from __future__ import annotations

import hashlib
import hmac
import logging
import secrets
import time
from typing import Dict, Optional

import redis
from fastapi import HTTPException, Request

from app.core.config import settings

sec_logger = logging.getLogger("tide.security")

_redis_client: Optional[redis.Redis] = None


def get_security_redis() -> redis.Redis:
    global _redis_client
    if _redis_client is None:
        _redis_client = redis.Redis(
            host=settings.REDIS_HOST,
            port=settings.REDIS_PORT,
            password=settings.REDIS_PASSWORD or None,
            db=settings.REDIS_DB,
            decode_responses=True,
            socket_connect_timeout=2,
        )
    return _redis_client


def canonical_signing_string(
    method: str,
    path: str,
    timestamp: str,
    nonce: str,
    raw_body: bytes,
) -> str:
    """
    PHP 与 Python 严格一致的规范化签名原文：
    {METHOD_UPPER}\n{PATH}\n{TIMESTAMP}\n{NONCE}\n{SHA256_HEX(RAW_BODY)}
    """
    body_hash = hashlib.sha256(raw_body).hexdigest()
    return f"{method.upper()}\n{path}\n{timestamp}\n{nonce}\n{body_hash}"


def sign_service_request(
    method: str,
    path: str,
    raw_body: bytes,
    service_id: str = "tide-ai-worker",
    secret: Optional[str] = None,
    timestamp: Optional[str] = None,
    nonce: Optional[str] = None,
) -> Dict[str, str]:
    key = (secret if secret is not None else settings.active_service_secret()).strip()
    if not key:
        raise RuntimeError("INTERNAL_SERVICE_SECRET is not configured")
    ts = timestamp if timestamp is not None else str(int(time.time()))
    nc = nonce if nonce is not None else secrets.token_hex(16)
    canonical = canonical_signing_string(method, path, ts, nc, raw_body)
    sig = hmac.new(key.encode("utf-8"), canonical.encode("utf-8"), hashlib.sha256).hexdigest()
    return {
        "X-Service-Id": service_id,
        "X-Service-Timestamp": ts,
        "X-Service-Nonce": nc,
        "X-Service-Signature": sig,
    }


def _verify_signature_with_rotation(canonical: str, signature: str) -> bool:
    candidates = [settings.active_service_secret()]
    prev = settings.INTERNAL_SERVICE_SECRET_PREVIOUS.strip()
    if prev:
        candidates.append(prev)
    for key in candidates:
        if not key:
            continue
        expected = hmac.new(key.encode("utf-8"), canonical.encode("utf-8"), hashlib.sha256).hexdigest()
        if hmac.compare_digest(expected, signature.lower()):
            return True
    return False


async def verify_internal_service_auth(request: Request) -> str:
    """
    FastAPI 依赖项：校验所有 /internal/* 内部接口的 HMAC-SHA256 签名、时间窗口、Redis Nonce 防重放与频率限制
    """
    service_id = (request.headers.get("x-service-id") or "").strip()
    ts_str = (request.headers.get("x-service-timestamp") or "").strip()
    nonce = (request.headers.get("x-service-nonce") or "").strip()
    signature = (request.headers.get("x-service-signature") or "").strip()
    client_ip = request.client.host if request.client else "unknown"
    path = request.url.path

    if not service_id or not ts_str or not nonce or not signature:
        sec_logger.warning("INTERNAL_AUTH_MISSING ip=%s path=%s service_id=%s", client_ip, path, service_id)
        raise HTTPException(status_code=401, detail="Missing internal service authentication headers")

    if service_id not in settings.allowed_services():
        sec_logger.warning("INTERNAL_AUTH_UNKNOWN_SERVICE ip=%s path=%s service_id=%s", client_ip, path, service_id)
        raise HTTPException(status_code=403, detail="Unauthorized service identity")

    if len(nonce) < 16 or len(nonce) > 128:
        sec_logger.warning("INTERNAL_AUTH_BAD_NONCE ip=%s path=%s service_id=%s", client_ip, path, service_id)
        raise HTTPException(status_code=401, detail="Invalid nonce format")

    try:
        ts_val = int(ts_str)
    except ValueError:
        sec_logger.warning("INTERNAL_AUTH_BAD_TS ip=%s path=%s", client_ip, path)
        raise HTTPException(status_code=401, detail="Invalid timestamp header")

    now = int(time.time())
    if abs(now - ts_val) > settings.INTERNAL_TIMESTAMP_WINDOW_SECONDS:
        sec_logger.warning("INTERNAL_AUTH_EXPIRED ip=%s path=%s delta=%ds", client_ip, path, abs(now - ts_val))
        raise HTTPException(status_code=401, detail="Request timestamp outside allowed window")

    raw_body = await request.body()
    canonical = canonical_signing_string(request.method, path, ts_str, nonce, raw_body)
    if not _verify_signature_with_rotation(canonical, signature):
        sec_logger.warning("INTERNAL_AUTH_BAD_SIG ip=%s path=%s service_id=%s", client_ip, path, service_id)
        raise HTTPException(status_code=401, detail="Invalid internal service signature")

    # Redis Nonce 防重放 + 内部接口频率限制
    try:
        r = get_security_redis()
        nonce_key = f"tide:sec:nonce:{service_id}:{nonce}"
        ttl = settings.INTERNAL_TIMESTAMP_WINDOW_SECONDS + 60
        is_new = r.set(nonce_key, "1", nx=True, ex=ttl)
        if not is_new:
            sec_logger.warning("INTERNAL_AUTH_REPLAY ip=%s path=%s service_id=%s nonce=%s", client_ip, path, service_id, nonce)
            raise HTTPException(status_code=401, detail="Replay attack detected: nonce already used")

        rl_key = f"tide:sec:rl:internal:{service_id}"
        count = int(r.incr(rl_key))
        if count == 1:
            r.expire(rl_key, 60)
        if count > settings.INTERNAL_RATE_LIMIT_PER_MIN:
            sec_logger.warning("INTERNAL_RATE_LIMIT ip=%s path=%s service_id=%s count=%d", client_ip, path, service_id, count)
            raise HTTPException(status_code=429, detail="Internal service rate limit exceeded")
    except HTTPException:
        raise
    except Exception as exc:
        sec_logger.error("INTERNAL_AUTH_REDIS_ERROR path=%s err=%s", path, exc)
        if settings.APP_ENV.lower() == "production":
            raise HTTPException(status_code=503, detail="Security nonce store unavailable")

    return service_id
