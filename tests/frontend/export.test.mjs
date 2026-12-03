import assert from "node:assert/strict";
import test from "node:test";
import { exportDate, exportProjects, exportRequest } from "../../resources/js/workspace/exports.ts";

test("an export offers only active project memberships including project guests", () => {
  const projects = [
    { id: "guest", member_role: 5 },
    { id: "member", member_role: 15 },
    { id: "admin", member_role: 20 },
    { id: "public-unjoined", member_role: null },
    { id: "archived", member_role: 20, archived_at: "2020-01-01" },
  ];
  assert.deepEqual(
    exportProjects(projects).map((project) => project.id),
    ["guest", "member", "admin"]
  );
});
test("empty specific selection never becomes an all-project export", () => {
  assert.equal(exportRequest("csv", false, [], false), null);
  assert.deepEqual(exportRequest("json", false, ["id"], true), { provider: "json", project: ["id"], multiple: true });
  assert.deepEqual(exportRequest("xlsx", true, ["stale"], false), { provider: "xlsx", project: [], multiple: false });
});

test("SQLite UTC timestamps and timezone-aware project exports identify the same instant", () => {
  assert.equal(exportDate("2026-12-03 02:00:00.123456").toISOString(), "2026-12-03T02:00:00.123Z");
  assert.equal(exportDate("2026-12-03T11:00:00+09:00").toISOString(), "2026-12-03T02:00:00.000Z");
  assert.equal(exportDate("invalid"), undefined);
});
