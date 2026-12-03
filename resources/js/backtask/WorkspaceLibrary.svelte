<script lang="ts">
  import DocumentPreviewButton from "../assets/DocumentPreviewButton.svelte";
  import {apiRequest} from "../auth/client";
  import {t} from "../surface";
  import {bt} from "./text";
  import {sections,ganttBounds,highlights,type Library,type LibraryItem,type LibrarySection,type LibraryKind} from "./library";
  let {slug,section}:{slug:string;section:LibrarySection}=$props();
  const ui=$derived("/"+encodeURIComponent(slug)+"/backtask/"),api=$derived("/api/workspaces/"+encodeURIComponent(slug)+"/");
  const initial=new URLSearchParams(location.search);
  let current=$state(initial),query=$state(initial.get("q")??""),project=$state(initial.get("project")??"");
  let revision=$state(0),working=$state(false),failed=$state(false),memo=$state(""),noting=$state("");
  const label=(s:LibrarySection)=>s==="recent"?t("project_wiki.recent"):s==="favorites"?t("favorites"):bt(s==="search"?"librarySearch":s==="watching"?"watchList":"crossGantt");
  const caption=(k:LibraryKind)=>bt(({issue:"issues",project:"projects",page:"docs",file:"files",wiki:"wiki"} as const)[k]);
  const choices=$derived((section==="gantt"?[]:section==="watching"?["issue","wiki"]:section==="search"?["issue","wiki","page","file","project"]:["project","issue","wiki","page"]) as LibraryKind[]);
  function path(k:LibrarySection,changes:Record<string,string|null>={}){const q=new URLSearchParams(current);for(const [key,v] of Object.entries(changes))if(v)q.set(key,v);else q.delete(key);return ui+k+"/"+(q.size?"?"+q:"")}
  function update(changes:Record<string,string|null>){const dest=new URL(path(section,changes),location.origin);history.pushState(history.state,"",dest);current=new URLSearchParams(dest.search);failed=false}
  const rows=$derived.by(():Promise<Library>=>{void revision;return apiRequest("web",api+"backtask-library/"+section+"/?"+current)});
  async function toggle(row:LibraryItem,feature:"star"|"watch"){if(working)return;working=true;failed=false;
    try{const base=api+"projects/"+row.project_id+"/";
      if(row.kind==="wiki"){const key=feature==="star"?"starred":"watching";await apiRequest("web",base+"wiki/"+row.id+"/preferences/","PUT",{[key]:!(feature==="star"?row.favorite_id:row.watching)})}
      else if(feature==="watch")await apiRequest("web",base+"issues/"+row.id+"/subscribe/",row.watching?"DELETE":"POST");
      else if(row.favorite_id)await apiRequest("web",api+"user-favorites/"+row.favorite_id+"/","DELETE");
      else await apiRequest("web",api+"user-favorites/","POST",{entity_type:row.kind,entity_identifier:row.id,project_id:row.project_id});
      revision++;noting=""
    }catch{failed=true}finally{working=false}}
  async function saveMemo(e:SubmitEvent){e.preventDefault();if(working)return;working=true;failed=false;try{await apiRequest("web",api+"backtask-library/watching/"+noting+"/note/","PUT",{note:memo});noting="";revision++}catch{failed=true}finally{working=false}}
  const date=(n:number)=>new Date(n*86400000).toISOString().slice(0,10);
  const change=(value:string|null)=>({name:t("name"),state:t("state"),priority:t("priority"),description:t("description"),assignees:t("assignee"),target_date:t("due_date"),start_date:t("start_date"),labels:t("labels"),comment:t("comments")}[value??""]??t("common.order_by.last_updated"));
</script>
<svelte:window onpopstate={()=>{current=new URLSearchParams(location.search);query=current.get("q")??"";project=current.get("project")??""}}/>
<section class="workspace-library">
  <header><h1>{label(section)}</h1><nav aria-label={bt("dashboard")}>{#each sections as s}<a data-plane-nav href={ui+s+"/"} aria-current={s===section?"page":undefined}>{label(s)}</a>{/each}</nav></header>
  <form role="search" onsubmit={e=>{e.preventDefault();update({q:query.trim(),project,page:null})}}>
    <label>{t("search")}<input type="search" bind:value={query} maxlength="255"/></label>
    {#await rows then data}<label>{t("common.workspace")}<select value={slug} onchange={e=>{if(e.currentTarget.value!==slug)location.assign("/"+encodeURIComponent(e.currentTarget.value)+"/backtask/"+section+"/")}}>
      {#each data.workspaces as w}<option value={w.slug}>{w.name}</option>{/each}</select></label>
      <label>{t("common.project")}<select name="library_project" bind:value={project}><option value="">{t("common.all")}</option>{#each data.projects as p}<option value={p.id}>{p.name}</option>{/each}</select></label>{:catch}{/await}
    <button class="project-primary">{t("search")}</button>
  </form>
  {#if choices.length}<nav class="library-kinds" aria-label={t("common.filters")}>
    {#each ["",...choices] as k}<a data-plane-nav aria-current={(current.get("kind")??"")===k?"page":undefined} href={path(section,{kind:k||null,page:null})}>{k?caption(k as LibraryKind):t("common.all")}</a>{/each}
  </nav>{/if}
  {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
  {#await rows}<p role="status">{t("loading")}</p>{:then data}
    <p class="library-count" aria-live="polite">{label(section)} · <strong>{data.total}</strong></p>
    {#if section==="gantt"}
      {@const scale=ganttBounds(data.results)}
      {#if scale.bars.length}<div class="cross-gantt"><div class="cross-gantt-head"><time>{date(scale.from)}</time><time>{date(scale.to)}</time></div>
        {#each scale.bars as {row,start,end}}<div class="cross-gantt-row"><a href={row.url} data-plane-nav><small>{row.identifier}-{row.number} · {row.project_name}</small>{row.title}</a>
          <div class="cross-gantt-track"><span style={'left:'+100*(start-scale.from)/scale.span+'%;width:'+100*(end-start+1)/scale.span+'%'}></span></div>
          <small>{date(start)} ～ {date(end)}</small></div>{/each}</div>{/if}
      {#if data.results.some(item=>!item.start_date&&!item.target_date)}<details class="library-undated"><summary>{bt("undated")}</summary>{#each data.results.filter(i=>!i.start_date&&!i.target_date) as item}<a href={item.url} data-plane-nav>{item.identifier}-{item.number} {item.title}</a>{/each}</details>{/if}
    {:else}
    <ul class="library-results">{#each data.results as row (row.project_id+row.kind+row.id)}
      <li data-kind={row.kind}><article><small>{row.kind==="file" && row.source ? bt(({issue:"issueFile",wiki:"wikiFile",shared:"sharedFile",document:"documentFile"} as const)[row.source]) : caption(row.kind)} · {row.project_name}{row.number?" · "+row.identifier+"-"+row.number:""}</small>
        <a href={row.url} data-plane-nav>{#each highlights(row.title,current.get("q")??"") as part}{#if part.match}<mark>{part.text}</mark>{:else}{part.text}{/if}{/each}</a>
        {#if row.snippet && section==="search"}<p>{#each highlights(row.snippet,current.get("q")??"") as part}{#if part.match}<mark>{part.text}</mark>{:else}{part.text}{/if}{/each}</p>{/if}
        {#if section==="watching"}<small>{bt("changeType")} · {row.kind==="wiki"?bt("wiki"):change(row.last_change)} · {row.activity_at?.slice(0,10)}</small>{#if row.note}<p class="watch-note">{row.note}</p>{/if}{/if}
      </article><div class="library-row-actions">
        {#if row.kind==="file" && row.preview_url && row.download_url}
          <DocumentPreviewButton name={row.title} href={row.preview_url} downloadHref={row.download_url}/>
        {/if}
        {#if row.kind==="wiki" || (row.kind!=="file" && data.may_star)}<button disabled={working} aria-pressed={!!row.favorite_id} onclick={()=>toggle(row,"star")}>{t(row.favorite_id?"remove_from_favorites":"add_to_favorites")}</button>{/if}
        {#if row.kind==="issue"||row.kind==="wiki"}<button disabled={working} aria-pressed={row.watching} onclick={()=>toggle(row,"watch")}>{t(row.watching?"common.actions.unsubscribe":"common.actions.subscribe")}</button>{/if}
        {#if section==="watching"&&row.kind==="issue"}<button onclick={()=>{noting=row.id;memo=row.note??""}}>{bt("watchNote")}</button>{/if}
      </div>
      {#if noting===row.id}<form class="library-note-form" onsubmit={saveMemo}><label>{bt("watchNote")}<textarea maxlength="2000" bind:value={memo}></textarea></label><button disabled={working}>{t("save")}</button><button type="button" onclick={()=>noting=""}>{t("cancel")}</button></form>{/if}
      </li>{/each}</ul>{/if}
    {#if !data.total}<p>{t("common.search.no_results.title")}</p>{/if}
    {#if data.pages>1}<nav class="library-pages">{#if data.page>1}<a data-plane-nav href={path(section,{page:String(data.page-1)})}>{t("common.back")}</a>{/if}<span>{data.page} / {data.pages}</span>{#if data.page<data.pages}<a data-plane-nav href={path(section,{page:String(data.page+1)})}>{t("next")}</a>{/if}</nav>{/if}
  {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button onclick={()=>revision++}>{t("common.retry")}</button>{/await}
</section>
<style>
.workspace-library{padding:clamp(1rem,2.5vw,2rem);max-width:78rem;margin:auto}.workspace-library h1{font-size:1.5rem;margin:0 0 .7rem;font-weight:650}.workspace-library nav,.workspace-library form,.library-row-actions,.library-pages{display:flex;flex-wrap:wrap;align-items:center;gap:.5rem}.workspace-library form{margin:1rem 0;align-items:end}.workspace-library label{display:grid;gap:.2rem;font-size:.8rem;min-width:0}.workspace-library input,.workspace-library select,.workspace-library textarea{min-width:0;max-width:100%}.workspace-library nav a,.library-row-actions button,.library-note-form button{background:var(--bg-surface-1);color:var(--txt-primary);padding:.35rem .6rem;border:1px solid var(--border-subtle);border-radius:5px;font-size:.86rem}.workspace-library nav a[aria-current],.library-row-actions button[aria-pressed=true]{background:var(--bt-soft);color:var(--bt-accent)}.library-count{color:var(--txt-secondary);margin:1rem 0 .3rem}.library-results{list-style:none;padding:0}.library-results>li{display:flex;align-items:center;gap:.6rem;flex-wrap:wrap;border-top:1px solid var(--border-subtle);padding:.8rem 0}.library-results article{flex:1;min-width:min(100%,220px);display:grid;gap:.15rem;overflow-wrap:anywhere}.library-results article>a,.cross-gantt-row a{font-weight:600}.library-results small,.cross-gantt-row small{color:var(--txt-secondary);font-size:.78rem}.library-results article p{margin:0}.library-results mark{background:#ffe0a1;color:#3c2900}.library-results .library-note-form{flex-basis:100%}.cross-gantt{padding:.6rem}.cross-gantt-head{display:flex;justify-content:space-between;color:var(--txt-secondary);font-size:.8rem}.cross-gantt-row{display:grid;align-items:center;grid-template-columns:minmax(120px,1fr) 2fr minmax(100px,auto);gap:.7rem;padding:.6rem 0;border-top:1px solid var(--border-subtle)}.cross-gantt-row a{display:grid}.cross-gantt-track{background:var(--bg-layer-2);height:18px;position:relative;border-radius:3px}.cross-gantt-track span{position:absolute;background:var(--bt-accent);height:100%;border-radius:3px}.library-undated a{display:block;margin:.4rem}.library-undated summary{cursor:pointer}.library-pages{margin-top:1rem}
@media(max-width:640px){.workspace-library{padding:.8rem}.cross-gantt-row{grid-template-columns:1fr}.library-results>li{align-items:start}.workspace-library form{gap:.35rem}.workspace-library input{width:100%}}
</style>
