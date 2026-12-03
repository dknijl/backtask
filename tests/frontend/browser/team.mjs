import { openIssueForm } from "./issue-form.mjs";
import assert from "node:assert/strict";
import { checkExcludedExport, checkExports, checkGuestExport } from "./exports.mjs";
import { checkCatalogPermissions } from "./catalog.mjs";
import { checkWorkspaceLogo } from "./workspace-logo.mjs";
import { checkJoin } from "./join.mjs";
import { checkIssueTeam } from "./comments.mjs";
import { checkPages } from "./pages.mjs";
import { checkViews } from "./views.mjs";
import { randomUUID } from "node:crypto";

export async function checkLocalTeam(browser, owner, { slug, project }, origin) {
  const recipient = "team-" + randomUUID().slice(0, 8) + "@example.test";
  const roster = origin + "/" + slug + "/settings/members/";
  const projectRoster = origin + "/" + slug + "/settings/projects/" + project.id + "/members/";
  const issues = origin + "/" + slug + "/projects/" + project.id + "/issues/";
  await owner.goto(roster);
  await owner.locator("[data-member-add]").click();
  const invite = owner.locator("form:has([name=invite_email])");
  await invite.locator("[name=invite_email]").fill(recipient);
  await invite.locator("[name=role]").selectOption("15");
  await invite.locator("button[type=submit]").click();
  const link = await invite.locator("[name=invitation_link]").inputValue();
  assert.equal(new URL(link).origin, origin);
  assert.match(new URL(link).hash, /^#token=.+/u);
  if (process.env.PLANE_TEST_EXTENDED === "1") {
    const cancelledEmail = "revoke-" + randomUUID().slice(0, 8) + "@example.test";
    await invite.locator("[name=invite_email]").fill(cancelledEmail);
    await invite.getByRole("button", { name: "招待を送信", exact: true }).click();
    const cancelled = invite.locator("[name=invitation_link]");
    await cancelled.waitFor();
    await owner.keyboard.press("Escape");
    const pending = owner.locator("details li").filter({ hasText: cancelledEmail });
    await pending.getByRole("button", { name: "削除", exact: true }).click();
    await pending.getByRole("button", { name: "確認", exact: true }).click();
    await pending.waitFor({ state: "detached" });
    await owner.locator("[data-member-add]").click();
    await cancelled.waitFor({ state: "detached" });
    await owner.keyboard.press("Escape");
  }
  const separate = await browser.newContext();
  try {
    const teammate = await separate.newPage();
    await teammate.goto(link);
    await teammate.getByRole("button", { name: "ログイン" }).click();
    await teammate.locator("[name=email]").fill(recipient);
    await teammate.locator("form button").click();
    const password = "Local-Team-Test-Secret-63!";
    await teammate.locator("[name=password]").fill(password);
    await teammate.locator("input[autocomplete=new-password]").last().fill(password);
    await teammate.locator("button[type=submit]").click();
    await teammate.getByRole("button", { name: "承諾して参加" }).click();
    await teammate.waitForURL("**/" + slug + "/projects/");
    const person = (await (await separate.request.get(origin + "/api/users/session/")).json()).user;
    const api = origin + "/api/workspaces/" + slug + "/projects/" + project.id + "/issues/";
    assert.ok([403, 404].includes((await separate.request.get(api)).status()));

    if (process.env.PLANE_TEST_EXTENDED === "1") {
      await checkJoin(owner, teammate, slug, origin);
      await checkExcludedExport(teammate, { slug, project }, origin);
    }
    await checkWorkspaceLogo(owner, teammate, slug, origin);
    await owner.goto(projectRoster);
    await owner.locator("[data-member-add]").click();
    const add = owner.locator("form:has([name=member_id])");
    await add.locator("[name=member_id]").selectOption(person.id);
    await add.getByRole("button", { name: "メンバーを追加", exact: true }).click();
    const row = owner.locator(".member-row").filter({ hasText: recipient });
    await row.waitFor();
    await checkCatalogPermissions(owner, teammate, row, { slug, project }, origin);
    await teammate.goto(issues);
    const name = "第二のメンバーが作成した課題";
    const form = await openIssueForm(teammate);
    await form.locator("[name=name]").fill(name);
    await form.locator("button[type=submit]").click();
    const createdIssue = teammate.getByRole("link").filter({ hasText: name });
    await createdIssue.waitFor();
    const commentScope = await checkIssueTeam(owner, teammate, createdIssue, person.id);
    let savedView, memberExport;
    if (process.env.PLANE_TEST_EXTENDED === "1") {
      memberExport = await checkExports(owner, teammate, { slug, project }, origin, name);
      savedView = await checkViews(owner, teammate, slug, origin, name);
      const writer = await owner.context().newPage();
      try {
        await checkPages(writer, { slug, project }, origin, teammate);
      } finally {
        await writer.close();
      }
    }
    await row.getByRole("button", { name: "削除", exact: true }).click();
    await row.getByRole("button", { name: "確認", exact: true }).click();
    await row.waitFor({ state: "detached" });
    assert.ok([403, 404].includes((await separate.request.get(api)).status()));

    if (process.env.PLANE_TEST_EXTENDED === "1") {
      assert.equal((await separate.request.get(memberExport)).status(), 403);
      const ownHistory = await (
        await separate.request.get(origin + "/api/workspaces/" + slug + "/export-issues/?per_page=10&cursor=10:0:0")
      ).json();
      const owned = ownHistory.results.find((entry) => memberExport.includes(entry.id));
      assert.equal(owned.status, "completed");
      assert.equal(owned.url, null);
      const filtered = await separate.request.get(
        origin + "/api/workspaces/" + slug + "/views/" + savedView + "/issues/"
      );
      assert.equal(filtered.status(), 200);
      assert.ok(!(await filtered.json()).results.some((item) => item.name === name));
      // A live revocation may already have disabled the editor before the next input.
      await teammate.locator(".document-body").evaluate(body=>{
        const field=body.querySelector('[contenteditable="true"]');
        if(field){field.focus();document.execCommand("insertText",false,"revoked writer")}
      });
      await teammate.locator('[data-document-status="unavailable"]').waitFor();
      const pageId=new URL(teammate.url()).pathname.split("/").filter(Boolean).at(-1);
      const latest=await owner.request.get(origin+"/api/workspaces/"+slug+"/projects/"+project.id+"/pages/"+pageId+"/");
      assert.ok(latest.ok());assert.ok(!(await latest.json()).description_html.includes("revoked writer"));
    }
    assert.ok([403, 404].includes((await separate.request.get(commentScope.comments)).status()));
    assert.ok([403, 404].includes((await teammate.goto(commentScope.detail)).status()));
    await owner.goto(roster);
    const wsMember = owner.locator(".member-row").filter({ hasText: recipient });
    await wsMember.getByRole("button", { name: "削除", exact: true }).click();
    const revoked = owner.waitForResponse((r) => r.request().method() === "DELETE" && r.url().includes("/members/"));
    await wsMember.getByRole("button", { name: "確認", exact: true }).click();
    assert.equal((await revoked).status(), 204);
    if (savedView)
      assert.equal(
        (await separate.request.get(origin + "/api/workspaces/" + slug + "/views/" + savedView + "/")).status(),
        403
      );
    await wsMember.waitFor({ state: "detached" });
    await owner.locator("[data-member-add]").click();
    await owner.locator("dialog[open] .existing-member").click();
    const addExisting = owner.locator("form:has([name=member_email])");
    await addExisting.locator("[name=member_email]").fill(recipient);
    await addExisting.getByRole("button", { name: "メンバーを追加", exact: true }).click();
    await wsMember.waitFor();
    assert.equal((await separate.request.get(origin + "/api/workspaces/" + slug + "/projects/")).status(), 200);
    if (process.env.PLANE_TEST_EXTENDED === "1")
      await checkGuestExport(owner, teammate, wsMember, { slug, project }, origin);
    return { email:recipient,password,webSession:await separate.storageState() };
  } finally {
    await separate.close();
  }
}
export async function checkLeaveTeam(browser, owner, {slug}, origin, collaborator) {
  const session=await browser.newContext({storageState:collaborator.webSession});
  try {
    const page=await session.newPage();
    await page.goto(origin+"/"+slug+"/settings/members/");
    const row = page.locator(".member-row").filter({hasText:collaborator.email});
    await row.getByRole("button").click();
    const dialog = page.getByRole("dialog");
    const input = dialog.locator("[name=leave_confirmation]");
    const confirm = dialog.getByRole("button",{name:"確認",exact:true});
    assert.ok(await confirm.isDisabled());
    const name = (await (await owner.request.get(origin+"/api/workspaces/"+slug+"/")).json()).name;
    await input.fill(name);
    const left = page.waitForResponse(r=>r.request().method()==="POST" && r.url().endsWith("/members/leave/"));
    await confirm.click();
    assert.equal((await left).status(),204);
    assert.equal((await session.request.get(origin+"/api/workspaces/"+slug+"/projects/")).status(),403);
    assert.equal((await owner.request.get(origin+"/api/workspaces/"+slug+"/projects/")).status(),200);
  } finally {await session.close()}
}
