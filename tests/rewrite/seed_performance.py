# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.
"""Expand two API-created fixtures in the disposable SQLite benchmark database."""
import json
import sqlite3
import sys
import uuid
from pathlib import Path

db = Path(sys.argv[1]).resolve()
if not any(part.startswith("plane-browser-sqlite-") for part in db.parts):
    raise ValueError("Requires the isolated SQLite browser fixture")

def insert(conn, table, sample, records):
    columns = list(sample)
    sql = f'INSERT INTO "{table}" ({",".join(columns)}) VALUES ({",".join("?" for _ in columns)})'
    conn.executemany(sql, ([{**sample, **record}[key] for key in columns] for record in records))

with sqlite3.connect(db) as conn:
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA foreign_keys=ON")
    for project in sys.argv[2:]:
        item = dict(conn.execute("SELECT * FROM issues WHERE project_id=?", (project,)).fetchone())
        wiki = dict(conn.execute("SELECT * FROM backtask_wiki_pages WHERE project_id=?", (project,)).fetchone())
        version = dict(conn.execute("SELECT * FROM backtask_wiki_versions WHERE page_id=?", (wiki["id"],)).fetchone())
        states = [r[0] for r in conn.execute("SELECT id FROM states WHERE project_id=? AND [group]!='triage'  ORDER BY sequence", (project,))]
        insert(conn, "issues", item, (dict(id=str(uuid.uuid5(uuid.NAMESPACE_URL,project+str(n))),sequence_id=n,
            name=("翻訳レビュー" if n%5==0 else "品質確認")+f" Task {n}", state_id=states[n%len(states)],
            priority=["none","low","medium","high"][n%4],target_date=f"2026-12-{n%28+1:02}") for n in range(2,10001)))
        for n in range(2,301):
            ident=str(uuid.uuid5(uuid.NAMESPACE_URL,project+"wiki"+str(n)))
            page=dict(id=ident,title=f"仕様書 {n}",body=f"## API仕様 {n}\nチームのレビュー内容",position=n)
            insert(conn,"backtask_wiki_pages",wiki,[page])
            snapshot={**json.loads(version["snapshot"]),**{k:page[k] for k in ("title","body","position")}}
            insert(conn,"backtask_wiki_versions",version,[dict(page_id=ident,snapshot=json.dumps(snapshot,ensure_ascii=False))])
        assert conn.execute("SELECT count(*) FROM issues WHERE project_id=?", (project,)).fetchone()[0]==10000
        assert conn.execute("SELECT count(*) FROM backtask_wiki_pages WHERE project_id=?", (project,)).fetchone()[0]==300
    conn.execute("ANALYZE")
