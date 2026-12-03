# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.
"""Record SQLite schema changes made by each Laravel migration on a new, isolated installation."""
import base64
import hashlib
import json
import os
from pathlib import Path
import sqlite3
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory(prefix="plane-checkpoint-") as scratch:
    storage = Path(scratch)
    database = storage / "database.sqlite"
    database.touch()
    for directory in ("framework/cache/data", "framework/views", "framework/sessions", "logs"):
        (storage / directory).mkdir(parents=True)
    env = dict(os.environ, APP_ENV="testing", DB_CONNECTION="sqlite", DB_URL="",
               DB_DATABASE=str(database), LARAVEL_STORAGE_PATH=scratch, APP_CONFIG_CACHE=str(storage / "config.php"),
               APP_KEY="base64:" + base64.b64encode(os.urandom(32)).decode())
    paths = sorted((*ROOT.glob("database/migrations/*.php"), *ROOT.glob("database/native-migrations/*.php")), key=lambda p:p.name)
    changes = {}
    before = {}
    for index, migration in enumerate(paths):
        subprocess.run(["php", "artisan", "migrate", "--force", "--path=" + str(migration.relative_to(ROOT))],
                       cwd=ROOT, check=True, env=env, stdout=subprocess.DEVNULL)
        with sqlite3.connect(database) as connection:
            after = {name:hashlib.sha256(sql.encode()).hexdigest() for name, sql in connection.execute(
                "SELECT name, sql FROM sqlite_schema WHERE substr(name, 1, 7) != 'sqlite_' AND sql IS NOT NULL ORDER BY name")}
        if index:
            changes[migration.stem] = {name:after[name] for name in after if before.get(name) != after[name]}
        before = after
    print(json.dumps(changes, indent=2))
