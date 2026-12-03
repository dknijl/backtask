import assert from "node:assert/strict";

export async function checkDocumentLibrary(owner, member, origin, slug, project, source, bytes) {
  const library = origin + "/" + slug + "/projects/" + project.id + "/pages/";
  async function convert(page) {
    await page.getByRole("button", { name: "Wiki → ドキュメント", exact: true }).click();
    const panel = page.locator(".wiki-document-copy");
    await panel.getByRole("button", { name: "プレビュー" }).click();
    await panel.getByRole("button", { name: "コピーを作成" }).click();
    const link = panel.getByRole("link", { name: "ドキュメント", exact: true });
    await link.waitFor();
    return origin + (await link.getAttribute("href"));
  }
  const appendix = await convert(member);
  await owner.goto(origin + source);
  const handbook = await convert(owner),
    id = new URL(handbook).pathname.split("/").filter(Boolean).at(-1);
  await member.goto(handbook);
  const article = member.locator(".document-body .ProseMirror");
  await member.locator('[data-document-status="saved"]').waitFor();
  const image = article.locator("img").first();
  await image.waitFor();
  await member.waitForFunction(() => document.querySelector(".document-body img")?.naturalWidth === 1);
  assert.deepEqual(await (await member.request.get(await image.evaluate((e) => e.src))).body(), bytes);
  assert.equal(await article.getByRole("link", { name: "次のページ" }).evaluate((a) => a.href), appendix);
  await article.click();
  await member.keyboard.press("ControlOrMeta+End");
  await member.keyboard.press("Enter");
  const text = "共同編集する資料";
  await member
    .locator("[name=document_file]")
    .setInputFiles({ name: "共有メモ.txt", mimeType: "text/plain", buffer: Buffer.from(text) });
  const attached = article.getByRole("link", { name: "共有メモ.txt" });
  await attached.waitFor();
  assert.equal(await (await member.request.get(await attached.evaluate((a) => a.href))).text(), text);
  await member.locator('[data-document-status="saved"]').waitFor();
  await owner.goto(library);
  const list = owner.locator(".document-library");
  await list.getByRole("searchbox").fill(text.slice(0, 4)); // Search inspects document text, including attachment labels.
  await list.getByText("一致するページがありません").waitFor();
  await list.getByRole("searchbox").fill("共有メモ");
  await list.getByRole("link", { name: "移行した手順書" }).waitFor();
  await list.getByRole("searchbox").fill("");
  await list.getByRole("button", { name: "ページを追加" }).click();
  const dlg = owner.getByRole("dialog");
  await dlg.locator("[name=document_name]").fill("資料の子ページ");
  await dlg.locator("[name=document_parent]").selectOption(id);
  await dlg.locator("[name=document_position]").fill("7");
  await dlg.getByRole("button", { name: "保存", exact: true }).click();
  await owner.locator('[data-document-status="saved"]').waitFor();
  const child = new URL(owner.url()).pathname.split("/").filter(Boolean).at(-1);
  await owner.goto(library);
  const childRow = list.locator("li").filter({ has: owner.getByRole("link", { name: "資料の子ページ", exact: true }) });
  await childRow.getByRole("button", { name: /移動/ }).click();
  await dlg.locator("[name=document_parent]").selectOption({ label: "ドキュメント" });
  await dlg.locator("[name=document_position]").fill("1");
  await dlg.getByRole("button", { name: "保存", exact: true }).click();
  await dlg.waitFor({ state: "hidden" });
  const persisted = await (
    await owner.request.get(origin + "/api/workspaces/" + slug + "/projects/" + project.id + "/pages/" + child + "/")
  ).json();
  assert.equal(persisted.parent, null);
  assert.equal(Number(persisted.sort_order), 1);
  await owner.goto(origin + source);
  await owner.getByRole("button", { name: "Wiki → ドキュメント" }).click();
  await owner.locator(".wiki-document-copy").getByRole("button", { name: "プレビュー" }).click();
  assert.equal(await owner.locator(".wiki-document-copy a").getAttribute("href"), new URL(handbook).pathname);
}
