from __future__ import annotations

import base64
import mimetypes
from pathlib import Path
from typing import Any, Dict, List, Optional
from urllib.parse import urljoin, urlparse

from app.core.ssrf import SSRFViolationError, create_safe_httpx_client, read_limited_bytes, validate_outbound_url
from .base import BaseAIProvider, ProviderError


class VideoGenericProvider(BaseAIProvider):
    """统一 AI 视频模型适配器（支持 Seedance / Sora 2 / 通用兼容协议与 SSRF 安全下载）"""

    def get_provider_name(self) -> str:
        return "AI Video Provider"

    def get_supported_models(self) -> List[str]:
        return ["sora-2", "doubao-seedance-1-0-pro", "kling-v1.6-pro", "runway-gen3"]

    def _is_seedance(self, model_name: str) -> bool:
        base_url = (self.config.api_base_url or "").lower()
        return "seedance" in (model_name or "").lower() or "ark.cn-beijing.volces.com" in base_url

    @staticmethod
    def _load_first_ref_image_data_uri(ref_image_paths: Optional[List[str]]) -> Optional[str]:
        if not ref_image_paths:
            return None
        first_path = str(ref_image_paths[0] or "").strip()
        if not first_path:
            return None
        path_obj = Path(first_path)
        if not path_obj.is_file():
            return None
        mime, _ = mimetypes.guess_type(str(path_obj))
        if not mime or not mime.startswith("image/"):
            suffix = path_obj.suffix.lower()
            mime = {
                ".png": "image/png",
                ".webp": "image/webp",
                ".jpg": "image/jpeg",
                ".jpeg": "image/jpeg",
            }.get(suffix, "image/jpeg")
        raw = path_obj.read_bytes()
        if not raw:
            return None
        b64 = base64.b64encode(raw).decode("ascii")
        return f"data:{mime};base64,{b64}"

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
        is_seedance = self._is_seedance(model_name)
        is_sora = (not is_seedance) and model_name.startswith("sora-2")
        if is_seedance:
            path_suffix = "/contents/generations/tasks"
        elif is_sora:
            path_suffix = "/videos"
        else:
            path_suffix = "/videos/generations"

        try:
            endpoint = validate_outbound_url(f"{self.config.api_base_url.rstrip('/')}{path_suffix}")
        except SSRFViolationError as exc:
            raise ProviderError(str(exc), error_code="SSRF_BLOCKED", http_status=400, retryable=False) from exc

        headers = {"Authorization": f"Bearer {self.config.api_key}", "Content-Type": "application/json"}
        first_frame_uri = self._load_first_ref_image_data_uri(ref_image_paths)

        if is_seedance:
            content_items: List[Dict[str, Any]] = [{"type": "text", "text": prompt}]
            if first_frame_uri:
                content_items.append({"type": "image_url", "image_url": {"url": first_frame_uri}})
            payload: Dict[str, Any] = {
                "model": model_name,
                "content": content_items,
                "duration": duration,
                "ratio": aspect_ratio,
                "resolution": resolution,
            }
        elif is_sora:
            size_map = {
                ("9:16", "720p"): "720x1280",
                ("16:9", "720p"): "1280x720",
                ("1:1", "720p"): "720x720",
                ("9:16", "1080p"): "1080x1920",
                ("16:9", "1080p"): "1920x1080",
                ("1:1", "1080p"): "1080x1080",
            }
            payload = {
                "model": model_name,
                "prompt": prompt,
                "seconds": str(duration),
                "size": size_map.get((aspect_ratio, resolution), "720x1280"),
            }
            if first_frame_uri:
                payload["input_reference"] = first_frame_uri
        else:
            payload = {
                "model": model_name,
                "prompt": prompt,
                "duration": duration,
                "aspect_ratio": aspect_ratio,
                "resolution": resolution,
            }
            if first_frame_uri:
                payload["image_url"] = first_frame_uri

        with create_safe_httpx_client(read_timeout=60.0) as client:
            resp = client.post(endpoint, json=payload, headers=headers)
        if 300 <= resp.status_code < 400:
            raise ProviderError("安全策略禁止自动重定向", error_code="SSRF_REDIRECT_BLOCKED", http_status=400)
        if resp.status_code >= 400:
            raise ProviderError(
                f"视频生成提交失败 (HTTP {resp.status_code}): {resp.text[:250]}",
                http_status=resp.status_code,
                retryable=resp.status_code >= 500,
            )
        return resp.json()

    def get_task_status(self, remote_task_id: str) -> Dict[str, Any]:
        if not self.config.api_base_url or not self.config.api_key:
            raise ProviderError("视频服务未配置", error_code="VIDEO_PROVIDER_NOT_CONFIGURED", http_status=400)
        model_name = self.config.provider_model_name or "sora-2"
        is_seedance = self._is_seedance(model_name)
        is_sora = (not is_seedance) and model_name.startswith("sora-2")
        if is_seedance:
            suffix = f"/contents/generations/tasks/{remote_task_id}"
        elif is_sora:
            suffix = f"/videos/{remote_task_id}"
        else:
            suffix = f"/videos/tasks/{remote_task_id}"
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

    def poll_task(self, remote_task_id: str) -> Dict[str, Any]:
        return self.get_task_status(remote_task_id)

    @staticmethod
    def _same_origin(url_a: str, url_b: str) -> bool:
        pa = urlparse(url_a)
        pb = urlparse(url_b)
        sa = (pa.scheme or "").lower()
        sb = (pb.scheme or "").lower()
        if not sa or sa != sb:
            return False
        ha = (pa.hostname or "").lower()
        hb = (pb.hostname or "").lower()
        if not ha or ha != hb:
            return False
        port_a = pa.port or (443 if sa == "https" else 80)
        port_b = pb.port or (443 if sb == "https" else 80)
        return port_a == port_b

    def download_video_bytes(self, video_url: Optional[str] = None, remote_task_id: Optional[str] = None) -> bytes:
        """安全下载远程生成的 MP4 成片（全量内网/元数据 SSRF 防护 + 最多 3 跳安全重定向 + 流式 150MB 上限）"""
        if not video_url and remote_task_id:
            model_name = self.config.provider_model_name or "sora-2"
            if model_name.startswith("sora-2") and self.config.api_base_url:
                video_url = f"{self.config.api_base_url.rstrip('/')}/videos/{remote_task_id}/content"
        if not video_url:
            raise ProviderError("上游未返回可下载的视频地址", error_code="VIDEO_URL_MISSING", http_status=502)

        current_url = validate_outbound_url(video_url, allowed_domains=[])
        base_url = (self.config.api_base_url or "").strip()
        max_bytes = 150 * 1024 * 1024
        max_redirects = 3

        with create_safe_httpx_client(read_timeout=120.0) as client:
            for hop in range(max_redirects + 1):
                headers: Dict[str, str] = {}
                if self.config.api_key and base_url and self._same_origin(current_url, base_url):
                    headers["Authorization"] = f"Bearer {self.config.api_key}"
                with client.stream("GET", current_url, headers=headers) as resp:
                    if 300 <= resp.status_code < 400:
                        if hop >= max_redirects:
                            raise ProviderError(
                                "视频下载重定向次数超过安全上限",
                                error_code="SSRF_REDIRECT_BLOCKED",
                                http_status=400,
                            )
                        location = (resp.headers.get("location") or "").strip()
                        if not location:
                            raise ProviderError(
                                "视频下载重定向缺少目标地址",
                                error_code="SSRF_REDIRECT_BLOCKED",
                                http_status=400,
                            )
                        next_url = urljoin(current_url, location)
                        current_url = validate_outbound_url(next_url, allowed_domains=[])
                        continue

                    if resp.status_code >= 400:
                        raise ProviderError(
                            f"下载视频成片失败 (HTTP {resp.status_code})",
                            error_code="VIDEO_DOWNLOAD_FAILED",
                            http_status=resp.status_code,
                            retryable=resp.status_code >= 500,
                        )
                    try:
                        content = read_limited_bytes(resp, max_bytes=max_bytes)
                    except SSRFViolationError as exc:
                        raise ProviderError(
                            "下载的视频文件超出 150MB 限制",
                            error_code="VIDEO_SIZE_INVALID",
                            http_status=422,
                        ) from exc
                    if not content:
                        raise ProviderError("下载的视频文件为空", error_code="VIDEO_SIZE_INVALID", http_status=422)
                    return content

        raise ProviderError("视频下载重定向次数超过安全上限", error_code="SSRF_REDIRECT_BLOCKED", http_status=400)

    def cancel_task(self, remote_task_id: str) -> Dict[str, Any]:
        if not self.config.api_base_url or not self.config.api_key:
            raise ProviderError("视频服务未配置", error_code="VIDEO_PROVIDER_NOT_CONFIGURED", http_status=400)
        model_name = self.config.provider_model_name or "sora-2"
        is_seedance = self._is_seedance(model_name)
        is_sora = (not is_seedance) and model_name.startswith("sora-2")
        headers = {"Authorization": f"Bearer {self.config.api_key}"}

        if is_seedance:
            endpoint = validate_outbound_url(
                f"{self.config.api_base_url.rstrip('/')}/contents/generations/tasks/{remote_task_id}"
            )
            with create_safe_httpx_client(read_timeout=30.0) as client:
                resp = client.delete(endpoint, headers=headers)
            resp.raise_for_status()
            return resp.json() if resp.content else {"status": "cancelled", "id": remote_task_id}

        suffix = f"/videos/{remote_task_id}/cancel" if is_sora else f"/videos/tasks/{remote_task_id}/cancel"
        endpoint = validate_outbound_url(f"{self.config.api_base_url.rstrip('/')}{suffix}")
        with create_safe_httpx_client(read_timeout=30.0) as client:
            resp = client.post(endpoint, headers=headers)
        resp.raise_for_status()
        return resp.json()
