from __future__ import annotations

import time
from pathlib import Path

import pytest
from fastapi.testclient import TestClient
from PIL import Image

from app.agents.ecommerce_agent import run_agent_plan, run_assist_action
from app.image.processor import analyze_image_cv, stitch_long_detail_image
from app.main import app
from app.providers.base import ProviderError
from app.providers.registry import build_provider
from app.workers.queue_worker import TideQueueWorker

client = TestClient(app)


def test_health_endpoint():
    resp = client.get("/health")
    assert resp.status_code == 200
    data = resp.json()
    assert data["service"] == "tide-ai-service"
    assert "seedream" in data["registered_providers"]
    assert "verification_sandbox" in data["registered_providers"]


def test_seedream_unconfigured_fails_explicitly_without_spoofing():
    provider = build_provider({
        "provider_code": "seedream",
        "adapter_class": "seedream",
        "api_base_url": "https://ark.cn-beijing.volces.com/api/v3",
        "api_key": "",
        "provider_model_name": "doubao-seedream-5-0-pro",
    })
    check = provider.validate_config()
    assert check["ok"] is False
    assert check["error_code"] == "PROVIDER_NOT_CONFIGURED"

    with pytest.raises(ProviderError) as exc_info:
        provider.generate_image(prompt="test dress")
    assert exc_info.value.error_code == "PROVIDER_NOT_CONFIGURED"
    assert exc_info.value.retryable is False


def test_video_provider_unconfigured_fails_explicitly():
    provider = build_provider({
        "provider_code": "video_generic",
        "adapter_class": "video_generic",
        "api_base_url": "",
        "api_key": "",
    })
    with pytest.raises(ProviderError) as exc_info:
        provider.generate_video(prompt="product turntable")
    assert exc_info.value.error_code == "VIDEO_PROVIDER_NOT_CONFIGURED"


def test_sandbox_provider_renders_labeled_output_and_preserves_reference(tmp_path: Path):
    ref_img = tmp_path / "product.png"
    Image.new("RGB", (400, 400), (64, 92, 255)).save(ref_img)

    provider = build_provider({
        "provider_code": "verification_sandbox",
        "adapter_class": "verification_sandbox",
        "is_sandbox": True,
    })
    out = provider.generate_image(
        prompt="SKU verification render",
        resolution="1K",
        aspect_ratio="3:4",
        ref_image_paths=[str(ref_img)],
        extra_params={"sku_code": "SKU-001", "color": "Blue", "size": "M"},
    )
    assert out.is_sandbox is True
    assert out.width == 768 and out.height == 1024
    assert out.metadata["used_reference_image"] is True
    assert len(out.image_bytes) > 1000


def test_opencv_image_analysis_and_long_stitch(tmp_path: Path):
    p1 = tmp_path / "sec1.png"
    p2 = tmp_path / "sec2.png"
    Image.new("RGB", (600, 800), (240, 244, 252)).save(p1)
    Image.new("RGB", (600, 800), (64, 92, 255)).save(p2)

    info = analyze_image_cv(str(p1))
    assert info["ok"] is True
    assert info["aspect_ratio"] == "3:4"
    assert len(info["dominant_colors"]) == 4

    stitched = stitch_long_detail_image([str(p1), str(p2)], target_width=750)
    assert len(stitched) > 1000


def test_ecommerce_agent_recognizes_indonesian_tiktok_product_set():
    res = run_agent_plan({
        "message": "帮我为这款女士服装制作一套 TikTok Shop 印尼市场的商品宣传图片，要求包含主图、卖点图、场景图、模特展示图和促销图，采用高级简约风格。",
        "agent_mode": True,
    })
    plan = res["plan"]
    assert plan["product_type"] == "女士服装"
    assert plan["platform"] == "TikTok Shop"
    assert plan["market"] == "印尼"
    assert plan["language"] == "印尼语"
    assert plan["recommended_task_type"] == "product_set"
    assert len(plan["slots"]) == 5


def test_viral_replicate_assist_includes_compliance_notice(tmp_path: Path):
    ref_img = tmp_path / "ref.png"
    Image.new("RGB", (600, 800), (220, 200, 180)).save(ref_img)
    res = run_assist_action({
        "action": "analyze_reference",
        "assets": [{"local_path": str(ref_img)}],
    })
    assert "严禁包含任何第三方水印" in res["reverse_prompt"]
    assert "合规" in res["compliance_notice"] or "自有" in res["compliance_notice"]


def test_worker_crash_recovery_requeues_expired_lease():
    worker = TideQueueWorker(worker_id="worker-recovery-test")
    fake_task = f"TSK_RECOVERY_{int(time.time())}"
    prefix = worker.prefix
    try:
        worker.redis.hset(f"{prefix}payloads", fake_task, '{"task_no":"' + fake_task + '"}')
        # 模拟一个 10 秒前已过期的 Worker 租约
        worker.redis.zadd(f"{prefix}leased", {fake_task: time.time() - 10})

        recovered = worker.recover_stale_leases()
        assert recovered >= 1
        assert worker.redis.zscore(f"{prefix}priority", fake_task) is not None
        assert worker.redis.zscore(f"{prefix}leased", fake_task) is None
    finally:
        worker.redis.zrem(f"{prefix}priority", fake_task)
        worker.redis.zrem(f"{prefix}leased", fake_task)
        worker.redis.hdel(f"{prefix}payloads", fake_task)
