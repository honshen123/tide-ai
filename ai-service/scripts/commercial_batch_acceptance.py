#!/usr/bin/env python3
"""
TIDE 商业化闭环批量验收脚本（5~10 个真实商品：真实模型出图 -> 积分计费 -> 签名下载 -> 人工质量验收单）

用法示例：
  $env:TIDE_API_BASE="http://127.0.0.1:8000/api/v1"
  $env:TIDE_MERCHANT_USER="merchant"
  $env:TIDE_MERCHANT_PASS="Merchant@123456"
  python ai-service/scripts/commercial_batch_acceptance.py --model seedream-5.0-pro --limit 6

严格约束：
- 禁止使用 verification-sandbox-image 冒充真实商用模型验收。
- 若后台未配置真实模型 API Key，立即报错退出并给出配置指引。
"""
from __future__ import annotations

import argparse
import json
import os
import time
from pathlib import Path
from typing import Any, Dict, List

import httpx

ROOT = Path(__file__).resolve().parents[2]
DEFAULT_MANIFEST = ROOT / "docs" / "testing" / "visual-quality-dataset" / "manifest.json"
DEFAULT_OUT_DIR = ROOT / "docs" / "testing" / "commercial_acceptance_outputs"


def _poll_task(client: httpx.Client, headers: Dict[str, str], task_no: str, timeout_s: int = 180) -> Dict[str, Any]:
    deadline = time.time() + timeout_s
    while time.time() < deadline:
        r = client.get(f"/tasks/{task_no}", headers=headers)
        r.raise_for_status()
        data = r.json()["data"]
        if data["status"] in ("succeeded", "partial_success", "failed", "cancelled"):
            return data
        time.sleep(1.5)
    raise TimeoutError(f"Task {task_no} timed out after {timeout_s}s")


def run_commercial_acceptance(
    api_base: str,
    username: str,
    password: str,
    model_code: str,
    manifest_path: Path,
    out_dir: Path,
    limit: int,
) -> int:
    if "sandbox" in model_code.lower():
        raise ValueError("Refusing to run commercial acceptance with sandbox model; use seedream-5.0-pro or openai-image-1.")

    manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
    items: List[Dict[str, Any]] = manifest.get("categories", [])[:limit]
    if not items:
        raise RuntimeError(f"No product items found in {manifest_path}")

    # 校验所有真实商品原图已就位
    missing_photos = [it["raw_image_ref"] for it in items if not (ROOT / it["raw_image_ref"]).is_file()]
    if missing_photos:
        print("BLOCKED: Missing real product photos for commercial QA:")
        for m in missing_photos:
            print(f"  - {m}")
        return 2

    out_dir.mkdir(parents=True, exist_ok=True)
    with httpx.Client(base_url=api_base, timeout=30.0) as client:
        login = client.post("/auth/login", json={"username": username, "password": password})
        login.raise_for_status()
        token = login.json()["data"]["access_token"]
        headers = {"Authorization": f"Bearer {token}"}

        # 检查目标商用模型是否已真实配置可用
        models = client.get("/models/available", headers=headers).json()["data"]
        target = next((m for m in models if m["model_code"] == model_code), None)
        if not target or not target.get("is_configured"):
            print(
                f"BLOCKED: Commercial model '{model_code}' has no API Key configured in Admin Model Center.\n"
                "Please configure a real Seedream or OpenAI API Key in Admin -> Models before running commercial acceptance."
            )
            return 2

        acct_start = client.get("/credits/account", headers=headers).json()["data"]
        results_summary: List[Dict[str, Any]] = []

        for item in items:
            sample_id = item["sample_id"]
            raw_path = ROOT / item["raw_image_ref"]
            item_dir = out_dir / sample_id
            item_dir.mkdir(parents=True, exist_ok=True)

            # 1. 上传真实商品原图
            with raw_path.open("rb") as fh:
                up = client.post(
                    "/assets/upload",
                    headers=headers,
                    files={"file": (raw_path.name, fh, "image/png")},
                    data={"category": "product"},
                )
            up.raise_for_status()
            asset_id = up.json()["data"]["id"]

            # 2. 创建商品主图生成任务
            t0 = time.perf_counter()
            gen = client.post(
                "/generation/image",
                headers=headers,
                json={
                    "model_code": model_code,
                    "prompt": f"{item['product_name']}，高转化电商主图，主体清晰居中、商业摄影级布光",
                    "resolution": "1K",
                    "aspect_ratio": "1:1",
                    "count": 1,
                    "input_asset_ids": [asset_id],
                },
            )
            gen.raise_for_status()
            task_no = gen.json()["data"]["task"]["task_no"]
            done = _poll_task(client, headers, task_no)
            latency_ms = int((time.perf_counter() - t0) * 1000)

            # 3. 签名下载生成图到本地供人工评审
            downloaded: List[str] = []
            for idx, res in enumerate(done.get("results", []), start=1):
                gen_asset_id = res.get("asset_file_id")
                if not gen_asset_id:
                    continue
                dl_tok = client.post(f"/assets/{gen_asset_id}/download-token", headers=headers)
                dl_tok.raise_for_status()
                dl_url = dl_tok.json()["data"]["download_url"]
                # download_url starts with /api/v1/...
                rel = dl_url.replace("/api/v1", "", 1)
                img_resp = client.get(rel)
                img_resp.raise_for_status()
                save_file = item_dir / f"{sample_id}_main_{idx}.png"
                save_file.write_bytes(img_resp.content)
                downloaded.append(str(save_file.relative_to(ROOT)))

            results_summary.append(
                {
                    "sample_id": sample_id,
                    "category": item["category"],
                    "product_name": item["product_name"],
                    "task_no": task_no,
                    "status": done["status"],
                    "actual_credits": done["actual_credits"],
                    "latency_ms": latency_ms,
                    "downloaded_files": downloaded,
                    "error": done.get("error_message"),
                }
            )

        acct_end = client.get("/credits/account", headers=headers).json()["data"]
        reconcile = client.get("/credits/reconcile", headers=headers).json()["data"]

        report = {
            "executed_at": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
            "model_code": model_code,
            "credits_before": acct_start["available_credits"],
            "credits_after": acct_end["available_credits"],
            "ledger_consistent": reconcile["is_consistent"],
            "items": results_summary,
        }
        (out_dir / "commercial_acceptance_report.json").write_text(
            json.dumps(report, ensure_ascii=False, indent=2), encoding="utf-8"
        )
        print(json.dumps(report, ensure_ascii=False, indent=2))
        return 0 if all(x["status"] == "succeeded" for x in results_summary) and reconcile["is_consistent"] else 1


def main() -> int:
    parser = argparse.ArgumentParser(description="TIDE Commercial Batch Acceptance Runner")
    parser.add_argument("--api-base", default=os.getenv("TIDE_API_BASE", "http://127.0.0.1:8000/api/v1"))
    parser.add_argument("--username", default=os.getenv("TIDE_MERCHANT_USER", "merchant"))
    parser.add_argument("--password", default=os.getenv("TIDE_MERCHANT_PASS", "Merchant@123456"))
    parser.add_argument("--model", default="seedream-5.0-pro")
    parser.add_argument("--manifest", type=Path, default=DEFAULT_MANIFEST)
    parser.add_argument("--out-dir", type=Path, default=DEFAULT_OUT_DIR)
    parser.add_argument("--limit", type=int, default=6)
    args = parser.parse_args()
    return run_commercial_acceptance(
        args.api_base, args.username, args.password, args.model, args.manifest, args.out_dir, args.limit
    )


if __name__ == "__main__":
    raise SystemExit(main())
