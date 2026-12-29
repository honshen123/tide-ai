from __future__ import annotations

import base64
import csv
import zipfile
from io import BytesIO, StringIO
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
    version="1.3.1",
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


class SkuErrorExportRequest(BaseModel):
    errors: List[Dict[str, Any]] = Field(default_factory=list)


SKU_MAX_FILE_BYTES = 5 * 1024 * 1024
SKU_MAX_UNZIPPED_BYTES = 20 * 1024 * 1024
SKU_MAX_ROWS = 50
SKU_MAX_COLS = 20
SKU_MAX_CELL_LEN = 200
SKU_HEADER_ALIASES = {"sku_code", "sku", "sku编号", "款号", "商品编号", "编码", "货号"}
SKU_STRONG_HEADER_ALIASES = {"sku_code", "sku编号", "商品编号", "款号", "货号"}
SKU_OTHER_HEADER_ALIASES = {"color", "颜色", "色号", "色", "size", "尺码", "尺寸", "码数", "spec", "规格", "规格备注", "备注", "description"}
FORMULA_PREFIXES = ("=", "+", "@", "\t", "\r")


def _is_sku_header_row(row_cells: List[str]) -> bool:
    """结合整行多列强证据识别表头，避免无表头时首条货号或备注列被误判丢失"""
    if not row_cells:
        return False
    first = row_cells[0].strip().lower().replace(" ", "").replace("-", "_")
    if first not in SKU_HEADER_ALIASES:
        return False
    other_matches = 0
    for cell in row_cells[1:4]:
        norm = cell.strip().lower().replace(" ", "").replace("-", "_")
        if norm in SKU_OTHER_HEADER_ALIASES:
            other_matches += 1
    non_empty_others = sum(1 for cell in row_cells[1:4] if cell.strip())
    if first in SKU_STRONG_HEADER_ALIASES:
        # 强别名仍需至少 1 列其他表头旁证（除非整行仅有 1 列）
        return other_matches >= 1 or non_empty_others == 0
    # 弱别名（如 SKU / 编码）至少需要 2 列其他表头旁证，避免 "SKU,奶白,350ml,备注" 误判
    return other_matches >= 2


def _has_formula_injection(val: str) -> bool:
    if not val:
        return False
    if val[0] in FORMULA_PREFIXES:
        return True
    trimmed = val.strip()
    if trimmed and trimmed[0] in ("=", "+", "@"):
        return True
    if trimmed.startswith("-") and len(trimmed) > 1 and not trimmed[1].isdigit():
        return True
    return False


def _sanitize_for_csv_export(val: str) -> str:
    return f"'{val}" if _has_formula_injection(val) else val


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


def _format_xlsx_cell(cell: Any) -> str:
    """保留 Excel 纯零填充数字格式（如 00000 显示的 00123），避免货号前导零丢失"""
    val = cell.value
    if val is None:
        return ""
    if isinstance(val, bool):
        return str(val).strip()
    if isinstance(val, int) and val >= 0:
        fmt = str(getattr(cell, "number_format", "") or "").strip()
        if len(fmt) > 1 and set(fmt) == {"0"}:
            return str(val).zfill(len(fmt))
    return str(val).strip()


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
    for row_idx in range(1, 55):
        ws.cell(row=row_idx, column=1).number_format = "@"
    buf = BytesIO()
    wb.save(buf)
    return {"filename": "tide_sku_template.xlsx", "content_b64": base64.b64encode(buf.getvalue()).decode("ascii")}


@app.post("/internal/sku/parse-excel")
def sku_parse_excel(
    req: SkuExcelParseRequest,
    _service_id: str = Depends(verify_internal_service_auth),
) -> Dict[str, Any]:
    """P1-017: 安全解析 .xlsx / .csv（csv标准库、ZIP炸弹防护、公式注入检测、行列与单元格上限）"""
    try:
        raw = base64.b64decode(req.content_b64, validate=True)
    except Exception as exc:
        raise HTTPException(status_code=400, detail="无效的 Base64 文件内容") from exc

    if len(raw) == 0 or len(raw) > SKU_MAX_FILE_BYTES:
        raise HTTPException(status_code=413, detail=f"SKU 文件大小必须在 1B ~ {SKU_MAX_FILE_BYTES}B 之间")

    rows: List[Dict[str, Any]] = []
    if req.filename.lower().endswith(".xlsx"):
        # 真实 ZIP/XLSX 魔数校验 + ZIP 炸弹解压大小校验
        if not raw.startswith(b"PK\x03\x04"):
            raise HTTPException(status_code=422, detail="文件头校验失败：不是合法的 .xlsx (ZIP) 文件")
        try:
            with zipfile.ZipFile(BytesIO(raw)) as zf:
                names = zf.namelist()
                if "[Content_Types].xml" not in names:
                    raise HTTPException(status_code=422, detail="无效的 .xlsx 结构：缺少 [Content_Types].xml")
                total_uncompressed = sum(info.file_size for info in zf.infolist())
                if total_uncompressed > SKU_MAX_UNZIPPED_BYTES:
                    raise HTTPException(
                        status_code=413,
                        detail=f"检测到疑似 ZIP 炸弹：解压后大小 ({total_uncompressed}B) 超出安全上限 ({SKU_MAX_UNZIPPED_BYTES}B)",
                    )
        except HTTPException:
            raise
        except zipfile.BadZipFile as exc:
            raise HTTPException(status_code=422, detail="损坏的 .xlsx 压缩包") from exc

        wb = openpyxl.load_workbook(BytesIO(raw), read_only=True, data_only=True)
        ws = wb.active
        checked_header = False
        for row_idx, r in enumerate(ws.iter_rows(values_only=False), start=1):
            raw_cols = list(r)
            if len(raw_cols) > SKU_MAX_COLS:
                raise HTTPException(status_code=422, detail=f"SKU 表格列数超过上限 ({SKU_MAX_COLS} 列)")
            vals = [_format_xlsx_cell(c) for c in raw_cols[:4]]
            while len(vals) < 4:
                vals.append("")
            if not any(vals):
                continue
            if not checked_header:
                checked_header = True
                if _is_sku_header_row(vals):
                    continue
            if len(rows) >= SKU_MAX_ROWS:
                raise HTTPException(status_code=422, detail=f"SKU 表格行数超过上限 ({SKU_MAX_ROWS} 行)")
            rows.append({"row_no": row_idx, "sku_code": vals[0], "color": vals[1], "size": vals[2], "spec": vals[3]})
    else:
        if b"\x00" in raw:
            raise HTTPException(status_code=422, detail="CSV 文件包含非法空字节，拒绝解析")
        try:
            text = raw.decode("utf-8-sig", errors="strict")
        except UnicodeDecodeError:
            try:
                text = raw.decode("gb18030", errors="strict")
            except UnicodeDecodeError as exc:
                raise HTTPException(
                    status_code=422,
                    detail="CSV 文件编码无法识别，请在 Excel 中另存为 UTF-8 CSV 或直接使用 .xlsx 模板",
                ) from exc
        reader = csv.reader(StringIO(text))
        checked_header = False
        for row_idx, cols in enumerate(reader, start=1):
            if len(cols) > SKU_MAX_COLS:
                raise HTTPException(status_code=422, detail=f"SKU CSV 列数超过上限 ({SKU_MAX_COLS} 列)")
            vals = [c.strip() for c in cols[:4]]
            while len(vals) < 4:
                vals.append("")
            if not any(vals):
                continue
            if not checked_header:
                checked_header = True
                if _is_sku_header_row(vals):
                    continue
            if len(rows) >= SKU_MAX_ROWS:
                raise HTTPException(status_code=422, detail=f"SKU CSV 行数超过上限 ({SKU_MAX_ROWS} 行)")
            rows.append({"row_no": row_idx, "sku_code": vals[0], "color": vals[1], "size": vals[2], "spec": vals[3]})

    seen_codes: Dict[str, int] = {}
    errors: List[Dict[str, Any]] = []
    for item in rows:
        row_errs: List[str] = []
        for field_name, field_label in [("sku_code", "SKU编号"), ("color", "颜色"), ("size", "尺码"), ("spec", "规格")]:
            v = item[field_name]
            if len(v) > SKU_MAX_CELL_LEN:
                row_errs.append(f"{field_label}长度超过 {SKU_MAX_CELL_LEN} 字符")
            if _has_formula_injection(v):
                row_errs.append(f"{field_label}包含潜在公式注入前缀 ({v[:12]})")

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
            errors.append({
                "row_no": item["row_no"],
                "sku_code": code,
                "color": item["color"],
                "size": item["size"],
                "spec": item["spec"],
                "messages": row_errs,
            })

    return {
        "total_rows": len(rows),
        "valid_rows": sum(1 for x in rows if x["valid"]),
        "error_rows": len(errors),
        "rows": rows,
        "errors": errors,
    }


@app.post("/internal/sku/export-errors")
def sku_export_errors(
    req: SkuErrorExportRequest,
    _service_id: str = Depends(verify_internal_service_auth),
) -> Dict[str, Any]:
    """P1-017: 导出校验失败的 SKU 错误行 CSV（自动防公式注入转义）"""
    out = StringIO()
    writer = csv.writer(out)
    writer.writerow(["row_no", "sku_code", "color", "size", "spec", "errors"])
    for err in req.errors:
        writer.writerow([
            err.get("row_no", ""),
            _sanitize_for_csv_export(str(err.get("sku_code", ""))),
            _sanitize_for_csv_export(str(err.get("color", ""))),
            _sanitize_for_csv_export(str(err.get("size", ""))),
            _sanitize_for_csv_export(str(err.get("spec", ""))),
            " ; ".join(str(m) for m in (err.get("messages") or [])),
        ])
    csv_bytes = ("\ufeff" + out.getvalue()).encode("utf-8")
    return {"filename": "tide_sku_errors.csv", "content_b64": base64.b64encode(csv_bytes).decode("ascii")}
