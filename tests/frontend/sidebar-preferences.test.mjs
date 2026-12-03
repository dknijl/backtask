import test from "node:test";
import assert from "node:assert/strict";
import {
  sidebarWidth,
  resizeKey,
  defaultProjectPath,
  tabKey,
  sortedLinks,
} from "../../resources/js/navigation/preferences.ts";
test("restored sidebar width respects supported desktop limits and keyboard steps", () => {
  assert.equal(sidebarWidth(null), 250);
  assert.equal(sidebarWidth(4000), 350);
  assert.equal(sidebarWidth("corrupt"), 250);
  assert.equal(resizeKey("Home", 270), 236);
  assert.equal(resizeKey("ArrowRight", 345), 350);
  assert.equal(resizeKey("Escape", 245), undefined);
});
test("the chosen project landing page must still be an enabled feature for this user", () => {
  assert.equal(tabKey("issues"), "work_items");
  const project = { member_role: 15, module_view: true };
  assert.equal(defaultProjectPath(project, { default_tab: "modules" }), "modules");
  assert.equal(defaultProjectPath({ ...project, member_role: 5 }, { default_tab: "modules" }), "issues");
  assert.deepEqual(
    sortedLinks([{ pref: "views" }, { pref: "analytics" }], {
      views: { sort_order: 2 },
      analytics: { sort_order: 1 },
    }).map((link) => link.pref),
    ["analytics", "views"]
  );
});
