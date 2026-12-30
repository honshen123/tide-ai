from io import BytesIO
import json
from PIL import Image

from app.image.processor import embed_aigc_compliance_metadata


def _make_sample_bytes(fmt: str) -> bytes:
    im = Image.new("RGB", (256, 256), (48, 92, 160))
    buf = BytesIO()
    im.save(buf, format=fmt)
    return buf.getvalue()


def test_aigc_metadata_embedded_in_png_jpeg_and_webp():
    # PNG: PngInfo text chunks
    png_bytes = _make_sample_bytes("PNG")
    out_png, meta = embed_aigc_compliance_metadata(
        png_bytes, "image/png", "TSK_TEST_001", "SUB_01", "seedream-5.0-pro", add_visible_badge=False
    )
    assert meta["Label"] == "1"
    assert meta["ContentProducer"] == "TIDE-AI"
    assert meta["ProduceID"] == "TSK_TEST_001:SUB_01"
    assert meta["ComplianceStandard"] == "AIGC-LABEL-2025"

    with Image.open(BytesIO(out_png)) as im:
        assert "AIGC" in im.info
        parsed = json.loads(im.info["AIGC"])
        assert parsed["ProduceID"] == "TSK_TEST_001:SUB_01"
        assert parsed["ModelCode"] == "seedream-5.0-pro"

    # JPEG: EXIF + COM comment + visible badge
    jpg_bytes = _make_sample_bytes("JPEG")
    out_jpg, _ = embed_aigc_compliance_metadata(
        jpg_bytes, "image/jpeg", "TSK_TEST_002", "SUB_02", "openai-image-1", add_visible_badge=True
    )
    with Image.open(BytesIO(out_jpg)) as im:
        comment = im.info.get("comment", b"")
        parsed = json.loads(comment.decode("utf-8"))
        assert parsed["ProduceID"] == "TSK_TEST_002:SUB_02"
        exif = im.getexif()
        assert "AIGC:" in str(exif.get(0x010E, ""))

    # WEBP: EXIF ImageDescription
    webp_bytes = _make_sample_bytes("WEBP")
    out_webp, _ = embed_aigc_compliance_metadata(
        webp_bytes, "image/webp", "TSK_TEST_003", "SUB_03", "seedream-4.0", add_visible_badge=False
    )
    with Image.open(BytesIO(out_webp)) as im:
        exif = im.getexif()
        assert "TSK_TEST_003:SUB_03" in str(exif.get(0x010E, ""))
