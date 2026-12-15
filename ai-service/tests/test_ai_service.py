from __future__ import annotations

import json
import secrets
import time
from pathlib import Path

import pytest
from fastapi.testclient import TestClient
from PIL import Image

from app.agents.ecommerce_agent import run_agent_plan, run_assist_action
from app.core.config import settings
from app.core.security import sign_service_request
from app.core.ssrf import SSRFViolationError, validate_outbound_url
from app.core.storage_guard import StorageAccessError, safe_resolve_storage_path
from app.image.processor import analyze_image_cv, stitch_long_detail_image
from app.main import app
from app.providers.base import ProviderError
from app.providers.registry import build_provider
from app.workers.queue_worker import TideQueueWorker

client = TestClient(app)


def _signed_post(path: str, payload: dict, timestamp: str | None = None, nonce: str | None = None, service_id: str = "tide-php-backend"):
    raw = json.dumps(payload, separators=(",", ":")).encode("utf-8")
    headers = sign_service_request("POST", path, raw, service_id=service_id, timestamp=timestamp, nonce=nonce)
    headers["Content-Type"] = "application/json"
    return client.post(path, content=raw, headers=headers)


# --- P0-002: Minimal health check ---
def test_health_endpoint_does_not_leak_internal_config():
    resp = client.get("/health")
    assert resp.status_code == 200
    data = resp.json()
    assert data["service"] == "tide-ai-service"
    assert "registered_providers" not in data


# --- P0-001: Internal HMAC auth, expiration, replay ---
def test_internal_endpoints_reject_unauthenticated_requests():
    r1 = client.post("/internal/image/analyze", json={"tenant_id": 1, "storage_key": "tenant_1/a.png"})
    assert r1.status_code == 401
    r2 = client.post("/internal/providers/test", json={"provider_code": "seedream", "adapter_class": "seedream"})
    assert r2.status_code == 401


def test_internal_auth_rejects_expired_timestamp_and_nonce_replay():
    old_ts = str(int(time.time()) - 900)
    r_exp = _signed_post(
        "/internal/providers/test",
        {"provider_code": "verification_sandbox", "adapter_class": "verification_sandbox", "is_sandbox": True},
        timestamp=old_ts,
    )
    assert r_exp.status_code == 401

    shared_nonce = secrets.token_hex(16)
    payload = {"provider_code": "verification_sandbox", "adapter_class": "verification_sandbox", "is_sandbox": True}
    r_ok = _signed_post("/internal/providers/test", payload, nonce=shared_nonce)
    assert r_ok.status_code == 200
    assert r_ok.json()["ok"] is True

    # Replay same nonce -> MUST fail with 401
    r_replay = _signed_post("/internal/providers/test", payload, nonce=shared_nonce)
    assert r_replay.status_code == 401


# --- P0-003: SSRF Protection ---
@pytest.mark.parametrize(
    "bad_url",
    [
        "http://127.0.0.1:6379",
        "http://localhost:8000/api/v1/health",
        "http://169.254.169.254/latest/meta-data/",
        "https://127.0.0.1/v1",
        "https://10.0.0.1/v1",
        "file:///etc/passwd",
        "https://evil-untrusted-domain.example.com/v1",
        "https://user:pass@api.openai.com/v1",
    ],
)
def test_ssrf_blocks_dangerous_and_non_whitelisted_urls(bad_url: str):
    with pytest.raises(SSRFViolationError):
        validate_outbound_url(bad_url)


def test_providers_test_blocks_ssrf_to_redis():
    resp = _signed_post(
        "/internal/providers/test",
        {
            "provider_code": "openai_compatible",
            "adapter_class": "openai_compatible",
            "api_base_url": "http://127.0.0.1:6379",
            "api_key": "sk-test",
        },
    )
    assert resp.status_code == 200
    body = resp.json()
    assert body["ok"] is False
    assert body["error_code"] == "SSRF_BLOCKED"


# --- P0-004: File Path Containment ---
def test_storage_guard_blocks_traversal_cross_tenant_and_fake_images():
    root = Path(settings.STORAGE_LOCAL_ROOT)
    t_dir = root / "tenant_999"
    t_dir.mkdir(parents=True, exist_ok=True)
    valid_png = t_dir / "valid.png"
    fake_png = t_dir / "fake.png"
    Image.new("RGB", (64, 64), (64, 92, 255)).save(valid_png)
    fake_png.write_text("<?php echo 1; ?>", encoding="utf-8")

    try:
        # Allowed own tenant valid image
        resolved = safe_resolve_storage_path("tenant_999/valid.png", tenant_id=999)
        assert resolved == valid_png.resolve()

        # Path traversal blocked
        with pytest.raises(StorageAccessError):
            safe_resolve_storage_path("../../.env", tenant_id=999)

        # Absolute path blocked
        with pytest.raises(StorageAccessError):
            safe_resolve_storage_path("d:/download/TIDE-AI/.env", tenant_id=999)

        # Cross-tenant blocked
        with pytest.raises(StorageAccessError):
            safe_resolve_storage_path("tenant_999/valid.png", tenant_id=2)

        # Fake PNG magic blocked
        with pytest.raises(StorageAccessError):
            safe_resolve_storage_path("tenant_999/fake.png", tenant_id=999)

        # HTTP endpoint rejects traversal with 403
        r_bad = _signed_post("/internal/image/analyze", {"tenant_id": 999, "storage_key": "../../.env"})
        assert r_bad.status_code == 403

        # HTTP endpoint accepts valid tenant storage_key
        r_good = _signed_post("/internal/image/analyze", {"tenant_id": 999, "storage_key": "tenant_999/valid.png"})
        assert r_good.status_code == 200
        assert r_good.json()["ok"] is True
    finally:
        valid_png.unlink(missing_ok=True)
        fake_png.unlink(missing_ok=True)


# --- Provider & Agent core checks ---
def test_seedream_and_video_unconfigured_fail_explicitly():
    p_img = build_provider({
        "provider_code": "seedream",
        "adapter_class": "seedream",
        "api_base_url": "https://ark.cn-beijing.volces.com/api/v3",
        "api_key": "",
        "provider_model_name": "doubao-seedream-5-0-pro",
    })
    with pytest.raises(ProviderError) as exc:
        p_img.generate_image(prompt="test dress")
    assert exc.value.error_code == "PROVIDER_NOT_CONFIGURED"

    p_vid = build_provider({"provider_code": "video_generic", "adapter_class": "video_generic", "api_base_url": "", "api_key": ""})
    with pytest.raises(ProviderError) as exc2:
        p_vid.generate_video(prompt="turntable")
    assert exc2.value.error_code == "VIDEO_PROVIDER_NOT_CONFIGURED"


def test_opencv_and_agent_planning(tmp_path: Path):
    p1 = tmp_path / "sec1.png"
    p2 = tmp_path / "sec2.png"
    Image.new("RGB", (600, 800), (240, 244, 252)).save(p1)
    Image.new("RGB", (600, 800), (64, 92, 255)).save(p2)
    assert analyze_image_cv(str(p1))["aspect_ratio"] == "3:4"
    assert len(stitch_long_detail_image([str(p1), str(p2)], target_width=750)) > 1000

    res = run_agent_plan({"message": "帮我为这款女士服装制作一套 TikTok Shop 印尼市场的商品宣传图片，要求包含主图、卖点图、场景图、模特展示图和促销图", "agent_mode": True})
    assert res["plan"]["platform"] == "TikTok Shop"
    assert len(res["plan"]["slots"]) == 5

    rep = run_assist_action({"action": "analyze_reference", "assets": [{"local_path": str(p1)}]})
    assert "严禁包含任何第三方水印" in rep["reverse_prompt"]


# --- P1-002 & P1-003: Atomic Claim, Ownership Lease Renewal, Crash Recovery & Callback Persistence ---
def test_worker_atomic_claim_lease_renewal_and_crash_recovery():
    worker = TideQueueWorker(worker_id="worker-v11-test")
    task_no = f"TSK_LEASE_{secrets.token_hex(4)}"
    prefix = worker.prefix
    try:
        worker.redis.hset(f"{prefix}payloads", task_no, json.dumps({"task_no": task_no}))
        worker.redis.zadd(f"{prefix}priority", {task_no: 1})

        claimed, token = worker.claim_next_task()
        assert claimed == task_no
        assert token is not None

        # Valid owner can renew lease; wrong token cannot
        assert worker.renew_lease(task_no, token) is True
        assert worker.renew_lease(task_no, "wrong-worker:token") is False

        # Simulate expired lease -> crash recovery requeues it
        worker.redis.zadd(f"{prefix}leased", {task_no: time.time() - 10})
        recovered = worker.recover_stale_leases()
        assert recovered >= 1
        assert worker.redis.zscore(f"{prefix}priority", task_no) is not None
    finally:
        worker.redis.zrem(f"{prefix}priority", task_no)
        worker.redis.zrem(f"{prefix}leased", task_no)
        worker.redis.delete(f"{prefix}lease:{task_no}")
        worker.redis.hdel(f"{prefix}payloads", task_no)


def test_worker_callback_failure_persists_to_cb_pending():
    worker = TideQueueWorker(worker_id="worker-cb-test")
    cb_key = f"{worker.prefix}cb_pending"
    before = worker.redis.llen(cb_key)
    ok = worker.send_callback_reliable("http://127.0.0.1:19999/unreachable", {"event": "task_finished", "task_no": "TSK_CB_TEST"})
    assert ok is False
    after = worker.redis.llen(cb_key)
    assert after == before + 1
    # Clean up our test entry
    worker.redis.rpop(cb_key)


def test_stage9_sku_excel_template_and_row_validation():
    # 1. Generate real .xlsx template via signed internal endpoint
    tpl_resp = _signed_post("/internal/sku/template-xlsx", {})
    assert tpl_resp.status_code == 200
    b64 = tpl_resp.json()["content_b64"]
    assert len(b64) > 200

    # 2. Parse valid .xlsx
    ok_parse = _signed_post("/internal/sku/parse-excel", {"filename": "tide_sku_template.xlsx", "content_b64": b64})
    assert ok_parse.status_code == 200
    assert ok_parse.json()["valid_rows"] == 3
    assert ok_parse.json()["error_rows"] == 0

    # 3. Parse CSV with duplicate SKU and missing color -> exact error row numbers reported
    import base64 as _b64
    bad_csv = "sku_code,color,size,spec\nSKU-1,Red,M,cotton\nSKU-1,,L,cotton\n,Blue,S,cotton\n"
    bad_parse = _signed_post(
        "/internal/sku/parse-excel",
        {"filename": "bad.csv", "content_b64": _b64.b64encode(bad_csv.encode("utf-8")).decode("ascii")},
    )
    assert bad_parse.status_code == 200
    data = bad_parse.json()
    assert data["valid_rows"] == 1
    assert data["error_rows"] == 2
    assert data["errors"][0]["row_no"] == 3
    assert data["errors"][1]["row_no"] == 4
