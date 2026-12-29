import base64
from app.main import _is_sku_header_row, sku_parse_excel, SkuExcelParseRequest


def test_is_sku_header_row_exact_aliases_only():
    # Valid header rows (multi-column or strong alias)
    assert _is_sku_header_row(["sku_code", "color", "size", "spec"]) is True
    assert _is_sku_header_row(["SKU", "颜色", "尺码", "规格"]) is True
    for h in ["sku_code", "sku编号", "款号", "商品编号", "货号", "SKU-Code"]:
        assert _is_sku_header_row([h, "", "", ""]) is True, f"Expected header match for {h}"

    # Actual data rows MUST NOT be misclassified as headers!
    assert _is_sku_header_row(["SKU", "黑色", "M", "纯棉"]) is False
    for data in ["SKU-01", "SKU-DRESS-01", "SKU_2026_001", "sku12345", "A-1001"]:
        assert _is_sku_header_row([data, "黑色", "M", "纯棉"]) is False, f"Data row misclassified as header: {data}"


def test_headerless_csv_preserves_first_sku_row():
    csv_text = "SKU-01,黑色,M,纯棉\nSKU-02,白色,L,纯棉\n"
    b64 = base64.b64encode(csv_text.encode("utf-8")).decode("ascii")
    res = sku_parse_excel(
        SkuExcelParseRequest(filename="headerless.csv", content_b64=b64),
        _service_id="test-service",
    )
    assert res["total_rows"] == 2
    assert res["valid_rows"] == 2
    assert res["rows"][0]["sku_code"] == "SKU-01"
    assert res["rows"][1]["sku_code"] == "SKU-02"


def test_csv_with_real_header_and_65_char_sku_code():
    long_code = "S" * 65
    csv_text = f"sku_code,color,size,spec\nSKU-01,红色,S,丝绸\n{long_code},蓝色,M,纯棉\n"
    b64 = base64.b64encode(csv_text.encode("utf-8")).decode("ascii")
    res = sku_parse_excel(
        SkuExcelParseRequest(filename="with_header.csv", content_b64=b64),
        _service_id="test-service",
    )
    assert res["total_rows"] == 2
    assert res["valid_rows"] == 1
    assert res["error_rows"] == 1
    assert res["rows"][0]["valid"] is True
    assert res["rows"][1]["valid"] is False
    assert any("64" in e for e in res["rows"][1]["errors"])


def test_headerless_csv_51_rows_rejected_with_422():
    import pytest
    from fastapi import HTTPException

    lines = [f"SKU-{i:02d},黑色,M,纯棉" for i in range(1, 52)]
    csv_text = "\n".join(lines) + "\n"
    b64 = base64.b64encode(csv_text.encode("utf-8")).decode("ascii")
    with pytest.raises(HTTPException) as exc_info:
        sku_parse_excel(
            SkuExcelParseRequest(filename="headerless_51.csv", content_b64=b64),
            _service_id="test-service",
        )
    assert exc_info.value.status_code == 422


def test_headerless_csv_50_rows_allowed():
    lines = [f"SKU-{i:02d},黑色,M,纯棉" for i in range(1, 51)]
    csv_text = "\n".join(lines) + "\n"
    b64 = base64.b64encode(csv_text.encode("utf-8")).decode("ascii")
    res = sku_parse_excel(
        SkuExcelParseRequest(filename="headerless_50.csv", content_b64=b64),
        _service_id="test-service",
    )
    assert res["total_rows"] == 50
    assert res["valid_rows"] == 50


def test_headerless_csv_with_sku_as_first_code_preserves_row():
    csv_text = "SKU,黑色,M,纯棉\nSKU-02,白色,L,纯棉\n"
    b64 = base64.b64encode(csv_text.encode("utf-8")).decode("ascii")
    res = sku_parse_excel(
        SkuExcelParseRequest(filename="sku_literal.csv", content_b64=b64),
        _service_id="test-service",
    )
    assert res["total_rows"] == 2
    assert res["rows"][0]["sku_code"] == "SKU"
    assert res["rows"][1]["sku_code"] == "SKU-02"


def test_headerless_csv_edge_aliases_and_leading_blank_row():
    # Edge aliases must NOT be dropped as headers
    assert _is_sku_header_row(["货号", "奶白", "350ml", "单杯"]) is False
    assert _is_sku_header_row(["SKU", "奶白", "350ml", "备注"]) is False

    # Leading blank row followed by real header must still skip the header
    csv_text = ",,,\nsku_code,color,size,spec\nSKU-01,黑色,M,纯棉\nSKU-02,白色,L,纯棉\n"
    b64 = base64.b64encode(csv_text.encode("utf-8")).decode("ascii")
    res = sku_parse_excel(
        SkuExcelParseRequest(filename="leading_blank.csv", content_b64=b64),
        _service_id="test-service",
    )
    assert res["total_rows"] == 2
    assert res["rows"][0]["sku_code"] == "SKU-01"
    assert res["rows"][1]["sku_code"] == "SKU-02"


def test_xlsx_preserves_zero_padded_numeric_sku():
    from io import BytesIO
    import openpyxl

    wb = openpyxl.Workbook()
    ws = wb.active
    ws.append(["sku_code", "color", "size", "spec"])
    cell = ws.cell(row=2, column=1, value=123)
    cell.number_format = "00000"
    ws.cell(row=2, column=2, value="奶白")
    ws.cell(row=2, column=3, value="350ml")
    ws.cell(row=2, column=4, value="单杯")
    buf = BytesIO()
    wb.save(buf)
    b64 = base64.b64encode(buf.getvalue()).decode("ascii")
    res = sku_parse_excel(
        SkuExcelParseRequest(filename="padded.xlsx", content_b64=b64),
        _service_id="test-service",
    )
    assert res["total_rows"] == 1
    assert res["rows"][0]["sku_code"] == "00123"


def test_gb18030_csv_decodes_cleanly():
    csv_text = "sku_code,color,size,spec\nSKU-GB-01,奶白色,均码,纯棉\n"
    b64 = base64.b64encode(csv_text.encode("gb18030")).decode("ascii")
    res = sku_parse_excel(
        SkuExcelParseRequest(filename="gb18030.csv", content_b64=b64),
        _service_id="test-service",
    )
    assert res["total_rows"] == 1
    assert res["rows"][0]["color"] == "奶白色"
    assert res["rows"][0]["sku_code"] == "SKU-GB-01"
