from io import BytesIO
from pathlib import Path
from PIL import Image

from app.image.processor import normalize_detail_slice, stitch_long_detail_image


def test_normalize_detail_slice_exact_dimensions():
    src = Image.new("RGB", (512, 512), (40, 120, 220))
    buf = BytesIO()
    src.save(buf, format="PNG")

    out_bytes = normalize_detail_slice(buf.getvalue(), target_width=750, target_height=1000)
    with Image.open(BytesIO(out_bytes)) as out_img:
        assert out_img.size == (750, 1000)


def test_stitch_long_detail_image_fixed_section_height(tmp_path: Path):
    colors = [
        (220, 60, 60),
        (60, 180, 75),
        (60, 100, 220),
        (240, 190, 40),
        (160, 70, 200),
        (40, 180, 200),
    ]
    paths = []
    for idx, rgb in enumerate(colors):
        p = tmp_path / f"slice_{idx + 1}.png"
        Image.new("RGB", (750, 1000), rgb).save(p, format="PNG")
        paths.append(str(p))

    master_bytes = stitch_long_detail_image(paths, target_width=750, target_height=1000)
    with Image.open(BytesIO(master_bytes)) as master_img:
        assert master_img.size == (750, 6000)
        # Verify each 1000px band preserves its distinct section color in exact order
        for idx, rgb in enumerate(colors):
            sample = master_img.getpixel((375, idx * 1000 + 500))
            assert abs(sample[0] - rgb[0]) <= 15
            assert abs(sample[1] - rgb[1]) <= 15
            assert abs(sample[2] - rgb[2]) <= 15


def test_worker_execute_subtask_all_five_image_types(tmp_path: Path, monkeypatch):
    from types import SimpleNamespace
    from app.core.config import settings
    from app.workers.queue_worker import TideQueueWorker

    monkeypatch.setattr(settings, "STORAGE_LOCAL_ROOT", str(tmp_path))

    png_buf = BytesIO()
    Image.new("RGB", (512, 512), (80, 140, 220)).save(png_buf, format="PNG")
    valid_png = png_buf.getvalue()

    class DummyProvider:
        def generate_image(self, **kwargs):
            return SimpleNamespace(
                image_bytes=valid_png,
                mime_type="image/png",
                metadata={},
                estimated_cost=0.01,
                is_sandbox=True,
            )

    worker = TideQueueWorker(worker_id="worker-test-5types")
    monkeypatch.setattr(worker, "_is_cancelled", lambda _task_no: False)

    events = []

    def fake_callback(_url, payload):
        events.append(payload)
        return True

    monkeypatch.setattr(worker, "send_callback_reliable", fake_callback)

    for task_type in ("image_gen", "product_set", "detail_page", "sku_batch", "replicate"):
        subtask_params = {"resolution": "1K", "aspect_ratio": "3:4"}
        if task_type == "detail_page":
            subtask_params.update({"width": 750, "section_height": 1000})
        ok = worker._execute_subtask(
            task_no=f"TSK_{task_type.upper()}",
            tenant_id=1,
            task_type=task_type,
            subtask={
                "subtask_no": f"SUB_{task_type.upper()}_1",
                "prompt": "测试商品图",
                "slot_label": "测试槽位",
                "params": subtask_params,
            },
            ref_paths=[],
            provider=DummyProvider(),
            runtime={"model_code": "verification-sandbox-image", "provider_code": "sandbox"},
            callback_url="http://127.0.0.1:8000/api/v1/internal/worker/callback",
        )
        assert ok is True

    assert len(events) == 5
    for ev in events:
        assert ev["event"] == "subtask_succeeded", f"Unexpected callback: {ev}"

    detail_ev = next(e for e in events if e["task_no"] == "TSK_DETAIL_PAGE")
    assert detail_ev["result"]["width"] == 750
    assert detail_ev["result"]["height"] == 1000

