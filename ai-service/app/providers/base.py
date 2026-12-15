from __future__ import annotations

from abc import ABC, abstractmethod
from dataclasses import dataclass, field
from typing import Any, Dict, List, Optional


class ProviderError(Exception):
    def __init__(
        self,
        message: str,
        error_code: str = "PROVIDER_ERROR",
        http_status: int = 500,
        retryable: bool = False,
    ):
        super().__init__(message)
        self.message = message
        self.error_code = error_code
        self.http_status = http_status
        self.retryable = retryable


@dataclass
class ProviderRuntimeConfig:
    provider_code: str
    adapter_class: str
    api_base_url: str = ""
    api_key: str = ""
    provider_model_name: str = ""
    model_type: str = "image_gen"
    auth_type: str = "bearer"
    extra_headers: Dict[str, str] = field(default_factory=dict)
    is_sandbox: bool = False
    timeout_seconds: int = 120


@dataclass
class GeneratedImageOutput:
    image_bytes: bytes
    mime_type: str = "image/png"
    width: int = 0
    height: int = 0
    is_sandbox: bool = False
    estimated_cost: float = 0.0
    metadata: Dict[str, Any] = field(default_factory=dict)


class BaseAIProvider(ABC):
    """统一 AI 模型服务商适配器接口（按模型实际能力实现对应方法）"""

    def __init__(self, config: ProviderRuntimeConfig):
        self.config = config

    @abstractmethod
    def get_provider_name(self) -> str:
        ...

    @abstractmethod
    def get_supported_models(self) -> List[str]:
        ...

    @abstractmethod
    def validate_config(self) -> Dict[str, Any]:
        ...

    def generate_text(self, prompt: str, system_prompt: str = "", **kwargs: Any) -> str:
        raise NotImplementedError(f"{self.get_provider_name()} 不支持 generate_text 能力")

    def analyze_image(self, image_paths: List[str], prompt: str, **kwargs: Any) -> Dict[str, Any]:
        raise NotImplementedError(f"{self.get_provider_name()} 不支持 analyze_image 能力")

    def generate_image(
        self,
        prompt: str,
        resolution: str = "1K",
        aspect_ratio: str = "1:1",
        ref_image_paths: Optional[List[str]] = None,
        extra_params: Optional[Dict[str, Any]] = None,
    ) -> GeneratedImageOutput:
        raise NotImplementedError(f"{self.get_provider_name()} 不支持 generate_image 能力")

    def generate_video(
        self,
        prompt: str,
        ref_image_paths: Optional[List[str]] = None,
        duration: int = 5,
        aspect_ratio: str = "9:16",
        resolution: str = "720p",
    ) -> Dict[str, Any]:
        raise NotImplementedError(f"{self.get_provider_name()} 不支持 generate_video 能力")

    def get_task_status(self, remote_task_id: str) -> Dict[str, Any]:
        raise NotImplementedError(f"{self.get_provider_name()} 不支持异步任务状态查询")

    def cancel_task(self, remote_task_id: str) -> Dict[str, Any]:
        raise NotImplementedError(f"{self.get_provider_name()} 不支持远程任务取消")
