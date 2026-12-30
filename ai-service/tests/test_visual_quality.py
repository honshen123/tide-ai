import unittest

from app.image.visual_quality import assess_dimensions


class VisualQualityTest(unittest.TestCase):
    def test_actual_dimensions_match_requested_spec(self):
        result = assess_dimensions(1728, 2304, "2K", "3:4", False)
        self.assertTrue(result["ratio_ok"])
        self.assertTrue(result["resolution_ok"])
        self.assertEqual(result["technical_status"], "pass")
        self.assertTrue(result["manual_review_required"])

    def test_wrong_ratio_or_resolution_does_not_pass(self):
        self.assertEqual(assess_dimensions(2048, 2048, "2K", "3:4", False)["technical_status"], "review")
        self.assertEqual(assess_dimensions(512, 512, "1K", "1:1", False)["technical_status"], "review")
        self.assertEqual(assess_dimensions(0, 0, "1K", "1:1", False)["technical_status"], "review")

    def test_sandbox_never_passes_technical_delivery_gate(self):
        result = assess_dimensions(1024, 1024, "1K", "1:1", True)
        self.assertEqual(result["technical_status"], "review")
        self.assertTrue(result["sandbox"])


class ProfessionalWorkerGuardTest(unittest.TestCase):
    def test_does_not_call_provider_without_required_reference(self):
        from unittest.mock import MagicMock
        from app.workers.queue_worker import TideQueueWorker

        worker = TideQueueWorker.__new__(TideQueueWorker)
        worker.redis = MagicMock()
        worker.prefix = "test:"
        worker.worker_id = "test"
        worker.failed_total = 0
        worker._is_cancelled = MagicMock(return_value=False)
        worker.send_callback_reliable = MagicMock(return_value=True)
        provider = MagicMock()
        worker._execute_subtask(
            "TSK1", 1, "product_set",
            {"subtask_no": "SUB1", "prompt": "product reference", "params": {"visual_pro": True, "required_ref_count": 1}},
            [], provider, {"adapter_class": "seedream"}, "http://localhost/callback",
        )
        provider.generate_image.assert_not_called()
        self.assertEqual(worker.send_callback_reliable.call_args.args[1]["error_code"], "VISUAL_REF_MISSING")


def test_reference_symlink_cannot_cross_tenant(tmp_path, monkeypatch):
    from PIL import Image
    import pytest
    from app.core.config import settings
    from app.core.storage_guard import safe_resolve_storage_path, StorageAccessError

    monkeypatch.setattr(settings, "STORAGE_LOCAL_ROOT", str(tmp_path))
    own = tmp_path / "tenant_1"
    other = tmp_path / "tenant_2"
    own.mkdir()
    other.mkdir()
    Image.new("RGB", (64, 64)).save(other / "product.png")
    (own / "linked.png").symlink_to(other / "product.png")
    with pytest.raises(StorageAccessError):
        safe_resolve_storage_path("tenant_1/linked.png", tenant_id=1)


def test_seedream_pro_does_not_accept_empty_ref_or_fallback_resolution(monkeypatch):
    import pytest
    from app.providers import seedream
    from app.providers.base import ProviderError
    from app.providers.registry import build_provider

    provider = build_provider({"provider_code": "seedream", "adapter_class": "seedream",
                               "api_base_url": "https://ark.cn-beijing.volces.com/api/v3", "api_key": "test-only"})
    monkeypatch.setattr(seedream, "validate_outbound_url", lambda url: url)

    def forbidden_call(*args, **kwargs):
        pytest.fail("Invalid professional request must not reach upstream")

    monkeypatch.setattr(seedream, "create_safe_httpx_client", forbidden_call)
    params = {"visual_pro": True, "required_ref_count": 1}
    with pytest.raises(ProviderError) as exc:
        provider.generate_image(prompt="test", ref_image_paths=[], extra_params=params)
    assert exc.value.error_code == "VISUAL_REF_MISSING"
    with pytest.raises(ProviderError) as exc:
        provider.generate_image(prompt="test", resolution="5K", ref_image_paths=["not-read.png"], extra_params=params)
    assert exc.value.error_code == "VISUAL_SPEC_UNSUPPORTED"
