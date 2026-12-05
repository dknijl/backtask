# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.
"""Prepare only the converter's private spool, preserving existing jobs."""
import os
import re
import stat
from pathlib import Path

spool = Path(os.environ["ONLYOFFICE_PREVIEW_SPOOL"])
uid = int(os.environ["PLANE_PREVIEW_UID"])
gid = int(os.environ["PLANE_PREVIEW_GID"])
if not spool.is_absolute() or spool == Path("/") or ".." in spool.parts or uid <= 0 or gid < 0:
    raise SystemExit("Expected an absolute path to a dedicated preview spool and valid IDs.")
os.umask(0o077)
spool.mkdir(mode=0o700, exist_ok=True, parents=True)
fd = os.open(spool, os.O_DIRECTORY | os.O_NOFOLLOW)
try:
    for name in os.listdir(fd):
        if name != ".heartbeat" and not re.fullmatch("[0-9a-f]{32}", name):
            raise SystemExit(f"Refusing to change a directory containing unrelated files: {spool}")
    current = os.fstat(fd)
    if current.st_uid != uid or current.st_gid != gid:
        os.fchown(fd, uid, gid)
    if stat.S_IMODE(current.st_mode) != 0o700:
        os.fchmod(fd, 0o700)
    try:
        heartbeat = os.stat(".heartbeat", dir_fd=fd, follow_symlinks=False)
    except FileNotFoundError:
        pass
    else:
        if not stat.S_ISREG(heartbeat.st_mode) or heartbeat.st_uid != uid:
            os.unlink(".heartbeat", dir_fd=fd)
finally:
    os.close(fd)
