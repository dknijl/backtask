import assert from "node:assert/strict";
import test from "node:test";
import { groupStatus, canArchiveGroup } from "../../resources/js/planning/presentation.ts";
import { globalViews, builtinTitle, builtinFilter } from "../../resources/js/views/globalViews.ts";
test("cycle and module labels and archive eligibility mirror the domain", () => {
  assert.equal(groupStatus("cycles", "CURRENT"), "project_cycles.status.in_progress");
  assert.equal(groupStatus("modules", "in-progress"), "project_modules.status.in_progress");
  assert.equal(canArchiveGroup("cycles", { end_date: null }), false);
  assert.equal(canArchiveGroup("cycles", { end_date: "2001-01-01T00:00:00Z" }), true);
  assert.equal(canArchiveGroup("modules", { status: "in-progress" }), false);
  assert.equal(canArchiveGroup("modules", { status: "cancelled" }), true);
});
test("each built-in workspace view requests the logged-in actor's precise relationship", () => {
  assert.deepEqual(
    globalViews.map((key) => builtinFilter(key, "person").toString()),
    ["", "assignees=person", "created_by=person", "subscriber=person"]
  );
  assert.equal(builtinTitle("all-issues"), "default_global_view.all_issues");
});
