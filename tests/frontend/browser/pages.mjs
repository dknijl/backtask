import { dropFiles } from "./file-drop.mjs";
import {checkPdfPreview, twoPagePdf} from "./document-preview.mjs";
import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";

export async function checkPages(member, { slug, project }, origin, other, rich = false) {
  const list = origin + "/" + slug + "/projects/" + project.id + "/pages/";
  await member.goto(list);
  const title = "Shared page " + Date.now();
  await member.locator(".collection-bar .project-primary").click();
  await member.getByRole("dialog").locator("[name=name], [name=document_name]").fill(title);
  const created = member.waitForResponse((r) => r.request().method() === "POST" && r.url().endsWith("/pages/"));
  await member.getByRole("dialog").locator("form button").click();
  const response = await created;
  if (response.status() !== 201) {
    const body = await response.text();
    assert.fail("Page creation returned " + response.status() + ". " + body.slice(0, 300));
  }
  await member.waitForURL(/\/pages\/[0-9a-f-]{36}\/$/u);
  const pageId = new URL(member.url()).pathname.split("/").at(-2);
  await member.locator('[data-document-status="saved"]').waitFor();
  await other.goto(member.url());
  await other.locator('[data-document-status="saved"]').waitFor();
  const left = member.locator(".document-body [contenteditable=true]");
  const right = other.locator(".document-body [contenteditable=true]");
  await left.click();
  await member.keyboard.insertText("冒頭の段落");
  await right.getByText("冒頭の段落").waitFor();
  await right.click();
  await other.keyboard.press("End");
  await other.keyboard.insertText(" — 二人目の編集");
  await left.getByText("冒頭の段落 — 二人目の編集", { exact: true }).waitFor();
  await member.reload();
  await member
    .locator(".document-body [contenteditable=true]")
    .getByText("冒頭の段落 — 二人目の編集", { exact: true })
    .waitFor();
  await member.locator('[data-document-status="saved"]').waitFor();
  const saved = await member.request.get(
    origin + "/api/workspaces/" + slug + "/projects/" + project.id + "/pages/" + pageId + "/"
  );
  assert.equal(saved.status(), 200);
  assert.match((await saved.json()).description_html, /冒頭の段落 — 二人目の編集/u);
  await member.locator(".page-actions summary").click();
  await member.locator(".page-action-list").getByRole("button", { name: "バージョン履歴", exact: true }).click();
  await member.locator(".page-history details li button").first().click();
  await member.locator("[data-version-preview]").filter({ hasText: "冒頭の段落 — 二人目の編集" }).waitFor();
  if (rich) {
    const prior = member.locator(".page-history details li button").first(),
      priorId = await prior.getAttribute("data-version");
    await member.bringToFront();
    const paragraph = left.getByText("冒頭の段落 — 二人目の編集", { exact: true });
    const bounds = await paragraph.boundingBox();
    await paragraph.click({ position: { x: bounds.width - 2, y: bounds.height / 2 } });
    await member.keyboard.press("End");
    await member.keyboard.press("Enter");
    assert.deepEqual(await left.locator("p").allTextContents(), ["冒頭の段落 — 二人目の編集", ""]);
    await member.keyboard.press("/");
    await member.getByRole("menuitem", { name: /見出し 2/u }).click();
    await member.keyboard.insertText("今週のまとめ");
    await left.locator("h2").getByText("今週のまとめ").waitFor();
    await member.keyboard.press("Enter");
    await member.getByRole("button", { name: "太字", exact: true }).click();
    await member.getByRole("button", { name: "斜体", exact: true }).click();
    await member.keyboard.insertText("重要な決定");
    await left.locator("strong em").getByText("重要な決定").waitFor();
    await member.keyboard.press("Enter");
    await member.keyboard.press("@");
    const mentionPicker = member.getByRole("dialog", { name: "メンション" });
    await mentionPicker.getByRole("searchbox").fill("editor");
    await mentionPicker.getByRole("button", { name: "editor", exact: true }).click();
    await left.locator("[data-entity=user_mention]").getByText("@editor", { exact: true }).waitFor();
    await member.getByRole("button", { name: "埋め込み", exact: true }).click();
    const embedded = member.getByRole("dialog", { name: "埋め込み" });
    await embedded.getByRole("searchbox").fill("レビュー");
    await embedded.getByRole("button", { name: /編集者レビュー/u }).click();
    await left.locator("[data-embed]").getByRole("link", { name: "編集者レビュー", exact: true }).waitFor();
    await member.getByRole("button", { name: "絵文字", exact: true }).click();
    const emoji = member.getByRole("dialog", { name: "絵文字" });
    await emoji.getByRole("searchbox").fill("smile");
    await emoji.getByRole("button", { name: "smile", exact: true }).click();
    await left.locator('[data-name="smile"]').waitFor();
    await member
      .locator(".page-toolbox input[name=document_image]")
      .setInputFiles({
        name: "原稿.png",
        mimeType: "image/png",
        buffer: Buffer.from(
          "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+sBMcAAAAASUVORK5CYII=",
          "base64"
        ),
      });
    const img = left.locator("img[src]");
    await img.waitFor();
    await member.waitForFunction(() => document.querySelector(".document-body img[src]")?.naturalWidth === 1);
    const asset = await img.getAttribute("src");
    await right.locator("img[src]").waitFor();
    await member.getByRole("button",{name:"Markdownを挿入",exact:true}).click();
    const insert = member.getByRole("dialog",{name:"Markdownを挿入"});
    await insert.getByRole("textbox",{name:"Markdown"}).fill(["## 入力例", "", "```js", "const 件数 = 10;", "```"].join("\n"));
    await insert.getByRole("button",{name:"プレビュー"}).click();
    await insert.locator("pre.plane-highlighted-code span").first().waitFor();
    await insert.getByRole("button",{name:"Markdownを挿入"}).click();
    await right.locator("pre.plane-highlighted-code").filter({hasText:"const 件数 = 10;"}).waitFor();
    assert.equal(await right.locator("img[src]").getAttribute("src"), asset);
    const attachment = { name: "仕様一覧.pdf", mimeType: "application/pdf", buffer: twoPagePdf() };
    const code = left.locator("pre").filter({ hasText: "const 件数 = 10;" });
    await code.scrollIntoViewIfNeeded();
    const box = await code.boundingBox();
    await dropFiles(member, code, [attachment], true, { clientX: box.x + 8, clientY: box.y + box.height / 2 });
    const linkedFile = right.locator("pre + p").getByRole("link", { name: attachment.name, exact: true });
    await linkedFile.waitFor();
    const fileUrl = new URL(await linkedFile.getAttribute("href"),origin).href;
    assert.deepEqual(await (await other.request.get(fileUrl)).body(),attachment.buffer);
    await other.locator(".page-pane-trigger").click();
    await other.getByRole("button", {name:"アセット",exact:true}).click();
    await checkPdfPreview(other, attachment.name);
    await other.locator(".page-pane-trigger").click();
    const menu = member.locator(".page-actions summary"),
      api = origin + "/api/workspaces/" + slug + "/projects/" + project.id + "/pages/" + pageId + "/";
    const open = async (text) => {
      await menu.click();
      return member.locator(".page-action-list").getByRole("button", { name: text, exact: true });
    };
    await member.locator('[data-document-status="saved"]').waitFor();
    const md = member.waitForEvent("download");
    await (await open("エクスポート · Markdown")).click();
    const mdPath = await (await md).path(),
      markdown = await readFile(mdPath, "utf8");
    assert.match(markdown, /## 今週のまとめ/u);
    assert.match(markdown, /重要な決定/u);
    assert.ok(markdown.includes(asset));
    await (await open("エクスポート · PDF")).click();
    const form = member.getByRole("dialog");
    await form.getByLabel("用紙の向き").selectOption("landscape");
    const pdf = member.waitForEvent("download");
    await form.getByRole("button", { name: "エクスポート", exact: true }).click();
    assert.equal((await readFile(await (await pdf).path())).subarray(0, 5).toString(), "%PDF-");
    await member.reload();
    await member.locator('[data-document-status="saved"]').waitFor();
    await left.locator("h2").getByText("今週のまとめ").waitFor();
    await (await open("ロック")).click();
    await member.locator(".rich-readonly h2").getByText("今週のまとめ").waitFor();
    assert.equal(await member.locator(".document-body [contenteditable=true]").count(), 0);
    await (await open("ロック解除")).click();
    await member.locator('[data-document-status="saved"]').waitFor();
    await (await open("プライベートにする")).click();
    await member.locator(".page-actions").getByText("プライベート", { exact: true }).waitFor();
    assert.equal((await other.request.get(api)).status(), 404);
    assert.ok([403, 404].includes((await other.request.get(origin + asset)).status()));
    assert.ok([403,404].includes((await other.request.get(fileUrl)).status()));
    const originalUrl = member.url();
    await (await open("コピーを作成")).click();
    await member.waitForURL((u) => u.href !== originalUrl && /\/pages\/[0-9a-f-]{36}\/$/u.test(u.pathname));
    await member.locator('[data-document-status="saved"]').waitFor();
    const copiedAsset = await left.locator("img[src]").getAttribute("src");
    assert.notEqual(copiedAsset, asset);
    assert.deepEqual(
      await (await member.request.get(origin + copiedAsset)).body(),
      await (await member.request.get(origin + asset)).body()
    );
    assert.ok([403, 404].includes((await other.request.get(origin + copiedAsset)).status()));
    const copiedPageId = new URL(member.url()).pathname.split("/").at(-2);
    const copiedApi = origin + "/api/workspaces/" + slug + "/projects/" + project.id + "/pages/" + copiedPageId + "/";
    const copiedLink = left.getByRole("link", { name: attachment.name, exact: true });
    const copiedFileUrl = new URL(await copiedLink.getAttribute("href"), origin).href;
    assert.notEqual(copiedFileUrl, fileUrl, "The duplicate needs its own attachment");
    const copiedDownload = await member.request.get(copiedFileUrl);
    assert.equal(copiedDownload.status(), 200);
    assert.deepEqual(await copiedDownload.body(), attachment.buffer);
    assert.ok([403, 404].includes((await other.request.get(copiedFileUrl)).status()));
    await left.locator("[data-entity=user_mention]").getByText("@editor", { exact: true }).waitFor();
    await member.goto(originalUrl);
    await member.locator('[data-document-status="saved"]').waitFor();
    await (await open("公開する")).click();
    await member.locator(".page-actions").getByText("パブリック", { exact: true }).waitFor();
    assert.equal((await other.request.get(api)).status(), 200);
    await other.goto(list);
    await other.getByRole("link", { name: title, exact: true }).waitFor();
    assert.equal(await other.getByRole("link", { name: title + " (Copy)", exact: true }).count(), 0);
    assert.equal((await other.request.get(copiedApi)).status(), 404);
    const originalDownload = await other.request.get(fileUrl);
    assert.equal(originalDownload.status(), 200);
    assert.deepEqual(await originalDownload.body(), attachment.buffer);
    assert.ok([403, 404].includes((await other.request.get(copiedFileUrl)).status()));
    await (await open("アーカイブ")).click();
    await member.locator(".rich-readonly").waitFor();
    await (await open("復元")).click();
    await member.locator('[data-document-status="saved"]').waitFor();
    if (!(await member.locator(".page-history").isVisible())) await (await open("バージョン履歴")).click();
    await member.locator('.page-history [data-version="' + priorId + '"]').click();
    await member.locator("[data-version-preview]").getByText("冒頭の段落 — 二人目の編集", { exact: true }).waitFor();
    await member.locator(".page-history").getByRole("button",{name:"変更を比較",exact:true}).click();
    await member.locator(".page-history .wiki-diff [data-change=add]").filter({hasText:"重要な決定"}).waitFor();
    await member.locator(".page-history").getByRole("button", { name: "復元", exact: true }).click();
    await left.locator("h2").waitFor({ state: "detached" });
    await member.locator('[data-document-status="saved"]').waitFor();
    await member.reload();
    await left.getByText("冒頭の段落 — 二人目の編集", { exact: true }).waitFor();
    assert.equal(await left.locator("img[src]").count(), 0);
    const csrf = (await (await member.request.get(origin + "/auth/get-csrf-token/")).json()).csrf_token;
    const removed = await member.request.delete(fileUrl.replace("/download/", "/"), {
      headers: { Origin: origin, "X-CSRF-TOKEN": csrf },
    });
    assert.equal(removed.status(), 204);
    assert.equal((await member.request.get(fileUrl)).status(), 404);
    assert.deepEqual(await (await member.request.get(copiedFileUrl)).body(), attachment.buffer);
    // Block just the second browser's WebSocket. Both HTTP requests and the other socket stay real.
    await other.routeWebSocket("**/live/collaboration/**", socket=>socket.close({code:1001,reason:"Test transport disconnect"}));
    await other.goto(member.url());await other.locator('[data-document-transport="http"][data-document-status="saved"]').waitFor();
    await right.click();await other.keyboard.press("End");await other.keyboard.insertText("。HTTP経由の追記");
    await other.locator('[data-document-transport="http"][data-document-status="saved"]').waitFor();
    await left.getByText("冒頭の段落 — 二人目の編集。HTTP経由の追記",{exact:true}).waitFor();
    await left.click();await member.keyboard.press("End");await member.keyboard.insertText("、双方向");
    await right.getByText("冒頭の段落 — 二人目の編集。HTTP経由の追記、双方向",{exact:true}).waitFor();
  }
  return member.url();
}
