import assert from "node:assert/strict";
import test from "node:test";
import * as Y from "yjs";
import { newPageSnapshot } from "../../resources/js/pages/document.ts";

test("a new native page is readable by an independent Yjs client", () => {
  const doc = new Y.Doc();
  Y.applyUpdate(doc, Buffer.from(newPageSnapshot("共有ノート 🚀"), "base64"));
  assert.equal(doc.getXmlFragment("default").get(0).nodeName, "paragraph");
  const title = doc.getXmlFragment("title").get(0);
  assert.equal(title.nodeName, "heading");
  assert.equal(title.getAttribute("level"), 1);
  assert.equal(title.get(0).toString(), "共有ノート 🚀");
  doc.destroy();
});

import { readFileSync } from "node:fs";
import { bodySchema, safeUrl } from "../../resources/js/pages/schema.ts";
import { EditorState, NodeSelection, TextSelection } from "@tiptap/pm/state";
import { insertPageContent, versionContent } from "../../resources/js/pages/editor.ts";
import { pageMarkdown } from "../../resources/js/pages/markdown.ts";

test("inserting Markdown after an uploaded image preserves the image and places the caret in the new text", () => {
  const image = bodySchema.nodes.imageComponent.create({ src: "/image.png" });
  const doc = bodySchema.nodes.doc.create(null, image);
  const state = EditorState.create({ doc, selection: NodeSelection.create(doc, 0) });
  const paragraph = bodySchema.nodes.paragraph.create(null, bodySchema.text("追記"));
  const content = bodySchema.nodes.doc.create(null, paragraph).content;
  const next = state.apply(insertPageContent(state, content));
  assert.equal(next.doc.firstChild, image);
  assert.equal(next.doc.lastChild, paragraph);
  assert.equal(next.selection.$head.parent, paragraph);
  assert.equal(next.selection.$head.parentOffset, 2);

  const range = TextSelection.create(next.doc, image.nodeSize + 1, image.nodeSize + 3);
  const selected = next.apply(next.tr.setSelection(range));
  const updated = bodySchema.nodes.paragraph.create(null, bodySchema.text("修正"));
  const replaced = selected.apply(insertPageContent(selected, updated));
  assert.equal(replaced.doc.textContent, "修正");
  assert.equal(replaced.doc.firstChild, image);

  const anotherImage = bodySchema.nodes.imageComponent.create({ src: "/next.png" });
  const withImage = state.apply(insertPageContent(state, anotherImage));
  assert.deepEqual(withImage.doc.content.content, [image, anotherImage]);
  const linked = bodySchema.text("資料.txt", [bodySchema.marks.link.create({ href: "/files/download/1/" })]);
  const withLink = state.apply(insertPageContent(state, linked));
  assert.equal(withLink.doc.firstChild, image);
  assert.equal(withLink.doc.lastChild.firstChild, linked);
});

for (const name of ["rich-page", "page-extensions"]) {
  test("browser schema round-trips the retained " + name + " with all marks and node attributes", () => {
    const fixture = JSON.parse(readFileSync(new URL("../Runtime/fixtures/" + name + ".json", import.meta.url)));
    const doc = bodySchema.nodeFromJSON(fixture.json);
    doc.check();
    const restored = versionContent(fixture.snapshot);
    assert.deepEqual(JSON.parse(JSON.stringify(restored.body.toJSON())), fixture.json);
    assert.equal(restored.title.textContent, fixture.title);
    const md = pageMarkdown(fixture.title, fixture.json);
    assert.match(md, /^# /u);
    if (name === "rich-page") {
      assert.ok(md.includes("### 議事録"));
      assert.ok(md.includes("1.") || md.includes("3. "));
      assert.ok(md.includes("https://example.test"));
    } else {
      assert.ok(md.includes("😄"));
      assert.ok(md.includes("共有メモ"));
    }
  });
}
test("unsafe document URL schemes and external protocol-relative links stay inactive", () => {
  for (const value of ["javascript:alert(1)", "//evil.test", "data:image/svg+xml,test", "/path\\escape"])
    assert.equal(safeUrl(value), undefined);
  assert.equal(safeUrl("https://example.test/p"), "https://example.test/p");
});
