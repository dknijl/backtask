import assert from "node:assert/strict";
import { randomUUID } from "node:crypto";

export async function usePlaneDashboard(page, slug) {
  const origin = new URL(page.url()).origin;
  const csrf = await (await page.request.get(origin + "/auth/get-csrf-token/")).json();
  const mode = await page.request.patch(origin + "/api/workspaces/" + slug + "/backtask-mode/", {
    data: { enabled: false },
    headers: { "X-CSRFToken": csrf.csrf_token, Origin: origin },
  });
  assert.equal(mode.status(), 200);
  assert.equal((await mode.json()).enabled, false);
  await page.reload();
  await page.locator(".plane-shell:not(.backtask)").waitFor();
}

export async function checkWorkspaces(member) {
  const slug = "native-" + randomUUID().slice(0, 8);
  await member.evaluate(() => {
    window.nativeNavigationTest = 1;
  });
  await member.getByRole("link", { name: "ワークスペースを作成", exact: true }).click();
  await member.locator("input[name=name]").fill("Native workspace");
  assert.equal(await member.evaluate(() => window.nativeNavigationTest), 1);
  await member.locator("[name=slug]").fill(slug);
  await member.locator("[name=organization_size]").selectOption("2-10");
  await Promise.all([member.waitForURL("**/" + slug + "/"), member.locator("button[type=submit]").click()]);
  await usePlaneDashboard(member, slug);
  await member.getByRole("button",{name:"No thanks, I will explore it myself"}).click();
  await member.locator("dialog.tour[open]").waitFor({state:"hidden"});
  await member.locator('aside a[href="/'+slug+'/projects/"]').first().click();
  await member.getByRole("main").getByRole("button", {name:"プロジェクトを追加", exact:true}).click();
  await member.locator("[name=name]").fill("Native project");
  await member.locator("[name=identifier]").fill("NPT");
  const response = member.waitForResponse((r) => r.url().endsWith("/projects/") && r.request().method() === "POST");
  await member.getByRole("dialog").getByRole("button", { name: "プロジェクトを作成", exact: true }).click();
  const item = await response;
  assert.equal(item.status(), 201);
  const project = await item.json();
  const features=member.locator("dialog[open] .feature-list");
  await features.waitFor();
  if(process.env.PLANE_TEST_EXTENDED==="1") {
    for(const key of ["cycle_view","module_view"]){
      const flag=features.locator("[name="+key+"]");
      if(!(await flag.isChecked())){
        const saved=member.waitForResponse(r=>r.url().includes(project.id) && r.request().method()==="PATCH");
        await flag.check(); assert.ok((await saved).ok());
      }
    }
  }
  await member.locator("dialog[open] footer").getByRole("button",{name:"閉じる",exact:true}).click();
  await member.getByRole("main").getByRole("link", { name: "Native project" }).waitFor();
  await member.reload();
  await member.getByRole("main").getByRole("link", { name: "Native project" }).waitFor();
  if (process.env.PLANE_TEST_EXTENDED === "1") {
    const row = member.locator("li").filter({ has: member.getByRole("link", { name: project.name, exact: true }) });
    await row.getByRole("link",{name:"設定",exact:true}).click();
    const settings = member.locator("form:has([name=project_network])");
    await settings.locator("[name=project_network]").selectOption("0");
    const updated = member.waitForResponse((r) => r.request().method() === "PATCH" && r.url().includes(project.id));
    await settings.getByRole("button", { name: "変更を保存", exact: true }).click();
    const updateResult = await updated;
    assert.equal(updateResult.status(), 200, updateResult.ok() ? "" : (await updateResult.text()).slice(0, 500));
    await member.reload();

    assert.equal(await settings.locator("[name=project_network]").inputValue(), "0");
    await settings.locator("[name=project_network]").selectOption("2");
    const restored = member.waitForResponse((r) => r.request().method() === "PATCH" && r.url().includes(project.id));
    await settings.getByRole("button", { name: "変更を保存", exact: true }).click();
    assert.ok((await restored).ok());
  }
  assert.equal(project.identifier, "NPT");
  return { slug, project };
}
