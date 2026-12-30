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
SKU_FIELD_HEADER_ALIASES: Dict[str, set[str]] = {
    "sku_code": {"sku_code", "sku", "sku编号", "款号", "商品编号", "编码", "货号"},
    "color": {"color", "颜色", "色号", "色"},
    "size": {"size", "尺码", "尺寸", "码数"},
    "spec": {"spec", "规格", "规格备注", "备注", "description"},
}
SKU_HEADER_ALIASES = SKU_FIELD_HEADER_ALIASES["sku_code"]
SKU_STRONG_HEADER_ALIASES = {"sku_code", "sku编号", "商品编号", "款号", "货号"}
SKU_OTHER_HEADER_ALIASES = (
    SKU_FIELD_HEADER_ALIASES["color"]
    | SKU_FIELD_HEADER_ALIASES["size"]
    | SKU_FIELD_HEADER_ALIASES["spec"]
)
SKU_ALIAS_TO_FIELD: Dict[str, str] = {
    alias: field for field, aliases in SKU_FIELD_HEADER_ALIASES.items() for alias in aliases
}
SKU_REQUIRED_FIELDS = ("sku_code", "color", "size")
SKU_DEFAULT_COL_MAP: Dict[str, int] = {"sku_code": 0, "color": 1, "size": 2, "spec": 3}
SKU_FIELD_LABELS: Dict[str, str] = {"sku_code": "SKU编号", "color": "颜色", "size": "尺码", "spec": "规格"}
FORMULA_PREFIXES = ("=", "+", "@", "\t", "\r")


def _normalize_header_cell(cell: str) -> str:
    return cell.strip().lower().replace(" ", "").replace("-", "_")


def _detect_sku_header_mapping(row_cells: List[str]) -> Optional[Dict[str, int]]:
    """识别 SKU 表头并返回字段 -> 列下标映射；乱序表头按列名映射，重复列或缺失必需列返回 422"""
    if not row_cells:
        return None
    matched: Dict[str, List[int]] = {}
    for idx, cell in enumerate(row_cells):
        norm = _normalize_header_cell(cell)
        if not norm:
            continue
        field = SKU_ALIAS_TO_FIELD.get(norm)
        if field:
            matched.setdefault(field, []).append(idx)

    if not matched:
        return None

    distinct_fields = len(matched)
    # 防止无表头首行被误判：
    # - 仅命中 1 个字段时，只有单列强别名（其余列全空）才视为表头
    # - 命中 2 个字段且包含弱别名 sku_code（如 "SKU,奶白,350ml,备注"）时，要求非弱别名或命中 >= 3 字段或命中 color/size
    if distinct_fields == 1:
        if "sku_code" in matched:
            first_norm = _normalize_header_cell(row_cells[matched["sku_code"][0]])
            non_empty = sum(1 for c in row_cells if c.strip())
            if first_norm in SKU_STRONG_HEADER_ALIASES and non_empty == 1:
                return {field: idxs[0] for field, idxs in matched.items()}
        return None

    if distinct_fields == 2 and "sku_code" in matched:
        sku_norm = _normalize_header_cell(row_cells[matched["sku_code"][0]])
        if sku_norm not in SKU_STRONG_HEADER_ALIASES and "spec" in matched:
            # 避免 "SKU,奶白,350ml,备注" 被误判为表头
            return None

    # 已确认为表头行：检查重复列与必需列
    for field, idxs in matched.items():
        if len(idxs) > 1:
            raise HTTPException(
                status_code=422,
                detail=f"表头存在重复列：{SKU_FIELD_LABELS[field]}，请移除重复列后重新上传",
            )
    missing_req = [SKU_FIELD_LABELS[f] for f in SKU_REQUIRED_FIELDS if f not in matched]
    if missing_req:
        raise HTTPException(
            status_code=422,
            detail=f"表头缺少必需列：{'、'.join(missing_req)}（需包含 SKU编号、颜色、尺码）",
        )
    return {field: idxs[0] for field, idxs in matched.items()}


def _is_sku_header_row(row_cells: List[str]) -> bool:
    """兼容旧单测入口：仅返回布尔值判断是否为有效表头行"""
    try:
        return _detect_sku_header_mapping(row_cells) is not None
    except HTTPException:
        return True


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
        col_map = dict(SKU_DEFAULT_COL_MAP)
        for row_idx, r in enumerate(ws.iter_rows(values_only=False), start=1):
            raw_cols = list(r)
            if len(raw_cols) > SKU_MAX_COLS:
                raise HTTPException(status_code=422, detail=f"SKU 表格列数超过上限 ({SKU_MAX_COLS} 列)")
            vals = [_format_xlsx_cell(c) for c in raw_cols]
            if not any(vals):
                continue
            if not checked_header:
                checked_header = True
                detected = _detect_sku_header_mapping(vals)
                if detected is not None:
                    col_map = detected
                    continue
            if len(rows) >= SKU_MAX_ROWS:
                raise HTTPException(status_code=422, detail=f"SKU 表格行数超过上限 ({SKU_MAX_ROWS} 行)")
            rows.append({
                "row_no": row_idx,
                "sku_code": vals[col_map["sku_code"]] if "sku_code" in col_map and col_map["sku_code"] < len(vals) else "",
                "color": vals[col_map["color"]] if "color" in col_map and col_map["color"] < len(vals) else "",
                "size": vals[col_map["size"]] if "size" in col_map and col_map["size"] < len(vals) else "",
                "spec": vals[col_map["spec"]] if "spec" in col_map and col_map["spec"] < len(vals) else "",
            })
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
        col_map = dict(SKU_DEFAULT_COL_MAP)
        for row_idx, cols in enumerate(reader, start=1):
            if len(cols) > SKU_MAX_COLS:
                raise HTTPException(status_code=422, detail=f"SKU CSV 列数超过上限 ({SKU_MAX_COLS} 列)")
            vals = [c.strip() for c in cols]
            if not any(vals):
                continue
            if not checked_header:
                checked_header = True
                detected = _detect_sku_header_mapping(vals)
                if detected is not None:
                    col_map = detected
                    continue
            if len(rows) >= SKU_MAX_ROWS:
                raise HTTPException(status_code=422, detail=f"SKU CSV 行数超过上限 ({SKU_MAX_ROWS} 行)")
            rows.append({
                "row_no": row_idx,
                "sku_code": vals[col_map["sku_code"]] if "sku_code" in col_map and col_map["sku_code"] < len(vals) else "",
                "color": vals[col_map["color"]] if "color" in col_map and col_map["color"] < len(vals) else "",
                "size": vals[col_map["size"]] if "size" in col_map and col_map["size"] < len(vals) else "",
                "spec": vals[col_map["spec"]] if "spec" in col_map and col_map["spec"] < len(vals) else "",
            })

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
