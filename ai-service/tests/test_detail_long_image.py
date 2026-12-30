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
