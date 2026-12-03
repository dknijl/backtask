/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import assert from "node:assert/strict";
import test from "node:test";
import { isPreviewDocument, previewUrl } from "../../resources/js/assets/document-preview.ts";

test("the preview control recognizes the supported Office generations and PDF", () => {
  for (const ext of ["doc", "docx", "xls", "xlsx", "ppt", "pptx", "pdf"]) {
    assert.ok(isPreviewDocument("チームの文書." + ext.toUpperCase()));
  }
  assert.ok(isPreviewDocument("report", "application/pdf"));
  assert.ok(isPreviewDocument("team-notes", "application/vnd.openxmlformats-officedocument.wordprocessingml.document"));
  for (const name of ["document.docx.zip", "pages.pdf.html", "report", "notes.txt"]) {
    assert.equal(isPreviewDocument(name), false);
  }
});

test("preview requests keep their authorized local path and omit original-download mode", () => {
  const origin = "https://plane.example";
  assert.equal(previewUrl("/files/abc/?folder=1&download=1", origin), origin + "/files/abc/?folder=1&preview=1");
  assert.equal(previewUrl(origin + "/assets/a/?preview=1", origin), origin + "/assets/a/?preview=1");
  for (const url of ["https://elsewhere.example/file", "//elsewhere.example/file", "javascript:alert(1)"]) {
    assert.throws(() => previewUrl(url, origin));
  }
});
