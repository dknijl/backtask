<script lang="ts">
  import { getContext, untrack, type Snippet } from "svelte";
  import { apiRequest } from "../auth/client";
  import {bt} from "../backtask/text";
  import { t } from "../surface";
  import Icon from "../navigation/Icon.svelte";
  import ProjectCrumb from "../navigation/ProjectCrumb.svelte";
  import IssueTable from "../issues/IssueTable.svelte";
  import IssueLayouts from "../issues/IssueLayouts.svelte";
  import IssueList from "../issues/IssueList.svelte";
  import IssueDialog from "../issues/IssueDialog.svelte";
  import { issueListLocation, priorities, type IssueLabel, type IssueMember, type IssuePage, type IssueState, type WorkItem } from "../issues/presentation";
  import { builtinFilter, builtinTitle, globalViews } from "./globalViews";
  import "../../css/issues.css";
  type View={id:string;name:string;owned_by:string;is_locked:boolean;access:number;description:string;filters:Record<string,unknown>;display_filters:Record<string,unknown>;display_properties:Record<string,boolean>};
  let {slug, project, actor, role, path, api, builtin, row, rows, actions}:{
    slug:string;project?:string;actor:string;role:number;path:string;api:string;builtin?:string;row?:View;rows:Promise<View[]>|null;actions:Snippet;
  }=$props();
  const compat=getContext<()=>boolean>("backtask-enabled")?.()??false;
  const tabs=compat?[...globalViews,"notified"]:globalViews;
  const tabLabel=(s:string)=>s==="notified"?bt("notified"):t(builtinTitle(s));
  let copied=$state(false);
  async function copyUrl(){try{await navigator.clipboard.writeText(location.href);copied=true}catch{failed=true}}
  const workspace=$derived("/api/workspaces/"+encodeURIComponent(slug));
  const base=$derived(workspace+(project?"/projects/"+project:""));
  const id=$derived(row?.id??builtin!);
  const key=$derived("plane.views."+actor+"."+slug+"."+id);
  const pathname=$derived(path+id+"/");
  const isOwner=$derived(row?.owned_by===actor && !row.is_locked);
  const locked=$derived(!!row?.is_locked);
  const layouts=["list","kanban","calendar","spreadsheet","gantt"];
  const columns=[["key","ID"],["state","state"],["priority","priority"],["assignee","assignee"],["due_date","due_date"]] as const;
  const orders=[["-created_at","common.order_by.last_created"],["-updated_at","common.order_by.last_updated"],["name","name"],["target_date","due_date"],["start_date","start_date"],["sequence_id","ID"]] as const;
  function initialPrefs() {if(row)return {filters:row.display_filters,props:row.display_properties};try{return JSON.parse(localStorage.getItem(key)??"null")??{}}catch{return {}}}
  const initial=untrack(initialPrefs);
  let persisted=$state<Record<string,unknown>>({...initial.filters});
  let display=$state<Record<string,unknown>>({...initial.filters}), properties=$state<Record<string,boolean>>({...initial.props});
  let route=$state(new URLSearchParams(location.search)), revision=$state(0),filtersOpen=$state(false), displayOpen=$state(false), creating=$state(false), dirty=$state(false), saving=$state(false), failed=$state(false);
  const layout=$derived(project && layouts.includes(route.get("layout")??String(persisted.layout)) ? (route.get("layout")??String(persisted.layout)) : project?"list":"spreadsheet");
  const order=$derived(route.get("order_by")??String(persisted.order_by??"-created_at"));
  function navigate(query:URLSearchParams, replace=false){
    const url=pathname+(query.size?"?"+query:"");
    if(replace) history.replaceState(history.state,"",url); else history.pushState(history.state,"",url);
    route=new URLSearchParams(query);
  }
  function change(key:string,value:string|null){
    const query=new URLSearchParams(route); if(value)query.set(key,value);else query.delete(key);
    if(key!=="cursor")query.delete("cursor");navigate(query);
  }
  function preference(field:string,value:string|boolean,toggle=false) {
    if(locked)return;
    if(toggle)properties={...properties,[field]:Boolean(value)};else display={...display,[field]:value};
    if(builtin){persisted={...display};try{localStorage.setItem(key,JSON.stringify({filters:display,props:properties}))}catch{failed=true}}else dirty=true;
    if(field==="layout"||field==="order_by")change(field,String(value));
  }
  async function saveDisplay(){
    if(!isOwner||saving)return;saving=true;failed=false;
    try{await apiRequest("web",api+id+"/","PATCH",{display_properties:properties,display_filters:{...display,layout,order_by:order}});persisted={...display,layout,order_by:order};dirty=false}
    catch{failed=true}finally{saving=false}
  }
  const metadata=$derived.by(async()=>{
    const [states,members,labels]:[IssueState[],IssueMember[],IssueLabel[]]=await Promise.all([
      apiRequest("web",base+"/states/"),apiRequest("web",base+"/members/"),project?apiRequest("web",base+"/issue-labels/"):Promise.resolve([])]);
    return {states,members,labels};
  });
  const query=$derived.by(()=>{
    const q=builtin?builtinFilter(builtin,actor):new URLSearchParams();
    for(const name of ["priority","state","assignees","issue_search","state_group","target_date","cursor"])if(route.get(name) && !q.has(name))q.set(name,route.get(name)!);
    q.set("per_page","100");q.set("order_by",order);q.set("layout",layout);
    if(!project || display.sub_issue===false)q.set("sub_issue","false");
    return q;
  });
  const items=$derived.by(async()=>{
    void revision;const full=project && !["list","spreadsheet"].includes(layout);
    const request=new URLSearchParams(query);if(full)request.delete("cursor");
    const end=builtin?workspace+"/issues/":api+id+"/issues/";
    const page:IssuePage=await apiRequest("web",end+"?"+request);
    let next=full && page.next_page_results?page.next_cursor:null;
    const seen=new Set<string>();while(next && !seen.has(next)){
      seen.add(next);request.set("cursor",next);
      const batch:IssuePage=await apiRequest("web",end+"?"+request);page.results.push(...batch.results);next=batch.next_page_results?batch.next_cursor:null;
    }
    return page;
  });
  const href=(item:WorkItem)=>"/"+encodeURIComponent(slug)+"/projects/"+item.project_id+"/issues/"+item.id+"/";
  function submitFilter(event:SubmitEvent){
    event.preventDefault();const q=new URLSearchParams(route);q.delete("cursor");
    for(const [field,value] of new FormData(event.currentTarget as HTMLFormElement)){if(value)q.set(field,String(value));else q.delete(field)}
    navigate(q);
  }
</script>

<svelte:window onpopstate={()=>route=new URLSearchParams(location.search)}/>
<div class="issue-surface view-results">
  <header class="issue-project-bar collection-bar">
    <nav aria-label={t("views")}><ProjectCrumb/><Icon name="Views"/><a data-plane-nav href={path}>{t("views")}</a><Icon name="ChevronRight" size={12}/>
      <details class="view-switch"><summary><h1>{row?.name??tabLabel(builtin!)}</h1>⌄</summary><div>
        {#if !project}{#each tabs as tab}<a data-plane-nav href={path+tab+"/"}>{tabLabel(tab)}</a>{/each}{/if}
        {#await rows then views}{#each views??[] as item}<a data-plane-nav href={path+item.id+"/"}>{item.name}</a>{/each}{:catch}<span role="alert">{t("something_went_wrong_please_try_again")}</span>{/await}
      </div></details>
      {#await items then page}<span class="count-chip">{page.total_count??page.results.length}</span>{:catch}{/await}
    </nav>
    <div class="view-tools">
      {#if project && !locked}<nav class="view-layouts" aria-label={t("common.layout")}>{#each layouts as mode}
        <a aria-label={t("issue.layouts."+mode)} title={t("issue.layouts."+mode)} aria-current={layout===mode?"page":undefined}
          href={issueListLocation(pathname,route,{layout:mode,cursor:null})} onclick={e=>{if(!e.metaKey&&!e.ctrlKey&&!e.shiftKey){e.preventDefault();preference("layout",mode)}}}><span aria-hidden="true" class={"issue-layout-icon icon-"+mode}></span></a>
      {/each}</nav>{/if}
      <button class="quiet" aria-label={t("common.filters")} title={t("common.filters")} aria-expanded={filtersOpen} onclick={()=>filtersOpen=!filtersOpen}><Icon name="Preferences"/></button>
      {#if !locked}<button class="quiet" aria-expanded={displayOpen} onclick={()=>displayOpen=!displayOpen}>{t("common.display")}</button>{/if}
      {#if project && role>=15}<button class="project-primary" onclick={()=>creating=true}>{t("add_work_item")}</button>{/if}
      {#if compat}<button class="quiet" onclick={copyUrl}>{copied?t("link_copied"):t("copy_link")}</button>{/if}
      {@render actions()}
    </div>
  </header>
  {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
  {#if row?.description}<p class="view-note">{row.description}</p>{/if}
  {#if displayOpen && !locked}<section class="issue-display-options">
    <label>{t("common.order_by.label")}<select value={order} onchange={e=>preference("order_by",e.currentTarget.value)}>{#each orders as [value,label]}<option {value}>{label==="ID"?"ID":t(label)}</option>{/each}</select></label>
    {#if project && layout==="list"}<label>{t("common.group_by")}<select value={display.group_by==="state"?"state":""} onchange={e=>preference("group_by",e.currentTarget.value)}><option value="">{t("none")}</option><option value="state">{t("state")}</option></select></label>{/if}
    {#each columns as [col,label]}<label><input type="checkbox" checked={properties[col]!==false} onchange={e=>preference(col,e.currentTarget.checked,true)}/>{label==="ID"?"ID":t(label)}</label>{/each}
    {#if isOwner && dirty}<button class="quiet" disabled={saving} onclick={saveDisplay}>{t("rich_filters.view_controls.update_view")}</button>{/if}
  </section>{/if}
  {#await metadata}<p class="collection-message" role="status">{t("loading")}</p>{:then {states,members,labels}}
    {#if filtersOpen}<form class="issue-filters view-filters" role="search" onsubmit={submitFilter}>
      <label>{t("search")}<input type="search" name="issue_search" value={route.get("issue_search")??""}/></label>
      <label>{t("priority")}<select name="priority" value={route.get("priority")??""}><option value="">{t("common.all")}</option>{#each priorities as value}<option {value}>{t(value)}</option>{/each}</select></label>
      <label>{t("state")}<select name="state" value={route.get("state")??""}><option value="">{t("common.all")}</option>{#each states as state}<option value={state.id}>{state.name}</option>{/each}</select></label>
      {#if builtin!=="assigned"}<label>{t("assignee")}<select name="assignees" value={route.get("assignees")??""}><option value="">{t("common.all")}</option>{#each members as person}<option value={person.member.id}>{person.member.display_name}</option>{/each}</select></label>{/if}
      {#if compat}<label>{t("due_date")}<input type="date" name="target_date" value={route.get("target_date")??""}/></label>{/if}
      <button class="quiet" type="submit">{t("search")}</button></form>{/if}
    {#await items}<p class="collection-message" role="status">{t("loading")}</p>{:then page}
      {#if page.results.length}
        {#if layout==="list" && project}
          <IssueList items={page.results} identifier={page.results[0].project_identifier??""} {states} {members} {labels} {properties} byState={display.group_by==="state"} {href} {base} mayWrite={role>=15} create={()=>creating=true} changed={()=>revision++} cycles={false} modules={false}/>
          {#if role>=15}<button class="issue-row-add" onclick={()=>creating=true}>＋ {t("sidebar.new_work_item")}</button>{/if}
        {:else if layout==="spreadsheet"}
          <div data-hidden-columns={columns.filter(([key])=>properties[key]===false).map(([key])=>key).join(" ")}><IssueTable items={page.results} identifier={item=>item.project_identifier??""} {states} {members} {href}/></div>
        {:else}<IssueLayouts {layout} items={page.results} identifier={page.results[0].project_identifier??""} {states} {members} {href} {base} mayWrite={role>=15} changed={()=>revision++}/>{/if}
      {:else}<div class="project-empty"><div><header><h2>{t("project_empty_state.work_item_filter.title")}</h2><p>{t("project_empty_state.work_item_filter.description")}</p></header></div></div>{/if}
      {#if ["list","spreadsheet"].includes(layout)}<div class="collection-actions">
        {#if page.prev_page_results}<button class="quiet" onclick={()=>change("cursor",page.prev_cursor)}>{t("common.back")}</button>{/if}
        {#if page.next_page_results}<button class="quiet" onclick={()=>change("cursor",page.next_cursor)}>{t("next")}</button>{/if}</div>{/if}
    {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}
    {#if creating && project && role>=15}<IssueDialog path={base+"/issues/"} {states} {members} {labels} closed={()=>creating=false} saved={()=>{creating=false;revision++}}/>{/if}
  {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}
</div>

<style>
  .view-results .collection-bar {overflow:visible;flex-wrap:wrap;gap:6px}
  .view-tools,.view-layouts {display:flex;align-items:center;flex-wrap:wrap;gap:4px}
  .view-layouts a {display:grid;place-items:center;width:28px;height:27px;color:var(--txt-secondary);border-radius:5px}
  .view-layouts a[aria-current] {color:var(--txt-primary);background:var(--bg-layer-2)}
  .view-switch {position:relative;min-width:0}.view-switch summary {display:flex;align-items:center;gap:6px;cursor:pointer;list-style:none}
  .view-switch h1 {font-size:14px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:35ch}
  .view-switch>div {position:absolute;z-index:3;min-width:150px;padding:6px;background:var(--bg-surface-1);border:1px solid var(--border-subtle);border-radius:6px;box-shadow:0 5px 12px #0001}
  .view-switch>div a {display:block;padding:6px}
  .view-note,.view-filters {padding:.7rem 1.2rem}.view-filters {border-bottom:1px solid var(--border-subtle)}
  @media(max-width:760px){.view-switch h1{max-width:18ch}.view-results .collection-bar{padding-block:6px}.view-tools{max-width:100%}}
</style>
