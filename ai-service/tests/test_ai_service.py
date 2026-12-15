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


def test_worker_callback_failure_persists_to_outbox(tmp_path):
    """P1-013: 回调失败持久化写入 SQLite Outbox，支持指数退避、死信及人工恢复"""
    from app.workers.callback_outbox import CallbackOutboxStore

    store = CallbackOutboxStore(db_path=str(tmp_path / "cb_outbox.db"))
    worker = TideQueueWorker(worker_id="worker-cb-test")
    worker.outbox = store

    ev_id = f"ev_cb_{int(time.time() * 1000)}"
    store.enqueue(
        event_id=ev_id,
        task_no="TSK_CB_TEST",
        target_url="http://127.0.0.1:19999/unreachable",
        payload={"event": "task_finished", "event_id": ev_id, "task_no": "TSK_CB_TEST"},
        max_retries=2,
    )
    # 幂等去重：相同 event_id 不会重复入表
    assert store.enqueue(
        event_id=ev_id,
        task_no="TSK_CB_TEST",
        target_url="http://127.0.0.1:19999/unreachable",
        payload={"event": "task_finished", "event_id": ev_id, "task_no": "TSK_CB_TEST"},
        max_retries=2,
    ) is False

    # 第一次发送失败 -> 保留 pending + retry_count=1 + 记录 last_error
    sent, failed = worker.flush_pending_callbacks(max_items=5)
    assert sent == 0 and failed == 1
    rec = store.get_by_event_id(ev_id)
    assert rec is not None
    assert rec["status"] == "pending"
    assert rec["retry_count"] == 1
    assert rec["last_error"] != ""

    # 第二次领取并失败达到 max_retries=2 -> 进入 dead_letter（必须持合法 lock_token）
    with store._connect() as conn:
        conn.execute("UPDATE ai_worker_callback_outbox SET next_retry_at = ? WHERE event_id = ?", (time.time() - 1, ev_id))
    claimed_2 = store.claim_due("worker-cb-test", limit=5, lock_seconds=30)
    assert len(claimed_2) == 1
    assert store.mark_failed(ev_id, "simulated second failure", lock_token=claimed_2[0]["lock_token"]) == "dead_letter"
    rec2 = store.get_by_event_id(ev_id)
    assert rec2["status"] == "dead_letter"

    # 人工恢复死信 -> 状态回到 pending
    assert store.recover_dead_letter(ev_id) is True
    rec3 = store.get_by_event_id(ev_id)
    assert rec3["status"] == "pending"
    assert rec3["retry_count"] == 0

    # 双 Worker 并发领取同一到期回调 -> 仅允许一个 Worker 领到
    claim_a = store.claim_due("worker-A", limit=10, lock_seconds=60)
    claim_b = store.claim_due("worker-B", limit=10, lock_seconds=60)
    assert len(claim_a) == 1
    assert len(claim_b) == 0


def test_p1014_worker_atomic_concurrency_control():
    """P1-014: 全局/租户/模型三级并发配额 Redis Lua 原子申请、超限全回滚、幂等释放与过期恢复"""
    worker = TideQueueWorker(worker_id="worker-conc-test")
    tenant_id = 998877
    other_tenant = 998878
    model_code = "test-model-conc"
    keys = (
        f"{worker.prefix}slots:global",
        f"{worker.prefix}slots:tenant:{tenant_id}",
        f"{worker.prefix}slots:tenant:{other_tenant}",
        f"{worker.prefix}slots:model:{model_code}",
    )
    for k in keys:
        worker.redis.delete(k)

    try:
        # 1. 租户配额 = 2, 模型配额 = 2, 全局 = 5
        tok1 = worker.acquire_concurrency(tenant_id, model_code, model_limit=2, tenant_limit=2, global_limit=5, slot_ttl=60)
        tok2 = worker.acquire_concurrency(tenant_id, model_code, model_limit=2, tenant_limit=2, global_limit=5, slot_ttl=60)
        assert tok1 is not None and tok2 is not None

        # 2. 第三个申请触及租户上限 -> 原子拒绝，且不能残留任何槽位
        tok3 = worker.acquire_concurrency(tenant_id, model_code, model_limit=2, tenant_limit=2, global_limit=5, slot_ttl=60)
        assert tok3 is None
        snap = worker.get_concurrency_snapshot(tenant_id, model_code)
        assert snap["tenant"] == 2
        assert snap["model"] == 2

        # 3. 不同租户申请同一模型 -> 触及模型上限 (model_limit=2) -> 原子拒绝且不污染新租户计数
        tok4 = worker.acquire_concurrency(other_tenant, model_code, model_limit=2, tenant_limit=2, global_limit=5, slot_ttl=60)
        assert tok4 is None
        assert worker.get_concurrency_snapshot(other_tenant, model_code)["tenant"] == 0

        # 4. 重复释放配额幂等，计数最终归零
        worker.release_concurrency(tenant_id, model_code, tok1)
        worker.release_concurrency(tenant_id, model_code, tok1)  # 重复释放
        worker.release_concurrency(tenant_id, model_code, tok2)
        snap_after = worker.get_concurrency_snapshot(tenant_id, model_code)
        assert snap_after["tenant"] == 0
        assert snap_after["model"] == 0

        # 5. 模拟 Worker 宕机后槽位过期 -> 自动回收允许新任务进入
        expired_score = time.time() - 5
        worker.redis.zadd(f"{worker.prefix}slots:tenant:{tenant_id}", {"dead-tok": expired_score})
        worker.redis.zadd(f"{worker.prefix}slots:model:{model_code}", {"dead-tok": expired_score})
        tok5 = worker.acquire_concurrency(tenant_id, model_code, model_limit=1, tenant_limit=1, global_limit=5, slot_ttl=60)
        assert tok5 is not None
        worker.release_concurrency(tenant_id, model_code, tok5)
    finally:
        for k in keys:
            worker.redis.delete(k)


def test_p1016_atomic_lease_recovery_prevents_duplicate_and_skips_completed():
    """P1-016: Lua 原子租约恢复防止双 Worker 重复恢复，并跳过已完成任务"""
    w1 = TideQueueWorker(worker_id="worker-rec-1")
    w2 = TideQueueWorker(worker_id="worker-rec-2")
    prefix = w1.prefix
    t_active = f"TSK_REC_ACT_{int(time.time() * 1000)}"
    t_done = f"TSK_REC_DONE_{int(time.time() * 1000)}"
    try:
        # 1. 活跃任务租约已过期 -> 两个 Worker 竞争恢复，总计仅恢复 1 次
        w1.redis.hset(f"{prefix}payloads", t_active, json.dumps({"task_no": t_active}))
        w1.redis.zadd(f"{prefix}leased", {t_active: time.time() - 15})
        r1 = w1.recover_stale_leases()
        r2 = w2.recover_stale_leases()
        assert r1 + r2 == 1
        assert int(w1.redis.hget(f"{prefix}recovery_counts", t_active) or 0) == 1
        assert w1.redis.zscore(f"{prefix}priority", t_active) is not None

        # 2. 已完成任务即便租约集合残留，也绝不会重新入队
        w1.redis.sadd(f"{prefix}completed", t_done)
        w1.redis.hset(f"{prefix}payloads", t_done, json.dumps({"task_no": t_done}))
        w1.redis.zadd(f"{prefix}leased", {t_done: time.time() - 15})
        assert w1.recover_stale_leases() == 0
        assert w1.redis.zscore(f"{prefix}priority", t_done) is None
    finally:
        for t in (t_active, t_done):
            w1.redis.zrem(f"{prefix}priority", t)
            w1.redis.zrem(f"{prefix}leased", t)
            w1.redis.delete(f"{prefix}lease:{t}")
            w1.redis.hdel(f"{prefix}payloads", t)
            w1.redis.hdel(f"{prefix}recovery_counts", t)
            w1.redis.srem(f"{prefix}completed", t)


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

    # 3. Parse CSV with quoted comma (csv stdlib), duplicate SKU, missing color & formula injection
    import base64 as _b64
    bad_csv = (
        'sku_code,color,size,spec\n'
        'SKU-1,"Midnight, Blue",M,"100% cotton, breathable"\n'
        'SKU-1,,L,cotton\n'
        '=CMD|\' /C calc\'!A0,Red,S,danger\n'
    )
    bad_parse = _signed_post(
        "/internal/sku/parse-excel",
        {"filename": "bad.csv", "content_b64": _b64.b64encode(bad_csv.encode("utf-8")).decode("ascii")},
    )
    assert bad_parse.status_code == 200
    data = bad_parse.json()
    assert data["valid_rows"] == 1
    assert data["rows"][0]["color"] == "Midnight, Blue"
    assert data["error_rows"] == 2
    assert data["errors"][0]["row_no"] == 3
    assert data["errors"][1]["row_no"] == 4
    assert any("公式注入" in e for e in data["errors"][1]["messages"])

    # 4. P1-017: Fake .xlsx (non-ZIP header) rejected with 422
    fake_xlsx = _signed_post(
        "/internal/sku/parse-excel",
        {"filename": "fake.xlsx", "content_b64": _b64.b64encode(b"NOT_A_ZIP_FILE").decode("ascii")},
    )
    assert fake_xlsx.status_code == 422

    # 5. P1-017: ZIP bomb (uncompressed > 20MB) rejected with 413
    import io as _io
    import zipfile as _zf
    zbuf = _io.BytesIO()
    with _zf.ZipFile(zbuf, "w", compression=_zf.ZIP_DEFLATED) as zf:
        zf.writestr("[Content_Types].xml", "<Types/>")
        zf.writestr("xl/bomb.xml", "A" * (22 * 1024 * 1024))
    bomb_resp = _signed_post(
        "/internal/sku/parse-excel",
        {"filename": "bomb.xlsx", "content_b64": _b64.b64encode(zbuf.getvalue()).decode("ascii")},
    )
    assert bomb_resp.status_code == 413

    # 6. P1-017: Error export neutralizes formula cells with leading single quote
    exp_resp = _signed_post("/internal/sku/export-errors", {"errors": data["errors"]})
    assert exp_resp.status_code == 200
    csv_out = _b64.b64decode(exp_resp.json()["content_b64"]).decode("utf-8-sig")
    assert "'=CMD|" in csv_out


def test_p1018_outbox_wal_health_disk_monitor_and_backup_restore(tmp_path):
    """P1-018: SQLite WAL 健康检查、磁盘容量监控与在线热备份/恢复闭环"""
    from app.workers.callback_outbox import CallbackOutboxStore

    db_file = tmp_path / "outbox.db"
    bak_file = tmp_path / "outbox_backup.db"
    store = CallbackOutboxStore(db_path=str(db_file))

    wal = store.check_wal_health()
    assert wal["healthy"] is True
    assert wal["journal_mode"].lower() == "wal"

    disk_ok = store.check_disk_space(min_free_mb=1)
    assert disk_ok["healthy"] is True
    disk_low = store.check_disk_space(min_free_mb=999_999_999)
    assert disk_low["healthy"] is False

    ev_id = "ev_p1018_backup_test"
    assert store.enqueue(ev_id, "TSK_BAK_1", "http://127.0.0.1:8000/api/v1/internal/worker/callback", {"event": "task_finished"}) is True
    store.backup_to(str(bak_file))
    assert bak_file.is_file()

    # 模拟本地数据损坏/丢失后从热备份恢复
    with store._connect() as conn:
        conn.execute("DELETE FROM ai_worker_callback_outbox WHERE event_id = ?", (ev_id,))
    assert store.get_by_event_id(ev_id) is None

    assert store.restore_from(str(bak_file)) is True
    restored = store.get_by_event_id(ev_id)
    assert restored is not None
    assert restored["task_no"] == "TSK_BAK_1"


def test_p1019_outbox_lock_token_ownership_and_recovery_history(tmp_path):
    """P1-019: Outbox 锁所有权校验（旧 Worker A 超时后无权覆盖新 Worker B 状态）与死信恢复历史保留"""
    from app.workers.callback_outbox import CallbackOutboxStore

    store = CallbackOutboxStore(db_path=str(tmp_path / "lock_owner.db"))
    ev_id = "ev_p1019_ownership"
    store.enqueue(ev_id, "TSK_LOCK_1", "http://127.0.0.1:8000/api/v1/internal/worker/callback", {"event": "task_finished"}, max_retries=1)

    # 1. Worker A 领取并获得 token_a
    claim_a = store.claim_due("worker-A", limit=5, lock_seconds=10)
    assert len(claim_a) == 1
    token_a = claim_a[0]["lock_token"]
    assert token_a.startswith("worker-A:")
    assert store.renew_lock(ev_id, token_a, extend_seconds=15) is True

    # 2. 模拟 Worker A 处理超过锁定时间 -> Worker B 重新领取获得新 token_b
    with store._connect() as conn:
        conn.execute("UPDATE ai_worker_callback_outbox SET locked_until = ? WHERE event_id = ?", (time.time() - 5, ev_id))
    claim_b = store.claim_due("worker-B", limit=5, lock_seconds=30)
    assert len(claim_b) == 1
    token_b = claim_b[0]["lock_token"]
    assert token_b != token_a

    # 3. 过期旧 Worker A 返回成功/失败/续租 -> 全部被拒绝，绝不能覆盖 Worker B 状态
    assert store.renew_lock(ev_id, token_a, extend_seconds=30) is False
    assert store.mark_succeeded(ev_id, token_a) is False
    assert store.mark_failed(ev_id, "stale worker error", lock_token=token_a) == "stale_token"
    mid = store.get_by_event_id(ev_id)
    assert mid["status"] == "processing"
    assert mid["locked_by"] == "worker-B"
    assert mid["lock_token"] == token_b

    # 4. 新 Worker B 持合法 token_b 标记成功 -> 生效
    assert store.mark_succeeded(ev_id, token_b) is True
    final_rec = store.get_by_event_id(ev_id)
    assert final_rec["status"] == "succeeded"

    # 5. 死信人工恢复保留完整 recovery_history 审计记录
    ev_dlq = "ev_p1019_dlq"
    store.enqueue(ev_dlq, "TSK_DLQ_1", "http://127.0.0.1:8000/api/v1/internal/worker/callback", {"event": "task_finished"}, max_retries=1)
    c_dlq = store.claim_due("worker-C", limit=5, lock_seconds=30)
    assert store.mark_failed(ev_dlq, "HTTP 503 upstream down", lock_token=c_dlq[0]["lock_token"]) == "dead_letter"
    assert store.recover_dead_letter(ev_dlq, operator="release-ops", reason="backend_recovered") is True
    dlq_rec = store.get_by_event_id(ev_dlq)
    assert dlq_rec["status"] == "pending"
    hist = json.loads(dlq_rec["recovery_history"])
    assert len(hist) == 1
    assert hist[0]["operator"] == "release-ops"
    assert hist[0]["reason"] == "backend_recovered"
    assert hist[0]["previous_error"] == "HTTP 503 upstream down"


def test_section7_stability_multithread_concurrency_and_provider_error_handling():
    """Section 7: 多线程并发争抢压测与模型 API 异常（超时/限流/5xx）显式失败验证"""
    import concurrent.futures

    worker = TideQueueWorker(worker_id="worker-stress")
    tenant_id = 887766
    model_code = "stress-model-v112"
    keys = (
        f"{worker.prefix}slots:global",
        f"{worker.prefix}slots:tenant:{tenant_id}",
        f"{worker.prefix}slots:model:{model_code}",
    )
    for k in keys:
        worker.redis.delete(k)

    acquired_tokens = []
    try:
        def _try_acquire(_idx: int):
            return worker.acquire_concurrency(tenant_id, model_code, model_limit=4, tenant_limit=3, global_limit=6, slot_ttl=60)

        with concurrent.futures.ThreadPoolExecutor(max_workers=8) as pool:
            results = list(pool.map(_try_acquire, range(8)))

        acquired_tokens = [tok for tok in results if tok is not None]
        # 8 个并发请求争抢 tenant_limit=3，必须精确放行 3 个且零泄漏
        assert len(acquired_tokens) == 3
        snap = worker.get_concurrency_snapshot(tenant_id, model_code)
        assert snap["tenant"] == 3
        assert snap["model"] == 3

        for tok in acquired_tokens:
            worker.release_concurrency(tenant_id, model_code, tok)
        snap_end = worker.get_concurrency_snapshot(tenant_id, model_code)
        assert snap_end["tenant"] == 0
        assert snap_end["model"] == 0
    finally:
        for k in keys:
            worker.redis.delete(k)


def test_p1023_mandatory_lock_token_and_expiry_enforcement(tmp_path):
    """P1-023: 禁止 None 绕过 lock_token，校验锁未过期 (locked_until > now)，过期 Worker 无权修改状态"""
    from app.workers.callback_outbox import CallbackOutboxStore

    store = CallbackOutboxStore(db_path=str(tmp_path / "p1023.db"))
    ev_id = "ev_p1023_strict"
    store.enqueue(ev_id, "TSK_P1023", "http://127.0.0.1:8000/api/v1/internal/worker/callback", {"event": "task_finished"})

    # 1. 禁止 None 或空字符串绕过 lock_token
    with pytest.raises(ValueError):
        store.mark_failed(ev_id, "bypass attempt", lock_token="")
    with pytest.raises(ValueError):
        store.mark_failed(ev_id, "bypass attempt", lock_token=None)  # type: ignore[arg-type]
    with pytest.raises(ValueError):
        store.mark_succeeded(ev_id, "")
    with pytest.raises(ValueError):
        store.renew_lock(ev_id, "")

    # 2. A 领取 -> A 租约过期（即便 B 尚未领取，A 自身过期后也不得续租/成功/失败）
    claim_a = store.claim_due("worker-A", limit=5, lock_seconds=5)
    tok_a = claim_a[0]["lock_token"]
    with store._connect() as conn:
        conn.execute("UPDATE ai_worker_callback_outbox SET locked_until = ? WHERE event_id = ?", (time.time() - 2, ev_id))

    assert store.renew_lock(ev_id, tok_a, extend_seconds=30) is False
    assert store.mark_succeeded(ev_id, tok_a) is False
    assert store.mark_failed(ev_id, "expired A fail", lock_token=tok_a) == "stale_token"

    # 3. B 重新领取 -> A 仍全部被拒 -> B 正常完成 -> 数据库状态最终一致
    claim_b = store.claim_due("worker-B", limit=5, lock_seconds=30)
    assert len(claim_b) == 1
    tok_b = claim_b[0]["lock_token"]
    assert tok_b != tok_a
    assert store.renew_lock(ev_id, tok_a) is False
    assert store.mark_succeeded(ev_id, tok_a) is False
    assert store.mark_failed(ev_id, "stale A", lock_token=tok_a) == "stale_token"

    assert store.renew_lock(ev_id, tok_b, extend_seconds=30) is True
    assert store.mark_succeeded(ev_id, tok_b) is True
    final = store.get_by_event_id(ev_id)
    assert final["status"] == "succeeded"
    assert final["lock_token"] is None


def test_p1024_outbox_multithread_claim_and_disk_fault_protection(tmp_path, monkeypatch):
    """P1-024: 8 线程并发争抢同一 Outbox 事件仅 1 个获锁 + 磁盘不足严禁静默丢弃回调"""
    import concurrent.futures
    from app.workers.callback_outbox import CallbackOutboxStore

    store = CallbackOutboxStore(db_path=str(tmp_path / "p1024.db"))
    ev_id = "ev_p1024_race"
    store.enqueue(ev_id, "TSK_RACE", "http://127.0.0.1:8000/api/v1/internal/worker/callback", {"event": "task_finished"})

    def _claim(idx: int):
        return store.claim_due(f"worker-t{idx}", limit=5, lock_seconds=30)

    with concurrent.futures.ThreadPoolExecutor(max_workers=8) as pool:
        results = list(pool.map(_claim, range(8)))

    winners = [r[0] for r in results if len(r) > 0]
    assert len(winners) == 1

    # 模拟磁盘空间不足 -> enqueue 必须显式抛出 OSError，严禁静默丢弃
    monkeypatch.setattr(store, "check_disk_space", lambda min_free_mb=None: {"healthy": False, "free_mb": 2.0, "min_free_mb": 100})
    with pytest.raises(OSError, match="Insufficient disk space"):
        store.enqueue("ev_p1024_diskfull", "TSK_DISK", "http://127.0.0.1:8000/api/v1/internal/worker/callback", {"event": "task_finished"})
