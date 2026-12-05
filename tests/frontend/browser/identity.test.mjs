import assert from "node:assert/strict";
import test from "node:test";
import { chromium } from "playwright-core";
import { checkIntake } from "./intake.mjs";
import { checkProjectSettings } from "./project-settings.mjs";
import { checkAccountScreens } from "./accounts.mjs";
import { checkSettings } from "./settings.mjs";
import { checkTokens } from "./tokens.mjs";
import { checkArchive } from "./archive.mjs";
import { checkWorkspaces } from "./workspaces.mjs";
import { checkIssues } from "./issues.mjs";
import { checkAttachments } from "./attachments.mjs";
import { checkPublication } from "./space.mjs";
import { checkPlanning } from "./planning.mjs";
import { checkInvitations } from "./invitations.mjs";
import { checkCatalog } from "./catalog.mjs";
import { checkLocalTeam, checkLeaveTeam } from "./team.mjs";
import { checkRecovery } from "./recovery.mjs";

// This flow provisions an administrator on an explicitly supplied fresh fixture.
test("first-admin setup, workspace, project and persisted work item with independent member/admin sessions", async (context) => {
  const origin = process.env.PLANE_TEST_FRESH_URL;
  assert.ok(origin, "Set PLANE_TEST_FRESH_URL to a disposable freshly seeded database and server");
  const browser = await chromium.launch({ channel: process.env.PLANE_TEST_BROWSER_CHANNEL });
  context.after(() => browser.close());
  const session = await browser.newContext();
  const admin = await session.newPage();
  const member = await session.newPage();
  const errors = [];
  for (const tab of [admin, member]) tab.on("pageerror", (error) => errors.push(error.message));

  const email = "native-admin@example.test";
  const password = "Plane-Disposable-Fixture-62!";
  const get = async (path) => {
    const response = await session.request.get(new URL(path, origin).href);
    assert.equal(response.status(), 200, path);
    return response.json();
  };

  assert.equal((await get("/api/instances/")).instance.is_setup_done, false);
  await admin.goto(origin);
  await admin.waitForURL("**/god-mode/");
  await admin.locator("[name=first_name]").fill("Native");
  await admin.locator("[name=last_name]").fill("Admin");
  await admin.locator("[name=company_name]").fill("Plane test");
  await admin.locator("[name=email]").fill(email);
  const weak = "aaaaaaaa";
  const confirmation = admin.locator("input[autocomplete=new-password]").last();
  await admin.locator("[name=password]").fill(weak);
  await confirmation.fill(weak);
  const originalForm = await admin.locator("form").elementHandle();
  await admin.locator("button[type=submit]").click();
  await admin.getByRole("alert").filter({ hasText: "強力なパスワード" }).waitFor();
  assert.ok(await originalForm.evaluate(form => form.isConnected), "validation must retain the mounted form");
  for (const [field, expected] of Object.entries({
    first_name: "Native", last_name: "Admin", company_name: "Plane test", email, password: weak,
  })) assert.equal(await admin.locator(`[name=${field}]`).inputValue(), expected);
  assert.equal(await confirmation.inputValue(), weak);
  await admin.locator("[name=password]").fill(password);
  await admin.locator("input[autocomplete=new-password]").last().fill(password);
  await Promise.all([admin.waitForURL("**/god-mode/general/"), admin.locator("button[type=submit]").click()]);
  await checkSettings(admin, origin);
  const adminUser = (await get("/api/instances/admins/session/")).user;
  assert.equal(adminUser.email, email);
  assert.deepEqual(await get("/api/users/session/"), { is_authenticated: false });

  await member.goto(new URL("/settings/profile?from=test", origin).href);
  assert.equal(new URL(member.url()).searchParams.get("next_path"), "/settings/profile?from=test");
  await member.getByRole("link", { name: "Backtask", exact: true }).waitFor();
  assert.match(await member.title(), / · Backtask$/u);
  await member.locator("[name=email]").fill(email);
  await member.locator("form button").click();
  await member.locator("[name=password]").fill("incorrect-password");
  await member.locator("button[type=submit]").click();
  await member.getByRole("alert").waitFor();
  assert.equal(await member.locator("[name=password]").inputValue(), "incorrect-password");
  assert.equal(new URL(member.url()).searchParams.get("next_path"), "/settings/profile?from=test");
  await member.locator("[name=password]").fill(password);
  await Promise.all([
    member.waitForURL("**/settings/profile?from=test"),
    member.locator("button[type=submit]").click(),
  ]);
  await member.reload();
  const emailField = member.getByRole("main").locator("input[name=email]");
  await emailField.waitFor();
  assert.equal(await emailField.inputValue(), email);
  const profile = member.locator("form:has([name=display_name])");
  await profile.locator("[name=display_name]").fill("チーム管理者");
  await profile.getByRole("button").click();
  await profile.getByRole("status").waitFor();
  await member.reload();
  assert.equal(await profile.locator("[name=display_name]").inputValue(), "チーム管理者");
  const memberSession = await get("/api/users/session/");
  assert.equal(memberSession.user.id, adminUser.id);
  if (process.env.PLANE_TEST_EXTENDED === "1") await checkAccountScreens(browser, origin);
  await member.goto(origin + "/settings/profile/preferences/");
  await member.locator("#theme").selectOption("custom");
  const color = member.locator("input[name=primary]");
  await color.fill("#4a729f");
  const language = member.locator("#language");
  await language.selectOption("en");
  await member.waitForFunction(() => document.documentElement.lang === "en");
  await member.getByRole("heading", {name: "Preferences", exact: true}).waitFor();
  assert.equal(await color.inputValue(), "#4a729f");
  await language.selectOption("ja");
  await member.waitForFunction(() => document.documentElement.lang === "ja");
  assert.equal(await color.inputValue(), "#4a729f");
  await member.goto(origin + "/settings/profile");
  const scope = await checkWorkspaces(member);
  if (process.env.PLANE_TEST_EXTENDED === "1") await checkProjectSettings(member, scope, origin);
  const issue = await checkIssues(member, scope, origin);
  if (process.env.PLANE_TEST_EXTENDED === "1") {
    await member.goto(origin+"/"+scope.slug+"/projects/");
    await member.locator(".plane-command").focus();
    await member.keyboard.press("Control+k");
    const palette = member.getByRole("dialog");
    await palette.getByRole("searchbox").fill(scope.project.identifier+"-"+issue.sequence_id);
    await palette.locator('a[href$="/browse/'+scope.project.identifier+'-'+issue.sequence_id+'/"]').click();
    await member.getByRole("heading",{name:issue.name}).waitFor();
  }
  if (process.env.PLANE_TEST_EXTENDED === "1") await checkTokens(member, scope, issue, origin);
  if (process.env.PLANE_TEST_EXTENDED === "1") await checkArchive(member, scope, origin);
  await checkCatalog(member, scope, issue, origin);
  if (process.env.PLANE_TEST_EXTENDED === "1") await checkIntake(member,scope,origin);
  await admin.goto(origin + "/god-mode/authentication/");
  const openSignup = admin.getByRole("switch", { name: "招待なしでのユーザー登録を許可する" });
  async function toggleRegistration() {
    const response = admin.waitForResponse(
      (r) => r.request().method() === "PATCH" && r.url().includes("/configurations/")
    );
    await openSignup.click();
    assert.ok((await response).ok());
  }
  assert.equal(await openSignup.getAttribute("aria-checked"), "true");
  await toggleRegistration();
  const collaborator = await checkLocalTeam(browser, member, scope, origin);
  await toggleRegistration();
  if (process.env.PLANE_TEST_EXTENDED === "1") {
    await checkAttachments(browser, member, scope, issue, origin);
    await checkPublication(browser, member, scope, origin, collaborator);
    await checkPlanning(member, scope, issue, origin);
    await checkLeaveTeam(browser,member,scope,origin,collaborator);
  }
  if (process.env.PLANE_TEST_MAILPIT_URL) {
    const inbox = process.env.PLANE_TEST_MAILPIT_URL;
    const smtpPort = process.env.PLANE_TEST_SMTP_PORT;
    assert.ok(smtpPort, "Set PLANE_TEST_SMTP_PORT for mail delivery to the test inbox");
    await checkInvitations({ browser, admin, member, origin, slug: scope.slug, inbox, smtpPort });
    await checkRecovery(browser, admin, origin, inbox);
  }
  await member.goto(origin + "/settings/profile");
  await member.locator("[aria-controls=settings-account-menu]").click();
  const loggedOut = member.waitForResponse(response =>
    response.request().method() === "POST" && new URL(response.url()).pathname === "/auth/sign-out/"
  );
  await member.locator("#settings-account-menu").getByRole("button", {name:"サインアウト"}).click();
  assert.equal((await loggedOut).status(), 200);
  await member.locator("form input#member-email").waitFor();
  assert.deepEqual(await get("/api/users/session/"), { is_authenticated: false });
  assert.equal((await get("/api/instances/admins/session/")).user.id, adminUser.id);
  await admin.getByRole("button", { name: "サインアウト" }).click();
  await admin.locator("[name=email]").waitFor();
  assert.deepEqual(await get("/api/instances/admins/session/"), { is_authenticated: false });
  assert.deepEqual(errors, []);
});
