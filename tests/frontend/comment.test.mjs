import assert from "node:assert/strict";
import test from "node:test";
import { commentHtml } from "../../resources/js/issues/comment.ts";

import { linkUrl } from "../../resources/js/issues/rich-text.ts";
test("rich links accept web and workspace paths and reject active content or a cross-host path", () => {
  assert.equal(linkUrl("/design-team/projects/"), "/design-team/projects/");
  assert.equal(linkUrl("mailto:design@example.test"), "mailto:design@example.test");
  for (const unsupported of ["//other.test/path", "javascript:alert(1)", "data:text/html,hi", "java\nscript:run", "/\\host"]) {
    assert.equal(linkUrl(unsupported), null);
  }
});

test("plain comment text preserves paragraphs and escaped markup in the API representation", () => {
  assert.equal(commentHtml("A & B\r\n<x>日本語</x>\n"), "<p>A &amp; B</p><p>&lt;x&gt;日本語&lt;/x&gt;</p><p></p>");
});
