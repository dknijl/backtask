import assert from "node:assert/strict";

export async function checkJoin(owner, teammate, slug, origin) {
  const ownerTab = await owner.context().newPage();
  try {
    const location = origin + "/" + slug + "/projects/";
    await ownerTab.goto(location);
    await ownerTab.getByRole("main").getByRole("button", { name: "プロジェクトを追加", exact: true }).click();
    const create = ownerTab.getByRole("dialog");
    await create.locator("[name=name]").fill("Open team project");
    await create.locator("[name=identifier]").fill("OPEN");
    await create.getByRole("button", { name: "プロジェクトを作成", exact: true }).click();
    await ownerTab.locator("dialog[open] footer").getByRole("button",{name:"閉じる",exact:true}).click();
    await ownerTab.getByRole("main").getByRole("link", { name: "Open team project", exact: true }).waitFor();
    await teammate.goto(location);
    const available = teammate.locator("li").filter({ hasText: "Open team project" });
    const joined = teammate.waitForResponse(
      (r) => r.request().method() === "POST" && r.url().endsWith("/projects/invitations/")
    );
    await available.getByRole("button", { name: "参加", exact: true }).click();
    assert.equal((await joined).status(), 201);
    await available.getByRole("link", { name: "Open team project", exact: true }).click();
    await teammate.locator(".issue-surface").getByRole("button", { name: "課題を追加", exact: true }).waitFor();
  } finally {
    await ownerTab.close();
  }
}
