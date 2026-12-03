// Copyright (c) 2023-present Plane Software, Inc. and contributors
// SPDX-License-Identifier: AGPL-3.0-only
import assert from "node:assert/strict";
import {execFileSync} from "node:child_process";
import {readFile, writeFile} from "node:fs/promises";
import {setTimeout as wait} from "node:timers/promises";
import {chromium} from "playwright-core";

const [mode, origin, receipt] = process.argv.slice(2);
assert.ok(["fresh","restored","worker"].includes(mode) && /^http:\/\/127\.0\.0\.1:\d+$/.test(origin) && receipt);
const options = {baseURL:origin, locale:"ja-JP"};
const browser = await chromium.launch({channel:process.env.PLANE_TEST_BROWSER_CHANNEL});
const bytes = Buffer.from("配布版の非公開ファイル\n");
const workspace = "/api/workspaces/package-qa/";
const text = "復元後も読める共同編集";
const password = "Disposable-Native-Release-927!";
async function request(context,path,method="GET",data={},expected=200,action="data"){
  const headers={Accept:"application/json",Origin:origin};
  if(method!=="GET"){
    const url=path.startsWith("/api/instances/admins/")?"/api/instances/admins/csrf/":"/auth/get-csrf-token/";
    const {csrf_token}=await(await context.request.get(url)).json();
    headers["X-CSRF-TOKEN"]=csrf_token;
    if(action==="form") data={...data,csrfmiddlewaretoken:csrf_token};
  }
  const result=await context.request.fetch(path,{method,headers,maxRedirects:0,...(method==="GET"?{}:{[action]:data})});
  assert.equal(result.status(),expected,method+" "+path+" -> "+result.status());
  return result;
}

try {
  let record, session;
  if(mode==="fresh"){
    session=await browser.newContext(options);
    const instance=await(await request(session,"/api/instances/")).json();
    assert.equal(instance.instance.is_setup_done,false,"This test requires a disposable, freshly installed instance.");
    const credentials={email:"release-fixture@example.test", password};
    await request(session,"/api/instances/admins/sign-up/","POST",{...credentials,first_name:"配布"},302,"form");
    await request(session,"/auth/sign-in/","POST",credentials,302,"form");
    await request(session,"/api/workspaces/","POST",{name:"配布試験",slug:"package-qa"},201);
    assert.equal((await (await request(session, workspace + "backtask-mode/")).json()).enabled, true);
    let project;
    for(let i=0;i<50&&!project;i++){
      const list=await(await request(session,workspace+"projects/")).json();
      project=list.find(p=>p.name==="配布試験");
      if(!project)await wait(250);
    }
    assert.ok(project,"the database worker provisioned the starter project");
    const p=await session.newPage();
    await p.goto("/package-qa/projects/"+project.id+"/pages/");
    await p.locator(".collection-bar .project-primary").click();
    await p.getByRole("dialog").locator("[name=document_name]").fill("配布ノート");
    await p.getByRole("dialog").locator("form button").click();
    await p.waitForURL(/\/pages\/[0-9a-f-]{36}\/$/u);
    await p.locator('[data-document-status="saved"]').waitFor();
    const peer=await browser.newContext({...options,storageState:await session.storageState()});
    const other=await peer.newPage();
    await other.goto(p.url());
    await other.locator('[data-document-status="saved"]').waitFor();
    await p.locator(".document-body [contenteditable=true]").click();
    await p.keyboard.insertText(text);
    await other.getByText(text,{exact:true}).waitFor();
    const page=new URL(p.url()).pathname;
    const issue=await(await request(session,workspace+"projects/"+project.id+"/issues/","POST",{name:"保管資料"},201)).json();
    const attachment=workspace+"projects/"+project.id+"/issues/"+issue.id+"/issue-attachments/";
    const file=await(await request(session,attachment,"POST",{asset:{name:"release.txt",mimeType:"text/plain",buffer:bytes}},201,"multipart")).json();
    record={page,issue:workspace+"projects/"+project.id+"/issues/"+issue.id+"/",file:"/api/assets/v2/workspaces/package-qa/projects/"+project.id+"/"+file.id+"/",storage:await session.storageState()};
    await writeFile(receipt,JSON.stringify(record),{mode:0o600,flag:"wx"});
  } else {
    record=JSON.parse(await readFile(receipt,"utf8"));
    session=await browser.newContext({...options,storageState:record.storage});
  }
  assert.equal((await(await request(session,"/api/users/session/")).json()).user.email,"release-fixture@example.test");
  if (mode==="worker") {
    const stack=process.env.PLANE_TEST_SWARM;
    assert.match(stack??"",/^plane-native-[a-f0-9]{12}$/);
    assert.ok(process.env.DOCKER_CONTEXT,"Select the disposable QA Swarm explicitly");
    const service=stack+"_worker";
    const scale=n=>execFileSync("docker",["service","scale","--detach=false",service+"="+n],{stdio:"pipe"});
    const slug="swarm-"+Date.now(), collection="/api/workspaces/"+slug+"/projects/";
    scale(0);
    try {
      await request(session,"/api/workspaces/","POST",{name:"再配信",slug},201);
      assert.equal((await(await request(session,collection)).json()).length,0);
    } finally {scale(1);}
    let projects=[];
    for(let i=0;i<80 && !projects.length;i++){projects=await(await request(session,collection)).json();if(!projects.length)await wait(250);}
    assert.equal(projects.length,1);
    assert.equal(projects[0].name,"再配信");
    console.log("Swarm replacement worker processed a job queued with zero worker replicas");
  }
  assert.equal((await(await request(session,record.issue)).json()).name,"保管資料");
  const grant=await request(session,record.file,"GET",{},302);
  const signed=new URL(grant.headers().location,origin);
  assert.equal(signed.origin,origin);
  assert.deepEqual(await(await request(session,signed.pathname+signed.search)).body(),bytes);
  const anonymous=await browser.newContext(options);
  await request(anonymous,record.file,"GET",{},401);
  const page=await session.newPage();await page.goto(record.page);
  await page.locator(".document-body [contenteditable=true]").getByText(text,{exact:true}).waitFor();
  console.log(mode+" passed: worker seed, authenticated project, protected file bytes and collaborative document");
} finally {await browser.close();}
