import assert from "node:assert/strict";

// Let Chrome encode each fixture as a genuine PNG so decoded previews and byte equality exercise actual images.
export async function png(page, color) {
  const base64 = await page.evaluate((fill) => {
    const canvas = document.createElement("canvas");
    canvas.width = 8;
    canvas.height = 8;
    const drawing = canvas.getContext("2d");
    drawing.fillStyle = fill;
    drawing.fillRect(0, 0, 8, 8);
    return canvas.toDataURL("image/png").split(",")[1];
  }, color);
  return Buffer.from(base64, "base64");
}

async function persistLogo(owner, slug, color) {
  const buffer = await png(owner, color);
  const form = owner.locator("form:has([name=workspace_logo])");
  await form.locator("input").setInputFiles({ name: "チーム.png", mimeType: "image/png", buffer });
  const confirmed = owner.waitForResponse(
    (r) => r.request().method() === "PATCH" && r.url().includes("/api/assets/v2/workspaces/" + slug + "/")
  );
  await form.getByRole("button", { name: "変更を保存", exact: true }).click();
  assert.equal((await confirmed).status(), 204);
  await owner.reload();
  const image = owner.locator("img.workspace-logo");
  await image.waitFor();
  assert.equal(
    await image.evaluate(async (img) => {
      await img.decode();
      return img.naturalWidth;
    }),
    8
  );
  const url = new URL(await image.getAttribute("src"), owner.url()).href;
  const response = await owner.request.get(url);
  assert.equal(response.status(), 200);
  assert.deepEqual(await response.body(), buffer);
  return url;
}

export async function checkWorkspaceLogo(owner, member, slug, origin) {
  const page = origin + "/" + slug + "/settings/";
  const logo = owner.getByRole("region", { name: "ワークスペースのロゴ", exact: true });
  const grant = origin + "/api/assets/v2/workspaces/" + slug + "/";
  await owner.goto(origin + "/" + slug + "/projects/");
  await owner.locator(".workspace-switch").click();
  await owner.getByRole("link", { name: "ワークスペース設定", exact: true }).click();
  await owner.waitForURL(page);
  const first = await persistLogo(owner, slug, "#e23344");
  const current = await persistLogo(owner, slug, "#3355aa");
  assert.notEqual(first, current);
  assert.equal((await owner.request.get(first)).status(), 404);
  assert.equal((await member.goto(page)).status(), 200);
  await member.locator("img.workspace-logo").waitFor();
  assert.equal(await member.locator("input[name=workspace_logo], section button").count(), 0);
  const csrf = (await (await member.request.get(origin + "/auth/get-csrf-token/")).json()).csrf_token;
  const proof = { headers: { "X-CSRF-TOKEN": csrf, Origin: origin } };
  assert.equal(
    (
      await member.request.post(grant, {
        ...proof,
        data: { entity_type: "WORKSPACE_LOGO", name: "denied.png", size: 100, type: "image/png" },
      })
    ).status(),
    403
  );
  const id = new URL(current).pathname.split("/").findLast(Boolean);
  const denied = await member.request.delete(grant + id + "/", proof);
  assert.ok([403, 404].includes(denied.status()));
  assert.equal((await owner.request.get(current)).status(), 200);
  const removeLogo = owner
    .getByRole("region", { name: "ワークスペースのロゴ" })
    .getByRole("button", { name: "削除", exact: true });
  await removeLogo.click();
  await logo.getByRole("button", { name: "キャンセル", exact: true }).click();
  assert.equal((await owner.request.get(current)).status(), 200);
  await removeLogo.click();
  const deleted = owner.waitForResponse((r) => r.request().method() === "DELETE" && r.url().startsWith(grant));
  await logo.getByRole("button", { name: "確認", exact: true }).click();
  assert.equal((await deleted).status(), 204);
  await owner.reload();
  await owner.locator("[name=workspace_logo]").waitFor();
  assert.equal(await owner.locator("img.workspace-logo").count(), 0);
  assert.equal((await owner.request.get(current)).status(), 404);

  // Seed the URL shape from a pre-asset workspace using only the owner's normal settings API.
  const legacyApi = origin + "/api/workspaces/" + slug + "/";
  const ownerCsrf = (await (await owner.request.get(origin + "/auth/get-csrf-token/")).json()).csrf_token;
  const legacy = await owner.request.patch(legacyApi, {
    headers: { "X-CSRF-TOKEN": ownerCsrf, Origin: origin },
    data: { logo: origin + "/favicon.ico" },
  });
  assert.equal(legacy.status(), 200);
  const restored = await legacy.json();
  assert.equal(restored.logo_asset, null);
  assert.equal(restored.logo_url, origin + "/favicon.ico");
  await owner.reload();
  await removeLogo.click();
  const cleared = owner.waitForResponse((r) => r.request().method() === "PATCH" && r.url() === legacyApi);
  await logo.getByRole("button", { name: "確認", exact: true }).click();
  assert.equal((await cleared).status(), 200);
  await owner.reload();
  await owner.locator("[name=workspace_logo]").waitFor();
  assert.equal(await owner.locator("img.workspace-logo").count(), 0);
}
