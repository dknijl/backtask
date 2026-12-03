/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import assert from "node:assert/strict";
import test from "node:test";
import { parseIssueMarkdown, issueMarkdownSource } from "../../resources/js/issues/issue-markdown.ts";
import { schema } from "../../resources/js/issues/rich-text.ts";

const prose = [
  "## 日本語見出し",
  "",
  "1. **太字**と[仕様](/docs/)",
  "2. ~~削除~~",
  "",
  "> 引用",
  "",
  "```typescript",
  'const key = "`";',
  "```",
].join("\n");
test("Markdown for work items preserves supported text, links, nested lists and fenced languages when reopened", () => {
  const doc = parseIssueMarkdown(prose);
  assert.equal(doc.firstChild.type.name, "heading");
  assert.equal(doc.lastChild.attrs.languageClass, "language-typescript");
  const source = issueMarkdownSource(doc);
  assert.ok(source.includes("```typescript"));
  assert.equal(parseIssueMarkdown(source).eq(doc), true);
});
test("legacy alignment and underlining keep their original document when Markdown would discard formatting", () => {
  const para = schema.nodes.paragraph.create(
    { style: "text-align: center" },
    schema.text("中央のまま", [schema.marks.underline.create()])
  );
  const original = schema.nodes.doc.create(null, para);
  assert.equal(issueMarkdownSource(original), null);
  assert.equal(original.firstChild.attrs.style, "text-align: center");
  assert.equal(original.firstChild.firstChild.marks[0].type.name, "underline");
});
test("Markdown treats HTML and unsupported links literally and keeps existing private attachment URLs", () => {
  const id = "62f0405e-b1ca-458d-ab1a-64a122c1ca3d",
    url = "/api/assets/v2/workspaces/team/projects/" + id + "/" + id + "/";
  const doc = parseIssueMarkdown(
    "<img src=x onerror=alert(1)>\n\n[no](javascript:alert(1))\n\n![remote](https://example.invalid/image.png)\n\n![図](" +
      url +
      ")"
  );
  const images = [],
    links = [];
  doc.descendants((n) => {
    if (n.type.name === "image") images.push(n.attrs.src);
    for (const m of n.marks) if (m.type.name === "link") links.push(m.attrs.href);
  });
  assert.deepEqual(images, [url]);
  assert.deepEqual(links, []);
  assert.ok(doc.textContent.includes("onerror="));
});

test("Markdown image alt text preserves brackets and formatting punctuation in filenames", () => {
  const id = "62f0405e-b1ca-458d-ab1a-64a122c1ca3d";
  const url = "/api/assets/v2/workspaces/team/projects/" + id + "/" + id + "/";
  const doc = parseIssueMarkdown(String.raw`![確認\[画面\] \*初稿\*.png](` + url + ")");
  assert.equal(doc.firstChild.firstChild.attrs.alt, "確認[画面] *初稿*.png");
  assert.ok(parseIssueMarkdown(issueMarkdownSource(doc)).eq(doc));
});
