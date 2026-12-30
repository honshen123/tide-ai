from __future__ import annotations

import hashlib
import json
import os
from datetime import datetime, timezone
from io import BytesIO
from pathlib import Path
from typing import Any, Dict, List, Tuple

import cv2
import numpy as np
from PIL import Image, ImageDraw, ImageOps, PngImagePlugin

from app.core.config import settings


def embed_aigc_compliance_metadata(
    image_bytes: bytes,
    mime_type: str,
    task_no: str,
    subtask_no: str,
    model_code: str = "",
    add_visible_badge: bool | None = None,
) -> Tuple[bytes, Dict[str, Any]]:
    """
    为 AI 生成图片写入符合《人工智能生成合成内容标识办法》（GB 45438-2025）的 AIGC 隐式元数据标识，
    并支持按配置叠加可见合规角标。
    """
    if add_visible_badge is None:
        add_visible_badge = os.getenv("AIGC_VISIBLE_WATERMARK", "false").lower() in ("1", "true", "yes", "on")

    generated_at = datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
    content_hash = hashlib.sha256(image_bytes).hexdigest()[:16]
    aigc_payload = {
        "Label": "1",
        "ContentProducer": "TIDE-AI",
        "ProduceID": f"{task_no}:{subtask_no}",
        "ReservedCode1": content_hash,
        "ContentPropagator": "TIDE-AI",
        "PropagateID": task_no,
        "ModelCode": model_code or "tide-aigc",
        "GeneratedAt": generated_at,
        "ComplianceStandard": "AIGC-LABEL-2025",
    }
    aigc_json = json.dumps(aigc_payload, ensure_ascii=False, separators=(",", ":"))

    ext = "jpg" if "jpeg" in mime_type else ("webp" if "webp" in mime_type else "png")
    with Image.open(BytesIO(image_bytes)) as im:
        out_im = im.convert("RGBA" if ext == "png" and im.mode in ("RGBA", "LA", "P") else "RGB")
        if add_visible_badge:
            draw = ImageDraw.Draw(out_im)
            badge_text = "AI Generated · TIDE"
            bw, bh = 148, 22
            x0 = max(8, out_im.width - bw - 10)
            y0 = max(8, out_im.height - bh - 10)
            draw.rectangle([x0, y0, x0 + bw, y0 + bh], fill=(15, 23, 42))
            draw.text((x0 + 8, y0 + 5), badge_text, fill=(241, 245, 249))

        buf = BytesIO()
        if ext == "png":
            pnginfo = PngImagePlugin.PngInfo()
            pnginfo.add_text("AIGC", aigc_json)
            pnginfo.add_text("Software", "TIDE-AI Studio")
            pnginfo.add_text("Description", f"AIGC:{aigc_json}")
            out_im.save(buf, format="PNG", pnginfo=pnginfo)
        elif ext == "webp":
            exif = out_im.getexif()
            exif[0x010E] = f"AIGC:{aigc_json}"  # ImageDescription
            exif[0x0131] = "TIDE-AI Studio"    # Software
            out_im.save(buf, format="WEBP", quality=92, exif=exif.tobytes())
        else:
            exif = out_im.getexif()
            exif[0x010E] = f"AIGC:{aigc_json}"  # ImageDescription
            exif[0x0131] = "TIDE-AI Studio"    # Software
            out_im.save(buf, format="JPEG", quality=92, optimize=True, exif=exif.tobytes(), comment=aigc_json.encode("utf-8"))

    return buf.getvalue(), aigc_payload


def analyze_image_cv(image_path: str) -> Dict[str, Any]:
    """使用 OpenCV + Pillow 对商品/爆款参考图进行真实视觉特征分析"""
    p = Path(image_path)
    if not p.is_file():
        return {"ok": False, "error": "图片文件不存在"}

    img_bgr = cv2.imread(str(p))
    if img_bgr is None:
        with Image.open(p) as im:
            arr = np.array(im.convert("RGB"))
            img_bgr = cv2.cvtColor(arr, cv2.COLOR_RGB2BGR)

    h, w = img_bgr.shape[:2]
    ratio_val = w / max(1, h)
    if abs(ratio_val - 1.0) < 0.12:
        aspect_label = "1:1"
    elif ratio_val < 0.65:
        aspect_label = "9:16"
    elif ratio_val < 0.9:
        aspect_label = "3:4"
    elif ratio_val > 1.55:
        aspect_label = "16:9"
    else:
        aspect_label = "4:3"

    # 亮度、对比度与清晰度 (Laplacian 方差)
    gray = cv2.cvtColor(img_bgr, cv2.COLOR_BGR2GRAY)
    brightness = float(np.mean(gray))
    contrast = float(np.std(gray))
    sharpness = float(cv2.Laplacian(gray, cv2.CV_64F).var())

    # K-Means 主色板提取 (Top 4 色彩)
    small = cv2.resize(img_bgr, (96, 96))
    pixels = cv2.cvtColor(small, cv2.COLOR_BGR2RGB).reshape((-1, 3)).astype(np.float32)
    criteria = (cv2.TERM_CRITERIA_EPS + cv2.TERM_CRITERIA_MAX_ITER, 10, 1.0)
    _, labels, centers = cv2.kmeans(pixels, 4, None, criteria, 3, cv2.KMEANS_PP_CENTERS)
    counts = np.bincount(labels.flatten())
    order = np.argsort(-counts)
    palette = []
    for idx in order:
        r, g, b = [int(c) for c in centers[idx]]
        palette.append(f"#{r:02X}{g:02X}{b:02X}")

    # 光影与背景风格判定
    lighting = "明亮高调棚拍光" if brightness > 165 else ("暗调质感轮廓光" if brightness < 95 else "均衡自然商业光")
    composition = "居中聚焦主体构图" if contrast > 40 else "柔和留白极简构图"

    return {
        "ok": True,
        "width": int(w),
        "height": int(h),
        "aspect_ratio": aspect_label,
        "brightness": round(brightness, 1),
        "contrast": round(contrast, 1),
        "sharpness": round(sharpness, 1),
        "dominant_colors": palette,
        "lighting_style": lighting,
        "composition_style": composition,
    }


def save_image_variants(
    image_bytes: bytes,
    tenant_id: int,
    task_no: str,
    subtask_no: str,
    mime_type: str = "image/png",
    model_code: str = "",
    embed_metadata: bool = True,
    add_visible_badge: bool | None = None,
) -> Dict[str, Any]:
    """将生成的原图（按配置注入 AIGC 合规元数据与可见角标）、1280px 压缩预览图和 360px 缩略图写入共享存储目录"""
    root = Path(settings.STORAGE_LOCAL_ROOT)
    date_prefix = datetime.now().strftime("%Y/%m/%d")
    ext = "jpg" if "jpeg" in mime_type else ("webp" if "webp" in mime_type else "png")

    rel_dir = f"tenant_{tenant_id}/{date_prefix}/generated/{task_no}"
    abs_dir = root / rel_dir
    abs_dir.mkdir(parents=True, exist_ok=True)

    orig_key = f"{rel_dir}/{subtask_no}.{ext}"
    preview_key = f"{rel_dir}/{subtask_no}_preview.jpg"
    thumb_key = f"{rel_dir}/{subtask_no}_thumb.jpg"

    if embed_metadata:
        labeled_bytes, aigc_meta = embed_aigc_compliance_metadata(
            image_bytes=image_bytes,
            mime_type=mime_type,
            task_no=task_no,
            subtask_no=subtask_no,
            model_code=model_code,
            add_visible_badge=add_visible_badge,
        )
        aigc_comment = json.dumps(aigc_meta, ensure_ascii=False, separators=(",", ":")).encode("utf-8")
    else:
        labeled_bytes = image_bytes
        aigc_meta = {}
        aigc_comment = b""

    (root / orig_key).write_bytes(labeled_bytes)

    with Image.open(BytesIO(labeled_bytes)) as im:
        w, h = im.size
        rgb = im.convert("RGB")

        p_im = rgb.copy()
        p_im.thumbnail((1280, 1280), Image.Resampling.LANCZOS)
        p_im.save(root / preview_key, format="JPEG", quality=84, optimize=True, **({"comment": aigc_comment} if aigc_comment else {}))

        t_im = rgb.copy()
        t_im.thumbnail((360, 360), Image.Resampling.LANCZOS)
        t_im.save(root / thumb_key, format="JPEG", quality=80, optimize=True, **({"comment": aigc_comment} if aigc_comment else {}))

    return {
        "storage_key": orig_key,
        "preview_key": preview_key,
        "thumbnail_key": thumb_key,
        "width": w,
        "height": h,
        "mime_type": mime_type,
        "aigc_metadata": aigc_meta,
    }


def normalize_detail_slice(
    image_bytes: bytes,
    target_width: int = 750,
    target_height: int = 1000,
) -> bytes:
    """将详情长图单屏切片精准标准化为 W×H 无变形 PNG，避免后续母版合成错位"""
    tw = max(480, min(1500, int(target_width)))
    th = max(600, min(1800, int(target_height)))
    with Image.open(BytesIO(image_bytes)) as im:
        rgb = im.convert("RGB")
        if rgb.width == tw and rgb.height == th:
            fitted = rgb
        else:
            fitted = ImageOps.fit(
                rgb,
                (tw, th),
                method=Image.Resampling.LANCZOS,
                centering=(0.5, 0.5),
            )
        buf = BytesIO()
        fitted.save(buf, format="PNG")
        return buf.getvalue()


def stitch_long_detail_image(
    image_paths: List[str],
    target_width: int = 750,
    target_height: int | None = None,
) -> bytes:
    """将多屏详情图拼接为标准电商详情长图（支持固定单屏高度精确拼接 W×(H×N)）"""
    resized: List[Image.Image] = []
    total_h = 0
    for p in image_paths:
        if not Path(p).is_file():
            continue
        with Image.open(p) as im:
            rgb = im.convert("RGB")
            if target_height is not None and target_height > 0:
                r = ImageOps.fit(
                    rgb,
                    (target_width, target_height),
                    method=Image.Resampling.LANCZOS,
                    centering=(0.5, 0.5),
                )
            else:
                scale = target_width / max(1, rgb.width)
                nh = max(1, int(round(rgb.height * scale)))
                r = rgb.resize((target_width, nh), Image.Resampling.LANCZOS)
            resized.append(r)
            total_h += r.height
    if not resized:
        raise ValueError("没有可拼接的有效详情图片段")
    canvas = Image.new("RGB", (target_width, total_h), (255, 255, 255))
    y = 0
    for im in resized:
        canvas.paste(im, (0, y))
        y += im.height
    buf = BytesIO()
    canvas.save(buf, format="JPEG", quality=92, optimize=True)
    return buf.getvalue()
