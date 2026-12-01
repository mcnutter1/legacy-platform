import hashlib
from email.message import EmailMessage

import pytest

from legacy_runners import mail


def _write(tmp_path, msg: EmailMessage):
    p = tmp_path / "message.eml"
    p.write_bytes(bytes(msg))
    return p


def test_text_attachments_and_forwarded_message(tmp_path, monkeypatch):
    monkeypatch.setenv("LEGACY_JOB_DIR", str(tmp_path))
    inner = EmailMessage()
    inner["From"] = "Example Contractor <billing@example.com>"
    inner["Subject"] = "Invoice 42"
    inner.set_content("Please find invoice 42 attached.")
    inner.add_attachment(b"%PDF-1.4 inner", maintype="application", subtype="pdf", filename="invoice-42.pdf")

    msg = EmailMessage()
    msg["From"] = "Example Owner <owner@example.org>"
    msg["To"] = "owner+example+family@legacy.example.test"
    msg["Subject"] = "Fwd: Invoice 42"
    msg["Message-ID"] = "<abc@example.org>"
    msg["Date"] = "Tue, 01 Dec 2026 10:00:00 -0500"
    msg.set_content("Plain body")
    msg.add_alternative("<html><body><p>HTML <b>body</b></p><script>alert(1)</script></body></html>", subtype="html")
    msg.add_attachment(b"a,b\n1,2\n", maintype="text", subtype="csv", filename="../../etc/data.csv")
    msg.add_attachment(inner)

    out = mail.run({"file_path": str(_write(tmp_path, msg))})

    assert out["from"] == {"name": "Example Owner", "address": "owner@example.org"}
    assert out["subject"] == "Fwd: Invoice 42" and out["message_id"] == "<abc@example.org>"
    assert out["text"].startswith("Plain body")
    assert "Forwarded message" in out["text"] and "invoice 42 attached" in out["text"]
    names = [a["filename"] for a in out["attachments"]]
    assert names == ["data.csv", "invoice-42.pdf"]
    for a in out["attachments"]:
        data = (tmp_path / a["path"]).read_bytes()
        assert hashlib.sha256(data).hexdigest() == a["sha256"] and len(data) == a["size"]


def test_html_only_body_is_reduced_to_text_and_large_files_are_flagged(tmp_path, monkeypatch):
    monkeypatch.setenv("LEGACY_JOB_DIR", str(tmp_path))
    msg = EmailMessage()
    msg["From"] = "owner@example.org"
    msg["Subject"] = "Scan"
    msg.set_content("<div>Hello<br>there</div><style>p{}</style>", subtype="html")
    msg.add_attachment(b"x" * 2000, maintype="image", subtype="jpeg", filename="scan.jpg")

    out = mail.run({"file_path": str(_write(tmp_path, msg)), "max_attachment_bytes": 1000})

    assert out["text"] == "Hello\nthere"
    assert out["attachments"] == [{"filename": "scan.jpg", "mime": "image/jpeg", "size": 2000, "inline": False, "status": "too_large"}]


def test_rejects_paths_outside_the_job_directory(tmp_path, monkeypatch):
    monkeypatch.setenv("LEGACY_JOB_DIR", str(tmp_path / "job"))
    (tmp_path / "job").mkdir()
    (tmp_path / "x.eml").write_bytes(b"Subject: x\n\nbody")
    with pytest.raises(ValueError):
        mail.run({"file_path": str(tmp_path / "x.eml")})
