/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import assert from "node:assert/strict";

export async function personalJourney({
  page,
  api,
  origin,
  workspacePath,
  project,
  capture,
}) {
  const apiBase = origin + "/api/workspaces" + workspacePath;
  await page.setViewportSize({ width: 1440, height: 950 });
  await page.goto(origin + workspacePath);
  await page
    .getByRole("button", { name: "No thanks, I will explore it myself" })
    .click();
  await page.locator("dialog.tour[open]").waitFor({ state: "hidden" });
  await page.reload();
  assert.equal(
    (await (await api.get(origin + "/api/users/me/profile/")).json())
      .is_tour_completed,
    true,
  );
  await page.locator(".quick-cards").waitFor();
  await page.locator(".quick-start header button").click();
  await page.reload();
  await page.locator(".dashboard-body .widget").first().waitFor();
  assert.equal(await page.locator(".quick-cards").count(), 0);
  await page
    .locator(".widget")
    .first()
    .getByRole("button", { name: "クイックリンクを追加", exact: true })
    .first()
    .click();
  let form = page.locator("dialog[open] form");
  await form.locator("input").first().fill("Team guide");
  await form.locator("input[type=url]").fill("https://example.test/guide");
  await form.locator("button.primary").click();
  await page.getByRole("link", { name: "Team guide" }).waitFor();
  await page.reload();
  assert.equal(
    await page.getByRole("link", { name: "Team guide" }).getAttribute("href"),
    "https://example.test/guide",
  );

  const currentUser = (
    await (await api.get(origin + "/api/users/session/")).json()
  ).user;
  const csrf = (await (await api.get(origin + "/auth/get-csrf-token/")).json())
    .csrf_token;
  const projectApi = apiBase + "projects/" + project.id + "/";
  const headers = { Origin: origin, "X-CSRFToken": csrf };
  const feature = await api.patch(projectApi, {
    data: { cycle_view: true, module_view: true },
    headers,
  });
  assert.equal(feature.status(), 200);
  const groups = {};
  for (const [kind, data] of [
    ["issue-labels", { name: "Review", color: "#335577" }],
    ["cycles", { name: "Release" }],
    ["modules", { name: "QA" }],
  ]) {
    const response = await api.post(projectApi + kind + "/", { data, headers });
    assert.equal(response.status(), 201);
    groups[kind] = (await response.json()).id;
  }
  const states = await (
    await api.get(apiBase + "projects/" + project.id + "/states/")
  ).json();
  const started = states.find((s) => s.group === "started").id;
  for (const [kind, name, updated] of [
    ["stickies", "SQLite sticky", "Edited sticky"],
    ["drafts", "SQLite draft", "Published draft"],
  ]) {
    await page.goto(origin + workspacePath + kind + "/");
    await page.locator(".personal-bar .primary").click();
    form = page.locator("dialog[open] form");
    await form.locator("input").first().fill(name);
    await form.locator("textarea").fill("Team discussion");
    if (kind === "drafts") {
      await form.locator("select").first().selectOption(project.id);
      await form.locator("[name=state_id]").selectOption(started);
      await form
        .locator("[name=label_ids]")
        .selectOption(groups["issue-labels"]);
      await form.locator("[name=cycle_id]").selectOption(groups.cycles);
      await form.locator("[name=module_ids]").selectOption(groups.modules);
      await form.locator("[name=assignee_ids]").selectOption(currentUser.id);
      await form.locator("[name=target_date]").fill("2027-04-06");
    }
    await form.locator("button.primary").click();
    await page.locator(".note").filter({ hasText: name }).waitFor();
    if (kind === "drafts") {
      await capture("native-desktop-draft-settings", workspacePath+"drafts/", async ()=>{
        await page.locator(".note").filter({hasText:name}).click();
        await form.locator("[name=state_id]").waitFor();
      });
    } else {
      await page.reload();
      await page.locator(".note").filter({ hasText: name }).click();
    }
    await form.locator("input").first().fill(updated);
    if (kind === "drafts") {
      assert.equal(await form.locator("[name=state_id]").inputValue(), started);
      assert.equal(
        await form.locator("[name=target_date]").inputValue(),
        "2027-04-06",
      );
      assert.equal(
        await form
          .locator("[name=assignee_ids] option:checked")
          .getAttribute("value"),
        currentUser.id,
      );
      const published = page.waitForResponse(
        (r) =>
          r.url().includes("/draft-to-issue/") &&
          r.request().method() === "POST",
      );
      await form.getByRole("button", { name: "新規課題" }).click();
      assert.equal((await published).status(), 201);
      await page.reload();
      await page.locator(".personal-empty").waitFor();
      const res = await api.get(
        apiBase + "projects/" + project.id + "/issues/",
      );
      const saved = (await res.json()).results.find(
        (issue) => issue.name === updated,
      );
      assert.deepEqual(saved.label_ids, [groups["issue-labels"]]);
      assert.equal(saved.cycle_id, groups.cycles);
      assert.deepEqual(saved.module_ids, [groups.modules]);
      assert.equal(saved.state_id, started);
      assert.equal(saved.target_date, "2027-04-06");
      assert.deepEqual(saved.assignee_ids, [currentUser.id]);
    } else {
      await form.locator("button.primary").click();
      await page.locator(".note").filter({ hasText: updated }).waitFor();
      await capture(
        "native-desktop-sticky-populated",
        workspacePath + "stickies/",
      );
      await page.locator(".note").filter({ hasText: updated }).click();
      await form.getByRole("button", { name: "削除", exact: true }).click();
      const confirmed = page.waitForResponse(
        (r) =>
          r.url().includes("/stickies/") && r.request().method() === "DELETE",
      );
      await page.locator("dialog[open] button.danger").click();
      assert.equal((await confirmed).status(), 204);
      await page.locator(".personal-empty").waitFor();
    }
  }
  await page.goto(
    origin + workspacePath + "profile/" + currentUser.id + "/created/",
  );
  await page.getByRole("link", { name: /Published draft/ }).click();
  await page.getByRole("heading", { name: "Published draft" }).waitFor();
  await page.goto(origin + workspacePath);
  await page
    .locator(".widget")
    .getByRole("link", { name: /Published draft/ })
    .waitFor();
  await page
    .getByRole("combobox", { name: "最近", exact: true })
    .selectOption("page");
  await page.locator(".recent-link").first().waitFor({ state: "detached" });
  await page
    .getByRole("combobox", { name: "最近", exact: true })
    .selectOption("issue");
  await page
    .locator(".recent-link")
    .filter({ hasText: "Published draft" })
    .waitFor();
  await page.goto(
    origin + workspacePath + "profile/" + currentUser.id + "/created/",
  );
  await page.getByRole("button", { name: "ボードレイアウト" }).click();
  await page
    .locator(".profile-task-collection.board")
    .getByRole("link", { name: /Published draft/ })
    .waitFor();
  await page.reload();
  await page
    .locator(".profile-task-collection.board")
    .getByRole("link", { name: /Published draft/ })
    .waitFor();
  await page
    .locator(".profile-task-tools summary")
    .filter({ hasText: "フィルター" })
    .click();
  await page
    .getByRole("combobox", { name: "優先度", exact: true })
    .selectOption("urgent");
  await page.locator(".profile-task-empty").waitFor();
  await page
    .getByRole("combobox", { name: "優先度", exact: true })
    .selectOption("");
  await page
    .locator(".profile-task-collection.board")
    .getByRole("link", { name: /Published draft/ })
    .waitFor();
  await page
    .locator(".profile-task-tools summary")
    .filter({ hasText: "フィルター" })
    .click();
  await page.getByRole("button", { name: "リストレイアウト" }).click();
  await page.locator(".profile-task-collection:not(.board)").waitFor();
  await page.goto(origin + workspacePath + "analytics/work-items/");
  await page.locator(".stats-table:not(.category-table)").waitFor();
  await page.getByLabel("期間").selectOption("yesterday");
  await page.waitForFunction(
    () =>
      document.querySelector(".metric-grid strong")?.textContent.trim() === "0",
  );
  const select = page.locator(".chart-section select").first();
  await select.selectOption("LABELS");
  await page.getByLabel("期間").selectOption("");
  await page.waitForFunction(
    () =>
      Number(
        document.querySelector(".metric-grid strong")?.textContent.trim(),
      ) > 0,
  );
  await capture(
    "native-desktop-analytics-after-publish",
    workspacePath + "analytics/work-items/",
  );
}
