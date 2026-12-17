from __future__ import annotations

from typing import Any, Dict, List, Optional

from app.core.ssrf import SSRFViolationError, create_safe_httpx_client, validate_outbound_url
from .base import BaseAIProvider, ProviderError


class VideoGenericProvider(BaseAIProvider):
    """统一 AI 视频模型适配器（已加固 SSRF 防护与明确未配置报错）"""

    def get_provider_name(self) -> str:
        return "AI Video Provider"

    def get_supported_models(self) -> List[str]:
        return ["sora-2", "doubao-seedance-1-0-pro", "kling-v1.6-pro", "runway-gen3"]

    def validate_config(self) -> Dict[str, Any]:
        if not self.config.api_base_url or not self.config.api_key:
            return {
                "ok": False,
                "error_code": "VIDEO_PROVIDER_NOT_CONFIGURED",
                "message": "AI 视频生成服务尚未配置 API 地址与 API Key，请管理员在【模型管理】中配置真实视频服务商",
            }
        try:
            validate_outbound_url(self.config.api_base_url)
        except SSRFViolationError as exc:
            return {"ok": False, "error_code": "SSRF_BLOCKED", "message": str(exc)}
        return {"ok": True, "message": "视频服务商配置完整（已通过 SSRF 域名白名单与 HTTPS 校验）"}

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

        model_name = self.config.provider_model_name or "sora-2"
        is_sora = model_name.startswith("sora-2")
        path_suffix = "/videos" if is_sora else "/videos/generations"
        try:
            endpoint = validate_outbound_url(f"{self.config.api_base_url.rstrip('/')}{path_suffix}")
        except SSRFViolationError as exc:
            raise ProviderError(str(exc), error_code="SSRF_BLOCKED", http_status=400, retryable=False) from exc

        headers = {"Authorization": f"Bearer {self.config.api_key}", "Content-Type": "application/json"}
        if is_sora:
            size_map = {
                ("9:16", "720p"): "720x1280",
                ("16:9", "720p"): "1280x720",
                ("1:1", "720p"): "720x720",
                ("9:16", "1080p"): "1080x1920",
                ("16:9", "1080p"): "1920x1080",
                ("1:1", "1080p"): "1080x1080",
            }
            payload: Dict[str, Any] = {
                "model": model_name,
                "prompt": prompt,
                "seconds": str(duration),
                "size": size_map.get((aspect_ratio, resolution), "720x1280"),
            }
        else:
            payload = {
                "model": model_name,
                "prompt": prompt,
                "duration": duration,
                "aspect_ratio": aspect_ratio,
                "resolution": resolution,
            }
        with create_safe_httpx_client(read_timeout=60.0) as client:
            resp = client.post(endpoint, json=payload, headers=headers)
        if 300 <= resp.status_code < 400:
            raise ProviderError("安全策略禁止自动重定向", error_code="SSRF_REDIRECT_BLOCKED", http_status=400)
        if resp.status_code >= 400:
            raise ProviderError(f"视频生成提交失败 (HTTP {resp.status_code}): {resp.text[:250]}", http_status=resp.status_code, retryable=resp.status_code >= 500)
        return resp.json()

    def get_task_status(self, remote_task_id: str) -> Dict[str, Any]:
        if not self.config.api_base_url or not self.config.api_key:
            raise ProviderError("视频服务未配置", error_code="VIDEO_PROVIDER_NOT_CONFIGURED", http_status=400)
        model_name = self.config.provider_model_name or "sora-2"
        is_sora = model_name.startswith("sora-2")
        suffix = f"/videos/{remote_task_id}" if is_sora else f"/videos/tasks/{remote_task_id}"
        endpoint = validate_outbound_url(f"{self.config.api_base_url.rstrip('/')}{suffix}")
        headers = {"Authorization": f"Bearer {self.config.api_key}"}
        with create_safe_httpx_client(read_timeout=30.0) as client:
            resp = client.get(endpoint, headers=headers)
        if 300 <= resp.status_code < 400:
            raise ProviderError("安全策略禁止自动重定向", error_code="SSRF_REDIRECT_BLOCKED", http_status=400)
        if resp.status_code >= 400:
            raise ProviderError(
                f"查询视频任务状态失败 (HTTP {resp.status_code}): {resp.text[:200]}",
                error_code="VIDEO_STATUS_QUERY_FAILED",
                http_status=resp.status_code,
                retryable=resp.status_code >= 500,
            )
        return resp.json()

    def download_video_bytes(self, video_url: Optional[str] = None, remote_task_id: Optional[str] = None) -> bytes:
        """安全下载远程生成的 MP4 成片（SSRF 校验 + 150MB 体积上限）"""
        if not video_url and remote_task_id:
            model_name = self.config.provider_model_name or "sora-2"
            if model_name.startswith("sora-2") and self.config.api_base_url:
                video_url = f"{self.config.api_base_url.rstrip('/')}/videos/{remote_task_id}/content"
        if not video_url:
            raise ProviderError("上游未返回可下载的视频地址", error_code="VIDEO_URL_MISSING", http_status=502)

        safe_url = validate_outbound_url(video_url)
        headers: Dict[str, str] = {}
        if self.config.api_key and self.config.api_base_url and safe_url.startswith(self.config.api_base_url.rstrip("/")):
            headers["Authorization"] = f"Bearer {self.config.api_key}"

        max_bytes = 150 * 1024 * 1024
        with create_safe_httpx_client(read_timeout=120.0) as client:
            resp = client.get(safe_url, headers=headers)
        if 300 <= resp.status_code < 400:
            raise ProviderError("视频下载禁止未经验证的重定向", error_code="SSRF_REDIRECT_BLOCKED", http_status=400)
        if resp.status_code >= 400:
            raise ProviderError(
                f"下载视频成片失败 (HTTP {resp.status_code})",
                error_code="VIDEO_DOWNLOAD_FAILED",
                http_status=resp.status_code,
                retryable=resp.status_code >= 500,
            )
        content = resp.content
        if not content or len(content) > max_bytes:
            raise ProviderError("下载的视频文件为空或超出 150MB 限制", error_code="VIDEO_SIZE_INVALID", http_status=422)
        return content

    def cancel_task(self, remote_task_id: str) -> Dict[str, Any]:
        if not self.config.api_base_url or not self.config.api_key:
            raise ProviderError("视频服务未配置", error_code="VIDEO_PROVIDER_NOT_CONFIGURED", http_status=400)
        model_name = self.config.provider_model_name or "sora-2"
        is_sora = model_name.startswith("sora-2")
        suffix = f"/videos/{remote_task_id}/cancel" if is_sora else f"/videos/tasks/{remote_task_id}/cancel"
        endpoint = validate_outbound_url(f"{self.config.api_base_url.rstrip('/')}{suffix}")
        headers = {"Authorization": f"Bearer {self.config.api_key}"}
        with create_safe_httpx_client(read_timeout=30.0) as client:
            resp = client.post(endpoint, headers=headers)
        resp.raise_for_status()
        return resp.json()
