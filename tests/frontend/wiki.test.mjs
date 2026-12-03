import assert from "node:assert/strict";
import test from "node:test";
import { markdownLink, wikiDiff, wikiTree } from "../../resources/js/backtask/wiki.ts";

test("Wiki tree retains sibling order, projects filtered parents to the root and ignores cycles", () => {
  const pages = [
    ["a", null, 2],
    ["b", null, 1],
    ["c", "a", 0],
    ["d", "unknown", 3],
    ["e", "e", 4],
  ].map(([id, parent_id, position]) => ({ id, title: id, parent_id, position }));
  assert.deepEqual(
    wikiTree(pages).map(({ page, depth }) => [page.id, depth]),
    [
      ["b", 0],
      ["a", 0],
      ["c", 1],
      ["d", 0],
    ]
  );
});
test("Wiki version comparison preserves Japanese and unchanged lines between distinct edits", () => {
  assert.deepEqual(
    wikiDiff("議事録\n旧\n\n項目A", "議事録\n新\n\n項目A\n追記").map((row) => [row.kind, row.text]),
    [
      ["same", "議事録"],
      ["remove", "旧"],
      ["add", "新"],
      ["same", ""],
      ["same", "項目A"],
      ["add", "追記"],
    ]
  );
  assert.equal(markdownLink("原稿[1]", "/file/a(2)", true), "![原稿\\[1\\]](/file/a%282%29)");
});
