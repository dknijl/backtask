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
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.pdfgen.canvas import Canvas


def create_documents(directory: Path) -> None:
    directory.mkdir(mode=0o700)
    needles = {ext: "Receipt" + uuid4().hex for ext in ("pdf", "docx", "xlsx", "pptx")}

    heading = "納品確認書"
    font = Path(__file__).resolve().parents[3] / "resources/fonts/pdf/BIZUDPGothic-Regular.ttf"
    pdfmetrics.registerFont(TTFont("Japanese", str(font)))
    pdf = Canvas(str(directory / "statement.pdf"))
    pdf.setFont("Japanese", 24)
    pdf.drawString(50, 750, heading)
    pdf.setFont("Japanese", 12)
    pdf.drawString(50, 710, "検収番号")
    pdf.drawString(50, 685, needles["pdf"])
    pdf.showPage()
    pdf.drawString(50, 750, "Page two of the preview receipt")
    pdf.save()

    document = Document()
    document.add_heading(heading, level=1)
    document.add_paragraph("検収番号")
    document.add_paragraph(needles["docx"])
    document.add_paragraph("年間サブスクリプションの更新")
    document.save(directory / "statement.docx")

    workbook = Workbook()
    workbook.active.column_dimensions["B"].width = 55
    workbook.active["B1"] = heading
    workbook.active["A3"] = "検収番号"
    workbook.active.cell(3, 2).value = needles["xlsx"]
    workbook.save(directory / "statement.xlsx")

    deck = Presentation()
    slide = deck.slides.add_slide(deck.slide_layouts[1])
    slide.shapes.title.text = heading
    slide.placeholders[1].text = needles["pptx"]
    deck.save(directory / "statement.pptx")

    (directory / "needles.json").write_text(json.dumps(needles), encoding="utf-8")


if __name__ == "__main__":
    create_documents(Path(sys.argv[1]))
