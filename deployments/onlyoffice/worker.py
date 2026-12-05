# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.
"""Convert private Laravel preview jobs with the ONLYOFFICE Docs x2t engine."""
import os
from pathlib import Path
import re
import resource
import shutil
import subprocess
import tempfile
import time

SPOOL = Path("/spool")
X2T = Path("/var/www/onlyoffice/documentserver/server/FileConverter/bin/x2t")
FORMATS = {".docx", ".xlsx", ".pptx", ".doc", ".xls", ".ppt"}
MAX_RESULT = 64 * 1024 * 1024


def limit_converter():
    resource.setrlimit(resource.RLIMIT_FSIZE, (MAX_RESULT, MAX_RESULT))
    resource.setrlimit(resource.RLIMIT_CPU, (30, 31))


def convert(job):
    inputs = list(job.glob("source.*"))
    if len(inputs) != 1 or inputs[0].suffix not in FORMATS:
        raise ValueError("Unsupported Office format")
    with tempfile.TemporaryDirectory() as temporary:
        output = Path(temporary, "result.pdf")
        command = [str(X2T), str(inputs[0]), str(output)]
        if inputs[0].suffix == ".docx":
            command = ["python3", "-IB", "/docx_fonts.py", *command]
        with subprocess.Popen(
            command,
            cwd=temporary, stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL, preexec_fn=limit_converter,
        ) as process:
            deadline = time.monotonic() + 35
            while process.poll() is None:
                if time.monotonic() >= deadline or not job.is_dir():
                    process.kill()
                    raise ValueError("Preview expired")
                (SPOOL / ".heartbeat").touch()
                try:
                    process.wait(timeout=2)
                except subprocess.TimeoutExpired:
                    continue
            if process.returncode != 0:
                raise ValueError("Conversion failed")
        with output.open("rb") as pdf:
            if pdf.read(5) != b"%PDF-" or output.stat().st_size > MAX_RESULT:
                raise ValueError("Invalid conversion output")
        shutil.copyfile(output, job / "writing")
        (job / "writing").replace(job / "result.pdf")


def process(job):
    if not re.fullmatch("[0-9a-f]{32}", job.name) or job.is_symlink() or not job.is_dir():
        return
    if time.time() - job.stat().st_mtime > 300:
        shutil.rmtree(job)
        return
    try:
        (job / "ready").rename(job / "processing")
    except FileNotFoundError:
        return
    try:
        convert(job)
    except (OSError, ValueError, subprocess.SubprocessError):
        # An aborted web request may already have removed the job.
        if job.is_dir():
            (job / "failed").touch()


if __name__ == "__main__":
    os.umask(0o077)
    if not os.access(X2T, os.X_OK):
        raise SystemExit("ONLYOFFICE x2t is unavailable")
    next_heartbeat = 0
    try:
        while True:
            if time.monotonic() >= next_heartbeat:
                (SPOOL / ".heartbeat").touch()
                next_heartbeat = time.monotonic() + 2
            for folder in SPOOL.iterdir():
                try:
                    process(folder)
                except FileNotFoundError:
                    pass
            time.sleep(0.15)
    finally:
        (SPOOL / ".heartbeat").unlink(missing_ok=True)
