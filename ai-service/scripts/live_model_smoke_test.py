#!/usr/bin/env python3
"""Explicitly opt-in real image smoke. Budget is a reviewed estimate, not an upstream hard cap."""
from __future__ import annotations

import argparse
import json
import math
import os
import sys
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
if str(ROOT) not in sys.path:
    sys.path.insert(0, str(ROOT))

from app.providers.registry import build_provider  # noqa: E402
from app.providers.base import ProviderError  # noqa: E402

MODELS = {
    "seedream": {"seedream-5.0-pro": "doubao-seedream-5-0-pro", "doubao-seedream-5-0-pro": "doubao-seedream-5-0-pro"},
    "openai": {"gpt-image-1": "gpt-image-1", "openai-image-1": "gpt-image-1"},
}


def run_smoke_test(provider_name: str, model_code: str, prompt: str, count: int, max_budget_usd: float,
                   out_dir: Path, reviewed_unit_budget_usd: float) -> dict:
    if provider_name not in MODELS or model_code not in MODELS[provider_name]:
        raise ValueError("Unsupported provider/model combination")
    if not 1 <= count <= 4:
        raise ValueError("count must be 1–4")
    if not math.isfinite(max_budget_usd) or not math.isfinite(reviewed_unit_budget_usd):
        raise ValueError("Budget must be finite")
    if not 0 < reviewed_unit_budget_usd <= max_budget_usd <= 5:
        raise ValueError("Review supplier pricing and provide explicit budget values")
    estimate = reviewed_unit_budget_usd * count
    if estimate > max_budget_usd:
        raise ValueError("Estimated cost exceeds the requested budget")
    prefix = "SEEDREAM" if provider_name == "seedream" else "OPENAI"
    key = os.getenv(prefix + "_API_KEY", "").strip()
    if not key:
        raise RuntimeError("Real model API key missing; no sandbox fallback")
    adapter = "seedream" if provider_name == "seedream" else "openai_compatible"
    base = os.getenv(prefix + "_API_BASE_URL", "").strip() or (
        "https://ark.cn-beijing.volces.com/api/v3" if provider_name == "seedream" else "https://api.openai.com/v1"
    )
    provider = build_provider({
        "provider_code": adapter, "adapter_class": adapter, "api_base_url": base,
        "api_key": key, "provider_model_name": MODELS[provider_name][model_code],
        "is_sandbox": False, "timeout_seconds": 90,
    })
    out_dir.mkdir(parents=True, exist_ok=True)
    report = {
        "provider": provider_name, "model_code": model_code, "count_requested": count,
        "budget_estimate_usd": estimate, "actual_billed_cost_usd": None,
        "cost_is_estimated": True, "upstream_hard_budget_enforced": False,
        "status": "failed", "saved_files": [], "error_code": None, "attempts": 0,
    }
    started = time.monotonic()
    try:
        for i in range(count):
            report["attempts"] += 1
            output = provider.generate_image(prompt=prompt, resolution="1K", aspect_ratio="1:1")
            if output.is_sandbox or not output.image_bytes:
                raise RuntimeError("No real image output")
            suffix = ".jpg" if output.mime_type == "image/jpeg" else ".png"
            target = out_dir / f"image_{i + 1}{suffix}"
            target.write_bytes(output.image_bytes)
            report["saved_files"].append({"file": target.name, "width": output.width, "height": output.height})
        report["status"] = "passed"
    except ProviderError as exc:
        report["error_code"] = exc.error_code
    except Exception as exc:
        report["error_code"] = type(exc).__name__
    finally:
        report["latency_ms"] = int((time.monotonic() - started) * 1000)
        (out_dir / "live_smoke_report.json").write_text(json.dumps(report, ensure_ascii=False, indent=2), encoding="utf-8")
    return report


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--provider", choices=list(MODELS), required=True)
    parser.add_argument("--model", required=True)
    parser.add_argument("--prompt", required=True)
    parser.add_argument("--count", type=int, default=1)
    parser.add_argument("--max-budget-usd", type=float, required=True)
    parser.add_argument("--reviewed-unit-budget-usd", type=float, required=True)
    parser.add_argument("--out-dir", default="live_smoke_outputs")
    args = parser.parse_args()
    try:
        report = run_smoke_test(args.provider, args.model, args.prompt, args.count,
                                args.max_budget_usd, Path(args.out_dir), args.reviewed_unit_budget_usd)
    except (ValueError, RuntimeError) as exc:
        print(str(exc), file=sys.stderr)
        return 2
    print(json.dumps(report, ensure_ascii=False, indent=2))
    return 0 if report["status"] == "passed" else 1


if __name__ == "__main__":
    raise SystemExit(main())
