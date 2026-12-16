"""No external AI calls: test the live runner's boundary and adapter contract."""
from pathlib import Path
from tempfile import TemporaryDirectory
from unittest import TestCase, main
from unittest.mock import patch, Mock

from app.providers.base import GeneratedImageOutput
from scripts.live_model_smoke_test import run_smoke_test


class LiveSmokeTests(TestCase):
    def test_no_key_fails_closed(self):
        with TemporaryDirectory() as folder, patch.dict("os.environ", {"SEEDREAM_API_KEY": ""}):
            with self.assertRaises(RuntimeError):
                run_smoke_test("seedream", "seedream-5.0-pro", "product", 1, 0.5, Path(folder), 0.3)

    def test_budget_rejects_before_provider(self):
        with TemporaryDirectory() as folder, patch("scripts.live_model_smoke_test.build_provider") as factory:
            with self.assertRaises(ValueError):
                run_smoke_test("seedream", "seedream-5.0-pro", "product", 4, 0.5, Path(folder), 0.3)
            factory.assert_not_called()

    def test_adapter_contract_and_no_fake_cost(self):
        provider = Mock()
        provider.generate_image.return_value = GeneratedImageOutput(image_bytes=b"test-only", width=1024, height=1024)
        with TemporaryDirectory() as folder, patch.dict("os.environ", {"OPENAI_API_KEY": "TEST_ONLY"}), patch(
            "scripts.live_model_smoke_test.build_provider", return_value=provider
        ) as factory:
            report = run_smoke_test("openai", "gpt-image-1", "product", 2, 1, Path(folder), 0.4)
            self.assertEqual(report["status"], "passed")
            self.assertEqual(provider.generate_image.call_count, 2)
            self.assertEqual(factory.call_args.args[0]["adapter_class"], "openai_compatible")
            self.assertIsNone(report["actual_billed_cost_usd"])
            self.assertFalse(report["upstream_hard_budget_enforced"])

    def test_sandbox_output_is_rejected(self):
        provider = Mock()
        provider.generate_image.return_value = GeneratedImageOutput(image_bytes=b"test-only", is_sandbox=True)
        with TemporaryDirectory() as folder, patch.dict("os.environ", {"OPENAI_API_KEY": "TEST_ONLY"}), patch(
            "scripts.live_model_smoke_test.build_provider", return_value=provider
        ):
            report = run_smoke_test("openai", "gpt-image-1", "product", 1, 0.5, Path(folder), 0.4)
            self.assertEqual(report["status"], "failed")
            self.assertEqual(report["saved_files"], [])


if __name__ == "__main__":
    main()
