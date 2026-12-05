# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.
"""Check the local converters and their optional dependencies as the indexing user."""
from importlib.metadata import version
import mammoth
import openpyxl
import pandas
import pdfminer.high_level
import pdfplumber
import pptx
from markitdown import StreamInfo
from markitdown.converters import DocxConverter, PdfConverter, PptxConverter, XlsxConverter

if version("markitdown") != "0.1.6":
    raise SystemExit("Expected MarkItDown 0.1.6")
