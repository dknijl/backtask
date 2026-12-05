<script lang="ts">
  import { onMount, tick, untrack } from "svelte";
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  import { getContext } from "svelte";
  import type { NavProject } from "../navigation/project";
  import IssueList from "./IssueList.svelte";
  import IssueTable from "./IssueTable.svelte";
  import IssueDetail from "./IssueDetail.svelte";
  import IssueTrash from "../backtask/IssueTrash.svelte";
  import ChartActions from "../backtask/ChartActions.svelte";
  import IssueBatches from "../backtask/IssueBatches.svelte";
  import {bt} from "../backtask/text";
  import AttributeFilters from "../backtask/AttributeFilters.svelte";
  const attributeFilterKeys=["type_ids","category_ids","version_ids","milestone_ids"];
  import IssueDialog from "./IssueDialog.svelte";
  import IssuePeek from "./IssuePeek.svelte";
  import IssueAnalytics from "./IssueAnalytics.svelte";
  import NavIcon from "../navigation/Icon.svelte";
  import IssueLayouts from "./IssueLayouts.svelte";
  import {
    issueListQuery,
    issueListLocation,
    priorities,
    type WorkItem,
    type IssuePage,
    type IssueMember,
    type IssueState,
    type IssueLabel,
  } from "./presentation";
  import ProjectEmpty from "../project/ProjectEmpty.svelte";
  // eslint-disable-next-line import/no-unassigned-import -- Vite emits this stylesheet for issue screens.
  import "../../css/issues.css";

  let {
    savedDisplay, fixedLayout, compatibility=false,
    slug,
    project,
    projectName,
    identifier,
    issueId,
    mayWrite,
    mayArchive,
    mayDelete,
    panelEnabled,
    selectedIssueId,
    selectedMayWrite,
    selectedMayDelete,
  }: {
    fixedLayout?:"kanban"|"gantt"; compatibility?:boolean;
    savedDisplay?: { filters: Record<string, unknown>; properties: Record<string, boolean> };
    slug: string;
    project: string;
    projectName: string;
    identifier: string;
    issueId?: string;
    mayWrite: boolean;
    mayArchive: boolean;
    mayDelete: boolean;
    panelEnabled: boolean;
    selectedIssueId?: string;
    selectedMayWrite: boolean;
    selectedMayDelete: boolean;
  } = $props();
  const navigation=getContext<{actor:()=>string|undefined;project:()=>NavProject|undefined}>("plane-project-navigation");
  const base = $derived("/api/workspaces/" + encodeURIComponent(slug) + "/projects/" + project);
  const projectPath = $derived("/" + encodeURIComponent(slug) + "/projects/" + project);
  const locationBase = $derived(projectPath + (fixedLayout==="kanban"?"/board/":fixedLayout==="gantt"?"/gantt/":"/issues/"));
  const search = new URLSearchParams(location.search);
  const layouts = ["list", "kanban", "calendar", "spreadsheet", "gantt"];
  const initialMode = untrack(() => String(savedDisplay?.filters.layout ?? "list"));
  const layout = $derived(
    compatibility ? (fixedLayout || "spreadsheet") : panelEnabled
      ? "spreadsheet"
      : layouts.includes(search.get("layout") ?? initialMode)
        ? (search.get("layout") ?? initialMode)
        : "list"
  );
  let byState=$state(untrack(()=>savedDisplay?.filters.group_by==="state"));
  const columns = [
    ["key", "ID"],
    ["state", "state"],
    ["priority", "priority"],
    ["assignee", "assignee"],
    ["start_date", "start_date"],
    ["due_date", "due_date"],
    ["labels", "labels"],
  ] as const;
  const compatColumns=$derived("backtask.columns."+navigation?.actor?.()+"."+project);
  function readColumns():Record<string,boolean> {
    if(!compatibility)return {...savedDisplay?.properties};
    try{return {start_date:false,labels:false,...JSON.parse(localStorage.getItem(compatColumns)||"{}")}}catch{return {start_date:false,labels:false}}
  }
  let properties=$state(untrack(readColumns));
  let preferenceBusy = $state(false),
    preferenceError = $state(false),
    showDisplay = $state(false),
    showAnalytics = $state(false);
  let showFilters = $state(
    untrack(() => compatibility || panelEnabled || ["q", "issue_search", "state", "assignee", "priority"].some((key) => !!search.get(key)))
  );
  async function saveView(property: "display_properties" | "display_filters", key: string, value: string | boolean | null) {
    if (preferenceBusy) return false;
    if(compatibility && property==="display_properties"){
      properties={...properties,[key]:Boolean(value)};
      try{localStorage.setItem(compatColumns,JSON.stringify(properties));preferenceError=false;return true}catch{preferenceError=true;return false}
    }
    preferenceBusy = true;
    preferenceError = false;
    try {
      const current = await apiRequest("web", base + "/user-properties/");
      const saved = await apiRequest("web", base + "/user-properties/", "PATCH", {
        [property]: { ...current[property], [key]: value },
      });
      properties = saved.display_properties;
      byState=saved.display_filters.group_by==="state";
      return true;
    } catch {
      preferenceError = true;
      return false;
    } finally {
      preferenceBusy = false;
    }
  }
  async function chooseLayout(e: MouseEvent | null, mode: string) {
    if (e && (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey)) return;
    e?.preventDefault();
    if (compatibility) return;
    if (await saveView("display_filters", "layout", mode))
      location.assign(issueListLocation(locationBase, search, { layout: mode, cursor: null, create: null }));
  }
  const fullList = $derived(!issueId && ["kanban", "calendar", "gantt"].includes(layout));
  function filterQuery(source: URLSearchParams) {
    const value = issueListQuery(source);
    if(compatibility){
      if(value.has("issue_search")){value.set("keyword",value.get("issue_search")!);value.delete("issue_search")}
      for(const key of attributeFilterKeys){const ids=source.getAll(key).filter(Boolean);if(ids.length)value.set(key,ids.join(","));}
      for(const key of ["due_from","due_to","order_by","hierarchy"]) if(source.get(key))value.set(key,source.get(key)!);
    }
    return value;
  }
  const query = $derived.by(() => {
    const value=filterQuery(search);
    if (fullList) value.delete("cursor");
    return value;
  });
  const activeFilter = ["due_from","due_to","hierarchy",...attributeFilterKeys,"q", "issue_search", "state", "assignee", "assignees", "priority"].some((key) =>
    Boolean(search.get(key))
  );
  let revision = $state(0),
    creating = $state(untrack(() => !issueId && mayWrite && search.get("create") === "1"));
  const data = $derived.by(async () => {
    void revision;
    const [states, content, members, labels] = await Promise.all([
      apiRequest("web", base + "/states/") as Promise<IssueState[]>,
      apiRequest("web", issueId ? base + "/issues/" + issueId + "/" : base + "/issues/?" + query),
      apiRequest("web", base + "/members/") as Promise<IssueMember[]>,
      apiRequest("web", base + "/issue-labels/") as Promise<IssueLabel[]>,
    ]);
    const page = issueId ? null : (content as IssuePage);
    if (fullList && page) {
      let cursor = page.next_page_results ? page.next_cursor : null;
      const seen = new Set<string>();
      while (cursor && !seen.has(cursor)) {
        seen.add(cursor);
        const next = new URLSearchParams(query);
        next.set("cursor", cursor);
        // eslint-disable-next-line no-await-in-loop -- The server returns the cursor for the next page.
        const batch: IssuePage = await apiRequest("web", base + "/issues/?" + next);
        page.results.push(...batch.results);
        cursor = batch.next_page_results ? batch.next_cursor : null;
      }
    }
    const neighbors = issueId && sourceList
      ? await listNeighbors(issueId, sourceList) : undefined;
    return { states, members, labels, page, neighbors, detail: issueId ? (content as WorkItem) : null };
  });
  const peek = $derived.by((): Promise<WorkItem> | undefined => {
    void revision;
    return selectedIssueId ? apiRequest("web", base + "/issues/" + selectedIssueId + "/") : undefined;
  });
  const sourceList = $derived.by(()=>{
    const from=search.get("from");
    if(issueId && from){
      try{const previous=new URL(from,location.origin);if(previous.origin===location.origin && ["/issues/","/board/","/gantt/"].some(path=>previous.pathname===projectPath+path)) return previous.pathname+previous.search}catch{}
    }
    return undefined;
  });
  const back=$derived(sourceList??issueListLocation(locationBase, search, {create:null,from:null}));
  function detailUrl(item: WorkItem) {
    return "/" + encodeURIComponent(slug) + "/browse/" + encodeURIComponent(identifier + "-" + item.sequence_id) + "/";
  }
  function itemUrl(item: WorkItem) {
    if(compatibility||(!panelEnabled && activeFilter)) {const params=new URLSearchParams();params.set("from",back);return detailUrl(item)+"?"+params}
    return panelEnabled ? issueListLocation(locationBase, search, { issue: item.id, create: null }) : detailUrl(item);
  }
  async function listNeighbors(current:string, source:string) {
    const url=new URL(source,location.origin),params=filterQuery(url.searchParams);
    const fetchPage=(q:URLSearchParams):Promise<IssuePage>=>apiRequest("web",base+"/issues/?"+q);
    const page=await fetchPage(params);
    const index=page.results.findIndex(row=>row.id===current);
    if(index<0)return {};
    async function neighbor(offset:-1|1) {
      let row=page.results[index+offset];
      const context=new URL(url);
      if(!row){
        if(!(offset<0?page.prev_page_results:page.next_page_results))return;
        const cursor=offset<0?page.prev_cursor:page.next_cursor;
        const adjacent=new URLSearchParams(params);adjacent.set("cursor",cursor);
        const another=await fetchPage(adjacent);
        row=another.results[offset<0?another.results.length-1:0];
        context.searchParams.set("cursor",cursor);
      }
      if(row)return detailUrl(row)+"?"+new URLSearchParams({from:context.pathname+context.search});
    }
    const [previous,next]=await Promise.all([neighbor(-1),neighbor(1)]);
    return {previous,next};
  }
  function pageNeighbors(page:IssuePage,current:string){
    const index=page.results.findIndex(r=>r.id===current);
    if(index<0)return undefined;
    return {previous:index>0?itemUrl(page.results[index-1]):undefined,next:index+1<page.results.length?itemUrl(page.results[index+1]):undefined};
  }
  function closeCreate() {
    creating = false;
    const current = new URL(location.href);
    if (current.searchParams.has("create")) {
      current.searchParams.delete("create");
      history.replaceState(history.state, "", current);
    }
  }
  function beforeItem(e: MouseEvent) {
    const link = e.target instanceof Element ? e.target.closest<HTMLAnchorElement>(".issue-row-title a") : null;
    if (!link || (!panelEnabled && !compatibility) || e.button || e.ctrlKey || e.altKey || e.shiftKey || e.metaKey) return;
    sessionStorage.setItem(
      "plane.issue-panel.return",
      JSON.stringify({
        href: back,
        link: link.href,
        scroll: document.scrollingElement?.scrollTop ?? 0,
        inner: document.querySelector(".issue-surface")?.closest(".member-content")?.scrollTop ?? 0,
      })
    );
  }
  function readReturn(){try{return JSON.parse(sessionStorage.getItem("plane.issue-panel.return") || "null");}catch{return null;}}
  function closePeek() {
    const previous = readReturn();
    if (previous?.link === location.href && history.length > 1) {
      history.back();
    } else location.replace(back);
  }
  onMount(() => {
    if (selectedIssueId || issueId) return;
    const previous = readReturn();
    if (previous?.href !== location.pathname + location.search) return;
    sessionStorage.removeItem("plane.issue-panel.return");
    let active = true;
    void (async () => {
      await data;
      await tick();
      if (active) {
        const returnLink = [...document.querySelectorAll<HTMLAnchorElement>(".issue-row-title a")].find(
          (link) => link.href === previous.link
        );
        returnLink?.focus({ preventScroll: true });
        document.scrollingElement?.scrollTo(0, previous.scroll);
        returnLink?.closest(".member-content")?.scrollTo(0, previous.inner);
      }
    })();
    return () => {
      active = false;
    };
  });
</script>

<svelte:head><title>{identifier} · {t("work_items")} · Backtask</title></svelte:head>
<div class="issue-surface">
{#await data}
  <p class="issue-loading" role="status">{t("loading")}</p>
{:then {states,members,labels,detail,page,neighbors}}
  {#if detail}
    <header class="issue-project-bar"><nav aria-label={t("common.details")}><a data-plane-nav href={"/"+encodeURIComponent(slug)+"/projects/"}>{projectName}</a><span>›</span><a class="issue-back" data-plane-nav href={back}>{t("work_items")}</a><span>›</span><strong>{identifier}-{detail.sequence_id}</strong></nav></header>
    <IssueDetail item={detail} {identifier} {slug} {project} {states} {members} {labels} {mayWrite} {mayArchive} {mayDelete} {back} {neighbors} changed={()=>revision++}/>
  {:else if page}
    <header class="issue-project-bar"><nav aria-label={t("common.details")}><a data-plane-nav href={"/"+encodeURIComponent(slug)+"/projects/"}><i class="project-dot"></i><span class="project-crumb-name">{projectName}</span><span class="short-crumb" aria-hidden="true">···</span></a><NavIcon name="ChevronRight" size={12}/><h1><NavIcon name="WorkItems"/> {compatibility ? bt(fixedLayout==="kanban"?"board":fixedLayout==="gantt"?"gantt":"issues") : t("work_items")}</h1><span class="count-chip">{page.total_count ?? page.results.length}</span></nav>
    <div class="issue-bar-tools">
      {#if !panelEnabled && !compatibility}
        <details class="mobile-layouts"><summary aria-label={t("common.layout")}><NavIcon name="ChevronDown"/></summary><div>
          {#each layouts as mode}<a href={issueListLocation(locationBase,search,{layout:mode,cursor:null,create:null})} onclick={e=>chooseLayout(e,mode)} aria-current={mode===layout?"page":undefined}>{t("issue.layouts."+mode)}</a>{/each}
          <button aria-expanded={showFilters} onclick={e=>{showFilters=!showFilters;e.currentTarget.closest("details")?.removeAttribute("open")}}>{t("common.filters")}</button></div></details>
        <nav class="issue-layouts" aria-label={t("common.layout")}>{#each layouts as mode (mode)}
          <a onclick={e=>chooseLayout(e,mode)} title={t("issue.layouts."+mode)} aria-label={t("issue.layouts."+mode)} aria-current={mode===layout?"page":undefined} href={issueListLocation(locationBase,search,{layout:mode,cursor:null,create:null})}><span aria-hidden="true" class={"issue-layout-icon icon-"+mode}></span></a>
        {/each}</nav>
      {/if}
      <div class="issue-head-actions">
        {#if !panelEnabled}<button class="issue-minor issue-filter-toggle" title={t("common.filters")} aria-label={t("common.filters")} aria-expanded={showFilters} onclick={()=>showFilters=!showFilters}><NavIcon name="Preferences"/></button>{/if}
        <button class="issue-minor" aria-expanded={showDisplay} onclick={()=>{showDisplay=!showDisplay;showAnalytics=false;}}>{t("common.display")}</button>
        <button class="issue-minor" aria-expanded={showAnalytics} onclick={()=>{showAnalytics=!showAnalytics;showDisplay=false;}}>{t("analytics")}</button>
        {#if mayWrite}<button class="issue-primary list-create" type="button" aria-label={t("add_work_item")} onclick={()=>creating=true}><span class="full-caption"><span aria-hidden="true">＋</span>{t("add_work_item")}</span><span class="short-caption">{t("work_items")}</span></button>{/if}
      </div>
    </div></header>
    <div inert={!!selectedIssueId}>
    {#if preferenceError}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
    {#if showDisplay}
      <section class="issue-display-options"><strong>{t("common.display")}</strong>
        {#if layout==="list"}<label>{t("common.group_by")}<select value={byState?"state":""} disabled={preferenceBusy} onchange={e=>saveView("display_filters","group_by",e.currentTarget.value||null)}><option value="">{t("none")}</option><option value="state">{t("state")}</option></select></label>{/if}
        {#each columns as [column,key] (column)}
          <label><input type="checkbox" disabled={preferenceBusy} checked={properties[column]!==false} onchange={e=>saveView("display_properties",column,e.currentTarget.checked)}/>{key==="ID"?"ID":t(key)}</label>
        {/each}
        {#if compatibility && navigation?.project()?.member_role===20}<IssueTrash {base} {identifier} changed={()=>revision++}/>{/if}
        {#if mayArchive}<a data-plane-nav href={projectPath+"/archives/issues/"}>{t("archives")}</a>{/if}
      </section>
    {/if}
    {#if showAnalytics}<IssueAnalytics {base} title={projectName} mayReadStats={mayWrite} close={()=>showAnalytics=false}/>{/if}
    {#if showFilters}<div class="issue-toolbar">
      <form method="GET" action={locationBase} role="search" class="issue-filters">
        {#if !panelEnabled && search.has("layout")}<input type="hidden" name="layout" value={layout}/>{/if}
        <label class="issue-search"><span>{t("search")}</span><input type="search" name="q" placeholder={t("issue_list_preview.search")} value={query.get("keyword")??query.get("issue_search")??""}/></label>
        <label><span>{t("state")}</span><select name="state" onchange={e=>{if(panelEnabled)e.currentTarget.form?.requestSubmit();}} value={query.get("state")??""}><option value="">{t("common.all")}</option>{#each states as state (state.id)}<option value={state.id}>{state.name}</option>{/each}</select></label>
        <label><span>{t("assignee")}</span><select name="assignee" onchange={e=>{if(panelEnabled)e.currentTarget.form?.requestSubmit();}} value={query.get("assignees")??""}><option value="">{t("common.all")}</option>{#each members as row (row.member.id)}<option value={row.member.id}>{row.member.display_name || row.member.email}</option>{/each}</select></label>
        <label><span>{t("priority")}</span><select name="priority" value={query.get("priority")??""}><option value="">{t("common.all")}</option>{#each priorities as priority (priority)}<option value={priority}>{t(priority)}</option>{/each}</select></label>
        {#if compatibility}<details class="bt-advanced" open={Boolean(attributeFilterKeys.some(k=>search.has(k))||search.get("due_from")||search.get("due_to")||search.get("order_by")||search.get("hierarchy"))}><summary>{bt("advanced")}</summary><div>
          <AttributeFilters {base} {search}/>
          <label>{bt("from")}<input type="date" name="due_from" value={search.get("due_from")??""}/></label>
          <label>{bt("to")}<input type="date" name="due_to" value={search.get("due_to")??""}/></label>
          <label>{bt("hierarchy")}<select name="hierarchy" value={search.get("hierarchy")??""}><option value="">{t("common.all")}</option><option value="root">{bt("parentOnly")}</option><option value="child">{t("sub_work_items")}</option></select></label>
          <label>{bt("sort")}<select name="order_by" value={search.get("order_by")||"-created_at"}><option value="-created_at">{bt("newest")}</option><option value="-updated_at">{bt("updated")}</option><option value="target_date">{bt("due")}</option></select></label>
        </div></details>{/if}
        <button class="issue-minor">{t("search")}</button>
        {#if activeFilter}<a data-plane-nav href={issueListLocation(locationBase,new URLSearchParams(),{layout:search.get("layout")})}>{t("sub_work_item.empty_state.list_filters.action")}</a>{/if}
      </form>
    </div>{/if}
    {#if compatibility && fixedLayout!=="kanban"}<ChartActions {base} items={page.results} filters={query} gantt={fixedLayout==="gantt"} {mayWrite} changed={()=>revision++}/>{/if}
    {#if compatibility && mayWrite && !fixedLayout}<IssueBatches {base} items={page.results} filters={query} {states} total={page.total_count??page.results.length} changed={()=>revision++}/>{/if}
    {#if !page.results.length}
      {#if activeFilter}<div class="issue-empty" role="status"><h2>{t("project_empty_state.work_item_filter.title")}</h2><p>{t("project_empty_state.work_item_filter.description")}</p></div>{:else}<ProjectEmpty kind="issues" create={mayWrite?()=>creating=true:undefined}/>{/if}
    {:else if layout==="list" || layout==="spreadsheet"}
      <div class="issue-table-area" class:list-layout={layout==="list"} data-hidden-columns={columns.filter(([key])=>properties[key]===false).map(([key])=>key).join(" ")} onclickcapture={beforeItem} role="presentation">
        {#if layout==="list"}<IssueList {byState} items={page.results} {identifier} {states} {labels} {members} {properties} {base} href={itemUrl}
          {mayWrite} create={()=>creating=true} changed={()=>revision++} cycles={!!navigation?.project()?.cycle_view} modules={!!navigation?.project()?.module_view}/>
        {:else}<IssueTable items={page.results} {identifier} {states} {members} {labels} startColumn={compatibility && !!properties.start_date} labelsColumn={compatibility && !!properties.labels} href={itemUrl}/>{/if}
        {#if mayWrite && layout==="list"}<button class="issue-row-add" onclick={()=>creating=true}><span aria-hidden="true">＋</span>{t("sidebar.new_work_item")}</button>{/if}
      </div>
    {:else}
      <IssueLayouts {compatibility} {layout} items={page.results} {states} {identifier} {members} href={itemUrl} {mayWrite} {base} changed={()=>revision++}/>
    {/if}
    {#if !fullList && (page.next_page_results || page.prev_page_results)}
      <nav class="issue-pagination" aria-label={t("aria_labels.pagination.root")}>
        {#if page.prev_page_results}<a data-plane-nav href={issueListLocation(locationBase,search,{cursor:page.prev_cursor})}>{t("aria_labels.pagination.previous_page")}</a>{/if}
        {#if page.next_page_results}<a data-plane-nav href={issueListLocation(locationBase,search,{cursor:page.next_cursor})}>{t("aria_labels.pagination.next_page")}</a>{/if}
      </nav>
    {/if}
    {#if creating && mayWrite}<IssueDialog path={base+"/issues/"} {states} {members} {labels} closed={closeCreate} saved={()=>{closeCreate();revision++}} />{/if}
    </div>
    {#if peek}
      <IssuePeek close={closePeek}>
        {#await peek}<p role="status">{t("loading")}</p>{:then item}
          <IssueDetail {item} {identifier} {slug} {project} {states} {members} {labels} mayWrite={selectedMayWrite} {mayArchive} mayDelete={selectedMayDelete} {back} full={detailUrl(item)} neighbors={pageNeighbors(page,item.id)} changed={()=>revision++}/>
        {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}
      </IssuePeek>
    {/if}
  {/if}
{:catch}
  <p role="alert">{t("something_went_wrong_please_try_again")}</p><button class="issue-minor" onclick={()=>revision++}>{t("common.retry")}</button>
{/await}
</div>
