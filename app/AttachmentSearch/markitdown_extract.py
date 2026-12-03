# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.
"""Extract local Office/PDF text with MarkItDown in the indexing worker's subprocess."""

import os
import re
import resource
import sys
import zipfile
from pathlib import Path


def extract(path: Path, extension: str, limit: int) -> bytes:
    from markitdown import StreamInfo
    from markitdown.converters import DocxConverter, PdfConverter, PptxConverter, XlsxConverter

    converters = {"pdf": PdfConverter, "docx": DocxConverter, "pptx": PptxConverter, "xlsx": XlsxConverter}
    with path.open("rb") as source:
        if extension == "pdf":
            if source.read(5) != b"%PDF-":
                raise ValueError("Invalid PDF")
        else:
            with zipfile.ZipFile(source) as archive:
                entries = archive.infolist()
                if len(entries) > 2048 or sum(entry.file_size for entry in entries) > 24 * 1024 * 1024:
                    raise ValueError("Office package exceeds expansion limits")
        source.seek(0)
        document = converters[extension]().convert(source, StreamInfo(extension="." + extension))
    text = re.sub(r"\s+", " ", document.markdown).strip()
    return text.encode("utf-8")[:limit].decode("utf-8", errors="ignore").encode("utf-8")


if __name__ == "__main__":
    # The worker invokes one explicit local converter. No plug-ins, remote URLs or account credentials.
    source_path, extension, byte_limit = sys.argv[1:]
    os.environ.clear()
    os.environ.update(OPENBLAS_NUM_THREADS="1", OMP_NUM_THREADS="1", TOKENIZERS_PARALLELISM="false")
    resource.setrlimit(resource.RLIMIT_CPU, (20, 20))
    if sys.platform.startswith("linux"):
        resource.setrlimit(resource.RLIMIT_AS, (1536 * 1024**2, 1536 * 1024**2))

    def offline(event, args):
        if event in {"socket.connect", "socket.getaddrinfo", "socket.sendto", "os.system", "subprocess.Popen"}:
            raise PermissionError("Local document conversion only")

    sys.addaudithook(offline)
    sys.stdout.buffer.write(extract(Path(source_path), extension, int(byte_limit)))
