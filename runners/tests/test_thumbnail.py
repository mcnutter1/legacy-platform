import base64
import struct

import pytest
from pypdf import PdfWriter

from legacy_runners import thumbnail


def test_first_page_renders_to_png_within_bounds(tmp_path, monkeypatch):
    monkeypatch.setenv("LEGACY_JOB_DIR", str(tmp_path))
    w = PdfWriter()
    w.add_blank_page(width=612, height=792)
    w.add_blank_page(width=612, height=792)
    pdf = tmp_path / "input.pdf"
    with open(pdf, "wb") as fh:
        w.write(fh)

    out = thumbnail.run({"file_path": str(pdf), "max_px": 400})

    png = base64.b64decode(out["png"])
    assert png[:8] == b"\x89PNG\r\n\x1a\n"
    width, height = struct.unpack(">II", png[16:24])
    assert (width, height) == (out["width"], out["height"])
    assert height == 400 and abs(width - 612 * 400 / 792) <= 1
    assert out["pages"] == 2


def test_rejects_paths_outside_the_job_directory(tmp_path, monkeypatch):
    monkeypatch.setenv("LEGACY_JOB_DIR", str(tmp_path / "job"))
    with pytest.raises(ValueError):
        thumbnail.run({"file_path": str(tmp_path / "elsewhere.pdf")})
