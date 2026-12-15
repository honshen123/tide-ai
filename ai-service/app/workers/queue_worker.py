from __future__ import annotations

import json
import logging
import secrets
import socket
import threading
import time
from typing import Any, Dict, List, Optional, Tuple
from urllib.parse import urlparse

import httpx
import redis

from app.core.config import settings
from app.core.security import sign_service_request
from app.core.storage_guard import StorageAccessError, safe_resolve_storage_path
from app.image.processor import save_image_variants
from app.providers.base import ProviderError
from app.providers.registry import build_provider

logging.basicConfig(level=logging.INFO, format="[%(asctime)s] [%(levelname)s] %(message)s")
logger = logging.getLogger("tide.worker")

# P1-002: 原子领取最低分任务 + 写入带 lease_token 的独占租约 Lua 脚本
LUA_CLAIM_TASK = """
local items = redis.call('ZRANGE', KEYS[1], 0, 0)
if #items == 0 then
    return nil
end
local task_no = items[1]
redis.call('ZREM', KEYS[1], task_no)
local lease_key = ARGV[1] .. task_no
redis.call('SET', lease_key, ARGV[2], 'EX', tonumber(ARGV[3]))
redis.call('ZADD', KEYS[2], tonumber(ARGV[4]), task_no)
return task_no
"""

# P1-002: 校验当前 Worker 所有权后原子续租 Lua 脚本
LUA_RENEW_LEASE = """
local current = redis.call('GET', KEYS[1])
if current ~= ARGV[1] then
    return 0
end
redis.call('EXPIRE', KEYS[1], tonumber(ARGV[2]))
redis.call('ZADD', KEYS[2], tonumber(ARGV[3]), ARGV[4])
return 1
"""

# P1-002: 校验所有权后原子释放租约
LUA_RELEASE_LEASE = """
local current = redis.call('GET', KEYS[1])
if current == ARGV[1] then
    redis.call('DEL', KEYS[1])
    redis.call('ZREM', KEYS[2], ARGV[2])
    return 1
end
return 0
"""


class TideQueueWorker:
    """
    TIDE 潮汐 AI 生产级异步队列 Worker (V1.1 加固版)
    - P0-001: 所有回调与心跳使用规范化 HMAC-SHA256 + Timestamp + Nonce 签名
    - P0-004: 参考图严格通过 safe_resolve_storage_path(storage_key, tenant_id) 解析
    - P1-002: Redis Lua 原子领取 + lease_token 所有权校验 + 后台定时续租 + 宕机租约恢复
    - P1-003: 持久化回调待发队列 + 指数退避重试，回调成功才清理任务载荷
    - P1-006: 全局 / 租户级 / 模型级三级并发限流，防单租户打满集群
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

    def _post_signed(self, url: str, payload: Dict[str, Any]) -> bool:
        raw_str = json.dumps(payload, ensure_ascii=False, separators=(",", ":"))
        raw_bytes = raw_str.encode("utf-8")
        path = urlparse(url).path or "/"
        auth_headers = sign_service_request(
            method="POST",
            path=path,
            raw_body=raw_bytes,
            service_id="tide-ai-worker",
        )
        try:
            with httpx.Client(timeout=15.0, trust_env=False) as client:
                resp = client.post(
                    url,
                    content=raw_bytes,
                    headers={"Content-Type": "application/json", **auth_headers},
                )
            if resp.status_code >= 400:
                logger.warning("Signed callback failed (%s) to %s: %s", resp.status_code, path, resp.text[:250])
                return False
            return True
        except Exception as exc:
            logger.error("Signed callback exception to %s: %s", path, exc)
            return False

    def send_callback_reliable(self, url: str, payload: Dict[str, Any]) -> bool:
        """P1-003: 发送回调；若失败则持久化到 Redis 回调补偿队列，网络恢复后指数退避重发"""
        if self._post_signed(url, payload):
            return True
        envelope = {
            "url": url,
            "payload": payload,
            "attempts": 1,
            "next_retry_at": time.time() + 2,
            "created_at": time.time(),
        }
        self.redis.rpush(f"{self.prefix}cb_pending", json.dumps(envelope, ensure_ascii=False))
        return False

    def flush_pending_callbacks(self, max_items: int = 20) -> Tuple[int, int]:
        """P1-003: 扫描并补偿重发之前失败的回调事件"""
        key = f"{self.prefix}cb_pending"
        dlq_key = f"{self.prefix}cb_dead_letter"
        sent = 0
        requeued = 0
        now = time.time()

        for _ in range(max_items):
            raw = self.redis.lpop(key)
            if not raw:
                break
            env = json.loads(raw)
            if float(env.get("next_retry_at", 0)) > now:
                self.redis.rpush(key, raw)
                break
            if self._post_signed(env["url"], env["payload"]):
                sent += 1
                # 若这是 task_finished 回调，成功后再安全清理载荷
                if env["payload"].get("event") == "task_finished":
                    tno = env["payload"].get("task_no")
                    if tno:
                        self.redis.hdel(f"{self.prefix}payloads", tno)
            else:
                attempts = int(env.get("attempts", 1)) + 1
                if attempts > 8:
                    self.redis.lpush(dlq_key, raw)
                else:
                    env["attempts"] = attempts
                    env["next_retry_at"] = now + min(120, 2 ** attempts)
                    self.redis.rpush(key, json.dumps(env, ensure_ascii=False))
                    requeued += 1
        return sent, requeued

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

    def claim_next_task(self) -> Tuple[Optional[str], Optional[str]]:
        """P1-002: Redis Lua 原子领取任务并生成唯一 lease_token"""
        lease_token = f"{self.worker_id}:{secrets.token_hex(12)}"
        ttl = settings.WORKER_LEASE_TTL_SECONDS
        deadline = int(time.time()) + ttl
        task_no = self.redis.eval(
            LUA_CLAIM_TASK,
            2,
            f"{self.prefix}priority",
            f"{self.prefix}leased",
            f"{self.prefix}lease:",
            lease_token,
            str(ttl),
            str(deadline),
        )
        if not task_no:
            return None, None
        return str(task_no), lease_token

    def renew_lease(self, task_no: str, lease_token: str) -> bool:
        """P1-002: 仅当当前 Worker 仍持有有效 lease_token 时才允许续租"""
        ttl = settings.WORKER_LEASE_TTL_SECONDS
        deadline = int(time.time()) + ttl
        ok = self.redis.eval(
            LUA_RENEW_LEASE,
            2,
            f"{self.prefix}lease:{task_no}",
            f"{self.prefix}leased",
            lease_token,
            str(ttl),
            str(deadline),
            task_no,
        )
        return bool(ok)

    def release_lease(self, task_no: str, lease_token: str) -> bool:
        ok = self.redis.eval(
            LUA_RELEASE_LEASE,
            2,
            f"{self.prefix}lease:{task_no}",
            f"{self.prefix}leased",
            lease_token,
            task_no,
        )
        return bool(ok)

    def recover_stale_leases(self) -> int:
        """P1-002: 扫描超时未续租任务，重新放回优先级队列实现 Worker 宕机恢复"""
        lease_key = f"{self.prefix}leased"
        now = time.time()
        stale = self.redis.zrangebyscore(lease_key, 0, now)
        recovered = 0
        for task_no in stale:
            if self.redis.zrem(lease_key, task_no):
                self.redis.delete(f"{self.prefix}lease:{task_no}")
                if self.redis.hexists(f"{self.prefix}payloads", task_no):
                    self.redis.zadd(f"{self.prefix}priority", {task_no: int(now)})
                    recovered += 1
                    logger.warning("Recovered expired task lease: %s", task_no)
        self.last_recovery_scan = now
        return recovered

    def _is_cancelled(self, task_no: str) -> bool:
        return bool(self.redis.exists(f"{self.prefix}cancel:{task_no}"))

    def _acquire_concurrency(self, tenant_id: int, model_code: str, model_limit: int) -> bool:
        """P1-006: 全局 / 租户级 / 模型级三级并发控制"""
        g_key = f"{self.prefix}conc:global"
        t_key = f"{self.prefix}conc:tenant:{tenant_id}"
        m_key = f"{self.prefix}conc:model:{model_code}"

        g_val = int(self.redis.incr(g_key))
        self.redis.expire(g_key, 300)
        t_val = int(self.redis.incr(t_key))
        self.redis.expire(t_key, 300)
        m_val = int(self.redis.incr(m_key))
        self.redis.expire(m_key, 300)

        if (
            g_val > settings.WORKER_GLOBAL_MAX_CONCURRENCY
            or t_val > settings.WORKER_DEFAULT_USER_CONCURRENCY
            or m_val > max(1, model_limit)
        ):
            self._release_concurrency(tenant_id, model_code)
            return False
        return True

    def _release_concurrency(self, tenant_id: int, model_code: str) -> None:
        for key in (
            f"{self.prefix}conc:global",
            f"{self.prefix}conc:tenant:{tenant_id}",
            f"{self.prefix}conc:model:{model_code}",
        ):
            val = self.redis.decr(key)
            if val < 0:
                self.redis.set(key, 0)

    def _start_lease_renewer(self, task_no: str, lease_token: str) -> Tuple[threading.Event, threading.Thread]:
        stop_ev = threading.Event()

        def _loop() -> None:
            interval = max(5, settings.WORKER_LEASE_RENEW_INTERVAL_SECONDS)
            while not stop_ev.wait(interval):
                if not self.renew_lease(task_no, lease_token):
                    logger.warning("Lease lost for task %s", task_no)
                    break

        t = threading.Thread(target=_loop, daemon=True)
        t.start()
        return stop_ev, t

    def process_job(self, job: Dict[str, Any], lease_token: str) -> None:
        task_no = str(job["task_no"])
        tenant_id = int(job["tenant_id"])
        task_type = str(job["task_type"])
        callback_url = str(job.get("callback_url") or settings.BACKEND_CALLBACK_URL)
        runtime = job.get("model_runtime") or {}
        model_code = str(runtime.get("model_code") or "unknown")
        model_limit = int(runtime.get("max_concurrency") or settings.WORKER_DEFAULT_MODEL_CONCURRENCY)

        if not self._acquire_concurrency(tenant_id, model_code, model_limit):
            self.release_lease(task_no, lease_token)
            self.redis.zadd(f"{self.prefix}priority", {task_no: time.time() + 2})
            return

        stop_ev, renew_thread = self._start_lease_renewer(task_no, lease_token)
        self.active_jobs += 1
        all_callbacks_ok = True
        try:
            self.send_callback_reliable(callback_url, {
                "event": "task_started",
                "event_id": f"start:{task_no}:{lease_token[:16]}",
                "task_no": task_no,
                "worker_id": self.worker_id,
            })

            # P0-004: 参考图严格经 safe_resolve_storage_path 解析
            ref_paths: List[str] = []
            for asset in job.get("input_assets") or []:
                skey = asset.get("storage_key")
                if skey:
                    try:
                        ref_paths.append(str(safe_resolve_storage_path(str(skey), tenant_id=tenant_id, require_image=True)))
                    except StorageAccessError as exc:
                        logger.warning("Skipping unsafe asset %s: %s", skey, exc)

            provider = build_provider(runtime)
            subtasks: List[Dict[str, Any]] = job.get("subtasks") or []

            for sub in subtasks:
                if self._is_cancelled(task_no):
                    logger.info("Task %s cancelled, stopping remaining subtasks", task_no)
                    break
                cb_ok = self._execute_subtask(
                    task_no=task_no,
                    tenant_id=tenant_id,
                    task_type=task_type,
                    subtask=sub,
                    ref_paths=ref_paths,
                    provider=provider,
                    runtime=runtime,
                    callback_url=callback_url,
                )
                all_callbacks_ok = all_callbacks_ok and cb_ok

            fin_ok = self.send_callback_reliable(callback_url, {
                "event": "task_finished",
                "event_id": f"finish:{task_no}:{lease_token[:16]}",
                "task_no": task_no,
                "worker_id": self.worker_id,
            })
            all_callbacks_ok = all_callbacks_ok and fin_ok
            self.processed_total += 1
        finally:
            stop_ev.set()
            renew_thread.join(timeout=2.0)
            self.active_jobs = max(0, self.active_jobs - 1)
            self._release_concurrency(tenant_id, model_code)
            self.release_lease(task_no, lease_token)
            # P1-003: 仅当回调成功时才删除任务载荷，否则保留用于补偿恢复
            if all_callbacks_ok:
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
    ) -> bool:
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
                return True
            try:
                if task_type == "video_gen":
                    video_res = provider.generate_video(
                        prompt=prompt,
                        ref_image_paths=ref_paths,
                        duration=int(params.get("duration") or 5),
                        aspect_ratio=str(params.get("aspect_ratio") or "9:16"),
                        resolution=str(params.get("resolution") or "720p"),
                    )
                    return self.send_callback_reliable(callback_url, {
                        "event": "subtask_succeeded",
                        "event_id": f"sub_ok:{subtask_no}",
                        "task_no": task_no,
                        "subtask_no": subtask_no,
                        "worker_id": self.worker_id,
                        "provider_code": runtime.get("provider_code"),
                        "latency_ms": int((time.time() - start_ts) * 1000),
                        "estimated_cost": 1.5,
                        "result": {"file_url": video_res.get("video_url"), "mime_type": "video/mp4", "metadata": video_res},
                    })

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
                return self.send_callback_reliable(callback_url, {
                    "event": "subtask_succeeded",
                    "event_id": f"sub_ok:{subtask_no}",
                    "task_no": task_no,
                    "subtask_no": subtask_no,
                    "worker_id": self.worker_id,
                    "provider_code": runtime.get("provider_code"),
                    "latency_ms": int((time.time() - start_ts) * 1000),
                    "estimated_cost": output.estimated_cost,
                    "result": {
                        **saved,
                        "original_name": f"{subtask.get('slot_label') or subtask_no}.png",
                        "is_sandbox": output.is_sandbox,
                        "metadata": output.metadata,
                    },
                })
            except ProviderError as pe:
                last_err = pe
                if not pe.retryable or attempt >= max_retries:
                    break
                time.sleep(min(30, 2 ** (attempt + 1)))
                attempt += 1
            except Exception as exc:
                last_err = ProviderError(str(exc), error_code="WORKER_EXCEPTION", http_status=500, retryable=False)
                break

        self.failed_total += 1
        err_code = last_err.error_code if last_err else "UNKNOWN_ERROR"
        err_msg = last_err.message if last_err else "未知错误"
        http_status = last_err.http_status if last_err else 500
        self.redis.lpush(
            f"{self.prefix}dead_letter",
            json.dumps({"task_no": task_no, "subtask_no": subtask_no, "error_code": err_code, "error": err_msg, "ts": int(time.time())}, ensure_ascii=False),
        )
        return self.send_callback_reliable(callback_url, {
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
        now = time.time()
        if now - self.last_heartbeat >= 15:
            self.send_heartbeat()
        if now - self.last_recovery_scan >= 30:
            self.recover_stale_leases()
        self.flush_pending_callbacks()

        task_no, lease_token = self.claim_next_task()
        if not task_no or not lease_token:
            return False

        raw = self.redis.hget(f"{self.prefix}payloads", task_no)
        if not raw:
            self.release_lease(task_no, lease_token)
            return False

        job = json.loads(raw)
        logger.info("Claimed task %s (token=%s)", task_no, lease_token[:18])
        self.process_job(job, lease_token)
        return True

    def run_forever(self) -> None:
        logger.info("TIDE AI Queue Worker V1.1 [%s] started on %s", self.worker_id, self.hostname)
        self.recover_stale_leases()
        self.send_heartbeat()
        while True:
            try:
                worked = self.poll_once()
                if not worked:
                    self.redis.brpop(f"{self.prefix}wakeup", timeout=1)
            except KeyboardInterrupt:
                logger.info("Worker stopping gracefully...")
                break
            except Exception as exc:
                logger.exception("Worker loop error: %s", exc)
                time.sleep(2)


if __name__ == "__main__":
    TideQueueWorker().run_forever()
