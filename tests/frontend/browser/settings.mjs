/* eslint-disable no-await-in-loop -- Each provider form is loaded in the same administrator tab. */
import assert from "node:assert/strict";
import { checkProviderSettings } from "./provider-settings.mjs";
import { checkAuthOptions } from "./auth-options.mjs";

export async function checkSettings(admin, origin) {
  const general = admin.locator("main");
  const name = general.getByLabel("インスタンス名");
  const updatedName = (await name.inputValue()) === "Plane native instance" ? "Plane local instance" : "Plane native instance";
  await name.fill(updatedName);
  await general.getByRole("button", { name: "変更を保存" }).click();
  await general.getByText("設定を保存しました").waitFor();
  await admin.reload();
  assert.equal(await name.inputValue(), updatedName);
  await admin.getByRole("link", { name: "画像", exact: true }).click();
  const key = admin.getByLabel("API キー");
  const original = await key.inputValue();
  await key.fill("native-disposable-image-key");
  await admin.getByRole("button", { name: "変更を保存" }).click();
  await admin.getByText("設定を保存しました").waitFor();
  await admin.reload();
  assert.equal(await admin.getByLabel("API キー").inputValue(), "native-disposable-image-key");
  await key.fill(original);
  await admin.getByRole("button", { name: "変更を保存" }).click();
  await admin.getByText("設定を保存しました").waitFor();
  assert.equal(
    (await (await admin.request.get(origin + "/api/instances/")).json()).config.has_unsplash_configured,
    Boolean(original)
  );
  for (const provider of ["google", "github", "gitlab", "gitea"]) {
    await admin.goto(new URL("/god-mode/authentication/" + provider + "/", origin).href);
    await admin.getByLabel("クライアントシークレット").waitFor();
    assert.equal(
      await admin.locator("input[readonly]").last().inputValue(),
      origin + "/auth/" + provider + "/callback/"
    );
  }
  await checkProviderSettings(admin, origin);
  await checkAuthOptions(admin, origin);
}
