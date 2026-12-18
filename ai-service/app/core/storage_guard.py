from __future__ import annotations

import logging
from pathlib import Path
from typing import Optional

from PIL import Image

from app.core.config import settings

sec_logger = logging.getLogger("tide.security")

# P0-004: 限制 Pillow 解压最大像素，防止解压炸弹 (Decompression Bomb)
Image.MAX_IMAGE_PIXELS = settings.MAX_IMAGE_PIXELS

ALLOWED_EXTENSIONS = {".png", ".jpg", ".jpeg", ".webp"}


class StorageAccessError(ValueError):
    """文件路径越权或格式不合法"""


def _detect_image_magic(raw_head: bytes) -> Optional[str]:
    if raw_head.startswith(b"\x89PNG\r\n\x1a\n"):
        return "image/png"
    if raw_head.startswith(b"\xff\xd8\xff"):
        return "image/jpeg"
    if len(raw_head) >= 12 and raw_head[:4] == b"RIFF" and raw_head[8:12] == b"WEBP":
        return "image/webp"
    return None


def safe_resolve_storage_path(
    storage_key: str,
    tenant_id: Optional[int] = None,
    require_image: bool = True,
) -> Path:
    """
    P0-004 严格受限的存储路径解析：
    - 禁止绝对路径、盘符、空字节、.. 路径穿越
    - 解析符号链接后强制校验位于 STORAGE_LOCAL_ROOT 之内
    - 当传入 tenant_id 时，强制校验归属 tenant_{tenant_id}/ 目录，杜绝跨租户读取
    - 校验扩展名、文件大小上限、以及真实文件头魔数（拒绝 SVG / PHP / .env 等任意非图片文件）
    """
    key = (storage_key or "").strip().replace("\\", "/")
    if not key or "\x00" in key:
        raise StorageAccessError("无效的素材存储路径")
    if key.startswith("/") or ".." in key.split("/") or ":" in key:
        sec_logger.warning("PATH_TRAVERSAL_BLOCKED key=%s tenant_id=%s", key, tenant_id)
        raise StorageAccessError("安全拦截：禁止传入绝对路径或路径穿越字符")

    if tenant_id is not None:
        expected_prefix = f"tenant_{int(tenant_id)}/"
        if not key.startswith(expected_prefix):
            sec_logger.warning("CROSS_TENANT_PATH_BLOCKED key=%s tenant_id=%s", key, tenant_id)
            raise StorageAccessError("安全拦截：无权访问其他租户的素材文件")

    root = Path(settings.STORAGE_LOCAL_ROOT).resolve()
    candidate = root / key
    try:
        resolved = candidate.resolve(strict=True)
    except FileNotFoundError as exc:
        raise StorageAccessError("目标素材文件不存在") from exc

    # 符号链接逃逸检测：resolve 后的真实路径必须仍在 root 内
    try:
        resolved.relative_to(root)
    except ValueError as exc:
        sec_logger.warning("SYMLINK_ESCAPE_BLOCKED key=%s resolved=%s", key, resolved)
        raise StorageAccessError("安全拦截：禁止读取存储根目录以外的系统文件") from exc

    # A tenant-owned key must resolve inside that tenant, not merely inside
    # the shared storage root (a symlink can otherwise point at another tenant).
    if tenant_id is not None:
        try:
            resolved.relative_to(root / f"tenant_{int(tenant_id)}")
        except ValueError as exc:
            sec_logger.warning("CROSS_TENANT_SYMLINK_BLOCKED key=%s tenant_id=%s", key, tenant_id)
            raise StorageAccessError("安全拦截：禁止通过符号链接读取其他租户文件") from exc

    if not resolved.is_file():
        raise StorageAccessError("目标不是有效文件")

    size = resolved.stat().st_size
    if size <= 0 or size > settings.MAX_IMAGE_FILE_BYTES:
        raise StorageAccessError(f"文件大小超出允许范围 (1B ~ {settings.MAX_IMAGE_FILE_BYTES}B)")

    if require_image:
        if resolved.suffix.lower() not in ALLOWED_EXTENSIONS:
            raise StorageAccessError("仅允许访问 PNG/JPG/JPEG/WEBP 格式图片素材")
        with resolved.open("rb") as f:
            head = f.read(16)
        if _detect_image_magic(head) is None:
            sec_logger.warning("BAD_IMAGE_MAGIC_BLOCKED key=%s", key)
            raise StorageAccessError("文件真实魔数校验失败，拒绝处理非图片内容")

    return resolved
