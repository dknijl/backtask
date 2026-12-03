import assert from "node:assert/strict";

// Exercise the drawer and accordion through the links a team member actually sees.
export async function checkSidebarRoutes(page, { slug, project, origin }) {
  const base = origin + "/" + slug;
  const path = base + "/projects/" + project.id + "/issues/";
  const original = page.viewportSize();
  for (const mobile of [false, true]) {
    await page.setViewportSize(
      mobile ? { width: 390, height: 844 } : { width: 1440, height: 950 },
    );
    const side = page.locator(".plane-side");
    async function enter() {
      await page.goto(path);
      if (mobile) await page.locator(".mobile-toggle").click();
      await side
        .locator(".project-link")
        .filter({ hasText: project.name })
        .waitFor();
    }
    await enter();
    assert.equal(await side.locator(".sidebar-favorites").count(), 0);
    assert.equal(
      await side
        .getByRole("link", { name: "プロジェクトを追加", exact: true })
        .count(),
      0,
    );
    await side
      .locator(".side-heading")
      .getByRole("button", { name: "ナビゲーションをカスタマイズ" })
      .click();
    await page
      .getByRole("dialog")
      .getByRole("button", { name: "閉じる", exact: true })
      .click();
    const row = side
      .locator(".project-row")
      .filter({
        has: page.locator(".project-link", { hasText: project.name }),
      });
    const disclosure = row.locator(".project-link");
    await disclosure.click();
    assert.equal(await disclosure.getAttribute("aria-expanded"), "false");
    await disclosure.click();
    const archives = page.getByRole("link", {
      name: "アーカイブ",
      exact: true,
    });
    if (!mobile) await row.hover();
    await row
      .getByRole("button", { name: "クイックアクションメニューの切り替え" })
      .click();
    await archives.click();
    await page.waitForURL("**/archives/issues/");
    await enter();
    await side.getByRole("link", { name: "プロジェクト", exact: true }).click();
    await page.waitForURL("**/" + slug + "/projects/");
    await enter();
    await side
      .getByRole("button", { name: "その他", exact: true })
      .first()
      .click();
    await side
      .getByRole("link", { name: "アナリティクス", exact: true })
      .click();
    await page.waitForURL("**/analytics/overview/");
    await enter();
    if (!mobile) await side.locator(".project-nav-heading").hover();
    await side.getByRole("link", { name: "新しいプロジェクトを作成" }).click();
    await page.getByRole("dialog").waitFor();
    assert.match(new URL(page.url()).pathname, /\/projects\/?$/u);
    if (mobile) {
      await enter();
      await page.keyboard.press("Escape");
      await side.waitFor({ state: "hidden" });
      assert.equal(
        await page
          .locator(".mobile-toggle")
          .evaluate((el) => el === document.activeElement),
        true,
      );
    }
  }
  await page.setViewportSize(original);
}

export async function checkSidebar(page, { slug, project, origin }) {
  const root = origin + "/" + slug + "/projects/" + project.id + "/";
  await page.goto(root + "issues/");
  const side = page.locator(".plane-side");
  const resizer = side.getByRole("separator");
  await resizer.focus();
  await page.keyboard.press("End");
  assert.equal(Math.round((await side.boundingBox()).width), 350);
  await page.reload();
  await page.waitForFunction(
    () =>
      Math.round(
        document.querySelector(".plane-side")?.getBoundingClientRect().width,
      ) === 350,
  );
  await resizer.focus();
  await page.keyboard.press("Home");
  await page.keyboard.press("ArrowRight");
  assert.equal(Math.round((await side.boundingBox()).width), 246);
  await resizer.dblclick();
  const more = side.getByRole("button", { name: "その他", exact: true });
  await more.click();
  await side
    .locator(".side-heading")
    .getByRole("button", { name: "ナビゲーションをカスタマイズ" })
    .click();
  const dialog = page.getByRole("dialog");
  const pin = dialog.getByRole("checkbox", {
    name: "ピン留め · ビュー",
    exact: true,
  });
  const pinned = page.waitForResponse(
    (r) =>
      r.request().method() === "PATCH" &&
      r.url().endsWith("/sidebar-preferences/"),
  );
  await pin.check();
  assert.ok((await pinned).ok());
  await page.waitForFunction(
    () => !document.querySelector(".sidebar-options fieldset")?.disabled,
  );
  const rank = dialog.getByRole("spinbutton", {
    name: "並び順 · ビュー",
    exact: true,
  });
  const sorted = page.waitForResponse(
    (r) =>
      r.request().method() === "PATCH" &&
      r.url().endsWith("/sidebar-preferences/"),
  );
  await rank.fill("3");
  await rank.press("Tab");
  assert.ok((await sorted).ok());
  await page.waitForFunction(
    () => !document.querySelector(".sidebar-options fieldset")?.disabled,
  );
  const prefs = await (
    await page.request.get(
      origin + "/api/workspaces/" + slug + "/sidebar-preferences/",
    )
  ).json();
  assert.equal(
    Object.entries(prefs).toSorted(
      (a, b) => a[1].sort_order - b[1].sort_order,
    )[2][0],
    "views",
  );
  const saved = page.waitForResponse(
    (r) => r.request().method() === "PATCH" && r.url().includes(project.id),
  );
  await dialog.locator("[name=default_tab]").selectOption("modules");
  assert.ok((await saved).ok());
  await dialog.getByRole("button", { name: "閉じる", exact: true }).click();
  await page.reload();
  await side
    .getByRole("link", { name: "ビュー", exact: true })
    .first()
    .waitFor();
  const stored = await (
    await page.request.get(
      origin +
        "/api/workspaces/" +
        slug +
        "/projects/" +
        project.id +
        "/user-properties/",
    )
  ).json();
  assert.equal(stored.preferences.navigation.default_tab, "modules");
  await page.goto(root);
  assert.match(new URL(page.url()).pathname, /\/modules\/?$/u);
  const currentProject = side
    .locator(".project-row")
    .filter({ has: page.locator(".project-link", { hasText: project.name }) });
  await currentProject.hover();
  await currentProject
    .getByRole("button", { name: "クイックアクションメニューの切り替え" })
    .click();
  let response = page.waitForResponse(
    (r) =>
      r.request().method() === "POST" && r.url().endsWith("/user-favorites/"),
  );
  await side
    .getByRole("button", { name: "お気に入りに追加", exact: true })
    .click();
  assert.ok((await response).ok());
  await side.locator(".sidebar-favorites a").getByText(project.name).waitFor();
  await side.getByRole("button", { name: "お気に入りメニューを開く" }).click();
  await dialog.locator("[name=folder_name]").fill("検証用");
  response = page.waitForResponse(
    (r) =>
      r.request().method() === "POST" && r.url().endsWith("/user-favorites/"),
  );
  await dialog
    .getByRole("button", { name: "フォルダを作成", exact: true })
    .click();
  assert.ok((await response).ok());
  await dialog
    .locator(".fav-manage")
    .filter({ hasText: project.name })
    .locator("select")
    .selectOption({ label: "検証用" });
  await dialog
    .getByRole("button", { name: "フォルダを開く", exact: true })
    .click();
  await dialog.getByRole("button", { name: "閉じる", exact: true }).click();
  const folder = side
    .locator(".sidebar-favorites")
    .getByRole("button", { name: "検証用", exact: true });
  if ((await folder.getAttribute("aria-expanded")) !== "true")
    await folder.click();
  await side.locator(".sidebar-favorites a").getByText(project.name).click();
  await page.waitForURL("**/issues/");
}
