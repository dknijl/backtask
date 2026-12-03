// Copyright (c) 2023-present Plane Software, Inc. and contributors
// SPDX-License-Identifier: AGPL-3.0-only
import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { join } from "node:path";
import { setTimeout as delay } from "node:timers/promises";

const mimes = {
  pdf: "application/pdf",
  docx: "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
  xlsx: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
  pptx: "application/vnd.openxmlformats-officedocument.presentationml.presentation",
};

export async function checkDocumentSearch(directory, admin, reader, origin, base, project, issue, headers) {
  const needles = JSON.parse(await readFile(join(directory, "needles.json"), "utf8"));
  const files = [];
  for (const [extension, mimeType] of Object.entries(mimes)) {
    const needle = needles[extension];
    assert.match(needle, /^Receipt[0-9a-f]{32}$/);
    const name = "statement." + extension;
    const bytes = await readFile(join(directory, name));
    const collection = origin + base + "projects/" + project + "/issues/" + issue + "/issue-attachments/";
    const sent = await admin.request.post(collection, { headers, multipart: { asset: { name, mimeType, buffer: bytes } } });
    assert.equal(sent.status(), 201, name + ": " + sent.status());
    const { id } = await sent.json();
    const query = origin + base + "search/?search=" + needle;
    const url = origin + base.replace("/api/workspaces/", "/api/assets/v2/workspaces/") + "projects/" + project + "/" + id + "/";
    let matches = [];
    for (let attempt = 0; attempt < 80; attempt++) {
      const response = await reader.request.get(query);
      assert.equal(response.status(), 200);
      matches = (await response.json()).results.file;
      if (matches.length) break;
      await delay(250);
    }
    assert.equal(matches.length, 1, name + " must match exactly one file by body");
    assert.equal(matches[0].name, name);
    assert.equal(matches[0].id, id);
    assert.equal(matches[0].project_id, project);
    assert.equal(matches[0].source, "issue");
    assert.ok(matches[0].snippet.includes(needle), name + " must include the matching extracted text");
    const download = await reader.request.get(url);
    assert.equal(download.status(), 200);
    assert.deepEqual(await download.body(), bytes);
    files.push({ query, url });
  }
  return files;
}

export async function checkRevokedDocuments(reader, files) {
  for (const { query, url } of files) {
    const search = await reader.request.get(query);
    assert.equal(search.status(), 200);
    assert.deepEqual((await search.json()).results.file, []);
    assert.equal((await reader.request.get(url)).status(), 403);
  }
}
