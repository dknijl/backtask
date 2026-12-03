// Copyright (c) 2023-present Plane Software, Inc. and contributors
// SPDX-License-Identifier: AGPL-3.0-only

import assert from "node:assert/strict";
import {execFileSync} from "node:child_process";
import test from "node:test";
import {setTimeout as delay} from "node:timers/promises";
import {chromium} from "playwright-core";

test("organization defaults, member roles, personal mail frequency, actual SMTP and project retirement",async t=>{
  const origin=process.env.PLANE_TEST_FRESH_URL;
  assert.ok(origin && process.env.PLANE_TEST_SUITE==="administration");
  const browser=await chromium.launch({channel:process.env.PLANE_TEST_BROWSER_CHANNEL});
  t.after(()=>browser.close());
  const profile={baseURL:origin,locale:"ja-JP",viewport:{width:1440,height:900}};
  const admin=await browser.newContext(profile),member=await browser.newContext(profile),guest=await browser.newContext(profile);
  async function call(context,path,method="GET",data={},expected=200,form=false) {
    const headers={Accept:"application/json",Origin:origin};
    if(method!=="GET") {
      const token=(await(await context.request.get(path.startsWith("/api/instances/admins/")?"/api/instances/admins/csrf/":"/auth/get-csrf-token/")).json()).csrf_token;
      headers["X-CSRF-TOKEN"]=token; if(form) data={...data,csrfmiddlewaretoken:token};
    }
    const result=await context.request.fetch(path,{method,headers,maxRedirects:0,...(method==="GET"?{}:form?{form:data}:{data})});
    assert.equal(result.status(),expected,path+" "+result.status()+" "+(result.status()>=400?(await result.text()).slice(0,140):""));
    return result;
  }
  async function select(page,name,value,url) {
    const wait=page.waitForResponse(r=>r.url().endsWith(url) && r.request().method()==="PATCH");
    await page.locator(name).selectOption(value);
    assert.ok((await wait).ok(),url);
  }
  const password="Browser-Admin-Only-Test-46!";
  const owner={email:"organizer@example.test",password},writer={email:"editor@example.test",password},visitor={email:"guest@example.test",password};
  await call(admin,"/api/instances/admins/sign-up/","POST",{...owner,first_name:"管理"},302,true);
  await call(admin,"/auth/sign-in/","POST",owner,302,true);
  await call(member,"/auth/sign-up/","POST",writer,302,true);
  await call(guest,"/auth/sign-up/","POST",visitor,302,true);
  const base="/api/workspaces/team-ops/",shell="/team-ops/";
  await call(admin,"/api/workspaces/","POST",{slug:"team-ops",name:"管理チーム"},201);
  const page=await admin.newPage(),m=await member.newPage();
  await page.goto(shell+"settings/");
  await page.locator("[name=default_language]").waitFor();
  await select(page,"[name=project_creation_role]","20","backtask-preferences/");
  await select(page,"[name=default_language]","en","backtask-preferences/");
  await select(page,"[name=text_format]","backlog","backtask-preferences/");
  await page.reload();
  assert.equal(await page.locator("[name=project_creation_role]").inputValue(),"20");
  const person=(await(await call(member,"/api/users/session/")).json()).user;
  const invited=(await(await call(guest,"/api/users/session/")).json()).user;
  await call(admin,base+"members/","POST",{email:writer.email,role:15},201);
  await call(admin,base+"members/","POST",{email:visitor.email,role:5},201);
  assert.equal((await(await call(member,"/api/users/me/profile/")).json()).language,"en");
  const project=await(await call(admin,base+"projects/","POST",{name:"会場運営",identifier:"OPS"},201)).json();
  const path=base+"projects/"+project.id+"/";
  for (const [user,role] of [[person,15],[invited,5]]) await call(admin,path+"members/","POST",{members:[{member_id:user.id,role}]},201);
  await call(member,base+"projects/","POST",{name:"不可",identifier:"DENY"},403);
  await call(guest,base+"projects/","POST",{name:"不可",identifier:"DENY"},403);
  await m.goto(shell+"projects/");await m.locator(".directory-toolbar").waitFor();
  assert.equal(await m.locator("button.directory-create").count(),0);
  await m.goto("/settings/profile/notifications/");
  await select(m,"#digest-frequency","1440","notification-preferences/");
  const item=await(await call(admin,path+"issues/","POST",{name:"会場案内"},201)).json();
  const issue=path+"issues/"+item.id+"/";
  await call(admin,issue,"PATCH",{assignee_ids:[person.id]},204);
  const inbox=base+"users/notifications/";
  assert.ok((await(await call(member,inbox+"unread/")).json()).total_unread_notifications_count>=1);
  const run=()=>execFileSync(process.env.PHP_BINARY||"php",["artisan","plane:publish-issue-digests"],{env:process.env,stdio:"pipe"});
  run();
  const messages=async()=> (await(await fetch(process.env.PLANE_TEST_INBOX+"/api/v1/messages")).json()).messages;
  const matching=async()=> (await messages()).filter(x=>x.Subject.includes("会場案内") && x.To.some(y=>y.Address===writer.email));
  assert.equal((await matching()).length,0);
  await call(member,inbox+"mark-all-read/","POST",{},200);
  await select(m,"#digest-frequency","5","notification-preferences/");
  run();
  let receipt;
  for(let i=0;i<60&&!receipt;i++){receipt=(await matching())[0];if(!receipt)await delay(200);}
  assert.ok(receipt,"managed queue worker delivered issue digest to the configured SMTP mailbox");
  const message=await(await fetch(process.env.PLANE_TEST_INBOX+"/api/v1/message/"+receipt.ID)).json();
  assert.ok(message.Text.includes("/settings/profile/notifications/") && message.Text.includes(item.id));
  await m.reload();assert.equal(await m.locator("#digest-frequency").inputValue(),"5");
  await m.setViewportSize({width:390,height:844});
  assert.ok(await m.locator('#digest-frequency').isVisible());
  await m.goto("/settings/profile/api-tokens/");
  await m.locator(".token-settings .settings-title button").click();
  await m.locator("dialog[open] [name=token_label]").fill("組織試験");
  await m.locator("dialog[open] form button").last().click();
  const personal=await m.locator("[name=issued_token]").inputValue();
  const used=await member.request.get("/api/v1/users/me/",{headers:{"X-Api-Key":personal}});assert.equal(used.status(),200);
  await m.reload();const list=await(await call(member,"/api/users/api-tokens/")).json();
  const key=list.find(x=>x.label==="組織試験");assert.ok(key.last_used && !key.token);
  assert.equal(await m.locator("[name=issued_token]").count(),0);
  await call(member,"/api/users/api-tokens/"+key.id+"/","DELETE",{},204);
  assert.equal((await member.request.get("/api/v1/users/me/",{headers:{"X-Api-Key":personal}})).status(),403);
  await call(admin,path+"members/leave/","POST",{},400);
  const records=await(await call(admin,path+"members/")).json();
  const memberRow=records.find(u=>u.member.id===person.id);
  await call(admin,path+"members/"+memberRow.id+"/","PATCH",{role:20});
  const vrow=records.find(u=>u.member.id===invited.id);
  await call(member,path+"members/"+vrow.id+"/","PATCH",{role:15},400);
  await call(guest,path+"members/leave/","POST",{},204);
  await call(guest,path+"issues/","GET",{},403);
  await call(guest,base+"members/leave/","POST",{},204);
  await page.goto(shell+"profile/"+invited.id+"/");
  await page.getByRole("heading",{name:"退会したメンバー"}).waitFor();
  assert.equal(await page.getByText(visitor.email,{exact:true}).count(),0);
  await call(admin,base+"members/","POST",{email:visitor.email,role:5},201);
  await call(guest,path+"issues/","GET",{},403);
  await page.goto(shell+"settings/projects/");
  assert.equal(new URL(page.url()).pathname,shell+"settings/projects/");
  await page.locator(".directory-toolbar button[aria-expanded]").click();
  await page.locator("#project-search").fill(project.identifier);
  await page.locator(".project-summary h2").getByRole("link",{name:project.name,exact:true}).click();
  await page.waitForURL(url=>url.pathname===shell+"settings/projects/"+project.id+"/");
  await select(page,"[name=text_format]","markdown","text-format/");
  const deleteRow=page.locator(".settings-row.lifecycle").last();
  await deleteRow.getByRole("button").click();
  const dialog=page.locator("dialog[open]");
  await dialog.getByText("課題",{exact:true}).waitFor();
  const submit=dialog.locator("form button").last();
  assert.equal(await submit.isDisabled(),true);
  await dialog.locator("input").fill(project.name);
  await submit.click();
  await page.waitForURL(url=>url.pathname===shell+"projects/");
  const audit=await(await call(admin,base+"backtask-operations/audit/?action=project.deleted")).json();
  assert.equal(audit.data[0].target_id,project.id);
});
