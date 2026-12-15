from __future__ import annotations

import hashlib
import hmac
import json
import logging
import socket
import time
from typing import Any, Dict, List, Optional

import httpx
import redis

from app.core.config import settings
from app.image.processor import save_image_variants
from app.providers.base import ProviderError
from app.providers.registry import build_provider

logging.basicConfig(level=logging.INFO, format="[%(asctime)s] [%(levelname)s] %(message)s")
logger = logging.getLogger("tide.worker")


class TideQueueWorker:
    """
    TIDE 潮汐 AI 异步队列 Worker
    特性:
    - Redis 优先级队列 (ZSET) 消费
    - 全局 / 用户级 / 模型级并发限制
    - 批量任务按子任务独立执行（单张失败不丢失整批数据）
    - 指数退避重试 + 死信队列
    - 取消信号实时响应
    - Worker 心跳上报 + 宕机租约过期恢复
    - HMAC-SHA256 签名回调通知 PHP 业务后端
    """

    def __init__(self, worker_id: Optional[str] = None):
        self.worker_id = worker_id or settings.WORKER_ID
        self.hostname = socket.gethostname()
        self.prefix = settings.REDIS_QUEUE_PREFIX
        self.redis = redis.Redis(
            host=settings.REDIS_HOST,
            port=settings.REDIS_PORT,
            password=settings.REDIS_PASSWORD or None,
            db=settings.REDIS_DB,
            decode_responses=True,
        )
        self.active_jobs = 0
        self.processed_total = 0
        self.failed_total = 0
        self.last_heartbeat = 0.0
        self.last_recovery_scan = 0.0

    def _sign_body(self, raw_body: str) -> str:
        return hmac.new(
            settings.INTERNAL_WEBHOOK_SECRET.encode("utf-8"),
            raw_body.encode("utf-8"),
            hashlib.sha256,
        ).hexdigest()

    def _post_signed(self, url: str, payload: Dict[str, Any]) -> bool:
        raw = json.dumps(payload, ensure_ascii=False, separators=(",", ":"))
        sig = self._sign_body(raw)
        try:
            with httpx.Client(timeout=15.0) as client:
                resp = client.post(
                    url,
                    content=raw.encode("utf-8"),
                    headers={"Content-Type": "application/json", "X-Tide-Signature": sig},
                )
            if resp.status_code >= 400:
                logger.warning("Signed callback failed (%s): %s", resp.status_code, resp.text[:300])
                return False
            return True
        except Exception as exc:
            logger.error("Callback exception to %s: %s", url, exc)
            return False

    def send_heartbeat(self) -> None:
        cb_url = settings.BACKEND_CALLBACK_URL
        hb_url = cb_url.replace("/worker/callback", "/worker/heartbeat")
        self._post_signed(
            hb_url,
            {
                "worker_id": self.worker_id,
                "hostname": self.hostname,
                "concurrency": settings.WORKER_CONCURRENCY,
                "active_jobs": self.active_jobs,
                "processed_total": self.processed_total,
                "failed_total": self.failed_total,
                "status": "busy" if self.active_jobs > 0 else "online",
            },
        )
        self.last_heartbeat = time.time()

    def recover_stale_leases(self) -> int:
        """Worker 启动或巡检时扫描已超时租约，将宕机遗留任务重新放回优先级队列"""
        lease_key = f"{self.prefix}leased"
        now = time.time()
        stale = self.redis.zrangebyscore(lease_key, 0, now)
        recovered = 0
        for task_no in stale:
            removed = self.redis.zrem(lease_key, task_no)
            if removed:
                # 若仍有载荷则重新入队
                if self.redis.hexists(f"{self.prefix}payloads", task_no):
                    self.redis.zadd(f"{self.prefix}priority", {task_no: int(now)})
                    recovered += 1
                    logger.warning("Recovered stale task lease: %s", task_no)
        self.last_recovery_scan = now
        return recovered

    def _is_cancelled(self, task_no: str) -> bool:
        return bool(self.redis.exists(f"{self.prefix}cancel:{task_no}"))

    def _acquire_concurrency(self, user_id: int, model_code: str, model_limit: int) -> bool:
        g_key = f"{self.prefix}conc:global"
        u_key = f"{self.prefix}conc:user:{user_id}"
        m_key = f"{self.prefix}conc:model:{model_code}"

        g_val = int(self.redis.incr(g_key))
        self.redis.expire(g_key, 300)
        u_val = int(self.redis.incr(u_key))
        self.redis.expire(u_key, 300)
        m_val = int(self.redis.incr(m_key))
        self.redis.expire(m_key, 300)

        if (
            g_val > settings.WORKER_GLOBAL_MAX_CONCURRENCY
            or u_val > settings.WORKER_DEFAULT_USER_CONCURRENCY
            or m_val > max(1, model_limit)
        ):
            self._release_concurrency(user_id, model_code)
            return False
        return True

    def _release_concurrency(self, user_id: int, model_code: str) -> None:
        for key in (
            f"{self.prefix}conc:global",
            f"{self.prefix}conc:user:{user_id}",
            f"{self.prefix}conc:model:{model_code}",
        ):
            val = self.redis.decr(key)
            if val < 0:
                self.redis.set(key, 0)

    def process_job(self, job: Dict[str, Any]) -> None:
        task_no = str(job["task_no"])
        tenant_id = int(job["tenant_id"])
        user_id = int(job["user_id"])
        task_type = str(job["task_type"])
        callback_url = str(job.get("callback_url") or settings.BACKEND_CALLBACK_URL)
        runtime = job.get("model_runtime") or {}
        model_code = str(runtime.get("model_code") or "unknown")
        model_limit = int(runtime.get("max_concurrency") or settings.WORKER_DEFAULT_MODEL_CONCURRENCY)

        if not self._acquire_concurrency(user_id, model_code, model_limit):
            # 超过并发阈值：延迟 2 秒放回队列
            self.redis.zadd(f"{self.prefix}priority", {task_no: time.time() + 2})
            return

        self.active_jobs += 1
        try:
            self._post_signed(callback_url, {
                "event": "task_started",
                "event_id": f"start:{task_no}:{int(time.time())}",
                "task_no": task_no,
                "worker_id": self.worker_id,
            })

            ref_paths: List[str] = [
                a["local_path"] for a in (job.get("input_assets") or []) if a.get("local_path")
            ]
            provider = build_provider(runtime)
            subtasks: List[Dict[str, Any]] = job.get("subtasks") or []

            for sub in subtasks:
                if self._is_cancelled(task_no):
                    logger.info("Task %s cancelled, stopping remaining subtasks", task_no)
                    break
                self._execute_subtask(
                    task_no=task_no,
                    tenant_id=tenant_id,
                    task_type=task_type,
                    subtask=sub,
                    ref_paths=ref_paths,
                    provider=provider,
                    runtime=runtime,
                    callback_url=callback_url,
                )

            self._post_signed(callback_url, {
                "event": "task_finished",
                "event_id": f"finish:{task_no}:{int(time.time())}",
                "task_no": task_no,
                "worker_id": self.worker_id,
            })
            self.processed_total += 1
        finally:
            self.active_jobs = max(0, self.active_jobs - 1)
            self._release_concurrency(user_id, model_code)
            self.redis.zrem(f"{self.prefix}leased", task_no)
            self.redis.hdel(f"{self.prefix}payloads", task_no)

    def _execute_subtask(
        self,
        task_no: str,
        tenant_id: int,
        task_type: str,
        subtask: Dict[str, Any],
        ref_paths: List[str],
        provider: Any,
        runtime: Dict[str, Any],
        callback_url: str,
    ) -> None:
        subtask_no = str(subtask["subtask_no"])
        prompt = str(subtask["prompt"])
        params = subtask.get("params") or {}
        params["slot_label"] = subtask.get("slot_label")
        if subtask.get("sku_code"):
            params["sku_code"] = subtask.get("sku_code")

        max_retries = settings.WORKER_MAX_RETRIES
        attempt = 0
        last_err: Optional[ProviderError] = None
        start_ts = time.time()

        while attempt <= max_retries:
            if self._is_cancelled(task_no):
                return
            try:
                if task_type == "video_gen":
                    video_res = provider.generate_video(
                        prompt=prompt,
                        ref_image_paths=ref_paths,
                        duration=int(params.get("duration") or 5),
                        aspect_ratio=str(params.get("aspect_ratio") or "9:16"),
                        resolution=str(params.get("resolution") or "720p"),
                    )
                    latency_ms = int((time.time() - start_ts) * 1000)
                    self._post_signed(callback_url, {
                        "event": "subtask_succeeded",
                        "event_id": f"sub_ok:{subtask_no}",
                        "task_no": task_no,
                        "subtask_no": subtask_no,
                        "worker_id": self.worker_id,
                        "provider_code": runtime.get("provider_code"),
                        "latency_ms": latency_ms,
                        "estimated_cost": 1.5,
                        "result": {
                            "file_url": video_res.get("video_url"),
                            "mime_type": "video/mp4",
                            "metadata": video_res,
                        },
                    })
                    return

                # 图像类任务（image_gen / product_set / detail_page / sku_batch / replicate）
                output = provider.generate_image(
                    prompt=prompt,
                    resolution=str(params.get("resolution") or "1K"),
                    aspect_ratio=str(params.get("aspect_ratio") or "1:1"),
                    ref_image_paths=ref_paths,
                    extra_params=params,
                )
                saved = save_image_variants(
                    image_bytes=output.image_bytes,
                    tenant_id=tenant_id,
                    task_no=task_no,
                    subtask_no=subtask_no,
                    mime_type=output.mime_type,
                )
                latency_ms = int((time.time() - start_ts) * 1000)
                self._post_signed(callback_url, {
                    "event": "subtask_succeeded",
                    "event_id": f"sub_ok:{subtask_no}",
                    "task_no": task_no,
                    "subtask_no": subtask_no,
                    "worker_id": self.worker_id,
                    "provider_code": runtime.get("provider_code"),
                    "latency_ms": latency_ms,
                    "estimated_cost": output.estimated_cost,
                    "result": {
                        **saved,
                        "original_name": f"{subtask.get('slot_label') or subtask_no}.png",
                        "is_sandbox": output.is_sandbox,
                        "metadata": output.metadata,
                    },
                })
                return
            except ProviderError as pe:
                last_err = pe
                if not pe.retryable or attempt >= max_retries:
                    break
                backoff = min(30, 2 ** (attempt + 1))
                logger.warning("Subtask %s transient error (%s), retry %d in %ds", subtask_no, pe.error_code, attempt + 1, backoff)
                time.sleep(backoff)
                attempt += 1
            except Exception as exc:
                last_err = ProviderError(str(exc), error_code="WORKER_EXCEPTION", http_status=500, retryable=False)
                break

        # 失败进入死信记录并通知后端（触发失败子任务自动退还积分）
        self.failed_total += 1
        err_code = last_err.error_code if last_err else "UNKNOWN_ERROR"
        err_msg = last_err.message if last_err else "未知错误"
        http_status = last_err.http_status if last_err else 500
        self.redis.lpush(
            f"{self.prefix}dead_letter",
            json.dumps({"task_no": task_no, "subtask_no": subtask_no, "error_code": err_code, "error": err_msg, "ts": int(time.time())}, ensure_ascii=False),
        )
        self._post_signed(callback_url, {
            "event": "subtask_failed",
            "event_id": f"sub_fail:{subtask_no}",
            "task_no": task_no,
            "subtask_no": subtask_no,
            "worker_id": self.worker_id,
            "provider_code": runtime.get("provider_code"),
            "http_status": http_status,
            "latency_ms": int((time.time() - start_ts) * 1000),
            "retry_count": attempt,
            "error_code": err_code,
            "error_message": err_msg,
        })

    def poll_once(self) -> bool:
        """从优先级队列原子弹出 1 条任务并执行；返回是否处理了任务"""
        now = time.time()
        if now - self.last_heartbeat >= 15:
            self.send_heartbeat()
        if now - self.last_recovery_scan >= 30:
            self.recover_stale_leases()

        prio_key = f"{self.prefix}priority"
        items = self.redis.zrange(prio_key, 0, 0)
        if not items:
            return False
        task_no = items[0]
        if not self.redis.zrem(prio_key, task_no):
            return False

        # 记录租约（防 Worker 宕机丢失任务）
        self.redis.zadd(f"{self.prefix}leased", {task_no: now + settings.WORKER_TASK_TIMEOUT_SECONDS})
        raw = self.redis.hget(f"{self.prefix}payloads", task_no)
        if not raw:
            self.redis.zrem(f"{self.prefix}leased", task_no)
            return False

        job = json.loads(raw)
        logger.info("Processing task %s (%s, %d subtasks)", task_no, job.get("task_type"), len(job.get("subtasks") or []))
        self.process_job(job)
        return True

    def run_forever(self) -> None:
        logger.info("TIDE AI Queue Worker [%s] started on %s", self.worker_id, self.hostname)
        self.recover_stale_leases()
        self.send_heartbeat()
        while True:
            try:
                worked = self.poll_once()
                if not worked:
                    # 阻塞等待唤醒信号或 1 秒轮询
                    self.redis.brpop(f"{self.prefix}wakeup", timeout=1)
            except KeyboardInterrupt:
                logger.info("Worker stopping gracefully...")
                break
            except Exception as exc:
                logger.exception("Worker loop error: %s", exc)
                time.sleep(2)


if __name__ == "__main__":
    TideQueueWorker().run_forever()
