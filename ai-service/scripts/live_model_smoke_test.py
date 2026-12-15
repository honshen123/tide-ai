#!/usr/bin/env python3
"""
P1-025: TIDE 真实商用 AI 模型冒烟验收脚本（live-model-smoke-test）
严格约束：
1. 仅支持真实商用模型 API（seedream / openai），严禁回退至 Sandbox/Mock。
2. API Key 仅从环境变量读取（SEEDREAM_API_KEY / OPENAI_API_KEY），严禁硬编码。
3. 强制限制单次最大生成数量（<= 4）与最大费用预算上限（<= $5.00）。
4. 记录脱敏请求参数、响应摘要、模型耗时（ms）、预估成本、生成图片文件与真实错误信息。
"""
from __future__ import annotations

import argparse
import base64
import json
import os
import sys
import time
from pathlib import Path
from typing import Any, Dict

ROOT = Path(__file__).resolve().parents[1]
if str(ROOT) not in sys.path:
    sys.path.insert(0, str(ROOT))

from app.providers.openai_compatible import OpenAICompatibleProvider  # noqa: E402
from app.providers.seedream import SeedreamProvider  # noqa: E402

UNIT_COST_USD = {
    "seedream": 0.04,
    "openai": 0.08,
}


def run_smoke_test(provider_name: str, model_code: str, prompt: str, count: int, max_budget_usd: float, out_dir: Path) -> Dict[str, Any]:
    if provider_name not in ("seedream", "openai"):
        raise ValueError(f"Unsupported live provider: {provider_name}")
    if count < 1 or count > 4:
        raise ValueError(f"count must be between 1 and 4 (got {count})")
    if max_budget_usd <= 0 or max_budget_usd > 5.0:
        raise ValueError(f"max_budget_usd must be within (0, 5.0] (got {max_budget_usd})")

    est_cost = round(UNIT_COST_USD[provider_name] * count, 4)
    if est_cost > max_budget_usd:
        raise ValueError(f"Estimated cost ${est_cost} exceeds max_budget_usd ${max_budget_usd}")

    env_key = "SEEDREAM_API_KEY" if provider_name == "seedream" else "OPENAI_API_KEY"
    api_key = os.getenv(env_key, "").strip()
    if not api_key:
        raise RuntimeError(f"Missing required environment variable {env_key}; refusing to fall back to sandbox/mock.")

    base_url = os.getenv(
        "SEEDREAM_API_BASE_URL" if provider_name == "seedream" else "OPENAI_API_BASE_URL",
        "https://ark.cn-beijing.volces.com/api/v3" if provider_name == "seedream" else "https://api.openai.com/v1",
    )

    out_dir.mkdir(parents=True, exist_ok=True)
    provider = SeedreamProvider() if provider_name == "seedream" else OpenAICompatibleProvider()
    runtime_cfg = {
        "provider_code": provider_name,
        "api_base_url": base_url,
        "api_key": api_key,
        "model_code": model_code,
        "timeout_seconds": 90,
        "extra_config": {},
    }

    started = time.perf_counter()
    report: Dict[str, Any] = {
        "executed_at": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
        "provider": provider_name,
        "model_code": model_code,
        "api_base_url": base_url,
        "request_summary": {"prompt": prompt, "count": count, "resolution": "1K", "aspect_ratio": "1:1"},
        "max_budget_usd": max_budget_usd,
        "estimated_cost_usd": est_cost,
        "is_real_commercial_api": True,
        "status": "failed",
        "latency_ms": 0,
        "saved_files": [],
        "error": None,
    }

    try:
        res = provider.generate_image(
            prompt=prompt,
            model_code=model_code,
            runtime_config=runtime_cfg,
            params={"resolution": "1K", "aspect_ratio": "1:1", "count": count},
        )
        report["latency_ms"] = int((time.perf_counter() - started) * 1000)
        images = res.get("images") or []
        for idx, img in enumerate(images, start=1):
            raw_bytes = img.get("bytes")
            if not raw_bytes and img.get("b64_json"):
                raw_bytes = base64.b64decode(img["b64_json"])
            if raw_bytes:
                target = out_dir / f"{provider_name}_{model_code}_{idx}.png"
                target.write_bytes(raw_bytes)
                report["saved_files"].append(str(target))
        report["response_summary"] = {
            "image_count": len(images),
            "usage": res.get("usage", {}),
            "provider_request_id": res.get("request_id"),
        }
        report["status"] = "passed" if len(images) > 0 else "failed"
    except Exception as exc:
        report["latency_ms"] = int((time.perf_counter() - started) * 1000)
        report["error"] = f"{type(exc).__name__}: {exc}"
        report["status"] = "failed"

    summary_path = out_dir / "live_smoke_report.json"
    summary_path.write_text(json.dumps(report, ensure_ascii=False, indent=2), encoding="utf-8")
    return report


def main() -> int:
    parser = argparse.ArgumentParser(description="TIDE P1-025 Live Commercial AI Model Smoke Test")
    parser.add_argument("--provider", choices=["seedream", "openai"], required=True)
    parser.add_argument("--model", required=True)
    parser.add_argument("--prompt", default="Minimalist studio ecommerce hero shot of a tailored beige linen blazer on soft neutral backdrop")
    parser.add_argument("--count", type=int, default=1)
    parser.add_argument("--max-budget-usd", type=float, default=0.50)
    parser.add_argument("--out-dir", default="live_smoke_outputs")
    args = parser.parse_args()

    res = run_smoke_test(args.provider, args.model, args.prompt, args.count, args.max_budget_usd, Path(args.out_dir))
    print(json.dumps(res, ensure_ascii=False, indent=2))
    return 0 if res["status"] == "passed" else 1


if __name__ == "__main__":
    raise SystemExit(main())
