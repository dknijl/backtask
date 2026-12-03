import assert from "node:assert/strict";
import { png } from "./workspace-logo.mjs";

export async function checkProjectSettings(page, { slug, project }, origin) {
  const base = origin + "/" + slug + "/settings/projects/" + project.id + "/";
  const api = origin + "/api/workspaces/" + slug + "/projects/" + project.id + "/";
  await page.goto(base);
  const openCover = () => page.getByRole("button", { name: "カバーを変更", exact: true }).click();
  const save = () => page.getByRole("button", { name: "変更を保存", exact: true }).click();
  const cover = page.locator(".project-settings-cover img");
  const bytes = await png(page, "#523f8b");
  await openCover();
  await page.getByRole("dialog").getByRole("button", { name: "Upload", exact:true }).click();
  await page.locator("[name=project_cover]").setInputFiles({ name:"project.png", mimeType:"image/png", buffer:bytes });
  await save();
  await cover.waitFor();
  const uploaded = new URL(await cover.getAttribute("src"), origin);
  assert.deepEqual(await (await page.request.get(uploaded.href)).body(),bytes);
  await openCover();
  await page.getByRole("dialog").getByRole("button", { name:"Images", exact:true }).click();
  await page.getByRole("dialog").getByRole("button", { name:"Select cover image 1", exact:true }).click();
  const change = page.waitForResponse(r=>r.request().method()==="PATCH" && r.url()===api);
  await save();
  assert.ok((await change).ok());
  await page.reload();
  await cover.waitFor();
  assert.equal(await cover.getAttribute("src"),"/static/cover-images/image_1.jpg");
  assert.equal((await page.request.get(uploaded.href)).status(),404);

  await page.locator('aside a[href$="/estimates/"]').click();
  await page.getByRole("button", { name:"見積もりシステムを追加" }).click();
  const dialog=page.getByRole("dialog");
  await dialog.locator("input").first().fill("Team points");
  const create=page.waitForResponse(r=>r.url()===api+"estimates/" && r.request().method()==="POST");
  await dialog.getByRole("button",{name:"作成",exact:true}).click();
  const estimate=await (await create).json();
  await page.locator('select[aria-label="見積もり"]').waitFor();
  await page.reload();
  assert.equal(await page.locator('select[aria-label="見積もり"]').inputValue(),estimate.id);
  await page.getByRole("button",{name:"編集",exact:true}).click();
  await dialog.locator("input").first().fill("Points for review");
  await dialog.getByRole("button",{name:"変更を保存",exact:true}).click();
  await page.getByRole("main").getByText("Points for review",{exact:true}).last().waitFor();
  await page.getByRole("button",{name:"削除",exact:true}).click();
  await dialog.getByRole("button",{name:"確認",exact:true}).click();
  await page.getByRole("button",{name:"見積もりシステムを追加"}).waitFor();
  assert.equal((await (await page.request.get(api)).json()).estimate,null);
}
