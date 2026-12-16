"""Objective technical quality gates; not a semantic product identity score."""
from typing import Any


def assess_dimensions(width: int, height: int, resolution: str, ratio: str, sandbox: bool) -> dict[str, Any]:
    expected_long_edge = {"1K": 1024, "2K": 2048, "4K": 4096}.get(resolution)
    supported_ratios = {"1:1": 1.0, "3:4": 3 / 4, "4:3": 4 / 3, "9:16": 9 / 16, "16:9": 16 / 9}
    expected_ratio = supported_ratios.get(ratio)
    valid = width > 0 and height > 0
    ratio_ok = bool(valid and expected_ratio and abs((width / height) / expected_ratio - 1) <= 0.03)
    resolution_ok = bool(valid and expected_long_edge and max(width, height) >= expected_long_edge * 0.95)
    return {
        "version": "1.3",
        "technical_status": "pass" if ratio_ok and resolution_ok and not sandbox else "review",
        "ratio_ok": ratio_ok,
        "resolution_ok": resolution_ok,
        "width": width,
        "height": height,
        "target_ratio": ratio,
        "target_resolution": resolution,
        "sandbox": sandbox,
        "manual_review_required": True,
    }
