# Copyright (c) 2023-present Plane Software, Inc. and contributors.
# SPDX-License-Identifier: AGPL-3.0-only
"""Generate disposable documents for the packaged worker/search acceptance test.

Requires python-docx, python-pptx, openpyxl and reportlab on the test host.
Pass a new directory, then set PLANE_TEST_DOCUMENT_FIXTURES to its path when
running tests/frontend/browser/search-highlight.mjs against a fresh installation.
"""
import json
import sys
from pathlib import Path
from uuid import uuid4

from docx import Document
from openpyxl import Workbook
from pptx import Presentation
from reportlab.pdfgen.canvas import Canvas


def create_documents(directory: Path) -> None:
    directory.mkdir(mode=0o700)
    needles = {ext: "Receipt" + uuid4().hex for ext in ("pdf", "docx", "xlsx", "pptx")}

    pdf = Canvas(str(directory / "statement.pdf"))
    pdf.drawString(50, 750, needles["pdf"])
    pdf.save()

    document = Document()
    document.add_paragraph(needles["docx"])
    document.save(directory / "statement.docx")

    workbook = Workbook()
    workbook.active.cell(3, 2).value = needles["xlsx"]
    workbook.save(directory / "statement.xlsx")

    deck = Presentation()
    slide = deck.slides.add_slide(deck.slide_layouts[1])
    slide.placeholders[1].text = needles["pptx"]
    deck.save(directory / "statement.pptx")

    (directory / "needles.json").write_text(json.dumps(needles), encoding="utf-8")


if __name__ == "__main__":
    create_documents(Path(sys.argv[1]))
