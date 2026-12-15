from __future__ import annotations

from typing import Any, Dict, List, Optional

import httpx

from .base import BaseAIProvider, ProviderError


class VideoGenericProvider(BaseAIProvider):
    """
    统一 AI 视频模型适配器（预留完整异步提交/状态轮询/取消协议）
    未配置真实视频 API 时明确返回 VIDEO_PROVIDER_NOT_CONFIGURED，绝不伪造视频结果
    """

    def get_provider_name(self) -> str:
        return "AI Video Provider"

    def get_supported_models(self) -> List[str]:
        return ["doubao-seedance-1-0-pro", "kling-v1.6-pro", "runway-gen3"]

    def validate_config(self) -> Dict[str, Any]:
        if not self.config.api_base_url or not self.config.api_key:
            return {
                "ok": False,
                "error_code": "VIDEO_PROVIDER_NOT_CONFIGURED",
                "message": "AI 视频生成服务尚未配置 API 地址与 API Key，请管理员在【模型管理】中配置真实视频服务商",
            }
        return {"ok": True, "message": "视频服务商配置完整（已配置端点与鉴权密钥）"}

    def generate_video(
        self,
        prompt: str,
        ref_image_paths: Optional[List[str]] = None,
        duration: int = 5,
        aspect_ratio: str = "9:16",
        resolution: str = "720p",
    ) -> Dict[str, Any]:
        if not self.config.api_base_url or not self.config.api_key:
            raise ProviderError(
                "AI 视频模型未配置 API Key 或端点地址，无法执行视频生成，系统将自动退还本次冻结积分。",
                error_code="VIDEO_PROVIDER_NOT_CONFIGURED",
                http_status=400,
                retryable=False,
            )

        headers = {"Authorization": f"Bearer {self.config.api_key}", "Content-Type": "application/json"}
        payload = {
            "model": self.config.provider_model_name or "doubao-seedance-1-0-pro",
            "prompt": prompt,
            "duration": duration,
            "aspect_ratio": aspect_ratio,
            "resolution": resolution,
        }
        with httpx.Client(timeout=60.0) as client:
            resp = client.post(f"{self.config.api_base_url.rstrip('/')}/videos/generations", json=payload, headers=headers)
        if resp.status_code >= 400:
            raise ProviderError(f"视频生成提交失败 (HTTP {resp.status_code}): {resp.text[:250]}", http_status=resp.status_code, retryable=resp.status_code >= 500)
        return resp.json()

    def get_task_status(self, remote_task_id: str) -> Dict[str, Any]:
        if not self.config.api_base_url or not self.config.api_key:
            raise ProviderError("视频服务未配置", error_code="VIDEO_PROVIDER_NOT_CONFIGURED", http_status=400)
        headers = {"Authorization": f"Bearer {self.config.api_key}"}
        with httpx.Client(timeout=30.0) as client:
            resp = client.get(f"{self.config.api_base_url.rstrip('/')}/videos/tasks/{remote_task_id}", headers=headers)
        resp.raise_for_status()
        return resp.json()

    def cancel_task(self, remote_task_id: str) -> Dict[str, Any]:
        if not self.config.api_base_url or not self.config.api_key:
            raise ProviderError("视频服务未配置", error_code="VIDEO_PROVIDER_NOT_CONFIGURED", http_status=400)
        headers = {"Authorization": f"Bearer {self.config.api_key}"}
        with httpx.Client(timeout=30.0) as client:
            resp = client.post(f"{self.config.api_base_url.rstrip('/')}/videos/tasks/{remote_task_id}/cancel", headers=headers)
        resp.raise_for_status()
        return resp.json()
