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
from app.image.processor import normalize_detail_slice, save_image_variants
from app.image.visual_quality import assess_dimensions
from app.providers.base import ProviderError
from app.providers.registry import build_provider
from app.workers.callback_outbox import CallbackOutboxStore

logging.basicConfig(level=logging.INFO, format="[%(asctime)s] [%(levelname)s] %(message)s")
logger = logging.getLogger("tide.worker")

# P1-002: 原子领取最低分任务 + 写入带 lease_token 的独占租约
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

# P1-002: 校验所有权后原子续租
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

# P1-014: 原子三级并发配额申请（先清理过期宕机槽位 -> 校验全局/租户/模型限额 -> 任一超限则全量回滚）
LUA_ACQUIRE_CONCURRENCY = """
local now = tonumber(ARGV[1])
local deadline = tonumber(ARGV[2])
local token = ARGV[3]
local g_lim = tonumber(ARGV[4])
local t_lim = tonumber(ARGV[5])
local m_lim = tonumber(ARGV[6])

redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', now)
redis.call('ZREMRANGEBYSCORE', KEYS[2], '-inf', now)
redis.call('ZREMRANGEBYSCORE', KEYS[3], '-inf', now)

if redis.call('ZCARD', KEYS[1]) >= g_lim then return 0 end
if redis.call('ZCARD', KEYS[2]) >= t_lim then return 0 end
if redis.call('ZCARD', KEYS[3]) >= m_lim then return 0 end

redis.call('ZADD', KEYS[1], deadline, token)
redis.call('ZADD', KEYS[2], deadline, token)
redis.call('ZADD', KEYS[3], deadline, token)
return 1
"""

# P1-014: 原子续期并发槽位（仅当该 slot_token 仍存在时续期）
LUA_RENEW_CONCURRENCY = """
local deadline = tonumber(ARGV[1])
local token = ARGV[2]
local s = redis.call('ZSCORE', KEYS[1], token)
if not s then return 0 end
redis.call('ZADD', KEYS[1], deadline, token)
redis.call('ZADD', KEYS[2], deadline, token)
redis.call('ZADD', KEYS[3], deadline, token)
return 1
"""

# P1-014: 幂等释放三级并发配额（重复释放安全，永不出现负数）
LUA_RELEASE_CONCURRENCY = """
local token = ARGV[1]
local removed = 0
removed = removed + redis.call('ZREM', KEYS[1], token)
redis.call('ZREM', KEYS[2], token)
redis.call('ZREM', KEYS[3], token)
return removed
"""

# P1-016: 原子过期租约恢复（防多 Worker 重复恢复、防已完成任务重跑、记录恢复次数）
LUA_RECOVER_EXPIRED_LEASE = """
local task_no = ARGV[1]
local now = tonumber(ARGV[2])
local max_recoveries = tonumber(ARGV[3])

local deadline = redis.call('ZSCORE', KEYS[1], task_no)
if (not deadline) or (tonumber(deadline) > now) then
    return 0
end

-- 清理旧租约
redis.call('ZREM', KEYS[1], task_no)
redis.call('DEL', KEYS[2])

-- 已完成任务严禁重新入队
if redis.call('SISMEMBER', KEYS[5], task_no) == 1 then
    return -1
end

-- 无载荷不重入队
if redis.call('HEXISTS', KEYS[3], task_no) == 0 then
    return -2
end

local rec_count = tonumber(redis.call('HINCRBY', KEYS[6], task_no, 1))
if rec_count > max_recoveries then
    return -3
end

redis.call('ZADD', KEYS[4], now, task_no)
return 1
"""


class TideQueueWorker:
    """
    TIDE 潮汐 AI V1.1.1 生产级异步队列 Worker
    - P1-013: 独立持久化回调 Outbox (SQLite WAL 原子锁定 + 指数退避 + 死信 + 人工恢复)
    - P1-014: Redis Lua 原子三级并发配额 (全局/租户/模型 ZSET 槽位租约，宕机自愈，幂等释放)
    - P1-016: Redis Lua 原子过期租约恢复 (防多 Worker 重复恢复与已完成任务重跑)
    """

    def __init__(self, worker_id: Optional[str] = None, outbox_db_path: Optional[str] = None):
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
        self.outbox = CallbackOutboxStore(db_path=outbox_db_path)
        self.active_jobs = 0
        self.processed_total = 0
        self.failed_total = 0
        self.last_heartbeat = 0.0
        self.last_recovery_scan = 0.0

    def _post_signed_raw(self, url: str, raw_str: str) -> Tuple[bool, str]:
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
                err = f"HTTP {resp.status_code}: {resp.text[:220]}"
                logger.warning("Signed callback failed to %s: %s", path, err)
                return False, err
            return True, ""
        except Exception as exc:
            err = str(exc)
            logger.error("Signed callback exception to %s: %s", path, err)
            return False, err

    def send_callback_reliable(self, url: str, payload: Dict[str, Any]) -> bool:
        """P1-013: 先持久化写入 Outbox，再立即尝试投递；失败自动保留由退避循环恢复"""
        event_id = str(payload.get("event_id") or f"{payload.get('event')}:{payload.get('task_no')}:{secrets.token_hex(6)}")
        payload["event_id"] = event_id
        self.outbox.enqueue(
            event_id=event_id,
            task_no=str(payload.get("task_no") or ""),
            subtask_no=str(payload.get("subtask_no")) if payload.get("subtask_no") else None,
            target_url=url,
            payload=payload,
        )
        sent, _ = self.flush_pending_callbacks(max_items=5)
        rec = self.outbox.get_by_event_id(event_id)
        return bool(rec and rec["status"] == "succeeded")

    def flush_pending_callbacks(self, max_items: int = 20) -> Tuple[int, int]:
        """P1-013: 原子领取到期回调事件并发送；成功后再安全清理任务载荷"""
        rows = self.outbox.claim_due(self.worker_id, limit=max_items, lock_seconds=30)
        sent = 0
        failed = 0
        for row in rows:
            token = str(row["lock_token"])
            ok, err = self._post_signed_raw(row["target_url"], row["payload"])
            if ok:
                updated = self.outbox.mark_succeeded(row["event_id"], token)
                if not updated:
                    logger.warning("Outbox lock_token expired before mark_succeeded for %s; skipping cleanup", row["event_id"])
                    continue
                sent += 1
                try:
                    p = json.loads(row["payload"])
                    if p.get("event") == "task_finished" and p.get("task_no"):
                        self.redis.sadd(f"{self.prefix}completed", p["task_no"])
                        self.redis.expire(f"{self.prefix}completed", 86400)
                        self.redis.hdel(f"{self.prefix}payloads", p["task_no"])
                except Exception:
                    pass
            else:
                res_status = self.outbox.mark_failed(row["event_id"], err, lock_token=token)
                if res_status != "stale_token":
                    failed += 1
        return sent, failed

    def send_heartbeat(self) -> None:
        cb_url = settings.BACKEND_CALLBACK_URL
        hb_url = cb_url.replace("/worker/callback", "/worker/heartbeat")
        raw = json.dumps(
            {
                "worker_id": self.worker_id,
                "hostname": self.hostname,
                "concurrency": settings.WORKER_CONCURRENCY,
                "active_jobs": self.active_jobs,
                "processed_total": self.processed_total,
                "failed_total": self.failed_total,
                "status": "busy" if self.active_jobs > 0 else "online",
            },
            ensure_ascii=False,
            separators=(",", ":"),
        )
        self._post_signed_raw(hb_url, raw)
        self.last_heartbeat = time.time()

    def claim_next_task(self) -> Tuple[Optional[str], Optional[str]]:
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

    def recover_stale_leases(self, max_recoveries: int = 5) -> int:
        """P1-016: 使用 Redis Lua 原子校验过期租约并重新入队，防止多 Worker 重复恢复或重跑已完成任务"""
        now = int(time.time())
        candidates = self.redis.zrangebyscore(f"{self.prefix}leased", 0, now)
        recovered = 0
        for task_no in candidates:
            code = int(
                self.redis.eval(
                    LUA_RECOVER_EXPIRED_LEASE,
                    6,
                    f"{self.prefix}leased",
                    f"{self.prefix}lease:{task_no}",
                    f"{self.prefix}payloads",
                    f"{self.prefix}priority",
                    f"{self.prefix}completed",
                    f"{self.prefix}recovery_counts",
                    task_no,
                    str(now),
                    str(max_recoveries),
                )
            )
            if code == 1:
                recovered += 1
                logger.warning("Atomically recovered expired task lease: %s", task_no)
        self.last_recovery_scan = time.time()
        return recovered

    def acquire_concurrency(
        self,
        tenant_id: int,
        model_code: str,
        model_limit: int,
        tenant_limit: Optional[int] = None,
        global_limit: Optional[int] = None,
        slot_ttl: Optional[int] = None,
    ) -> Optional[str]:
        """P1-014: Redis Lua 原子申请三级并发配额；成功返回唯一 slot_token，超限全量回滚返回 None"""
        now = int(time.time())
        ttl = slot_ttl if slot_ttl is not None else settings.WORKER_LEASE_TTL_SECONDS
        deadline = now + ttl
        slot_token = f"{self.worker_id}:{secrets.token_hex(10)}"
        ok = int(
            self.redis.eval(
                LUA_ACQUIRE_CONCURRENCY,
                3,
                f"{self.prefix}slots:global",
                f"{self.prefix}slots:tenant:{tenant_id}",
                f"{self.prefix}slots:model:{model_code}",
                str(now),
                str(deadline),
                slot_token,
                str(global_limit if global_limit is not None else settings.WORKER_GLOBAL_MAX_CONCURRENCY),
                str(tenant_limit if tenant_limit is not None else settings.WORKER_DEFAULT_USER_CONCURRENCY),
                str(max(1, model_limit)),
            )
        )
        return slot_token if ok == 1 else None

    def renew_concurrency(self, tenant_id: int, model_code: str, slot_token: str) -> bool:
        deadline = int(time.time()) + settings.WORKER_LEASE_TTL_SECONDS
        ok = int(
            self.redis.eval(
                LUA_RENEW_CONCURRENCY,
                3,
                f"{self.prefix}slots:global",
                f"{self.prefix}slots:tenant:{tenant_id}",
                f"{self.prefix}slots:model:{model_code}",
                str(deadline),
                slot_token,
            )
        )
        return ok == 1

    def release_concurrency(self, tenant_id: int, model_code: str, slot_token: str) -> int:
        """P1-014: 幂等释放三级并发配额"""
        return int(
            self.redis.eval(
                LUA_RELEASE_CONCURRENCY,
                3,
                f"{self.prefix}slots:global",
                f"{self.prefix}slots:tenant:{tenant_id}",
                f"{self.prefix}slots:model:{model_code}",
                slot_token,
            )
        )

    def get_concurrency_snapshot(self, tenant_id: Optional[int] = None, model_code: Optional[str] = None) -> Dict[str, int]:
        now = int(time.time())
        g_key = f"{self.prefix}slots:global"
        self.redis.zremrangebyscore(g_key, "-inf", now)
        snap = {"global": int(self.redis.zcard(g_key))}
        if tenant_id is not None:
            t_key = f"{self.prefix}slots:tenant:{tenant_id}"
            self.redis.zremrangebyscore(t_key, "-inf", now)
            snap["tenant"] = int(self.redis.zcard(t_key))
        if model_code is not None:
            m_key = f"{self.prefix}slots:model:{model_code}"
            self.redis.zremrangebyscore(m_key, "-inf", now)
            snap["model"] = int(self.redis.zcard(m_key))
        return snap

    def _is_cancelled(self, task_no: str) -> bool:
        return bool(self.redis.exists(f"{self.prefix}cancel:{task_no}"))

    def _start_lease_renewer(
        self, task_no: str, lease_token: str, tenant_id: int, model_code: str, slot_token: str
    ) -> Tuple[threading.Event, threading.Thread]:
        stop_ev = threading.Event()

        def _loop() -> None:
            interval = max(5, settings.WORKER_LEASE_RENEW_INTERVAL_SECONDS)
            while not stop_ev.wait(interval):
                if not self.renew_lease(task_no, lease_token):
                    logger.warning("Lease lost for task %s", task_no)
                    break
                self.renew_concurrency(tenant_id, model_code, slot_token)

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

        slot_token = self.acquire_concurrency(tenant_id, model_code, model_limit)
        if not slot_token:
            self.release_lease(task_no, lease_token)
            self.redis.zadd(f"{self.prefix}priority", {task_no: time.time() + 2})
            return

        stop_ev, renew_thread = self._start_lease_renewer(task_no, lease_token, tenant_id, model_code, slot_token)
        self.active_jobs += 1
        try:
            self.send_callback_reliable(callback_url, {
                "event": "task_started",
                "event_id": f"start:{task_no}:{lease_token[:16]}",
                "task_no": task_no,
                "worker_id": self.worker_id,
            })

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

            self.send_callback_reliable(callback_url, {
                "event": "task_finished",
                "event_id": f"finish:{task_no}:{lease_token[:16]}",
                "task_no": task_no,
                "worker_id": self.worker_id,
            })
            self.processed_total += 1
        finally:
            stop_ev.set()
            renew_thread.join(timeout=2.0)
            self.active_jobs = max(0, self.active_jobs - 1)
            self.release_concurrency(tenant_id, model_code, slot_token)
            self.release_lease(task_no, lease_token)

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
                if params.get("visual_pro"):
                    required = int(params.get("required_ref_count") or 0)
                    if not 1 <= required <= 4 or len(ref_paths) != required:
                        raise ProviderError("专业版参考素材缺失，拒绝无参考图生成", error_code="VISUAL_REF_MISSING", http_status=422)
                    if runtime.get("adapter_class") not in ("seedream", "verification_sandbox"):
                        raise ProviderError("专业版模型不支持参考图", error_code="VISUAL_REF_UNSUPPORTED", http_status=422)
                if task_type == "video_gen":
                    video_res = provider.generate_video(
                        prompt=prompt,
                        ref_image_paths=ref_paths,
                        duration=int(params.get("duration") or 4),
                        aspect_ratio=str(params.get("aspect_ratio") or "9:16"),
                        resolution=str(params.get("resolution") or "720p"),
                    )
                    final_meta, video_url, remote_id = self._poll_video_until_ready(
                        provider=provider,
                        initial_res=video_res,
                        task_no=task_no,
                        timeout_sec=int(runtime.get("timeout_seconds") or 240),
                    )
                    saved_video = self._save_video_file(
                        provider=provider,
                        video_url=video_url,
                        remote_task_id=remote_id,
                        tenant_id=tenant_id,
                        subtask_no=subtask_no,
                    )
                    return self.send_callback_reliable(callback_url, {
                        "event": "subtask_succeeded",
                        "event_id": f"sub_ok:{subtask_no}",
                        "task_no": task_no,
                        "subtask_no": subtask_no,
                        "worker_id": self.worker_id,
                        "provider_code": runtime.get("provider_code"),
                        "latency_ms": int((time.time() - start_ts) * 1000),
                        "estimated_cost": float(final_meta.get("estimated_cost") or 1.5),
                        "result": {
                            **saved_video,
                            "original_name": f"{subtask.get('slot_label') or subtask_no}.mp4",
                            "mime_type": "video/mp4",
                            "metadata": final_meta,
                        },
                    })

                output = provider.generate_image(
                    prompt=prompt,
                    resolution=str(params.get("resolution") or "1K"),
                    aspect_ratio=str(params.get("aspect_ratio") or "1:1"),
                    ref_image_paths=ref_paths,
                    extra_params=params,
                )
                image_bytes = output.image_bytes
                out_mime = output.mime_type
                if not image_bytes:
                    raise ProviderError("模型未返回有效图像数据", error_code="EMPTY_IMAGE_OUTPUT", http_status=502, retryable=True)
                if task_type == "detail_page" and params.get("width") and params.get("section_height"):
                    image_bytes = normalize_detail_slice(
                        image_bytes=image_bytes,
                        target_width=int(params["width"]),
                        target_height=int(params["section_height"]),
                    )
                    out_mime = "image/png"
                saved = save_image_variants(
                    image_bytes=image_bytes,
                    tenant_id=tenant_id,
                    task_no=task_no,
                    subtask_no=subtask_no,
                    mime_type=out_mime,
                    model_code=str(runtime.get("model_code", "")),
                    embed_metadata=bool(params.get("aigc_metadata_enabled", True)),
                    add_visible_badge=bool(params["aigc_visible_watermark"]) if "aigc_visible_watermark" in params else None,
                )
                metadata = dict(output.metadata or {})
                if saved.get("aigc_metadata"):
                    metadata["aigc_compliance"] = saved["aigc_metadata"]
                if params.get("visual_pro"):
                    metadata["visual_quality"] = assess_dimensions(
                        saved["width"], saved["height"], str(params.get("resolution")),
                        str(params.get("aspect_ratio")), bool(output.is_sandbox),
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
                        "metadata": metadata,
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
            "event_id": f"sub_fail:{subtask_no}:{secrets.token_hex(4)}",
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

    def _extract_video_url(self, payload: Dict[str, Any]) -> Optional[str]:
        if not isinstance(payload, dict):
            return None
        for key in ("video_url", "url", "download_url"):
            val = payload.get(key)
            if isinstance(val, str) and val.startswith(("http://", "https://")):
                return val
        for nested_key in ("output", "content", "result", "data"):
            nested = payload.get(nested_key)
            if isinstance(nested, dict):
                found = self._extract_video_url(nested)
                if found:
                    return found
        return None

    def _poll_video_until_ready(
        self,
        provider: Any,
        initial_res: Dict[str, Any],
        task_no: str,
        timeout_sec: int = 240,
        poll_interval: float = 5.0,
    ) -> Tuple[Dict[str, Any], Optional[str], Optional[str]]:
        """异步视频生成状态机：pending/queued/in_progress -> 轮询 -> succeeded/failed/cancelled"""
        status = str(initial_res.get("status") or "").strip().lower()
        remote_id = str(initial_res.get("id") or initial_res.get("task_id") or "").strip() or None
        direct_url = self._extract_video_url(initial_res)

        if status in ("succeeded", "completed", "done") and (direct_url or remote_id):
            return initial_res, direct_url, remote_id
        if status in ("failed", "error", "cancelled", "canceled"):
            err = str(initial_res.get("error") or initial_res.get("message") or "上游视频生成失败")
            raise ProviderError(err, error_code="VIDEO_GENERATION_FAILED", http_status=502, retryable=False)
        if not remote_id:
            if direct_url:
                return initial_res, direct_url, None
            raise ProviderError("视频服务未返回有效的远程任务 ID 或成片地址", error_code="VIDEO_INVALID_RESPONSE", http_status=502, retryable=False)

        deadline = time.time() + max(30, min(600, timeout_sec))
        last_res = initial_res
        while time.time() < deadline:
            if self._is_cancelled(task_no):
                try:
                    provider.cancel_task(remote_id)
                except Exception:
                    pass
                raise ProviderError("视频任务已被用户取消", error_code="TASK_CANCELLED", http_status=499, retryable=False)

            time.sleep(poll_interval)
            last_res = provider.get_task_status(remote_id)
            cur_status = str(last_res.get("status") or "").strip().lower()
            cur_url = self._extract_video_url(last_res)
            if cur_status in ("succeeded", "completed", "done"):
                return last_res, cur_url, remote_id
            if cur_status in ("failed", "error", "cancelled", "canceled"):
                err = str(last_res.get("error") or last_res.get("message") or f"视频任务终止 ({cur_status})")
                raise ProviderError(err, error_code="VIDEO_GENERATION_FAILED", http_status=502, retryable=False)

        raise ProviderError(
            f"视频生成轮询超时（>{timeout_sec}s，remote_id={remote_id}）",
            error_code="VIDEO_POLL_TIMEOUT",
            http_status=504,
            retryable=True,
        )

    def _save_video_file(
        self,
        provider: Any,
        video_url: Optional[str],
        remote_task_id: Optional[str],
        tenant_id: int,
        subtask_no: str,
    ) -> Dict[str, Any]:
        from datetime import datetime
        from pathlib import Path
        from app.core.config import settings

        video_bytes = provider.download_video_bytes(video_url=video_url, remote_task_id=remote_task_id)
        if not video_bytes:
            raise ProviderError("生成的视频文件为空", error_code="EMPTY_VIDEO_OUTPUT", http_status=502, retryable=True)
        date_prefix = datetime.utcnow().strftime("%Y/%m/%d")
        storage_key = f"tenant_{tenant_id}/{date_prefix}/{subtask_no}.mp4"
        dest = Path(settings.STORAGE_LOCAL_ROOT) / storage_key
        dest.parent.mkdir(parents=True, exist_ok=True)
        dest.write_bytes(video_bytes)
        return {
            "storage_key": storage_key,
            "file_size": len(video_bytes),
        }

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
        logger.info("TIDE AI Queue Worker V1.1.1 [%s] started on %s", self.worker_id, self.hostname)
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
