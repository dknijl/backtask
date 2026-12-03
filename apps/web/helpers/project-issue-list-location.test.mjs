/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import assert from "node:assert/strict";
import { test } from "node:test";
import { projectIssueListFilters, projectIssueListLocation } from "./project-issue-list-location.ts";

test("詳細を開いて閉じると検索条件とページが元に戻る", () => {
  const list = new URLSearchParams({ q: "議事録", state: "進行中", assignee: "山田", cursor: "50:1:0" });
  const detail = projectIssueListLocation(list, "issue", "123");
  assert.equal(detail.get("issue"), "123");
  assert.equal(list.has("issue"), false);
  assert.deepEqual(projectIssueListLocation(detail, "issue", ""), list);
});

test("条件を変えたときは他の条件を保ち、先頭ページから検索する", () => {
  const list = new URLSearchParams({ q: "WEB-5", assignee: "山田", cursor: "50:1:0", issue: "123" });
  const form = new FormData();
  form.set("q", "");
  form.set("state", "完了");
  form.set("assignee", "山田");
  assert.deepEqual(projectIssueListFilters(list, form), new URLSearchParams({ assignee: "山田", state: "完了" }));
});

test("ページ送りでは課題を閉じ、条件に対応する新しいカーソルを使う", () => {
  const list = new URLSearchParams({ state: "完了", cursor: "50:1:0", issue: "123" });
  assert.deepEqual(
    projectIssueListLocation(list, "cursor", "50:2:0"),
    new URLSearchParams({
      state: "完了",
      cursor: "50:2:0",
    })
  );
});

test("検索直後に絞り込んでもフォームの最新の条件をまとめて適用する", () => {
  const oldLocation = new URLSearchParams({ state: "完了", cursor: "50:2:0", issue: "123", view: "list" });
  const form = new FormData();
  form.set("q", " 議事録 ");
  form.set("state", "未着手");
  form.set("assignee", "山田");
  assert.deepEqual(
    projectIssueListFilters(oldLocation, form),
    new URLSearchParams({
      view: "list",
      q: "議事録",
      state: "未着手",
      assignee: "山田",
    })
  );
});
