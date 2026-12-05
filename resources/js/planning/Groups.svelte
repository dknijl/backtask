<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  import activeLight from "../../images/project-empty/active-cycle-light.webp?url";
  import activeDark from "../../images/project-empty/active-cycle-dark.webp?url";
  import Icon from "../navigation/Icon.svelte";
  import ArchiveTabs from "../navigation/ArchiveTabs.svelte";
  import ProjectCrumb from "../navigation/ProjectCrumb.svelte";
  import ProjectDialog from "../project/ProjectDialog.svelte";
  import ProjectEmpty from "../project/ProjectEmpty.svelte";
  import { issueDate } from "../issues/presentation";
  import { groupStatus, canArchiveGroup, type Group, type Kind } from "./presentation";
  import GroupProgress from "./GroupProgress.svelte";
  import ModuleLinks from "./ModuleLinks.svelte";
  import type {IssueMember} from "../issues/presentation";
  import ActiveCycleSummary from "./ActiveCycleSummary.svelte";
  import GroupForm from "./GroupForm.svelte";
  import IssueAnalytics from "../issues/IssueAnalytics.svelte";
  import GroupIssues from "./GroupIssues.svelte";
  let {
    slug,
    project,
    kind,
    groupId,
    mayWrite,
    identifier,
    archived = false,
  }: {
    slug: string;
    project: string;
    kind: Kind;
    groupId?: string;
    mayWrite: boolean;
    identifier: string;
    archived?: boolean;
  } = $props();
  const projectBase = $derived("/" + encodeURIComponent(slug) + "/projects/" + encodeURIComponent(project) + "/");
  const apiBase = $derived("/api/workspaces" + projectBase);
  const path = $derived(apiBase + kind + "/"),
    root = $derived(projectBase + kind + "/"),
    archiveRoot = $derived(projectBase + "archives/" + kind + "/");
  let filtering = $state(false),
    query = $state(""),
    sort = $state("name"),
    moduleLayout = $state("list");
  const nameKey = $derived(kind === "cycles" ? "project_cycles.create_cycle" : "project_module.create_module");
  let analytics=$state(false);
  let revision = $state(0),
    editing = $state(false),
    busy = $state(false),
    failed = $state(false);
  const data = $derived.by((): Promise<Group[]> => {
    void revision;
    return groupId
      ? apiRequest("web", path + groupId + "/").then((row) => [row])
      : apiRequest("web", archived ? apiBase + "archived-" + kind + "/" : path);
  });
  const people=$derived(groupId?apiRequest("web",apiBase+"members/") as Promise<IssueMember[]>:undefined);
  function names(ids:string[], roster:IssueMember[]){
    return ids.map(id=>roster.find(row=>row.member.id===id)?.member.display_name??t("unknown_user")).join(", ")||"—";
  }
  async function changeArchive(row: Group) {
    if (busy) return;
    busy = true;
    failed = false;
    try {
      await apiRequest("web", path + row.id + "/archive/", archived ? "DELETE" : "POST");
      if (groupId) location.assign(archiveRoot);
      else revision++;
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
</script>
{#snippet groupRows(visible:Group[])}
      <ul class="collection-rows" class:module-cards={kind==="modules" && moduleLayout==="board"}>{#each visible as row (row.id)}
        <li><Icon name={kind==="cycles"?"Cycles":"Module"}/>
          <div class="collection-item">{#if archived}<strong>{row.name}</strong>{:else}<a data-plane-nav href={root+row.id+"/"}>{row.name}</a>{/if}
            {#if row.description}<small>{row.description}</small>{/if}</div>
          <span class="group-status">{t(groupStatus(kind,row.status))}</span>
          <span class="group-range">{issueDate(row.start_date,document.documentElement.lang)} – {issueDate(row.end_date??row.target_date,document.documentElement.lang)}</span>
          <span class="group-progress" title={t("project_modules.order_by.progress")}><progress value={row.completed_issues} max={row.total_issues||1}></progress>{row.completed_issues}/{row.total_issues}</span>
          {#if archived && mayWrite}<button class="quiet" onclick={()=>changeArchive(row)} disabled={busy}>{t("restore")}</button>{/if}
        </li>
      {/each}</ul>
{/snippet}
<svelte:head><title>{t(kind)} · Backtask</title></svelte:head>
<div class="project-surface">
  {#await data}<p class="collection-message" role="status">{t("loading")}</p>
  {:then rows}
    <header class="collection-bar">
      <div class="collection-heading"><ProjectCrumb/><Icon name={kind==="cycles"?"Cycles":"Module"}/>
        {#if groupId || archived}<a data-plane-nav href={root}>{t(kind)}</a><span aria-hidden="true">/</span>{/if}
        <h1>{groupId?rows[0].name:t(archived?"archives":kind)}</h1>
      </div>
      <div class="collection-actions">
        {#if !groupId && rows.length}
          <button class="quiet" aria-label={t("common.filters")} aria-expanded={filtering} onclick={()=>filtering=!filtering}><Icon name="Search"/></button>
          {#if kind==="modules" && !archived}<select class="collection-select" aria-label={t("common.layout")} bind:value={moduleLayout}><option value="list">{t("project_modules.layout.list")}</option><option value="board">{t("project_modules.layout.board")}</option></select>{/if}
        {/if}
        {#if !archived && mayWrite && !groupId}<a data-plane-nav href={archiveRoot}>{t("archives")}</a>{/if}
        {#if groupId && !archived}<button class="quiet" onclick={()=>analytics=true}>{t("analytics")}</button>{/if}
        {#if groupId && mayWrite && canArchiveGroup(kind,rows[0])}<button class="quiet" onclick={()=>changeArchive(rows[0])} disabled={busy}>{t("archive")}</button>{/if}
        {#if !archived && mayWrite && (!groupId || kind!=="cycles" || rows[0].status!=="COMPLETED")}<button class="project-primary" onclick={()=>editing=true}>{#if !groupId}<span aria-hidden="true">＋ </span>{/if}{t(groupId?"edit":nameKey)}</button>{/if}
      </div>
    </header>
    {#if archived}
      <ArchiveTabs base={projectBase} current={kind}/>
    {/if}
    {#if filtering}<div class="view-search"><Icon name="Search"/><input type="search" aria-label={t("search")} placeholder={t("search")} bind:value={query}/><select aria-label={t("project_modules.order_by.name")} bind:value={sort}><option value="name">{t("name")}</option><option value="due_date">{t("due_date")}</option></select></div>{/if}
    {#if groupId}
      {#if analytics}<IssueAnalytics base={apiBase} title={rows[0].name} filters={(kind==="cycles"?"cycle_id=":"module_id=")+groupId} mayReadStats={mayWrite} close={()=>analytics=false}/>{/if}
      <div class="group-detail">
        <section class="group-content">
          {#if rows[0].description}<p class="collection-description">{rows[0].description}</p>{/if}
          <GroupIssues allowCreate={kind!=="cycles" || rows[0].status!=="COMPLETED"} path={path+groupId+"/"+(kind==="cycles"?"cycle-issues/":"issues/")} {slug} {identifier} {mayWrite} changed={()=>revision++} projectIssues={apiBase+"issues/"} />
        </section>
        <aside class="group-info"><h2>{rows[0].name}</h2><h3>{t("common.properties")}</h3>
          <dl><dt>{t("common.status")}</dt><dd>{t(groupStatus(kind,rows[0].status))}</dd>
          <dt>{t("start_date")}</dt><dd>{issueDate(rows[0].start_date,document.documentElement.lang)}</dd>
          <dt>{t(kind==="cycles"?"project_cycles.end_date":"target_date")}</dt><dd>{issueDate(rows[0].end_date??rows[0].target_date,document.documentElement.lang)}</dd>
          {#if people}{#await people then roster}
            <dt>{t(kind==="cycles"?"common.created_by":"lead")}</dt><dd>{names([kind==="cycles"?rows[0].owned_by_id:rows[0].lead_id].filter((id):id is string=>!!id),roster)}</dd>
            <dt>{t(kind==="cycles"?"assignees":"members")}</dt><dd>{names((kind==="cycles"?rows[0].assignee_ids:rows[0].member_ids)??[],roster)}</dd>
          {:catch}<dd>{t("unknown_user")}</dd>{/await}{/if}
          </dl>
          <GroupProgress row={rows[0]} {kind} path={path+groupId+"/"}/>
          {#if kind==="modules"}<ModuleLinks path={path+groupId+"/module-links/"} {mayWrite}/>{/if}
        </aside>
      </div>
    {:else if !rows.length}<ProjectEmpty {kind} {archived} create={!archived && mayWrite?()=>editing=true:undefined}/>
    {:else}
      {@const results=rows.filter(row=>row.name.toLocaleLowerCase().includes(query.trim().toLocaleLowerCase())).toSorted((a,b)=>sort==="name"?a.name.localeCompare(b.name):String(a.end_date??a.target_date??"9999").localeCompare(String(b.end_date??b.target_date??"9999")))}
      {#if !results.length}<p class="collection-message">{t("common_empty_state.search.title")}</p>
      {:else if kind==="cycles" && !archived}
        {#each ["active_cycle","upcoming_cycle","completed_cycle"] as section}
          {@const list=results.filter(row=>section==="active_cycle"?row.status==="CURRENT":section==="completed_cycle"?row.status==="COMPLETED":["DRAFT","UPCOMING"].includes(row.status))}
          <details class="cycle-section" open={section!=="completed_cycle" || list.length>0}>
            <summary><i class={"cycle-dot "+section}></i>{t("project_cycles."+section+".label")} <small>{list.length}</small></summary>
            {#if list.length}{@render groupRows(list)}{#if section==="active_cycle"}{#each list as cycle}<ActiveCycleSummary row={cycle} {path} {slug} {identifier}/>{/each}{/if}
            {:else if section==="active_cycle"}<div class="active-empty"><img class="empty-light" src={activeLight} alt=""/><img class="empty-dark" src={activeDark} alt=""/><h2>{t("project_cycles.empty_state.active.title")}</h2><p>{t("project_cycles.empty_state.active.description")}</p></div>{/if}
          </details>
        {/each}
      {:else}{@render groupRows(results)}{/if}
    {/if}
    {#if editing && mayWrite}
      <ProjectDialog title={t(groupId?"edit":nameKey)} close={()=>editing=false}>
        <GroupForm {kind} path={path+(groupId?groupId+"/":"")} group={groupId?rows[0]:undefined} saved={()=>{editing=false;revision++;}} />
      </ProjectDialog>
    {/if}
  {:catch}<p class="collection-message" role="alert">{t("something_went_wrong_please_try_again")}</p><button onclick={()=>revision++}>{t("common.retry")}</button>{/await}
  {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
</div>
