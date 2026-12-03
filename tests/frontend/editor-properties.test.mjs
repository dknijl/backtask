/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import assert from "node:assert/strict";
import test from "node:test";
import { history, redo, undo } from "@tiptap/pm/history";
import { EditorState, NodeSelection, TextSelection } from "@tiptap/pm/state";
import { parseIssueMarkdown, issueMarkdownSource } from "../../resources/js/issues/issue-markdown.ts";
import { schema as issueSchema } from "../../resources/js/issues/rich-text.ts";
import { bodySchema } from "../../resources/js/pages/schema.ts";
import { insertPageContent } from "../../resources/js/pages/editor.ts";
import { pageMarkdown } from "../../resources/js/pages/markdown.ts";

const seed = Number(process.env.PLANE_PROPERTY_SEED ?? 0x504c414e);
const count = 256;
const first = Number(process.env.PLANE_PROPERTY_CASE ?? 0);
const end = process.env.PLANE_PROPERTY_CASE === undefined ? count : first + 1;
assert.ok(Number.isInteger(seed) && seed >= 0 && seed <= 0xffffffff, "Expected unsigned 32-bit seed");
assert.ok(Number.isInteger(first) && first >= 0 && first < count, "Expected case 0–255");

function generated(name, property) {
  test(name, (t) => {
    for (let i = first; i < end; i++) {
      // Each case has its own stream, so replaying case N never depends on earlier cases.
      let value = (seed + Math.imul(i + 1, 0x9e3779b9)) >>> 0;
      const integer = (limit) => {
        value = (Math.imul(1664525, value) + 1013904223) >>> 0;
        return Math.floor((value * limit) / 0x100000000);
      };
      const pick = (values) => values[integer(values.length)];
      try {
        property(integer, pick);
      } catch (cause) {
        throw new Error("Replay with PLANE_PROPERTY_SEED=" + seed + " PLANE_PROPERTY_CASE=" + i, { cause });
      }
    }
    t.diagnostic(end - first + " generated cases, seed " + seed);
  });
}

const tick = "`";
const pieces = [
  "課題",
  "かな\u3099",
  "🧑‍💻",
  "אב",
  "Ⅳ",
  "[初稿]",
  "**",
  "__",
  "~~",
  "!!",
  "&copy;",
  "&#91;",
  "<https://example.test>",
  tick,
  "\\",
  "'",
  '"',
  "【改】",
];
const text = (integer, pick) => Array.from({ length: 1 + integer(10) }, () => pick(pieces)).join("");
const escapePunctuation = (value) => value.replace(/[\u0021-\u002f\u003a-\u0040\u005b-\u0060\u007b-\u007e]/gu, "\\$&");
const asset =
  "/api/assets/v2/workspaces/team/projects/00000000-0000-4000-8000-000000000001/00000000-0000-4000-8000-000000000002/";

function reopen(doc) {
  const source = issueMarkdownSource(doc);
  assert.equal(typeof source, "string", "Markdown could not be reopened: " + JSON.stringify(doc.toJSON()));
  assert.deepEqual(parseIssueMarkdown(source).toJSON(), doc.toJSON());
}

generated("Markdown reopens literal punctuation in prose and attachment names", (integer, pick) => {
  const original = pick(["", "1. ", "12) ", "---", "> ", "# "]) + text(integer, pick) + ".png";
  const escaped = escapePunctuation(original);
  const doc = parseIssueMarkdown(escaped + "\n\n![" + escaped + "](" + asset + ")");
  assert.equal(doc.firstChild.textContent, original);
  assert.equal(doc.firstChild.childCount, 1);
  assert.deepEqual(doc.firstChild.firstChild.marks, []);
  assert.equal(doc.lastChild.firstChild.type.name, "image");
  assert.equal(doc.lastChild.firstChild.attrs.alt, original);
  assert.equal(doc.lastChild.firstChild.attrs.src, asset);
  reopen(doc);
});

generated("Markdown reopens link titles, destinations and labels with literal delimiters", (integer, pick) => {
  const label = "仕様" + text(integer, pick);
  const title = "版 " + text(integer, pick);
  const href =
    "/notes/" + pick(["x(y)", "issue-1", "v2"]) + "?key=" + pick(["a&amp;b", "v(2)", "&copy;", "north"]) + "#L1";
  const doc = parseIssueMarkdown(
    "[" + escapePunctuation(label) + "](<" + escapePunctuation(href) + '> "' + escapePunctuation(title) + '")'
  );
  assert.equal(doc.firstChild.textContent, label);
  const mark = doc.firstChild.firstChild.marks[0];
  assert.equal(mark.type.name, "link");
  assert.equal(mark.attrs.href, href);
  assert.equal(mark.attrs.title, title);
  reopen(doc);
});

generated("fenced code retains its language, whitespace and internal delimiters on reopen", (integer, pick) => {
  const language = pick(["js", "typescript", "c++", "shell", "diff", "text"]);
  const delimiter = pick([tick, "~"]);
  const lines = Array.from({ length: 1 + integer(12) }, () =>
    pick(["", "  ", "\t", text(integer, pick), tick.repeat(1 + integer(12)), "~".repeat(1 + integer(12))])
  );
  const body = lines.join("\n");
  const fence = delimiter.repeat(14 + integer(3));
  const doc = parseIssueMarkdown(fence + language + "\n" + body + "\n" + fence);
  assert.equal(doc.childCount, 1);
  assert.equal(doc.firstChild.type.name, "codeBlock");
  assert.equal(doc.firstChild.attrs.languageClass, "language-" + language);
  assert.equal(doc.firstChild.textContent, body);
  reopen(doc);
});

generated("unrepresentable formatting keeps imported rich text intact when requesting Markdown", (integer, pick) => {
  const value = text(integer, pick);
  const rich = pick([
    issueSchema.nodes.heading.create({ level: 2, style: "text-align: center" }, issueSchema.text(value)),
    issueSchema.nodes.paragraph.create(null, issueSchema.text(value, [issueSchema.marks.underline.create()])),
    issueSchema.nodes.orderedList.create(
      { type: "I" },
      issueSchema.nodes.listItem.create(null, issueSchema.nodes.paragraph.create(null, issueSchema.text(value)))
    ),
  ]);
  const ordinary = parseIssueMarkdown("手順").firstChild;
  const doc = issueSchema.nodes.doc.create(null, integer(2) ? [ordinary, rich] : [rich, ordinary]);
  const original = JSON.stringify(doc.toJSON());
  assert.equal(issueMarkdownSource(doc), null);
  assert.equal(JSON.stringify(doc.toJSON()), original);
});

const paragraph = (value) => bodySchema.nodes.paragraph.create(null, bodySchema.text(value));
const page = (children) => bodySchema.nodes.doc.create(null, children);
generated("page Markdown exports literal heading, paragraph and image text", (integer, pick) => {
  const title = "版" + text(integer, pick);
  const raw = pick(["1. ", "- ", "---", "> ", "# ", ""]) + text(integer, pick);
  const image = bodySchema.nodes.imageComponent.create({ src: asset, alt: raw });
  const exported = pageMarkdown(title, page([paragraph(raw), image]).toJSON());
  const doc = parseIssueMarkdown(exported);
  assert.equal(doc.childCount, 3);
  assert.equal(doc.child(0).textContent, title);
  assert.equal(doc.child(1).type.name, "paragraph");
  assert.equal(doc.child(1).textContent, raw);
  assert.equal(doc.child(2).firstChild.type.name, "image");
  assert.equal(doc.child(2).firstChild.attrs.alt, raw);
});

function undoRedo(before, after) {
  let undone, redone;
  assert.ok(
    undo(after, (tr) => {
      undone = after.apply(tr);
    })
  );
  assert.ok(undone.doc.eq(before.doc), "undo must restore all original nodes and attributes");
  assert.ok(
    redo(undone, (tr) => {
      redone = undone.apply(tr);
    })
  );
  assert.ok(redone.doc.eq(after.doc), "redo must restore the exact inserted content");
}

generated(
  "inserting blocks beside a selected page object preserves surrounding rich nodes and undo history",
  (integer, pick) => {
    const block = () => {
      const value = text(integer, pick);
      return pick([
        paragraph(value),
        bodySchema.nodes.heading.create({ level: 1 + integer(3) }, bodySchema.text(value)),
        bodySchema.nodes.blockquote.create(null, paragraph(value)),
        bodySchema.nodes.codeBlock.create({ language: "js" }, bodySchema.text(value)),
      ]);
    };
    const prefix = Array.from({ length: integer(4) }, block);
    const suffix = Array.from({ length: integer(4) }, block);
    const inserted = Array.from({ length: 1 + integer(4) }, block);
    const selected = pick([
      bodySchema.nodes.imageComponent.create({ src: asset, alt: text(integer, pick) }),
      bodySchema.nodes.horizontalRule.create(),
    ]);
    const before = page([...prefix, selected, ...suffix]);
    const offset = prefix.reduce((sum, node) => sum + node.nodeSize, 0);
    const state = EditorState.create({
      doc: before,
      selection: NodeSelection.create(before, offset),
      plugins: [history()],
    });
    const after = state.apply(insertPageContent(state, inserted));
    assert.ok(after.doc.eq(page([...prefix, selected, ...inserted, ...suffix])));
    after.doc.check();
    undoRedo(state, after);
  }
);

generated(
  "page text insertion and replacement only modify the chosen range, including reversed selections",
  (integer, pick) => {
    const left = text(integer, pick),
      selected = integer(4) ? text(integer, pick) : "",
      right = text(integer, pick);
    const replacement = text(integer, pick);
    const neighbor = bodySchema.nodes.imageComponent.create({ src: asset, alt: "元の資料" });
    const before = page([neighbor, paragraph(left + selected + right), neighbor]);
    const start = neighbor.nodeSize + 1 + left.length;
    const positions = [start, start + selected.length];
    if (integer(2)) positions.reverse();
    const state = EditorState.create({
      doc: before,
      selection: TextSelection.create(before, ...positions),
      plugins: [history()],
    });
    const after = state.apply(insertPageContent(state, bodySchema.text(replacement)));
    assert.ok(after.doc.eq(page([neighbor, paragraph(left + replacement + right), neighbor])));
    assert.equal(after.selection.head, start + replacement.length);
    assert.equal(after.selection.empty, true);
    undoRedo(state, after);
  }
);
