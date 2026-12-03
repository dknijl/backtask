<script lang="ts">
  import DocumentPreviewButton from "../assets/DocumentPreviewButton.svelte";
  import Icon from "./Icon.svelte";
  import { t } from "../surface";
  type Row={id:string;name:string;sequence_id?:number;project_id?:string;project_ids?:string[];project__identifier?:string;slug?:string;url?:string;preview_url?:string;download_url?:string;snippet?:string;identifier?:string};
  type Kind="issue"|"project"|"page"|"cycle"|"module"|"intake"|"issue_view"|"workspace"|"file";
  type Results=Partial<Record<Kind,Row[]>>;
  const kinds:Record<Kind,[string,string]>={issue:["sidebar.work_items","WorkItems"],file:["attachments","Archive"],project:["projects","Projects"],page:["pages","Pages"],cycle:["cycles","Cycles"],module:["modules","Module"],issue_view:["views","Views"],intake:["sidebar.intake","Intake"],workspace:["workspaces","Workspace"]};
  let {base,term}:{base:string;term:string}=$props();
  let results=$state<Results>({}),busy=$state(false),failed=$state(false),revision=$state(0);
  $effect(()=>{
    const text=term.trim(),root=base;
    void revision;results={};failed=false;busy=Boolean(text&&root);
    if(!text||!root)return;
    const controller=new AbortController();
    const timer=setTimeout(async()=>{
      try{
        const params=new URLSearchParams({search:text,workspace_search:"true"});
        const res=await fetch("/api/workspaces"+root+"/search/?"+params,{signal:controller.signal,headers:{Accept:"application/json"}});
        if(!res.ok)throw new Error(String(res.status));
        const data=await res.json();
        if(!controller.signal.aborted)results=data.results;
      }catch{if(!controller.signal.aborted)failed=true}finally{if(!controller.signal.aborted)busy=false}
    },140);
    return ()=>{clearTimeout(timer);controller.abort()};
  });
  function target(kind:Kind,row:Row){
    const id=encodeURIComponent(row.id);
    const prefix=base+"/projects/"+encodeURIComponent(row.project_id??row.project_ids?.[0]??row.id);
    switch(kind){
      case "file":return row.url;
      case "workspace":return "/"+encodeURIComponent(row.slug!)+"/";
      case "project":return prefix+"/";
      case "issue":return base+"/browse/"+encodeURIComponent(row.project__identifier+"-"+row.sequence_id)+"/";
      case "intake":return prefix+"/intake/?inboxIssueId="+id;
      default:return prefix+"/"+({issue_view:"views",cycle:"cycles",module:"modules",page:"pages"}[kind])+"/"+id+"/";
    }
  }
</script>
{#if busy}<p role="status">{t("loading")}</p>
{:else if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button class="secondary" onclick={()=>revision++}>{t("common.retry")}</button>
{:else}
  {#each Object.keys(kinds) as key}{@const kind=key as Kind}{@const rows=results[kind]??[]}
    {#if rows.length}<section class="command-group"><h2>{t(kinds[kind][0])}</h2>{#each rows as row (row.id)}<div class="search-result-row"><a data-plane-nav href={target(kind,row)}><Icon name={kinds[kind][1]}/>{#if row.sequence_id}<small>{row.project__identifier}-{row.sequence_id}</small>{/if}
      {#if kind==="file"}<span class="file-result"><strong>{row.name}</strong><small>{row.identifier}{row.snippet ? " · "+row.snippet : ""}</small></span>{:else}<span>{row.name}</span>{/if}
    </a>
    {#if kind==="file" && row.preview_url && row.download_url}
      <DocumentPreviewButton name={row.name} href={row.preview_url} downloadHref={row.download_url}/>
    {/if}</div>{/each}</section>{/if}
  {/each}
  {#if term.trim() && !Object.values(results).some(r=>r.length)}<p>{t("common.search.no_results.title")}</p>{/if}
{/if}
<style>
  .search-result-row{display:flex;align-items:center;gap:.4rem}.search-result-row>a{flex:1;min-width:0}
  .file-result{min-width:0;display:grid;gap:2px}
  .file-result strong,.file-result small{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .file-result small{color:var(--txt-secondary)}
</style>
