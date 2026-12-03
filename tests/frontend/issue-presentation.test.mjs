import assert from "node:assert/strict";
import test from "node:test";
import { assigneeNames, issueListQuery, issueListLocation, issueDate } from "../../resources/js/issues/presentation.ts";

test("native and restored issue URLs share search, filters and pagination", () => {
  assert.equal(
    issueListQuery(new URLSearchParams("q=日本語&state=done&priority=high&cursor=50:1:0")).get("issue_search"),
    "日本語"
  );
  assert.equal(issueListQuery(new URLSearchParams("issue_search=original")).get("issue_search"), "original");
  assert.equal(
    issueListLocation("/team/issues/", new URLSearchParams("q=hi&state=s&issue=old"), { cursor: "50:1:0" }),
    "/team/issues/?q=hi&state=s&cursor=50%3A1%3A0"
  );
});

test("calendar-only issue dates stay on the selected day in every timezone", () => {
  assert.equal(issueDate("2026-12-31", "ja"), "2026年12月31日");
  assert.equal(issueDate(null, "ja"), "—");
});

test("removed assignees have a localized fallback without exposing identifiers", () => {
  const names = assigneeNames(["active", "former"], [{ member: { id: "active", display_name: "山下" } }]);
  assert.deepEqual(names, ["山下", null]);
});
