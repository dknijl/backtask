import assert from "node:assert/strict";
import test from "node:test";
import { projectTabs, projectEmoji, avatarColor } from "../../resources/js/navigation/project.ts";

test("project tabs honor enabled features and effective guest access", () => {
  const project = {id: "p", member_role: 15, cycle_view: true, module_view: false, issue_views_view: true, page_view: true, inbox_view: true};
  const tabs = (row) => projectTabs(row).map((tab) => tab.path);
  assert.deepEqual(tabs(project), ["issues", "cycles", "views", "pages", "intake"]);
  assert.deepEqual(tabs({...project, member_role: 5}), ["issues", "views", "pages", "intake"]);
  assert.deepEqual(tabs({...project, member_role: null}), []);
});
test("persisted project emojis use local Unicode and invalid legacy values fall back", () => {
  assert.equal(projectEmoji({in_use:"emoji", emoji:{value:"128071"}}), "👇");
  assert.equal(projectEmoji({in_use:"emoji", emoji:{value:"90000000"}}), "");
  assert.equal(projectEmoji(null), "");
});

test("account avatar colors follow the original six-color display-name hash", () => {
  assert.equal(avatarColor("A"), "purple");
  assert.equal(avatarColor("B"), "orange");
  assert.equal(avatarColor("Alice"), "pink");
});
