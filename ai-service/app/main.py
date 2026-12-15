from __future__ import annotations

from typing import Any, Dict, List, Optional

import redis
from fastapi import FastAPI
from pydantic import BaseModel, Field

from app.agents.ecommerce_agent import run_agent_plan, run_assist_action
from app.core.config import settings
from app.image.processor import analyze_image_cv
from app.providers.registry import PROVIDER_REGISTRY, build_provider

app = FastAPI(
    title="TIDE 潮汐 AI 执行服务",
    version="1.0.0",
    description="独立部署的 AI 模型适配器、OpenCV 视觉分析与电商 Agent 引擎服务",
)


class ProviderTestRequest(BaseModel):
    provider_code: str
    adapter_class: str
    api_base_url: str = ""
    api_key: str = ""
    provider_model_name: str = ""
    model_type: str = "image_gen"
    is_sandbox: bool = False


class AssistRequest(BaseModel):
    action: str = Field(..., description="optimize_prompt|write_selling_points|analyze_reference")
    payload: Dict[str, Any] = Field(default_factory=dict)
    assets: List[Dict[str, Any]] = Field(default_factory=list)
    model_runtime: Optional[Dict[str, Any]] = None


class AgentPlanRequest(BaseModel):
    message: str
    mode: str = "create"
    agent_mode: bool = True
    skill_code: Optional[str] = None
    assets: List[Dict[str, Any]] = Field(default_factory=list)
    history: List[Dict[str, Any]] = Field(default_factory=list)
    available_models: List[Dict[str, Any]] = Field(default_factory=list)
    model_runtime: Optional[Dict[str, Any]] = None


class ImageAnalyzeRequest(BaseModel):
    image_path: str


@app.get("/health")
def health() -> Dict[str, Any]:
    redis_ok = False
    try:
        r = redis.Redis(host=settings.REDIS_HOST, port=settings.REDIS_PORT, password=settings.REDIS_PASSWORD or None, socket_connect_timeout=2)
        redis_ok = bool(r.ping())
    except Exception:
        redis_ok = False
    return {
        "service": "tide-ai-service",
        "status": "healthy" if redis_ok else "degraded",
        "redis": redis_ok,
        "registered_providers": list(PROVIDER_REGISTRY.keys()),
    }


@app.post("/internal/providers/test")
def test_provider(req: ProviderTestRequest) -> Dict[str, Any]:
    provider = build_provider(req.model_dump())
    return provider.validate_config()


@app.post("/internal/assist")
def assist(req: AssistRequest) -> Dict[str, Any]:
    return run_assist_action(req.model_dump())


@app.post("/internal/agent/plan")
def agent_plan(req: AgentPlanRequest) -> Dict[str, Any]:
    return run_agent_plan(req.model_dump())


@app.post("/internal/image/analyze")
def image_analyze(req: ImageAnalyzeRequest) -> Dict[str, Any]:
    return analyze_image_cv(req.image_path)
