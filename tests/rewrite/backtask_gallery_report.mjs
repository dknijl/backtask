/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import assert from "node:assert/strict";
import { copyFile, mkdir, readFile, writeFile } from "node:fs/promises";
import { join, resolve } from "node:path";

const [destination, ...sources] = process.argv.slice(2);
assert.ok(destination && sources.length, "Pass an output directory and one or more browser capture directories");
const entries = [];
const engines = new Set();
const widths = [390, 768, 1024, 1440];
let expectedScreens;
for (const source of sources) {
  const rows = JSON.parse(await readFile(join(source, "screens.json"), "utf8"));
  assert.ok(rows.length && rows.every((row) => row.image && !row.failure), "Incomplete capture: " + source);
  const engine = rows[0].engine;
  assert.ok(["chromium", "webkit", "firefox"].includes(engine) && !engines.has(engine));
  const screens = [...new Set(rows.map((row) => row.id))].sort();
  expectedScreens ??= screens;
  assert.deepEqual(screens, expectedScreens, "Screen IDs differ across browsers");
  for (const id of screens) {
    const captured = rows.filter((row) => row.id === id).map((row) => row.width).sort((a, b) => a - b);
    assert.deepEqual(captured, widths, "Incomplete or duplicated capture for " + engine + " " + id);
  }
  engines.add(engine);
  const folder = join(destination, engine);
  await mkdir(folder, { recursive: true });
  for (const row of rows) {
    assert.ok(row.engine === engine && /^[a-z]+-\d+\.png$/u.test(row.image));
    if (resolve(folder) !== resolve(source)) await copyFile(join(source, row.image), join(folder, row.image));
    entries.push({ ...row, image: engine + "/" + row.image });
  }
}
const json = JSON.stringify(entries).replaceAll("<", "\\u003c");
await writeFile(join(destination, "screens.json"), JSON.stringify(entries, null, 2) + "\n");
await writeFile(join(destination, "index.html"), `<!doctype html><html lang="ja"><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><title>Backlog互換モードの画面比較</title>
<style>*{box-sizing:border-box}body{font:15px system-ui,sans-serif;background:#eff3f1;color:#23372e;margin:0}
header{background:#174e40;color:white;padding:14px 18px}h1{margin:0;font-size:20px}main{padding:12px}
nav{display:flex;flex-wrap:wrap;gap:10px;align-items:end}label{display:grid;gap:4px;font-size:12px;max-width:100%}
select,button{max-width:100%;border:1px solid #a6b6ae;border-radius:4px;background:white;color:#19392b;padding:7px;font:inherit}
figure{margin:12px 0}figcaption{font-size:14px;margin-bottom:8px}img{background:white;display:block;max-width:100%;height:auto;border:1px solid #cbd4cf}
@media(max-width:550px){header{padding:10px 12px}nav label:first-child{width:100%}figure{overflow:hidden}}</style>
<header><h1>Backlog互換モードの画面比較</h1></header><main><nav aria-label="画面選択">
<label>画面<select id="scene"></select></label><label>ブラウザー<select id="browser"></select></label><label>表示幅<select id="width"></select></label>
<button id="previous">前へ</button><button id="next">次へ</button></nav><figure><figcaption></figcaption><a id="original"><img alt=""></a></figure></main>
<script>
const rows=${json}, byId=new Map(rows.map(row=>[row.id,row.name])), ids=[...byId.keys()].sort((a,b)=>a.localeCompare(b,'en',{numeric:true}));
const control=id=>document.getElementById(id),scene=control('scene'),browser=control('browser'),width=control('width');
for(const id of ids)scene.add(new Option(id+'　'+byId.get(id),id));
for(const engine of new Set(rows.map(row=>row.engine)))browser.add(new Option(({chromium:'Chromium',webkit:'WebKit',firefox:'Firefox'})[engine],engine));
for(const size of [...new Set(rows.map(row=>row.width))].sort((a,b)=>b-a))width.add(new Option(size+' px',size));
const prefs=new URLSearchParams(location.hash.slice(1));
function selectOr(control,value,fallback){control.value=value;if(!control.value)control.value=fallback}
selectOr(scene,prefs.get('screen'),'I01');selectOr(browser,prefs.get('browser'),'chromium');if(!browser.value)browser.selectedIndex=0;
selectOr(width,prefs.get('width'),'1440');
function draw(){
  const row=rows.find(row=>row.engine===browser.value&&row.width===Number(width.value)&&row.id===scene.value);
  const image=document.querySelector('img'), link=control('original'), caption=document.querySelector('figcaption');
  if(!row){image.hidden=true;link.removeAttribute('href');caption.textContent='この組み合わせの記録はありません。';return}
  image.hidden=false;image.src=row.image;image.width=row.width;image.alt=row.name;link.href=row.image;
  caption.textContent=row.name+' · '+row.width+' × '+row.height+' · ワークスペース管理者';
  location.replace('#'+new URLSearchParams({screen:scene.value,browser:browser.value,width:width.value}));
}
for(const input of [scene,browser,width])input.onchange=draw;
function step(offset){scene.selectedIndex=(scene.selectedIndex+offset+scene.length)%scene.length;draw()}
control('previous').onclick=()=>step(-1);control('next').onclick=()=>step(1);draw();
</script></html>\n`);
console.log(entries.length + " captures across " + engines.size + " browsers");
