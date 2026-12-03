<script lang="ts">
  import {apiRequest} from "../auth/client";
  import {t} from "../surface";
  import WikiDiff from "./WikiDiff.svelte";
  import type {WikiPage,WikiVersion} from "./wiki";
  let {page,base,changed}:{page:WikiPage;base:string;changed:()=>void}=$props();
  let left=$state(0),right=$state(0),confirm=$state(false),busy=$state(false),failed=$state(false);
  const versions=$derived(apiRequest("web",base+page.id+"/versions/") as Promise<WikiVersion[]>);
  async function restore(version:number){if(busy)return;busy=true;failed=false;
    try{await apiRequest("web",base+page.id+"/versions/"+version+"/restore/","POST",{base_version:page.version});changed()}catch{failed=true}finally{busy=false;confirm=false}}
  function snapshot(item:WikiVersion){return [item.title,item.tags.join(", "),item.visibility,item.parent_id??"",String(item.position),"",item.body].join("\n")}
</script>
<section class="wiki-history"><h2>{t("page_navigation_pane.tabs.info.version_history.label")}</h2>
  {#await versions}<p role="status">{t("loading")}</p>{:then list}
    {@const sorted=list.toSorted((a,b)=>b.version-a.version)}
    {@const a=sorted.find(v=>v.version===left) ?? sorted[1] ?? sorted[0]}
    {@const b=sorted.find(v=>v.version===right) ?? sorted[0]}
    {#if a && b}<div class="wiki-history-compare"><label>{t("project_wiki.compare_from")}<select name="wiki_version_from" value={a.version} onchange={e=>{left=Number(e.currentTarget.value);confirm=false}}>{#each sorted as v}<option value={v.version}>v{v.version} · {new Date(v.created_at).toLocaleString(document.documentElement.lang)} · {v.created_by?.display_name} · {v.title}</option>{/each}</select></label>
    <label>{t("project_wiki.compare_to")}<select name="wiki_version_to" value={b.version} onchange={e=>right=Number(e.currentTarget.value)}>{#each sorted as v}<option value={v.version}>v{v.version} · {new Date(v.created_at).toLocaleString(document.documentElement.lang)} · {v.created_by?.display_name} · {v.title}</option>{/each}</select></label></div>
    <WikiDiff before={snapshot(a)} after={snapshot(b)}/>
    {#if page.may_edit && a.version!==page.version}<button class="quiet" onclick={()=>confirm=!confirm}>{t("restore")} · v{a.version}</button>{/if}
    {#if confirm}<button class="project-primary" disabled={busy} onclick={()=>restore(a.version)}>{t("confirm")}</button><button onclick={()=>confirm=false}>{t("cancel")}</button>{/if}
    {/if}
  {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}
  {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
</section>
