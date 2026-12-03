/* eslint-disable no-await-in-loop -- Each view change and archive operation is checked in browser order. */
import assert from "node:assert/strict";

export async function checkProjectCollections(page, { origin, slug, project, item, shot }) {
  const base = origin + "/" + slug + "/projects/" + project.id + "/";
  await page.setViewportSize({ width: 1440, height: 950 });
  for (const kind of ["cycles", "modules"]) {
    await page.goto(base + kind + "/");
    await page.locator(".project-empty img.empty-light").waitFor();
    await page.waitForFunction(() => document.querySelector(".empty-light")?.naturalWidth > 0);
    await shot(kind + "-empty");
    const title = kind === "cycles" ? "公開前の検証" : "検索と絞り込み";
    await page.locator(".project-empty button").click();
    const dialog = page.getByRole("dialog");
    await dialog.locator("input[name=name]").fill(title);
    const day = (offset) => new Date(Date.now() + offset * 86400000).toISOString().slice(0, 10);
    await dialog.locator("input[name=start_date]").fill(day(-5));
    await dialog.locator("input[name=end_date]").fill(day(kind === "cycles" ? 3 : -2));
    let lead = "";
    if (kind === "modules") {
      await dialog.locator("[name=status]").selectOption("completed");
      const option = dialog.locator("[name=lead_id] option").nth(1);
      lead = await option.textContent();
      await dialog.locator("[name=lead_id]").selectOption({ index: 1 });
      await dialog.locator("[name=member_ids]").selectOption({ index: 0 });
    }
    await dialog.getByRole("button", { name: "作成", exact: true }).click();
    await page.getByRole("link", { name: title, exact: true }).click();
    await page.locator(".group-info > dl").waitFor();
    const issuePicker = page.locator(".group-content").getByRole("button", { name: "課題を追加", exact: true }).first();
    await issuePicker.click();
    await page
      .getByRole("dialog")
      .getByRole("button", { name: new RegExp(item.name) })
      .click();
    await page.locator(".group-progress-summary > span").filter({ hasText: "/ 1" }).waitFor();
    if (kind === "cycles") {
      await page.locator(".group-info .cycle-chart svg").waitFor();
      await page.locator(".collection-actions").getByRole("button", { name: "編集", exact: true }).click();
      await dialog.locator("input[name=end_date]").fill(day(-1));
      await dialog.getByRole("button", { name: "変更を保存" }).click();
      await dialog.waitFor({ state: "hidden" });
    }
    await page.locator(".group-info h2").getByText(title).waitFor();
    if (kind === "modules") {
      assert.ok((await page.locator(".group-info > dl dd").allTextContents()).includes(lead));
      const links = page.locator(".module-links");
      await links.getByRole("button", { name: "リンクを追加" }).click();
      await dialog.locator("[name=url]").fill("https://example.test/handbook");
      await dialog.locator("[name=title]").fill("設計ガイド");
      await dialog.getByRole("button", { name: "変更を保存" }).click();
      await links.getByRole("link", { name: "設計ガイド" }).waitFor();
      await links.getByRole("button", { name: "編集 · 設計ガイド" }).click();
      await dialog.locator("[name=title]").fill("公開ガイド");
      await dialog.getByRole("button", { name: "変更を保存" }).click();
      await links.getByRole("link", { name: "公開ガイド" }).waitFor();
      await page.reload();
      await links.getByRole("link", { name: "公開ガイド" }).waitFor();
      await links.getByRole("button", { name: "削除 · 公開ガイド" }).click();
      await links.getByRole("button", { name: "確認", exact: true }).click();
      await links.getByRole("link", { name: "公開ガイド" }).waitFor({ state: "detached" });
    }
    await page.locator(".collection-actions").getByRole("button", { name: "アーカイブ", exact: true }).click();
    await page.waitForURL("**/archives/" + kind + "/");
    const row = page.locator(".collection-rows li").filter({ hasText: title });
    await row.waitFor();
    await shot(kind + "-archive");
    await row.getByRole("button", { name: "復元", exact: true }).click();
    await row.waitFor({ state: "detached" });
    await page.goto(base + kind + "/");
    await page.getByRole("link", { name: title, exact: true }).waitFor();
  }
  await page.goto(base + "pages/");
  await page.locator(".project-empty img.empty-light").waitFor();
  await shot("pages-empty");
  await page.locator(".collection-tabs").getByRole("button", { name: "プライベート", exact: true }).click();
  await page.locator(".project-empty button").click();
  const dialog = page.getByRole("dialog");
  assert.equal(await dialog.locator("select").inputValue(), "1");
  await dialog.locator("input[name=name]").fill("リリースノート");
  await dialog.getByRole("button", { name: "作成", exact: true }).click();
  await page.locator('[data-document-status="saved"]').waitFor();
  await page.locator(".document-body [contenteditable]").fill("変更点を記録します。");
  await page.locator('[data-document-status="saved"]').waitFor();
  await shot("page-editor");
  await page.goto(base + "pages/");
  await page.locator(".collection-tabs").getByRole("button", { name: "プライベート", exact: true }).click();
  await page.locator(".collection-tools input").fill("見当たらない単語");
  await page.locator(".collection-message").waitFor();
  await page.locator(".collection-tools input").fill("リリース");
  await page.locator(".collection-tools select").selectOption("name");
  const pageRow = page.locator(".collection-rows li").filter({ hasText: "リリースノート" });
  await pageRow.locator(".page-actions summary").click();
  await pageRow.getByRole("button", { name: "アーカイブ", exact: true }).click();
  await pageRow.waitFor({ state: "detached" });
  await page.locator(".collection-tabs").getByRole("button", { name: "アーカイブ", exact: true }).click();
  await pageRow.locator(".page-actions summary").click();
  await pageRow.getByRole("button", { name: "復元", exact: true }).click();
  await pageRow.waitFor({ state: "detached" });
  await page.locator(".collection-tabs").getByRole("button", { name: "プライベート", exact: true }).click();
  await pageRow.getByRole("link", { name: "リリースノート", exact: true }).waitFor();
  await page.goto(base + "views/");
  await page.locator(".project-empty img.empty-light").waitFor();
  await shot("views-empty");
  await page.locator(".collection-bar .project-primary").click();
  const createView = page.getByRole("dialog");
  await createView.locator("[name=view_name]").fill("チームのリリース");
  await createView.locator("form button").click();
  await page.locator(".compact-issue").first().waitFor();
  const viewUrl = page.url();
  await page.locator(".view-layouts a[href*='layout=kanban']").click();
  await page.locator(".issue-board-card").filter({ hasText: item.name }).waitFor();
  await page.goBack();
  await page.locator(".compact-issue").first().waitFor();
  await page.locator(".view-layouts a[href*='layout=kanban']").click();
  await page.locator(".issue-board-card").filter({ hasText: item.name }).waitFor();
  await page.locator(".view-tools").getByRole("button", { name: "表示", exact: true }).click();
  await page.getByRole("button", { name: "ビューを更新", exact: true }).click();
  await page.getByRole("button", { name: "ビューを更新", exact: true }).waitFor({ state: "detached" });
  await page.goto(viewUrl);
  await page.locator(".issue-board-card").filter({ hasText: item.name }).waitFor();
  await page.locator(".view-layouts a[href*='layout=calendar']").click();
  await page.locator(".issue-calendar").waitFor();
  await page.locator(".view-layouts a[href*='layout=spreadsheet']").click();
  await page.locator(".issue-table").waitFor();
  await page.locator(".view-tools").getByRole("button", { name: "フィルター", exact: true }).click();
  await page.locator(".view-filters [name=issue_search]").fill("該当しない文字列");
  await page.locator(".view-filters button").click();
  await page.locator(".project-empty h2").waitFor();
  await page.goBack();
  await page.locator(".issue-table .issue-row-title").first().waitFor();
  const scope = origin + "/" + slug + "/workspace-views/";
  await page.goto(scope);
  await page.locator(".view-search").waitFor();
  assert.equal(await page.locator(".collection-rows a").count(), 4);
  for (const [key, visible] of [
    ["all-issues", true],
    ["assigned", true],
    ["created", true],
    ["subscribed", true],
  ]) {
    assert.ok((await page.goto(scope + key + "/")).ok());
    assert.equal(await page.locator(".view-layouts").count(), 0);
    if (visible) await page.locator(".issue-row-title a").filter({ hasText: item.name }).waitFor();
    else await page.locator(".project-empty h2").waitFor();
  }
}
