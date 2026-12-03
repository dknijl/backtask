import assert from "node:assert/strict";
import test from "node:test";
import { readFile, mkdir } from "node:fs/promises";
import { join } from "node:path";
import { chromium } from "playwright-core";
import { editorTeam } from "./editor-team.mjs";

test("project analytics, dashboard, saved personal filters and comment notifications use the real team scope", async (t) => {
  const origin = process.env.PLANE_TEST_FRESH_URL;
  assert.ok(origin && process.env.PLANE_TEST_SUITE === "dashboard");
  const browser = await chromium.launch({ channel: process.env.PLANE_TEST_BROWSER_CHANNEL });
  let diagnostic;
  t.after(async () => {
    try {
      if (t.passed === false) await diagnostic?.();
    } finally {
      await browser.close();
    }
  });
  const a = await browser.newContext({ locale: "ja-JP", viewport: { width: 1440, height: 900 } }),
    b = await browser.newContext({ locale: "ja-JP", viewport: { width: 1440, height: 900 } });
  const { slug, project, person, base } = await editorTeam(a, b, origin),
    root = origin + "/" + slug + "/",
    api = origin + base,
    projects = api + "projects/" + project.id + "/";
  const page = await b.newPage(),
    errors = [];
  page.setDefaultTimeout(7000);
  page.on("pageerror", (e) => errors.push(e.message));
  diagnostic = async () =>
    console.error(
      "Fixture page:",
      new URL(page.url()).pathname,
      (await page.locator("body").innerText()).slice(-2800),
      "errors",
      errors
    );
  async function write(ctx, url, method, data) {
    const token = (await (await ctx.request.get(origin + "/auth/get-csrf-token/")).json()).csrf_token;
    const res = await ctx.request.fetch(url, {
      method,
      data,
      headers: { Accept: "application/json", "X-CSRF-TOKEN": token, Origin: origin },
    });
    assert.ok(res.ok(), method + " " + url + " " + res.status() + " " + (await res.text()).slice(0, 250));
    return res;
  }
  const work = await (
    await write(a, projects + "issues/", "POST", {
      name: "リリース資料",
      priority: "high",
      assignee_ids: [person.id],
      target_date: "2026-12-11",
    })
  ).json();
  const comment = await (
    await write(a, projects + "issues/" + work.id + "/comments/", "POST", { comment_html: "<p>この段落を確認</p>" })
  ).json();
  async function shot(name) {
    const dir = process.env.PLANE_TEST_SCREENSHOT_DIR;
    if (dir) {
      await mkdir(dir, { recursive: true });
      await page.screenshot({ path: join(dir, name + ".png") });
    }
  }
  // Exercise the Plane-native analytics first and the Backtask dashboard below.
  await write(a, api + "backtask-mode/", "PATCH", { enabled: false });
  await page.goto(root + "projects/" + project.id + "/issues/");
  await page.getByRole("button", { name: "アナリティクス", exact: true }).click();
  const panel = page.getByRole("dialog");
  await panel.locator(".stats-table tr").filter({ hasText: person.display_name }).waitFor();
  await panel.locator(".period-trend circle").first().waitFor();
  await panel.locator(".chart-section select").first().selectOption("STATE_GROUPS");
  await panel.locator(".chart-section select").last().selectOption("PRIORITY");
  await panel.locator(".category-table tr").filter({ hasText: "バックログ" }).first().waitFor();
  const [csv] = await Promise.all([
    page.waitForEvent("download"),
    panel.getByRole("button", { name: "エクスポート", exact: true }).click(),
  ]);
  assert.match(await readFile(await csv.path(), "utf8"), new RegExp(person.display_name));
  await shot("analysis-project-1440");
  await panel.getByRole("button", { name: "全画面", exact: false }).click();
  await page.locator("dialog.analysis-drawer.fullscreen").waitFor();
  await page.keyboard.press("Escape");
  await panel.waitFor({ state: "hidden" });
  const owner = (await (await a.request.get(origin + "/api/users/session/")).json()).user;
  await page.goto(root + "profile/" + owner.id + "/activity/");
  const [activityCsv] = await Promise.all([
    page.waitForEvent("download"),
    page.getByRole("button", { name: "今日のアクティビティをダウンロード" }).click(),
  ]);
  const activityText = await readFile(await activityCsv.path(), "utf8");
  assert.match(activityText, /^"Actor name","Issue ID",Project/);
  assert.ok(activityText.includes(project.identifier + " - " + work.sequence_id));
  await write(a, api + "backtask-mode/", "PATCH", { enabled: true });
  await page.goto(root);
  await page
    .locator("[data-team-card=assigned]")
    .getByRole("link", { name: /リリース資料/ })
    .waitFor();
  await page.locator("[data-team-card=favorites]").getByText("一致する結果がありません").waitFor();
  await page.locator("[data-team-card=projects] header a").click();
  const card = page.locator(".project-card").filter({ hasText: project.name });
  await card.getByRole("button", { name: "お気に入りに追加" }).click();
  await card.getByRole("button", { name: "お気に入りから削除" }).waitFor();
  await page.goto(root);
  await page
    .locator("[data-team-card=favorites]")
    .getByRole("link", { name: new RegExp(project.name) })
    .waitFor();
  await page.locator("[data-team-card=favorites] header a").click();
  await card.waitFor();
  assert.equal(new URL(page.url()).searchParams.get("scope"), "favorites");
  await page.keyboard.press("Control+/");
  const shortcuts = page.getByRole("dialog", { name: "キーボードショートカット" });
  await shortcuts.waitFor();
  await shortcuts.getByRole("searchbox").fill("受信");
  await page.keyboard.press("Escape");
  await shortcuts.waitFor({ state: "hidden" });
  await page.locator("h1").click();
  await page.keyboard.press("g");
  await page.keyboard.press("x");
  await page.waitForURL("**/notifications/");
  await page
    .locator(".notice")
    .filter({ hasText: /リリース資料.*comment/ })
    .first()
    .click();
  await page.locator('.notice-details a[href*="#comment-"]').click();
  await page.locator("#comment-" + comment.id + ":focus").waitFor();
  await page.goto(root + "workspace-views/notified/");
  await page
    .getByRole("link", { name: /リリース資料/ })
    .first()
    .waitFor();
  await page.locator('.view-results button[aria-label="フィルター"]').click();
  await page.locator("[name=target_date]").fill("2026-12-11");
  await page.locator(".view-filters button[type=submit]").click();
  await page.locator(".view-results .project-primary").first().click();
  const form = page.getByRole("dialog");
  await form.locator("[name=view_name]").fill("今週の通知");
  assert.equal(await form.locator("[name=view_due]").inputValue(), "2026-12-11");
  await form.locator("button[type=submit]").click();
  await page.waitForURL(/workspace-views\/[0-9a-f-]{36}\//);
  const saved = page.url();
  await page
    .locator(".view-results")
    .getByRole("link", { name: /リリース資料/ })
    .first()
    .waitFor();
  assert.equal((await a.request.get(saved)).status(), 404);
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(root);
  await page.locator("[data-team-card=updated]").waitFor();
  await shot("dashboard-390");
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
  await page.locator(".bt-quick-create").click();
  await page.getByRole("dialog").locator("[name=name]").waitFor();
  await page.keyboard.press("Escape");
  await page.goto(root);
  await page.getByRole("button", { name: "ヘルプ", exact: true }).click();
  await page.getByRole("button", { name: "キーボードショートカット", exact: true }).click();
  await shortcuts.waitFor();
  await page.keyboard.press("Escape");
  await page.getByRole("button", { name: "ヘルプ", exact: true }).and(page.locator(":focus")).waitFor();
  const roster = await (await a.request.get(projects + "members/")).json();
  await write(a, projects + "members/" + roster.find((row) => row.member.id === person.id).id + "/", "DELETE", {});
  await page.goto(saved);
  await page.locator(".view-results .project-empty").waitFor();
  await page.goto(root);
  await page.locator("[data-team-card=assigned]").getByText("一致する結果がありません").waitFor();
  const forbidden = await page.goto(root + "projects/" + project.id + "/issues/" + work.id + "/");
  assert.ok([403, 404].includes(forbidden.status()));
  await page.locator(".error-page code").waitFor();
  assert.equal(await page.locator(".error-page code").textContent(), forbidden.headers()["x-request-id"]);
  assert.doesNotMatch(await page.locator("body").innerText(), /リリース資料/);
  assert.deepEqual(errors, []);
});
