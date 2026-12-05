// Copyright (c) 2023-present Plane Software, Inc. and contributors
// SPDX-License-Identifier: AGPL-3.0-only
import assert from "node:assert/strict";
import { mkdir, readFile } from "node:fs/promises";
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
    const name = extension === "docx" ? "会議の記録（最終版）.docx" : "statement." + extension;
    const bytes = await readFile(join(directory, "statement." + extension));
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
    files.push({ name, query, url, needle });
  }
  return files;
}

export async function checkDocumentPreviews(page, origin, slug, files) {
  assert.equal(files.length, 4, "Real Office and PDF fixtures are required for preview verification");
  for (const { name, url, needle } of files) {
    const pdf = name.endsWith(".pdf");
    const workerUrls = [];
    const trackWorker = worker => workerUrls.push(new URL(worker.url(), origin));
    page.on("worker", trackWorker);
    await page.setViewportSize(pdf ? { width: 390, height: 844 } : { width: 1280, height: 900 });
    await page.goto(origin + "/" + slug + "/backtask/search/?kind=file&q=" + encodeURIComponent(needle));
    const result = page.locator(".library-results li[data-kind=file]").filter({ hasText: name });
    if (name.endsWith(".docx")) {
      await page.route(
        routeUrl => routeUrl.origin === origin && routeUrl.searchParams.get("preview") === "1",
        route => route.fulfill({ status: 503, body: "" }),
        { times: 1 }
      );
    }
    await result.getByRole("button", { name: "プレビュー · " + name, exact: true }).click();
    const dialog = page.getByRole("dialog", { name, exact: true });
    if (name.endsWith(".docx")) {
      await dialog.locator(".word-text").filter({ hasText: needle }).waitFor();
      await dialog.getByRole("link", { name: "ダウンロード" }).waitFor();
      await page.route(
        routeUrl => routeUrl.origin === origin && routeUrl.searchParams.get("preview") === "1",
        route => route.abort("connectionreset"),
        { times: 1 }
      );
      await dialog.getByRole("button", { name: /再試行/ }).click();
      await dialog.locator(".word-text").filter({ hasText: needle }).waitFor();
      await dialog.getByRole("button", { name: /再試行/ }).click();
    }
    const canvas = dialog.locator('canvas[data-page="1"]');
    await canvas.waitFor({ timeout: 60000 });
    const workerUrl = workerUrls.find(url => url.pathname.includes("pdf.worker"));
    assert.ok(workerUrl, "Preview started a dedicated PDF worker");
    const worker = await page.request.get(workerUrl.href);
    assert.equal(worker.status(), 200);
    assert.match(workerUrl.pathname, /\.js$/, "Production worker uses the site's JavaScript asset extension");
    assert.match(worker.headers()["content-type"], /javascript/i);
    page.off("worker", trackWorker);
    const pageText = dialog.locator(".accessible-page-text");
    const receipt = new RegExp([...needle].join("\\s*"), "u");
    await pageText.filter({ hasText: receipt }).waitFor({ state: "attached" });
    assert.ok((await pageText.textContent()).replace(/\s+/gu, "").includes("納品確認書"), name + " preserves the Japanese heading");
    assert.ok(await canvas.evaluate((element) => {
      const context = element.getContext("2d");
      const pixels = context.getImageData(0, 0, element.width, element.height).data;
      for (let i = 0; i < pixels.length; i += 4) {
        if (pixels[i + 3] && Math.min(pixels[i], pixels[i + 1], pixels[i + 2]) < 160) return true;
      }
      return false;
    }), name + " painted visible document content");
    if (process.env.PLANE_TEST_SCREENSHOT_DIR) {
      await mkdir(process.env.PLANE_TEST_SCREENSHOT_DIR, { recursive: true });
      await dialog.screenshot({ path: join(process.env.PLANE_TEST_SCREENSHOT_DIR, name + ".png") });
    }
    if (pdf) {
      await dialog.locator('[data-step="next"]').click();
      await dialog.locator('canvas[data-page="2"]').waitFor();
      await pageText.filter({ hasText: /Page two/ }).waitFor({ state: "attached" });
      await dialog.locator('[data-step="previous"]').click();
      await canvas.waitFor();
    }
    await page.keyboard.press("Escape");
    await dialog.waitFor({ state: "hidden" });
    if (name.endsWith(".docx")) {
      await page.evaluate(() => {
        const original = HTMLCanvasElement.prototype.getContext;
        HTMLCanvasElement.prototype.getContext = function (...args) {
          if (args[0] === "2d") throw new Error("Canvas unavailable");
          return original.apply(this, args);
        };
      });
      await result.getByRole("button", { name: "プレビュー · " + name, exact: true }).click();
      const frame = dialog.locator("iframe");
      await frame.waitFor();
      const signature = await frame.evaluate(async element => (await (await fetch(element.src)).blob()).slice(0, 5).text());
      assert.equal(signature, "%PDF-");
      await dialog.getByRole("button", { name: "閉じる" }).click();
    }
    const served = await page.request.get(url + "?preview=1");
    assert.equal(served.status(), 200);
    assert.match(served.headers()["content-type"], /^application\/pdf/);
    assert.equal((await served.body()).subarray(0, 5).toString(), "%PDF-");
  }
}

export async function checkRevokedDocuments(reader, files) {
  for (const { query, url } of files) {
    const search = await reader.request.get(query);
    assert.equal(search.status(), 200);
    assert.deepEqual((await search.json()).results.file, []);
    assert.equal((await reader.request.get(url)).status(), 403);
    assert.equal((await reader.request.get(url + "?preview=1")).status(), 403);
    assert.equal((await reader.request.get(url + "?preview=1", { headers: { Accept: "text/plain" } })).status(), 403);
  }
}
