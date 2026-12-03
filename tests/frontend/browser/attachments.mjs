import {dropFiles} from "./file-drop.mjs";
/* eslint-disable no-await-in-loop -- Each browser upload and download uses the same active page and must finish before the next file selection. */
import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import {checkPdfPreview, twoPagePdf} from "./document-preview.mjs";

const png = Buffer.from(
  "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j4YQAAAAASUVORK5CYII=",
  "base64"
);

export async function checkAttachments(browser, member, scope, issue, origin) {
  await member.goto(origin + "/" + scope.slug + "/browse/" + scope.project.identifier + "-" + issue.sequence_id + "/");
  for (const [extension, mimeType, bytes] of [
    ["png", "image/png", png],
    ["pdf", "application/pdf", twoPagePdf()],
    ["txt", "text/plain", Buffer.from("チームの資料\n".repeat(130_000))],
  ]) {
    const name = "attachment-" + Date.now() + "." + extension;
    const form = member.locator("form:has([name=attachment])");
    const attachment = { name, mimeType, buffer: bytes };
    if (extension === "png") await dropFiles(member,form,[attachment]);
    else await form.locator("input").setInputFiles(attachment);
    await form.locator("button[type=submit]").click();
    const link = member.getByRole("link", { name, exact: true });
    await link.waitFor();
    await member.reload();
    if (extension === "pdf") await checkPdfPreview(member, name, {retry:true});
    const download = member.waitForEvent("download");
    await link.click();
    const file = await download;
    assert.equal(file.suggestedFilename(), name);
    assert.deepEqual(await readFile(await file.path()), bytes);
    const outsider = await browser.newContext();
    try {
      const response = await outsider.request.get(new URL(await link.getAttribute("href"), origin).href);
      assert.equal(response.status(), 401);
    } finally {
      await outsider.close();
    }
  }
}
