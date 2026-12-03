import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { createHmac } from "node:crypto";
import { once } from "node:events";
import { createServer } from "node:http";
import { setTimeout as delay } from "node:timers/promises";
import test from "node:test";
import { chromium } from "playwright-core";

test("real loopback SMTP with private attachments and signed project webhook delivery", async(t)=>{
  const origin=process.env.PLANE_TEST_FRESH_URL, email="integration@example.test", received=[];
  assert.ok(process.env.PLANE_TEST_SUITE==="integrations" && origin);
  const receiver=createServer(async(req,res)=>{const chunks=[];for await(const chunk of req)chunks.push(chunk);
    received.push({data:Buffer.concat(chunks),signature:req.headers["x-plane-signature"]});res.writeHead(204).end();});
  receiver.listen(0,"127.0.0.1");await once(receiver,"listening");t.after(()=>new Promise(resolve=>receiver.close(resolve)));
  const browser=await chromium.launch({channel:process.env.PLANE_TEST_BROWSER_CHANNEL});t.after(()=>browser.close());
  const context=await browser.newContext({locale:"ja-JP"}), page=await context.newPage(), request=context.request, errors=[];
  page.on("pageerror",e=>errors.push(e.message));
  const url=p=>new URL(p,origin).href;
  async function write(path,data,method="POST",guard="web",form=false){
    const csrf=(await(await request.get(url(guard==="admin"?"/api/instances/admins/csrf/":"/auth/get-csrf-token/"))).json()).csrf_token;
    const r=await request.fetch(url(path),{method,maxRedirects:0,...form?{form:{...data,csrfmiddlewaretoken:csrf}}:{data},headers:{Origin:origin,"X-CSRF-TOKEN":csrf}});
    assert.ok(r.ok()||form&&r.status()===302,path+" "+r.status());return r;
  }
  const account={email,password:"Studio-Local-Secret-48!"};
  await write("/api/instances/admins/sign-up/",{...account,first_name:"検証"},"POST","admin",true);
  await write("/auth/sign-in/",account,"POST","web",true);
  await write("/api/workspaces/",{slug:"help",name:"サポート"});
  const project=await(await write("/api/workspaces/help/projects/",{name:"受付",identifier:"HELP"})).json();
  const personal=await(await write("/api/users/api-tokens/",{label:"SMTP fixture"})).json();
  await page.goto(url("/help/settings/projects/"+project.id+"/integrations/"));
  const root=page.locator(".bt-integrations");
  await root.getByRole("button",{name:"アドレスを追加"}).click();
  await root.getByLabel("設定名").fill("制作チーム受付");await root.getByLabel(email).check();
  await root.getByRole("button",{name:"保存",exact:true}).click();
  const address=await root.getByLabel("登録用メールアドレス").inputValue();
  function submit(key=personal.token,to=address,from=email){
    const child=spawnSync("python3",["tests/Runtime/inbound_client.py"],{encoding:"utf8",input:JSON.stringify({port:process.env.PLANE_INBOUND_SMTP_PORT,address:to,sender:email,token:key,from_header:from})});
    assert.equal(child.status,0,child.stderr);return child.stdout.trim();
  }
  assert.match(submit("invalid"),/^535/);
  assert.match(submit(personal.token,address,"other@example.test"),/^550 .*sender_mismatch/);
  assert.match(submit(),/^250 .*accepted/);assert.match(submit(),/^250 .*duplicate/);
  await root.getByRole("button",{name:"受理ログ"}).click();
  const history=root.getByRole("list",{name:"受理ログ"});await history.getByText("再送・登録済み",{exact:false}).waitFor();
  const issue=(await history.getByRole("link",{name:"課題を開く"}).first().getAttribute("href")).split("/").filter(Boolean).at(-1);
  const attachmentBase="/api/assets/v2/workspaces/help/projects/"+project.id+"/issues/"+issue+"/attachments/";
  const files=await(await request.get(url(attachmentBase))).json();assert.equal(files.length,1);assert.equal(files[0].attributes.name,"手順.txt");
  assert.equal((await(await request.get(url(files[0].asset_url))).body()).toString(),"合成資料");
  page.once("dialog",d=>d.accept());
  await root.getByRole("button",{name:"再発行"}).click();
  await page.waitForFunction(old=>document.querySelector(".bt-integrations article input")?.value!==old,address);
  assert.match(submit(personal.token,address),/^550/);
  await root.getByRole("button",{name:"Webhook",exact:true}).click();await root.getByRole("button",{name:"Webhookを追加"}).click();
  await root.getByLabel("送信先URL",{exact:true}).fill("http://127.0.0.1:"+receiver.address().port+"/private-fixture-path");
  await root.getByRole("button",{name:"保存",exact:true}).click();
  const secret=await root.getByLabel("署名シークレット",{exact:false}).inputValue();assert.ok(secret);
  await root.getByRole("button",{name:"テスト配信"}).click();
  for(let i=0;i<60&&!received.length;i++)await delay(100);
  assert.equal(received.length,1);assert.equal(JSON.parse(received[0].data).event,"ping");
  assert.equal(received[0].signature,createHmac("sha256",secret).update(received[0].data).digest("hex"));
  await root.getByRole("button",{name:"配信履歴",exact:true}).click();await root.getByText(/HTTP 204/).waitFor();
  await page.reload();await root.getByRole("button",{name:"Webhook",exact:true}).click();
  assert.equal(await root.getByLabel("署名シークレット",{exact:false}).count(),0);
  assert.ok(!(await root.innerText()).includes("private-fixture-path"));
  await root.getByRole("button",{name:"無効化"}).click();await root.getByRole("button",{name:"有効化"}).waitFor();
  assert.deepEqual(errors,[]);
});
