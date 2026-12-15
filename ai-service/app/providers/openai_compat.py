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

OPENAI_SIZE_MAP = {
    "1:1": "1024x1024",
    "3:4": "1024x1536",
    "4:3": "1536x1024",
    "9:16": "1024x1536",
    "16:9": "1536x1024",
}


class OpenAICompatibleProvider(BaseAIProvider):
    """标准 OpenAI 兼容网关适配器（已加固 SSRF 防护与响应限额）"""

    def get_provider_name(self) -> str:
        return "OpenAI Compatible Gateway"

    def get_supported_models(self) -> List[str]:
        return ["gpt-4o-mini", "gpt-4o", "gpt-image-1", "qwen-vl-max", "deepseek-chat"]

    def validate_config(self) -> Dict[str, Any]:
        if not self.config.api_base_url:
            return {"ok": False, "error_code": "PROVIDER_NOT_CONFIGURED", "message": "OpenAI 兼容服务商 API 地址未配置"}
        try:
            endpoint = validate_outbound_url(f"{self.config.api_base_url.rstrip('/')}/models")
        except SSRFViolationError as exc:
            return {"ok": False, "error_code": "SSRF_BLOCKED", "message": str(exc)}

        if not self.config.api_key:
            return {"ok": False, "error_code": "PROVIDER_NOT_CONFIGURED", "message": "OpenAI 兼容服务商 API Key 未配置"}
        headers = {"Authorization": f"Bearer {self.config.api_key}", **self.config.extra_headers}
        try:
            with create_safe_httpx_client(read_timeout=15.0) as client:
                resp = client.get(endpoint, headers=headers)
            if 300 <= resp.status_code < 400:
                return {"ok": False, "error_code": "SSRF_REDIRECT_BLOCKED", "message": "安全策略禁止自动跟随重定向"}
            if resp.status_code == 200:
                return {"ok": True, "message": "OpenAI 兼容网关连通成功"}
            if resp.status_code in (401, 403):
                return {"ok": False, "error_code": "AUTH_FAILED", "message": "API Key 无效或无权限"}
            return {"ok": False, "error_code": "UPSTREAM_ERROR", "message": f"网关返回 HTTP {resp.status_code}"}
        except Exception as exc:
            return {"ok": False, "error_code": "NETWORK_ERROR", "message": f"连接失败: {exc}"}

    def generate_text(self, prompt: str, system_prompt: str = "", **kwargs: Any) -> str:
        if not self.config.api_key or not self.config.api_base_url:
            raise ProviderError("文本模型 API Key 未配置", error_code="PROVIDER_NOT_CONFIGURED", http_status=400, retryable=False)

        try:
            endpoint = validate_outbound_url(f"{self.config.api_base_url.rstrip('/')}/chat/completions")
        except SSRFViolationError as exc:
            raise ProviderError(str(exc), error_code="SSRF_BLOCKED", http_status=400, retryable=False) from exc

        messages = []
        if system_prompt:
            messages.append({"role": "system", "content": system_prompt})
        messages.append({"role": "user", "content": prompt})

        headers = {"Authorization": f"Bearer {self.config.api_key}", "Content-Type": "application/json", **self.config.extra_headers}
        body = {
            "model": self.config.provider_model_name or "gpt-4o-mini",
            "messages": messages,
            "temperature": kwargs.get("temperature", 0.5),
        }
        with create_safe_httpx_client(read_timeout=float(self.config.timeout_seconds)) as client:
            resp = client.post(endpoint, json=body, headers=headers)
        if 300 <= resp.status_code < 400:
            raise ProviderError("安全策略禁止自动重定向", error_code="SSRF_REDIRECT_BLOCKED", http_status=400)
        if resp.status_code >= 400:
            raise ProviderError(f"文本模型调用失败 (HTTP {resp.status_code}): {resp.text[:200]}", http_status=resp.status_code, retryable=resp.status_code >= 500)
        return resp.json()["choices"][0]["message"]["content"]

    def analyze_image(self, image_paths: List[str], prompt: str, **kwargs: Any) -> Dict[str, Any]:
        if not self.config.api_key or not self.config.api_base_url:
            raise ProviderError("视觉分析模型 API Key 未配置", error_code="PROVIDER_NOT_CONFIGURED", http_status=400, retryable=False)

        try:
            endpoint = validate_outbound_url(f"{self.config.api_base_url.rstrip('/')}/chat/completions")
        except SSRFViolationError as exc:
            raise ProviderError(str(exc), error_code="SSRF_BLOCKED", http_status=400, retryable=False) from exc

        content: List[Dict[str, Any]] = [{"type": "text", "text": prompt}]
        for p in image_paths[:4]:
            path_obj = Path(p)
            if path_obj.is_file():
                b64 = base64.b64encode(path_obj.read_bytes()).decode("ascii")
                ext = path_obj.suffix.lstrip(".").lower() or "png"
                mime = "image/jpeg" if ext in ("jpg", "jpeg") else f"image/{ext}"
                content.append({"type": "image_url", "image_url": {"url": f"data:{mime};base64,{b64}"}})

        headers = {"Authorization": f"Bearer {self.config.api_key}", "Content-Type": "application/json"}
        body = {"model": self.config.provider_model_name or "gpt-4o-mini", "messages": [{"role": "user", "content": content}], "temperature": 0.4}
        with create_safe_httpx_client(read_timeout=float(self.config.timeout_seconds)) as client:
            resp = client.post(endpoint, json=body, headers=headers)
        if resp.status_code >= 400:
            raise ProviderError(f"视觉分析调用失败 (HTTP {resp.status_code})", http_status=resp.status_code, retryable=resp.status_code >= 500)
        return {"analysis_text": resp.json()["choices"][0]["message"]["content"], "llm_used": True}

    def generate_image(
        self,
        prompt: str,
        resolution: str = "1K",
        aspect_ratio: str = "1:1",
        ref_image_paths: Optional[List[str]] = None,
        extra_params: Optional[Dict[str, Any]] = None,
    ) -> GeneratedImageOutput:
        if not self.config.api_key or not self.config.api_base_url:
            raise ProviderError("OpenAI 兼容生图模型 API Key 未配置，请管理员在【模型管理】配置后再试。", error_code="PROVIDER_NOT_CONFIGURED", http_status=400, retryable=False)

        try:
            endpoint = validate_outbound_url(f"{self.config.api_base_url.rstrip('/')}/images/generations")
        except SSRFViolationError as exc:
            raise ProviderError(str(exc), error_code="SSRF_BLOCKED", http_status=400, retryable=False) from exc

        size = OPENAI_SIZE_MAP.get(aspect_ratio, "1024x1024")
        payload = {"model": self.config.provider_model_name or "gpt-image-1", "prompt": prompt, "size": size, "n": 1}
        headers = {"Authorization": f"Bearer {self.config.api_key}", "Content-Type": "application/json"}
        try:
            with create_safe_httpx_client(read_timeout=float(self.config.timeout_seconds)) as client:
                resp = client.post(endpoint, json=payload, headers=headers)
        except httpx.TimeoutException as exc:
            raise ProviderError(f"请求超时: {exc}", error_code="TIMEOUT", http_status=504, retryable=True) from exc

        if 300 <= resp.status_code < 400:
            raise ProviderError("安全策略禁止自动重定向", error_code="SSRF_REDIRECT_BLOCKED", http_status=400)
        if resp.status_code >= 400:
            raise ProviderError(f"生图接口返回错误 (HTTP {resp.status_code}): {resp.text[:300]}", error_code="UPSTREAM_ERROR", http_status=resp.status_code, retryable=resp.status_code in (429, 500, 502, 503, 504))

        first = (resp.json().get("data") or [{}])[0]
        if first.get("b64_json"):
            img_bytes = base64.b64decode(first["b64_json"])
        elif first.get("url"):
            try:
                dl_url = validate_outbound_url(str(first["url"]), allowed_domains=[])
            except SSRFViolationError as exc:
                raise ProviderError(f"上游图片地址不安全: {exc}", error_code="SSRF_BLOCKED", http_status=400) from exc
            with create_safe_httpx_client(read_timeout=60.0) as dl_client:
                img_resp = dl_client.get(dl_url)
                img_resp.raise_for_status()
                img_bytes = read_limited_bytes(img_resp)
        else:
            raise ProviderError("上游未返回有效图片数据", error_code="EMPTY_RESULT", http_status=502, retryable=False)

        with Image.open(BytesIO(img_bytes)) as im:
            w, h = im.size
        return GeneratedImageOutput(
            image_bytes=img_bytes,
            mime_type="image/png",
            width=w,
            height=h,
            is_sandbox=False,
            estimated_cost=0.25,
            metadata={"provider": "openai_compatible", "model": payload["model"], "size": size, "cost_is_estimated": True},
        )
