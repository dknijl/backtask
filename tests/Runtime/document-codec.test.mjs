import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { test } from "node:test";
import * as Y from "yjs";

const script =
  process.env.PLANE_TEST_DOCUMENT_CODEC ?? fileURLToPath(new URL("../../scripts/document-codec.mjs", import.meta.url));
const fixture = JSON.parse(readFileSync(new URL("fixtures/v2-page.json", import.meta.url)));
const run = (request) => spawnSync(script, [], { input: JSON.stringify(request), encoding: "utf8" });

test("configured Yjs codec reads the canonical retained rich page in both directions", () => {
  const response = run({ snapshot: fixture.snapshot });
  assert.equal(response.status, 0);
  const state = JSON.parse(response.stdout);
  assert.deepEqual(state.projection, { title: fixture.title, html: fixture.html, json: fixture.json });
  const client = new Y.Doc();
  Y.applyUpdate(client, Buffer.from(state.snapshot, "base64"));
  const text = client.getXmlFragment("title").get(0).get(0);
  const previous = Y.encodeStateVector(client);
  text.insert(text.length, " 日本語");
  const edit = run({
    snapshot: fixture.snapshot,
    update: Buffer.from(Y.encodeStateAsUpdate(client, previous)).toString("base64"),
  });
  assert.equal(edit.status, 0);
  assert.equal(JSON.parse(edit.stdout).projection.title, fixture.title + " 日本語");
});

test("HTML paragraph initialization preserves Unicode and marks and fails closed on unknown markup", () => {
  const response = run({
    initialize_title: "新着",
    paragraphs: [[{ text: "🚀 & " }, { text: "保管", mark: "italic" }]],
  });
  assert.equal(response.status, 0);
  const state = JSON.parse(response.stdout);
  assert.equal(state.projection.html, '<p class="editor-paragraph-block">🚀 &amp; <em>保管</em></p>');
  assert.equal(state.projection.title, "新着");
  assert.equal(JSON.parse(run({ snapshot: state.snapshot, vector: state.vector }).stdout).diff, "AAA=");
  const unsupported = run({ initialize_title: "x", paragraphs: [[{ text: "hidden", mark: "unknown" }]] });
  assert.equal(unsupported.status, 1);
  assert.equal(unsupported.stdout, "");
  assert.equal(run({ snapshot: "invalid" }).status, 1);
});

test("extends a pre-title snapshot without changing the body history of an offline client", () => {
  const old = new Y.Doc();
  const p = new Y.XmlElement("paragraph");
  old.getXmlFragment("default").push([p]);
  const text = new Y.XmlText("前の本文");
  p.push([text]);
  const saved = Y.encodeStateAsUpdate(old);
  const vector = Y.encodeStateVector(old);
  text.insert(text.length, " + offline");
  const restored = JSON.parse(
    run({ snapshot: Buffer.from(saved).toString("base64"), restore_title: "既存の表題" }).stdout
  );
  const merged = JSON.parse(
    run({ snapshot: restored.snapshot, update: Buffer.from(Y.encodeStateAsUpdate(old, vector)).toString("base64") })
      .stdout
  );
  assert.equal(merged.projection.title, "既存の表題");
  assert.equal(merged.projection.html, '<p class="editor-paragraph-block">前の本文 + offline</p>');
  assert.equal(run({ snapshot: merged.snapshot, restore_title: "replacement" }).status, 1);
});

test("ordinary document blocks, nested marks, links and images retain the original Plane HTML and JSON", () => {
  const original = JSON.parse(readFileSync(new URL("fixtures/rich-page.json", import.meta.url)));
  const result = run({ snapshot: original.snapshot });
  assert.equal(result.status, 0);
  assert.deepEqual(JSON.parse(result.stdout).projection, {
    title: original.title,
    html: original.html,
    json: original.json,
  });
});

test("a duplicate has fresh Yjs history and remaps only the copied image, preserving formatting", () => {
  const source = JSON.parse(readFileSync(new URL("fixtures/rich-page.json", import.meta.url)));
  const original = "00000000-0000-0000-0000-000000000001",
    id = "00000000-0000-0000-0000-000000000002",
    url = "/api/assets/v2/workspaces/test/projects/test/" + id + "/";
  const res = run({ snapshot: source.snapshot, duplicate_title: "複製", asset_map: { [original]: { id, url } } });
  assert.equal(res.status, 0);
  const copy = JSON.parse(res.stdout);
  assert.equal(copy.projection.title, "複製");
  assert.ok(copy.projection.html.includes(url));
  assert.ok(!copy.projection.html.includes(original));
  const before = new Y.Doc(),
    after = new Y.Doc();
  Y.applyUpdate(before, Buffer.from(source.snapshot, "base64"));
  Y.applyUpdate(after, Buffer.from(copy.snapshot, "base64"));
  for (const client of Y.decodeStateVector(Y.encodeStateVector(before)).keys())
    assert.ok(!Y.decodeStateVector(Y.encodeStateVector(after)).has(client));
  assert.deepEqual(copy.projection.json.content[0], source.json.content[0]);
});

test("Plane extension nodes, emoji aliases, colors, callouts and table styling retain original JSON and HTML", () => {
  const original = JSON.parse(readFileSync(new URL("fixtures/page-extensions.json", import.meta.url)));
  const result = run({ snapshot: original.snapshot });
  assert.equal(result.status, 0);
  assert.deepEqual(JSON.parse(result.stdout).projection, {
    title: original.title,
    html: original.html,
    json: original.json,
  });
});

test("an imported document body is encoded for independent rich editing", () => {
  const content = {
    type: "doc",
    content: [
      { type: "heading", attrs: { level: 2 }, content: [{ type: "text", text: "資料" }] },
      { type: "paragraph", content: [{ type: "text", text: "内容", marks: [{ type: "bold" }] }] },
    ],
  };
  const created = run({ initialize_title: "案内", initialize_body: content });
  assert.equal(created.status, 0, created.stderr);
  const result = JSON.parse(created.stdout);
  assert.match(result.projection.html, /<h2[^>]*>資料<\/h2>/u);
  assert.match(result.projection.html, /<strong>内容<\/strong>/u);
  assert.equal(result.projection.title, "案内");
  const reloaded = run({ snapshot: result.snapshot });
  assert.equal(reloaded.status, 0, reloaded.stderr);
  assert.deepEqual(JSON.parse(reloaded.stdout).projection, result.projection);
});
