from __future__ import annotations

from typing import Dict, Type

from .base import BaseAIProvider, ProviderError, ProviderRuntimeConfig
from .openai_compat import OpenAICompatibleProvider
from .sandbox import VerificationSandboxProvider
from .seedream import SeedreamProvider
from .video import VideoGenericProvider

PROVIDER_REGISTRY: Dict[str, Type[BaseAIProvider]] = {
    "seedream": SeedreamProvider,
    "openai_compatible": OpenAICompatibleProvider,
    "video_generic": VideoGenericProvider,
    "verification_sandbox": VerificationSandboxProvider,
}


def build_provider(runtime_dict: Dict) -> BaseAIProvider:
    adapter = str(runtime_dict.get("adapter_class") or runtime_dict.get("provider_code") or "")
    cls = PROVIDER_REGISTRY.get(adapter)
    if cls is None:
        raise ProviderError(f"未注册的 AI 服务商适配器: {adapter}", error_code="UNKNOWN_PROVIDER", http_status=400)
    cfg = ProviderRuntimeConfig(
        provider_code=str(runtime_dict.get("provider_code") or adapter),
        adapter_class=adapter,
        api_base_url=str(runtime_dict.get("api_base_url") or ""),
        api_key=str(runtime_dict.get("api_key") or ""),
        provider_model_name=str(runtime_dict.get("provider_model_name") or ""),
        model_type=str(runtime_dict.get("model_type") or "image_gen"),
        auth_type=str(runtime_dict.get("auth_type") or "bearer"),
        extra_headers=runtime_dict.get("extra_headers") or {},
        is_sandbox=bool(runtime_dict.get("is_sandbox", False)),
        timeout_seconds=int(runtime_dict.get("timeout_seconds") or 120),
    )
    return cls(cfg)
