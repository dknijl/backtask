// Copyright (c) 2023-present Plane Software, Inc. and contributors
// SPDX-License-Identifier: AGPL-3.0-only
import assert from "node:assert/strict";
import test from "node:test";
import { request } from "playwright-core";

test("legacy multipart uploads, restored keys, copied bytes and revoked personal-key downloads", async(t)=>{
  const origin=process.env.PLANE_TEST_FRESH_URL;
  assert.ok(origin && process.env.PLANE_TEST_SUITE==="assets");
  const member=await request.newContext({baseURL:origin}),api=await request.newContext({baseURL:origin});
  t.after(()=>Promise.all([member.dispose(),api.dispose()]));
  async function write(path,data,{method="POST",admin=false,form=false}={}) {
    const proof=(await(await member.get(admin?"/api/instances/admins/csrf/":"/auth/get-csrf-token/")).json()).csrf_token;
    const result=await member.fetch(path,{method,maxRedirects:0,headers:{Origin:origin,"X-CSRF-TOKEN":proof},...(form?{form:{...data,csrfmiddlewaretoken:proof}}:{data})});
    assert.ok(result.ok()||form&&result.status()===302,path+" "+result.status());
    return result;
  }
  const auth={email:"legacy-file@example.test",password:"Only-Synthetic-File-493!",first_name:"添付"};
  await write("/api/instances/admins/sign-up/",auth,{admin:true,form:true});await write("/auth/sign-in/",auth,{form:true});
  const workspace=await(await write("/api/workspaces/",{name:"資料室",slug:"material"})).json();
  const project=await(await write("/api/workspaces/material/projects/",{name:"共有",identifier:"SHARE"})).json();
  const projectPath="/api/workspaces/material/projects/"+project.id+"/";
  const issue=await(await write(projectPath+"issues/",{name:"資料を登録"})).json(), raw=Buffer.from("独立した添付ファイルの検証\n");
  const csrf=(await(await member.get("/auth/get-csrf-token/")).json()).csrf_token;
  const file={name:"old.txt",mimeType:"text/plain",buffer:raw};
  const old=await member.post("/api/workspaces/material/file-assets/",{headers:{"X-CSRF-TOKEN":csrf},multipart:{asset:file,attributes:JSON.stringify({name:"原稿.txt"})}});
  assert.equal(old.status(),201);const record=await old.json(), keyUrl=new URL(record.asset,origin);
  assert.equal(record.workspace,workspace.id);
  assert.ok((await(await member.get(keyUrl.href)).body()).equals(raw));
  assert.equal((await api.get(keyUrl.href)).status(),401);
  const meta=keyUrl.pathname,look=await(await member.get(meta)).json();assert.equal(look.data[0].id,record.id);
  await write(meta,{}, {method:"DELETE"});assert.equal((await member.get(keyUrl.href)).status(),404);
  await write(meta.replace(/\/$/,"")+"/restore/",{});assert.ok((await(await member.get(keyUrl.href)).body()).equals(raw));
  const dest=await(await write("/api/assets/v2/workspaces/material/duplicate-assets/"+record.id+"/",{project_id:project.id,entity_type:"ISSUE_ATTACHMENT",entity_id:issue.id})).json();
  assert.notEqual(dest.asset_id,record.id);
  const token=await(await write("/api/users/api-tokens/",{label:"fixture"})).json();
  const detail="/api/v1/workspaces/material/projects/"+project.id+"/work-items/"+issue.id+"/attachments/"+dest.asset_id+"/";
  const call=await api.get(detail,{headers:{"X-Api-Key":token.token},maxRedirects:0});assert.equal(call.status(),302);
  const signed=call.headers().location;assert.ok((await(await api.get(signed)).body()).equals(raw));
  await write("/api/users/api-tokens/"+token.id+"/",{}, {method:"DELETE"});
  assert.equal((await api.get(signed)).status(),403);
  await write(projectPath+"issues/"+issue.id+"/issue-attachments/"+dest.asset_id+"/",{}, {method:"DELETE"});
  const again=await member.get("/api/assets/v2/workspaces/material/projects/"+project.id+"/issues/"+issue.id+"/attachments/"+dest.asset_id+"/");
  assert.equal(again.status(),404);assert.ok((await(await member.get(keyUrl.href)).body()).equals(raw));
});
