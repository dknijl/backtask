<script lang="ts">
  import type {Boot} from "../surface";
  import {apiRequest} from "../auth/client";
  import {label} from "./files";
  import {issueDate} from "../issues/presentation";
  let {archive, slug}:{archive:NonNullable<Boot["archive"]>;slug:string}=$props();
  const base=$derived("/"+encodeURIComponent(slug)+"/projects/"+archive.project+"/");
  const issue=(sequence:number)=>"/"+encodeURIComponent(slug)+"/browse/"+encodeURIComponent(archive.identifier)+"-"+sequence+"/";
  let confirm=$state(false), pending=$state(false), failed=$state(false);
  async function restore(){
    if(pending)return;
    pending=true;failed=false;
    try{await apiRequest("web","/api/workspaces"+base+"archive/","DELETE");location.assign(base)}
    catch{failed=true;pending=false}
  }
</script>
<section class="archive-card">
  <nav><a data-plane-nav href={"/"+encodeURIComponent(slug)+"/projects/archives/"}>{label("アーカイブ済みプロジェクト","Archived projects")}</a></nav>
  <header><h1>{archive.name}</h1><span>{label("アーカイブ済み","Archived")}</span></header>
  <p>{label("アーカイブ日","Archived on")} · {issueDate(archive.date,document.documentElement.lang)}</p>
  {#if archive.mayRestore}
    {#if confirm}<p>{label("このプロジェクトを復元しますか？","Restore this project?")}</p><button disabled={pending} onclick={restore}>{label("復元する","Restore")}</button> <button disabled={pending} onclick={()=>confirm=false}>{label("キャンセル","Cancel")}</button>
    {:else}<button onclick={()=>confirm=true}>{label("プロジェクトを復元","Restore project")}</button>{/if}
  {/if}
  {#if failed}<p role="alert">{label("復元できませんでした。プロジェクトの権限を確認してください。","Could not restore this project. Check your project access.")}</p>{/if}
  {#if archive.issue}
    <h2>{archive.identifier}-{archive.issue.sequence_id} · {archive.issue.name}</h2>
    <p>{archive.issue.state} · {issueDate(archive.issue.target_date,document.documentElement.lang)}</p>
    <div class="description">{archive.issue.description_stripped}</div>
    <a data-plane-nav href={base}>{label("課題一覧に戻る","Back to issues")}</a>
  {:else}
    <h2>{label("課題","Issues")}</h2>
    <ul>{#each archive.items as item (item.id)}<li><a data-plane-nav href={issue(item.sequence_id)}>{archive.identifier}-{item.sequence_id} · {item.name}</a><small>{item.state}</small></li>{:else}<li>{label("課題はありません","No issues")}</li>{/each}</ul>
    <nav>{#if archive.number>1}<a data-plane-nav href={base+"?page="+(archive.number-1)}>{label("前へ","Previous")}</a>{/if} {#if archive.more}<a data-plane-nav href={base+"?page="+(archive.number+1)}>{label("次へ","Next")}</a>{/if}</nav>
  {/if}
</section>
<style>
  .archive-card{max-width:880px;margin:24px auto;padding:0 24px}.archive-card nav{font-size:13px}.archive-card header,.archive-card li{display:flex;align-items:center;gap:12px}.archive-card h1{font-size:24px}.archive-card header span{font-size:12px;border:1px solid var(--border-subtle);border-radius:4px;padding:2px 6px}.archive-card h2{margin-top:24px;font-size:17px}.archive-card ul{list-style:none;padding:0}.archive-card li{justify-content:space-between;padding:10px 2px;border-bottom:1px solid var(--border-subtle)}.archive-card small,.archive-card p{color:var(--txt-secondary)}.archive-card button{color:inherit;border:1px solid var(--border-subtle);border-radius:5px;background:var(--surface-1,transparent);padding:5px 10px;cursor:pointer}.description{white-space:pre-wrap;margin-block:16px}
</style>
