"""Parse one raw email (RFC 5322 / MIME) from the job directory: headers, plain text and the attachments.

The message is untrusted: nothing is executed or fetched, HTML is reduced to text, and attachments are written as
opaque files inside the job directory (names are generated; the sender's filename is returned as data only).
Forwarded messages (message/rfc822) are walked so their attachments come through too.
"""
from __future__ import annotations

import email
import email.policy
import hashlib
import os
import re
from email.message import EmailMessage
from email.utils import getaddresses, parsedate_to_datetime
from html.parser import HTMLParser
from typing import Any

from pydantic import BaseModel, ConfigDict, Field


class Input(BaseModel):
    model_config = ConfigDict(extra="forbid")
    file_path: str
    max_attachment_bytes: int = Field(default=25 * 1024 * 1024, ge=1, le=100 * 1024 * 1024)
    max_attachments: int = Field(default=25, ge=0, le=100)
    max_text_chars: int = Field(default=200_000, ge=1000, le=1_000_000)


class _Text(HTMLParser):
    BLOCK = {"p", "div", "br", "tr", "li", "h1", "h2", "h3", "h4", "h5", "h6", "table", "blockquote", "section"}

    def __init__(self) -> None:
        super().__init__(convert_charrefs=True)
        self.out: list[str] = []
        self.skip = 0

    def handle_starttag(self, tag: str, attrs: Any) -> None:
        if tag in ("script", "style", "head", "title"):
            self.skip += 1
        elif tag in self.BLOCK:
            self.out.append("\n")
        elif tag == "td":
            self.out.append("\t")

    def handle_endtag(self, tag: str) -> None:
        if tag in ("script", "style", "head", "title") and self.skip:
            self.skip -= 1
        elif tag in self.BLOCK:
            self.out.append("\n")

    def handle_data(self, data: str) -> None:
        if not self.skip:
            self.out.append(data)


def html_to_text(html: str) -> str:
    p = _Text()
    p.feed(html)
    p.close()
    text = "".join(p.out).replace("\xa0", " ")
    text = re.sub(r"[ \t]+\n", "\n", text)
    return re.sub(r"\n{3,}", "\n\n", text).strip()


def _safe_name(name: str | None, mime: str, i: int) -> str:
    name = (name or "").replace("\\", "/").split("/")[-1].strip()
    name = re.sub(r"[\x00-\x1f\x7f]", "", name)[:200]
    if not name:
        ext = {"application/pdf": ".pdf", "image/jpeg": ".jpg", "image/png": ".png", "text/csv": ".csv", "text/plain": ".txt"}.get(mime, "")
        name = f"attachment-{i + 1}{ext}"
    return name


def _addr(value: str | None) -> dict[str, str | None]:
    pairs = getaddresses([value or ""])
    if not pairs or not pairs[0][1]:
        return {"name": None, "address": None}
    name, addr = pairs[0]
    return {"name": name or None, "address": addr.lower()}


def run(inp: dict[str, Any]) -> dict[str, Any]:
    args = Input.model_validate(inp)
    jobdir = os.path.realpath(os.environ.get("LEGACY_JOB_DIR", ""))
    real = os.path.realpath(args.file_path)
    if not jobdir or not real.startswith(jobdir + os.sep):
        raise ValueError("file path outside job directory")
    size = os.path.getsize(real)
    with open(real, "rb") as f:
        msg = email.message_from_binary_file(f, policy=email.policy.default)
    assert isinstance(msg, EmailMessage)

    body = msg.get_body(preferencelist=("plain", "html"))
    text = ""
    if body is not None:
        try:
            content = body.get_content()
        except (LookupError, UnicodeError, ValueError):
            content = (body.get_payload(decode=True) or b"").decode("utf-8", "replace")
        text = html_to_text(content) if body.get_content_type() == "text/html" else str(content)
    text = text.replace("\r\n", "\n")[: args.max_text_chars]

    attachments: list[dict[str, Any]] = []
    body_ids = {id(body)} if body is not None else set()
    for part in msg.walk():
        if part.get_content_type() == "message/rfc822":
            inner = part.get_payload()
            inner = inner[0] if isinstance(inner, list) and inner else None
            if isinstance(inner, EmailMessage):
                ib = inner.get_body(preferencelist=("plain", "html"))
                if ib is not None:
                    body_ids.add(id(ib))
                    try:
                        c = str(ib.get_content())
                    except (LookupError, UnicodeError, ValueError):
                        c = (ib.get_payload(decode=True) or b"").decode("utf-8", "replace")
                    c = html_to_text(c) if ib.get_content_type() == "text/html" else c
                    text = (text + f"\n\n---------- Forwarded message ----------\nFrom: {inner['from']}\nSubject: {inner['subject']}\n\n{c}")[: args.max_text_chars]
            continue
        if part.is_multipart() or id(part) in body_ids:
            continue
        disp = part.get_content_disposition()
        fname = part.get_filename()
        mime = part.get_content_type()
        # Inline parts without a filename are signatures/logos or alternative bodies, not documents.
        if disp != "attachment" and not fname:
            continue
        if mime in ("text/plain", "text/html") and disp != "attachment" and not fname:
            continue
        if len(attachments) >= args.max_attachments:
            break
        i = len(attachments)
        data = part.get_payload(decode=True) or b""
        entry: dict[str, Any] = {"filename": _safe_name(fname, mime, i), "mime": mime, "size": len(data), "inline": disp != "attachment"}
        if len(data) > args.max_attachment_bytes:
            entry["status"] = "too_large"
        elif not data:
            continue
        else:
            path = os.path.join(jobdir, f"att-{i:03d}.bin")
            with open(path, "wb") as out:
                out.write(data)
            entry.update({"status": "ok", "path": os.path.basename(path), "sha256": hashlib.sha256(data).hexdigest()})
        attachments.append(entry)

    date = None
    try:
        if msg["date"]:
            date = parsedate_to_datetime(str(msg["date"])).isoformat()
    except (TypeError, ValueError):
        date = None
    return {
        "message_id": str(msg["message-id"] or "")[:255] or None,
        "from": _addr(str(msg["from"] or "")),
        "subject": str(msg["subject"] or "")[:998],
        "date": date,
        "text": text,
        "size": size,
        "attachments": attachments,
    }
