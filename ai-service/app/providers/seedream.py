from __future__ import annotations

import base64
from io import BytesIO
from pathlib import Path
from typing import Any, Dict, List, Optional

import httpx
from PIL import Image

from app.core.ssrf import (
    SSRFViolationError,
    create_safe_httpx_client,
    read_limited_bytes,
    validate_outbound_url,
)
from .base import BaseAIProvider, GeneratedImageOutput, ProviderError

SEEDREAM_SIZE_MAP = {
    ("1K", "1:1"): "1024x1024",
    ("1K", "3:4"): "864x1152",
    ("1K", "4:3"): "1152x864",
    ("1K", "9:16"): "720x1280",
    ("1K", "16:9"): "1280x720",
    ("2K", "1:1"): "2048x2048",
    ("2K", "3:4"): "1728x2304",
    ("2K", "4:3"): "2304x1728",
    ("2K", "9:16"): "1440x2560",
    ("2K", "16:9"): "2560x1440",
    ("4K", "1:1"): "4096x4096",
    ("4K", "3:4"): "3072x4096",
    ("4K", "4:3"): "4096x3072",
    ("4K", "9:16"): "2304x4096",
    ("4K", "16:9"): "4096x2304",
}


class SeedreamProvider(BaseAIProvider):
    """火山方舟 Seedream 官方接口适配器（已加固 SSRF/超时/禁重定向/响应上限）"""

    def get_provider_name(self) -> str:
        return "Volcengine Ark Seedream"

    def get_supported_models(self) -> List[str]:
        return ["doubao-seedream-5-0-pro", "doubao-seedream-4-0", "doubao-seedream-3-0-t2i-250415"]

    def validate_config(self) -> Dict[str, Any]:
        if not self.config.api_base_url:
            return {
                "ok": False,
                "error_code": "PROVIDER_NOT_CONFIGURED",
                "message": "Seedream API 地址未配置，请在管理后台【模型管理】中填写火山方舟 API Base URL",
            }
        try:
            endpoint = validate_outbound_url(f"{self.config.api_base_url.rstrip('/')}/models")
        except SSRFViolationError as exc:
            return {"ok": False, "error_code": "SSRF_BLOCKED", "message": str(exc)}

        if not self.config.api_key:
            return {
                "ok": False,
                "error_code": "PROVIDER_NOT_CONFIGURED",
                "message": "Seedream API Key 未配置，请在管理后台【模型管理】中填写火山方舟 ARK API Key",
            }
        headers = {
            "Authorization": f"Bearer {self.config.api_key}",
            **self.config.extra_headers,
        }
        try:
            with create_safe_httpx_client(read_timeout=15.0) as client:
                resp = client.get(endpoint, headers=headers)
            if 300 <= resp.status_code < 400:
                return {"ok": False, "error_code": "SSRF_REDIRECT_BLOCKED", "message": "安全策略禁止自动跟随重定向"}
            if resp.status_code in (200, 404, 405):
                return {"ok": True, "message": f"Seedream 端点连通正常 (HTTP {resp.status_code})"}
            if resp.status_code in (401, 403):
                return {"ok": False, "error_code": "AUTH_FAILED", "message": "Seedream API Key 鉴权失败，请检查密钥权限"}
            return {"ok": False, "error_code": "UPSTREAM_ERROR", "message": f"服务商返回异常状态码 HTTP {resp.status_code}"}
        except httpx.TimeoutException:
            return {"ok": False, "error_code": "TIMEOUT", "message": "连接 Seedream API 超时"}
        except Exception as exc:
            return {"ok": False, "error_code": "NETWORK_ERROR", "message": f"网络错误: {exc}"}

    def generate_image(
        self,
        prompt: str,
        resolution: str = "1K",
        aspect_ratio: str = "1:1",
        ref_image_paths: Optional[List[str]] = None,
        extra_params: Optional[Dict[str, Any]] = None,
    ) -> GeneratedImageOutput:
        if not self.config.api_key or not self.config.api_base_url:
            raise ProviderError(
                "Seedream API Key 未配置，无法执行真实 AI 生图。请管理员在【模型管理】配置火山方舟 API Key，或在测试联调时显式选择【沙箱联调测试适配器】。",
                error_code="PROVIDER_NOT_CONFIGURED",
                http_status=400,
                retryable=False,
            )

        try:
            endpoint = validate_outbound_url(f"{self.config.api_base_url.rstrip('/')}/images/generations")
        except SSRFViolationError as exc:
            raise ProviderError(str(exc), error_code="SSRF_BLOCKED", http_status=400, retryable=False) from exc

        professional = bool((extra_params or {}).get("visual_pro"))
        if professional:
            required = (extra_params or {}).get("required_ref_count")
            if not isinstance(required, int) or isinstance(required, bool) or not 1 <= required <= 4 or len(ref_image_paths or []) != required:
                raise ProviderError("专业版缺少完整参考图", error_code="VISUAL_REF_MISSING", http_status=422)
            if (resolution.upper(), aspect_ratio) not in SEEDREAM_SIZE_MAP:
                raise ProviderError("专业版图片规格不受支持", error_code="VISUAL_SPEC_UNSUPPORTED", http_status=422)
        size = SEEDREAM_SIZE_MAP.get((resolution.upper(), aspect_ratio), "1024x1024")
        payload: Dict[str, Any] = {
            "model": self.config.provider_model_name or "doubao-seedream-5-0-pro",
            "prompt": prompt,
            "size": size,
            "response_format": "b64_json",
            "watermark": False,
        }

        if ref_image_paths:
            encoded_refs = []
            for p in ref_image_paths[:4]:
                path_obj = Path(p)
                if path_obj.is_file():
                    b64 = base64.b64encode(path_obj.read_bytes()).decode("ascii")
                    ext = path_obj.suffix.lstrip(".").lower() or "png"
                    mime = "image/jpeg" if ext in ("jpg", "jpeg") else f"image/{ext}"
                    encoded_refs.append(f"data:{mime};base64,{b64}")
            if professional and len(encoded_refs) != len(ref_image_paths):
                raise ProviderError("专业版参考图不可读取", error_code="VISUAL_REF_MISSING", http_status=422)
            if len(encoded_refs) == 1:
                payload["image"] = encoded_refs[0]
            elif len(encoded_refs) > 1:
                payload["image"] = encoded_refs

        headers = {
            "Authorization": f"Bearer {self.config.api_key}",
            "Content-Type": "application/json",
            **self.config.extra_headers,
        }

        try:
            with create_safe_httpx_client(read_timeout=float(self.config.timeout_seconds)) as client:
                resp = client.post(endpoint, json=payload, headers=headers)
        except httpx.TimeoutException as exc:
            raise ProviderError(f"Seedream 生成请求超时: {exc}", error_code="TIMEOUT", http_status=504, retryable=True) from exc
        except httpx.HTTPError as exc:
            raise ProviderError(f"Seedream 网络请求异常: {exc}", error_code="NETWORK_ERROR", http_status=502, retryable=True) from exc

        if 300 <= resp.status_code < 400:
            raise ProviderError("安全策略禁止自动跟随上游重定向", error_code="SSRF_REDIRECT_BLOCKED", http_status=400, retryable=False)
        if resp.status_code in (401, 403):
            raise ProviderError(f"Seedream 鉴权失败 (HTTP {resp.status_code})", error_code="AUTH_FAILED", http_status=resp.status_code, retryable=False)
        if resp.status_code == 429 or resp.status_code >= 500:
            raise ProviderError(f"Seedream 上游限流或繁忙 (HTTP {resp.status_code}): {resp.text[:300]}", error_code="UPSTREAM_BUSY", http_status=resp.status_code, retryable=True)
        if resp.status_code >= 400:
            raise ProviderError(f"Seedream 参数或业务错误 (HTTP {resp.status_code}): {resp.text[:300]}", error_code="BAD_REQUEST", http_status=resp.status_code, retryable=False)

        data = resp.json()
        items = data.get("data") or []
        if not items:
            raise ProviderError("Seedream 响应中未包含生成图片数据", error_code="EMPTY_RESULT", http_status=502, retryable=True)

        first = items[0]
        if first.get("b64_json"):
            img_bytes = base64.b64decode(first["b64_json"])
        elif first.get("url"):
            try:
                dl_url = validate_outbound_url(str(first["url"]), allowed_domains=[])
            except SSRFViolationError as exc:
                raise ProviderError(f"上游返回图片地址不安全: {exc}", error_code="SSRF_BLOCKED", http_status=400, retryable=False) from exc
            with create_safe_httpx_client(read_timeout=60.0) as dl_client:
                img_resp = dl_client.get(dl_url)
                img_resp.raise_for_status()
                img_bytes = read_limited_bytes(img_resp)
        else:
            raise ProviderError("Seedream 返回结构缺少 b64_json 与 url", error_code="INVALID_RESPONSE", http_status=502, retryable=False)

        with Image.open(BytesIO(img_bytes)) as im:
            w, h = im.size
            fmt = (im.format or "PNG").lower()

        return GeneratedImageOutput(
            image_bytes=img_bytes,
            mime_type=f"image/{'jpeg' if fmt in ('jpg', 'jpeg') else fmt}",
            width=w,
            height=h,
            is_sandbox=False,
            estimated_cost=(0.30 if w * h <= 2610000 else 0.60) + 0.02 * max(0, min(4, len(ref_image_paths or [])) - 1)
            if "5-0-pro" in payload["model"] else 0.20,
            metadata={"provider": "seedream", "model": payload["model"], "size": size, "cost_is_estimated": True},
        )
