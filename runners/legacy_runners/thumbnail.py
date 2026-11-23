"""First-page preview of a PDF: renders with pdfium and returns a base64 PNG (Laravel re-encodes it with GD)."""
from __future__ import annotations

import base64
import os
import struct
import zlib
from typing import Any

MAX_PX = 1200


def _png(width: int, height: int, rows: list[bytes]) -> bytes:
    def chunk(kind: bytes, data: bytes) -> bytes:
        return struct.pack(">I", len(data)) + kind + data + struct.pack(">I", zlib.crc32(kind + data) & 0xFFFFFFFF)

    raw = b"".join(b"\x00" + r for r in rows)
    return (b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", width, height, 8, 2, 0, 0, 0))
            + chunk(b"IDAT", zlib.compress(raw, 6)) + chunk(b"IEND", b""))


def run(inp: dict[str, Any]) -> dict[str, Any]:
    import pypdfium2 as pdfium

    jobdir = os.environ.get("LEGACY_JOB_DIR", "")
    real = os.path.realpath(str(inp["file_path"]))
    if not jobdir or not real.startswith(os.path.realpath(jobdir) + os.sep):
        raise ValueError("file path outside job directory")
    max_px = max(64, min(MAX_PX, int(inp.get("max_px", 600))))
    pdf = pdfium.PdfDocument(real)
    try:
        if len(pdf) == 0:
            return {"png": None, "pages": 0}
        page = pdf[0]
        w, h = page.get_size()
        scale = max_px / max(w, h, 1)
        bitmap = page.render(scale=scale, rev_byteorder=True, fill_color=(255, 255, 255, 255), may_draw_forms=True)
        width, height, stride = bitmap.width, bitmap.height, bitmap.stride
        channels = bitmap.n_channels
        buf = bytes(bitmap.buffer)
        rows = []
        for y in range(height):
            row = buf[y * stride: y * stride + width * channels]
            if channels == 4:
                rgb = bytearray(width * 3)
                rgb[0::3], rgb[1::3], rgb[2::3] = row[0::4], row[1::4], row[2::4]
                row = bytes(rgb)
            rows.append(row)
        return {"png": base64.b64encode(_png(width, height, rows)).decode(), "pages": len(pdf), "width": width, "height": height}
    finally:
        pdf.close()
