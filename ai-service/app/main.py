from __future__ import annotations

import base64
from io import BytesIO
from typing import Any, Dict, List, Optional

import openpyxl
import redis
from fastapi import Depends, FastAPI, HTTPException
from pydantic import BaseModel, Field

from app.agents.ecommerce_agent import run_agent_plan, run_assist_action
from app.core.config import settings
from app.core.security import verify_internal_service_auth
from app.core.ssrf import SSRFViolationError
from app.core.storage_guard import StorageAccessError, safe_resolve_storage_path
from app.image.processor import analyze_image_cv
from app.providers.registry import build_provider

app = FastAPI(
    title="TIDE 潮汐 AI 执行服务",
    version="1.1.0",
    docs_url="/docs" if settings.APP_ENV.lower() == "development" else None,
    redoc_url=None,
    openapi_url="/openapi.json" if settings.APP_ENV.lower() == "development" else None,
)


class ProviderTestRequest(BaseModel):
    provider_code: str
    adapter_class: str
    api_base_url: str = ""
    api_key: str = ""
    provider_model_name: str = ""
    model_type: str = "image_gen"
    is_sandbox: bool = False
    allowed_domains: Optional[List[str]] = None


class AssistRequest(BaseModel):
    action: str = Field(..., description="optimize_prompt|write_selling_points|analyze_reference")
    tenant_id: Optional[int] = None
    payload: Dict[str, Any] = Field(default_factory=dict)
    assets: List[Dict[str, Any]] = Field(default_factory=list)
    model_runtime: Optional[Dict[str, Any]] = None


class AgentPlanRequest(BaseModel):
    message: str
    tenant_id: Optional[int] = None
    mode: str = "create"
    agent_mode: bool = True
    skill_code: Optional[str] = None
    assets: List[Dict[str, Any]] = Field(default_factory=list)
    history: List[Dict[str, Any]] = Field(default_factory=list)
    available_models: List[Dict[str, Any]] = Field(default_factory=list)
    model_runtime: Optional[Dict[str, Any]] = None


class ImageAnalyzeRequest(BaseModel):
    tenant_id: int = Field(..., gt=0)
    storage_key: str = Field(..., min_length=3, max_length=512)


class SkuExcelParseRequest(BaseModel):
    filename: str
    content_b64: str


@app.get("/health")
def health() -> Dict[str, Any]:
    """P0-002: 最小化健康检查响应，不暴露服务商列表、路径或配置"""
    redis_ok = False
    try:
        r = redis.Redis(
            host=settings.REDIS_HOST,
            port=settings.REDIS_PORT,
            password=settings.REDIS_PASSWORD or None,
            socket_connect_timeout=2,
        )
        redis_ok = bool(r.ping())
    except Exception:
        redis_ok = False
    return {
        "service": "tide-ai-service",
        "status": "healthy" if redis_ok else "degraded",
        "redis": redis_ok,
    }


@app.post("/internal/providers/test")
def test_provider(
    req: ProviderTestRequest,
    _service_id: str = Depends(verify_internal_service_auth),
) -> Dict[str, Any]:
    try:
        provider = build_provider(req.model_dump())
        return provider.validate_config()
    except SSRFViolationError as exc:
        raise HTTPException(status_code=400, detail=f"SSRF_BLOCKED: {exc}") from exc


@app.post("/internal/assist")
def assist(
    req: AssistRequest,
    _service_id: str = Depends(verify_internal_service_auth),
) -> Dict[str, Any]:
    return run_assist_action(req.model_dump())


@app.post("/internal/agent/plan")
def agent_plan(
    req: AgentPlanRequest,
    _service_id: str = Depends(verify_internal_service_auth),
) -> Dict[str, Any]:
    return run_agent_plan(req.model_dump())


@app.post("/internal/image/analyze")
def image_analyze(
    req: ImageAnalyzeRequest,
    _service_id: str = Depends(verify_internal_service_auth),
) -> Dict[str, Any]:
    """P0-004: 仅接受服务端已鉴权的 tenant_id + storage_key，严格限制在存储根目录内"""
    try:
        resolved = safe_resolve_storage_path(req.storage_key, tenant_id=req.tenant_id, require_image=True)
    except StorageAccessError as exc:
        raise HTTPException(status_code=403, detail=str(exc)) from exc
    return analyze_image_cv(str(resolved))


@app.post("/internal/sku/template-xlsx")
def sku_template_xlsx(
    _service_id: str = Depends(verify_internal_service_auth),
) -> Dict[str, Any]:
    """第九阶段: 使用 openpyxl 生成标准 SKU 批量导入 Excel (.xlsx) 模板"""
    wb = openpyxl.Workbook()
    ws = wb.active
    ws.title = "SKU_Batch_Template"
    ws.append(["sku_code", "color", "size", "spec"])
    ws.append(["SKU-DRESS-01", "象牙白", "S", "真丝透气收腰"])
    ws.append(["SKU-DRESS-02", "雾霾蓝", "M", "真丝透气收腰"])
    ws.append(["SKU-DRESS-03", "曜石黑", "L", "真丝透气收腰"])
    buf = BytesIO()
    wb.save(buf)
    return {"filename": "tide_sku_template.xlsx", "content_b64": base64.b64encode(buf.getvalue()).decode("ascii")}


@app.post("/internal/sku/parse-excel")
def sku_parse_excel(
    req: SkuExcelParseRequest,
    _service_id: str = Depends(verify_internal_service_auth),
) -> Dict[str, Any]:
    """第九阶段: 解析 .xlsx / .csv SKU 表格并执行逐行数据校验与错误行定位"""
    raw = base64.b64decode(req.content_b64)
    if len(raw) > 5 * 1024 * 1024:
        raise HTTPException(status_code=413, detail="SKU 文件大小不能超过 5MB")

    rows: List[Dict[str, Any]] = []
    if req.filename.lower().endswith(".xlsx"):
        wb = openpyxl.load_workbook(BytesIO(raw), read_only=True, data_only=True)
        ws = wb.active
        for row_idx, r in enumerate(ws.iter_rows(values_only=True), start=1):
            vals = [str(c).strip() if c is not None else "" for c in list(r)[:4]]
            while len(vals) < 4:
                vals.append("")
            if row_idx == 1 and "sku" in vals[0].lower():
                continue
            if not any(vals):
                continue
            rows.append({"row_no": row_idx, "sku_code": vals[0], "color": vals[1], "size": vals[2], "spec": vals[3]})
    else:
        text = raw.decode("utf-8-sig", errors="replace")
        for row_idx, line in enumerate(text.splitlines(), start=1):
            if not line.strip():
                continue
            cols = [c.strip() for c in line.split(",")]
            while len(cols) < 4:
                cols.append("")
            if row_idx == 1 and "sku" in cols[0].lower():
                continue
            rows.append({"row_no": row_idx, "sku_code": cols[0], "color": cols[1], "size": cols[2], "spec": cols[3]})

    seen_codes: Dict[str, int] = {}
    errors: List[Dict[str, Any]] = []
    for item in rows:
        row_errs: List[str] = []
        code = item["sku_code"]
        if not code:
            row_errs.append("SKU 编号不能为空")
        elif len(code) > 64:
            row_errs.append("SKU 编号长度不能超过 64 字符")
        elif code in seen_codes:
            row_errs.append(f"SKU 编号与第 {seen_codes[code]} 行重复")
        else:
            seen_codes[code] = item["row_no"]

        if not item["color"]:
            row_errs.append("颜色不能为空")
        if not item["size"]:
            row_errs.append("尺码不能为空")

        item["errors"] = row_errs
        item["valid"] = len(row_errs) == 0
        if row_errs:
            errors.append({"row_no": item["row_no"], "sku_code": code, "messages": row_errs})

    return {
        "total_rows": len(rows),
        "valid_rows": sum(1 for x in rows if x["valid"]),
        "error_rows": len(errors),
        "rows": rows,
        "errors": errors,
    }
