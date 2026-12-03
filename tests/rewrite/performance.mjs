import test from "node:test";
import assert from "node:assert/strict";
import {request as playwright} from "playwright-core";
import {execFileSync} from "node:child_process";
import {stat,writeFile} from "node:fs/promises";
import {cpus,totalmem,platform,release} from "node:os";

test("compare native baseline and compatibility queries on two isolated 10,000-issue projects",async()=>{
  const origin=process.env.PLANE_TEST_FRESH_URL, db=process.env.DB_DATABASE;
  assert.ok(origin && db?.includes("plane-browser-sqlite-"));
  const client=await playwright.newContext({baseURL:origin});
  async function write(path,data,method="POST",auth=false){
    const csrf=(await(await client.get(auth?"/api/instances/admins/csrf/":"/auth/get-csrf-token/")).json()).csrf_token;
    const reply=await client.fetch(path,{method,data:{...data,csrfmiddlewaretoken:csrf},headers:{Origin:origin,"X-CSRFToken":csrf},maxRedirects:0});
    assert.ok(reply.ok()||reply.status()===302,path+" "+reply.status());
    return reply;
  }
  try {
    const user={email:"perf@example.test",password:"Local-Perf-34-Password!",first_name:"検証"};
    await write("/api/instances/admins/sign-up/",user,"POST",true);await write("/auth/sign-in/",user);
    const fixtures=[];
    for(const slug of ["benchmark-a","benchmark-b"]){
      await write("/api/workspaces/",{slug,name:slug});
      const root="/api/workspaces/"+slug+"/";
      assert.equal((await (await client.get(root+"backtask-mode/")).json()).enabled,true);
      const project=await(await write(root+"projects/",{name:"日本語プロジェクト",identifier:"QA"})).json();
      const api=root+"projects/"+project.id+"/";
      await write(api+"issues/",{name:"品質確認 Task 1"});
      await write(api+"wiki/",{title:"仕様書 1",body:"## 初版",tags:[],position:1,visibility:"project"});
      fixtures.push({root,api,id:project.id});
    }
    execFileSync("python3",["tests/rewrite/seed_performance.py",db,...fixtures.map(f=>f.id)]);
    const receipt={os:platform()+" "+release(),cpu:cpus()[0].model,logicalCpus:cpus().length,ramGiB:Math.round(totalmem()/2**30),
      databaseBytes:(await stat(db)).size,workspaces:2,issuesPerProject:10000,wikiPagesPerProject:300,concurrentClients:1,pageSize:50,php:execFileSync("php",["-r","echo PHP_VERSION;"]).toString(),samples:{}};
    // Cross over mode assignments to compare both tenants under both settings.
    for(let cycle=0;cycle<2;cycle++){
      for(const [i,{root}] of fixtures.entries()){
        await write(root+"backtask-mode/",{enabled:i===cycle},"PATCH");
        assert.equal((await (await client.get(root+"backtask-mode/")).json()).enabled,i===cycle);
      }
      for(let round=0;round<17;round++){
        for(const [i,{api,id}] of fixtures.entries()){
          const enabled=i===cycle;
          for(const search of [false,true]){
            const key=(enabled?"compat":"standard")+"-"+(search?"search":"list");
            const url=api+"issues/?per_page=50"+(search?"&"+(enabled?"keyword":"issue_search")+"="+encodeURIComponent("レビュー"):"");
            const start=performance.now(),reply=await client.get(url),body=await reply.body(),page=JSON.parse(body);
            const elapsed=performance.now()-start;
            assert.ok(reply.ok());assert.equal(page.total_count,search?2000:10000);assert.equal(page.results.length,50);
            assert.ok(page.results.every(row=>(row.project_id??row.project)===id));
            const sample=receipt.samples[key]??={firstRequestMs:[],warmMs:[],bytes:0};
            if(!round)sample.firstRequestMs.push(elapsed);else if(round>1)sample.warmMs.push(elapsed);
            sample.bytes=body.length;await reply.dispose();
          }
        }
      }
    }
    for(const sample of Object.values(receipt.samples)){
      const sorted=sample.warmMs.toSorted((a,b)=>a-b);sample.count=sorted.length;
      sample.p50=+sorted[Math.ceil(.5*sorted.length)-1].toFixed(1);sample.p95=+sorted[Math.ceil(.95*sorted.length)-1].toFixed(1);
    }
    if(process.env.PLANE_PERFORMANCE_RECEIPT)await writeFile(process.env.PLANE_PERFORMANCE_RECEIPT,JSON.stringify(receipt,null,2)+"\n");
    for(const [key,value] of Object.entries(receipt.samples)){console.log(key,value.count,"p50",value.p50,"p95",value.p95);assert.ok(value.p95<=500,key)}
  }finally{await client.dispose()}
});
