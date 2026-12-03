import assert from "node:assert/strict";

export async function checkProviderSettings(admin, origin) {
  const configUrl = origin + "/api/instances/configurations/";
  const read = async () => Object.fromEntries((await (await admin.request.get(configUrl)).json()).map(row => [row.key, row.value || ""]));
  const config = await read();
  const keys = ["GITHUB_CLIENT_ID","GITHUB_CLIENT_SECRET","GITHUB_ORGANIZATION_ID","IS_GITHUB_ENABLED"];
  const original = Object.fromEntries(keys.map(key => [key,config[key] || ""]));
  async function patch(data) {
    const {csrf_token} = await (await admin.request.get(origin + "/api/instances/admins/csrf/")).json();
    assert.equal((await admin.request.patch(configUrl,{headers:{"X-CSRF-TOKEN":csrf_token},data})).status(),200);
  }
  const viewport = admin.viewportSize();
  try {
    await patch({GITHUB_CLIENT_ID:"fixture-client", GITHUB_CLIENT_SECRET:"fixture-existing", GITHUB_ORGANIZATION_ID:"42", IS_GITHUB_ENABLED:"0"});
    await admin.goto(origin + "/god-mode/authentication/github/");
    const secret = admin.getByLabel("クライアントシークレット");
    assert.equal(await secret.inputValue(),"");
    const form = admin.locator(".provider-columns form"), services = admin.locator(".provider-services");
    const [left, right] = await Promise.all([form.boundingBox(),services.boundingBox()]);
    assert.ok(left.x + left.width <= right.x);
    await admin.context().grantPermissions(["clipboard-read","clipboard-write"],{origin});
    await admin.getByRole("button",{name:/クリップボードにコピー.*リダイレクト/}).click();
    assert.equal(await admin.evaluate(()=>navigator.clipboard.readText()),origin + "/auth/github/callback/");
    await admin.getByLabel("組織 ID").fill("43");
    await admin.getByRole("link",{name:"戻る",exact:true}).click();
    await admin.getByRole("dialog").getByRole("button",{name:"キャンセル"}).click();
    const payload = admin.waitForRequest(req=>req.method()==="PATCH" && req.url()===configUrl);
    await admin.getByRole("button",{name:"変更を保存",exact:true}).click();
    assert.deepEqual((await payload).postDataJSON(),{GITHUB_ORGANIZATION_ID:"43"});
    await admin.getByText("設定を保存しました").waitFor();
    assert.equal((await read()).GITHUB_CLIENT_SECRET,"fixture-existing");
    await secret.fill("fixture-new");
    await admin.getByRole("button",{name:"変更を保存",exact:true}).click();
    await admin.waitForFunction(()=>document.querySelector("input[type=password]").value==="");
    assert.equal((await read()).GITHUB_CLIENT_SECRET,"fixture-new");
    await admin.getByRole("switch",{name:"GitHub 認証"}).click();
    await admin.waitForFunction(()=>document.querySelector(".provider-header [role=switch]").getAttribute("aria-checked")==="true");
    await admin.setViewportSize({width:390,height:780});
    const [top,bottom]=await Promise.all([form.boundingBox(),services.boundingBox()]);
    assert.ok(top.y + top.height <= bottom.y);
    await admin.getByRole("link",{name:"戻る",exact:true}).click();
    await admin.getByRole("switch",{name:"GitHub"}).waitFor();
  } finally {
    await patch(original);
    if(viewport) await admin.setViewportSize(viewport);
  }
}
