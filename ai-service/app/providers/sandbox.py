from __future__ import annotations

from io import BytesIO
from pathlib import Path
from typing import Any, Dict, List, Optional, Tuple

from PIL import Image, ImageDraw, ImageFont, ImageOps

from .base import BaseAIProvider, GeneratedImageOutput

ASPECT_DIMENSIONS: Dict[Tuple[str, str], Tuple[int, int]] = {
    ("1K", "1:1"): (1024, 1024),
    ("1K", "3:4"): (768, 1024),
    ("1K", "4:3"): (1024, 768),
    ("1K", "9:16"): (720, 1280),
    ("1K", "16:9"): (1280, 720),
    ("2K", "1:1"): (1536, 1536),
    ("2K", "3:4"): (1152, 1536),
    ("2K", "4:3"): (1536, 1152),
    ("2K", "9:16"): (1080, 1920),
    ("2K", "16:9"): (1920, 1080),
    ("4K", "1:1"): (2048, 2048),
    ("4K", "3:4"): (1536, 2048),
    ("4K", "4:3"): (2048, 1536),
    ("4K", "9:16"): (1440, 2560),
    ("4K", "16:9"): (2560, 1440),
}

COLOR_PALETTES = {
    "极简商务": ((244, 246, 251), (64, 92, 255), (32, 35, 43)),
    "高级轻奢": ((247, 243, 237), (168, 134, 88), (35, 31, 28)),
    "电商促销": ((255, 244, 240), (235, 68, 56), (40, 24, 24)),
    "科技未来": ((18, 24, 38), (64, 138, 255), (240, 245, 255)),
    "日系清新": ((244, 250, 246), (72, 168, 126), (34, 46, 40)),
}


class VerificationSandboxProvider(BaseAIProvider):
    """
    显式本地验证测试沙箱适配器（仅在用户/管理员主动选择 verification-sandbox-image 时执行）。
    用途：在未购买外部商用 API Key 的开发/CI环境中，完整验证队列调度、积分扣费、
          参考图合成、缩略图分级存储与批量 ZIP 下载闭环。
    合规声明：所有产出图片顶部均印有醒目 'VERIFICATION SANDBOX OUTPUT - NOT REAL AI' 标识，
              并在元数据中设置 is_sandbox=True，绝不冒充真实 AI 生成结果。
    """

    def get_provider_name(self) -> str:
        return "TIDE Local Verification Sandbox (Non-AI)"

    def get_supported_models(self) -> List[str]:
        return ["sandbox-render-v1"]

    def validate_config(self) -> Dict[str, Any]:
        return {
            "ok": True,
            "is_sandbox": True,
            "message": "本地验证测试沙箱适配器已就绪（仅用于系统联调，产出图片带测试标识，非真实AI生图）",
        }

    def generate_image(
        self,
        prompt: str,
        resolution: str = "1K",
        aspect_ratio: str = "1:1",
        ref_image_paths: Optional[List[str]] = None,
        extra_params: Optional[Dict[str, Any]] = None,
    ) -> GeneratedImageOutput:
        params = extra_params or {}
        w, h = ASPECT_DIMENSIONS.get((resolution.upper(), aspect_ratio), (1024, 1024))
        if params.get("width") and params.get("section_height"):
            w = max(480, min(1600, int(params["width"])))
            h = max(600, min(2000, int(params["section_height"])))

        style = str(params.get("style") or "极简商务")
        bg_rgb, accent_rgb, text_rgb = COLOR_PALETTES.get(style, COLOR_PALETTES["极简商务"])

        canvas = Image.new("RGB", (w, h), bg_rgb)
        draw = ImageDraw.Draw(canvas)

        # 装饰背景网格与展台卡片
        pad = int(min(w, h) * 0.07)
        card_top = int(h * 0.12)
        card_bottom = int(h * 0.78)
        draw.rounded_rectangle(
            [(pad, card_top), (w - pad, card_bottom)],
            radius=28,
            fill=(255, 255, 255),
            outline=(226, 231, 240),
            width=3,
        )

        # 嵌入用户真实上传的商品参考图（保持商品外观一致性）
        ref_loaded = False
        if ref_image_paths:
            for rp in ref_image_paths:
                p = Path(rp)
                if p.is_file():
                    try:
                        with Image.open(p) as ref_im:
                            ref_rgb = ImageOps.exif_transpose(ref_im).convert("RGB")
                            box_w = (w - pad * 2) - 48
                            box_h = (card_bottom - card_top) - 48
                            ref_rgb.thumbnail((box_w, box_h), Image.Resampling.LANCZOS)
                            ox = (w - ref_rgb.width) // 2
                            oy = card_top + ((card_bottom - card_top) - ref_rgb.height) // 2
                            canvas.paste(ref_rgb, (ox, oy))
                            ref_loaded = True
                            break
                    except Exception:
                        continue

        if not ref_loaded:
            # 几何商品展台示意图形
            cx, cy = w // 2, (card_top + card_bottom) // 2
            r = int(min(w, h) * 0.16)
            draw.ellipse([(cx - r, cy - r), (cx + r, cy + r)], fill=accent_rgb)
            draw.ellipse([(cx - r // 2, cy - r // 2), (cx + r // 2, cy + r // 2)], fill=(255, 255, 255))

        # 顶部不可移除的沙箱测试标识横幅（严格遵守不冒充真实AI原则）
        banner_h = max(44, int(h * 0.055))
        draw.rectangle([(0, 0), (w, banner_h)], fill=(255, 193, 7))
        font = ImageFont.load_default()
        draw.text(
            (18, banner_h // 3),
            "VERIFICATION SANDBOX OUTPUT - NOT REAL AI (Configure Seedream API Key for Real Generation)",
            fill=(30, 30, 30),
            font=font,
        )

        # 底部任务元数据摘要（槽位/SKU/尺寸/比例）
        slot_label = str(params.get("slot_label") or params.get("sku_code") or "TIDE Studio")
        sku_info = f"SKU: {params.get('sku_code')} | Color: {params.get('color', '-')} | Size: {params.get('size', '-')}" if params.get("sku_code") else f"Slot: {slot_label} | {resolution} {aspect_ratio}"
        meta_y = card_bottom + 24
        draw.text((pad, meta_y), f"TIDE Sandbox Preview | {sku_info}", fill=text_rgb, font=font)
        draw.text((pad, meta_y + 24), f"Prompt Ref: {prompt[:96]}", fill=(110, 118, 134), font=font)

        buf = BytesIO()
        canvas.save(buf, format="PNG", optimize=True)
        return GeneratedImageOutput(
            image_bytes=buf.getvalue(),
            mime_type="image/png",
            width=w,
            height=h,
            is_sandbox=True,
            estimated_cost=0.0,
            metadata={
                "provider": "verification_sandbox",
                "is_sandbox": True,
                "notice": "本地验证沙箱渲染图，非真实AI生图模型输出",
                "used_reference_image": ref_loaded,
                "resolution": resolution,
                "aspect_ratio": aspect_ratio,
            },
        )
