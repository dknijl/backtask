<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  import {bt} from "../backtask/text";
  import { getContext } from "svelte";
  import { globalViews, builtinTitle, builtinFilter } from "./globalViews";
  import ViewResults from "./ViewResults.svelte";
  import ProjectDialog from "../project/ProjectDialog.svelte";
  import ProjectEmpty from "../project/ProjectEmpty.svelte";
  import Icon from "../navigation/Icon.svelte";
  import ProjectCrumb from "../navigation/ProjectCrumb.svelte";
  import { issueDate } from "../issues/presentation";

  interface SavedView {
    id: string;
    name: string;
    description: string;
    updated_at: string;
    owned_by: string;
    access: number;
    is_locked: boolean;
    is_favorite: boolean;
    display_filters: Record<string,unknown>;
    display_properties: Record<string,boolean>;
    filters: Record<string, unknown> & { priority?: string[] };
  }
  let {
    slug,
    project,
    viewId,
    builtin,
    actor,
    role,
  }: { builtin?: string; slug: string; project?: string; viewId?: string; actor: string; role: number } = $props();
  const compat=getContext<()=>boolean>("backtask-enabled")?.()??false;
  const tabs=compat?[...globalViews,"notified"]:globalViews;
  const tabLabel=(s:string)=>s==="notified"?bt("notified"):t(builtinTitle(s));
  let extraFilters=$state<Record<string,unknown>>({}), filterDate=$state(""),filterState=$state("");
  const scope = $derived("/" + encodeURIComponent(slug) + (project ? "/projects/" + project : ""));
  const api = $derived("/api/workspaces" + scope + "/views/");
  let search = $state("");
  const matches = (value: string) => value.toLocaleLowerCase().includes(search.trim().toLocaleLowerCase());
  const path = $derived(scope + (project ? "/views/" : "/workspace-views/"));
  let revision = $state(0),
    name = $state(""),
    priority = $state<string[]>([]),
    shared = $state(false);
  let busy = $state(false),
    failed = $state(false),
    confirmDelete = $state(false),
    editing = $state(false),
    adding = $state(false),
    description = $state("");
  const detail = $derived.by((): Promise<SavedView> | null => {
    void revision;
    return viewId ? apiRequest("web", api + viewId + "/") : null;
  });
  const list = $derived.by((): Promise<SavedView[]> | null => {
    void revision;
    return apiRequest("web", api);
  });
  function create() {
    adding = true;
    name = ""; description="";
    priority = [];
    extraFilters={}; filterDate="";filterState="";
    if (compat) {
      const params = new URLSearchParams(location.search);
      if (builtin) for(const [field,value] of builtinFilter(builtin,actor))extraFilters[field]=field==="notified"?true:[value];
      for (const field of ["state","assignees","state_group"]) if(params.get(field))extraFilters[field]=[params.get(field)!];
      if(params.get("issue_search"))extraFilters.name=params.get("issue_search");
      if(params.get("priority"))priority=[params.get("priority")!];
      filterDate=params.get("target_date")??"";
      filterState=params.get("state_group")??"";
    }
    shared = false;
    failed = false;
    editing = true;
  }
  function edit(view: SavedView) {
    adding = false;
    name = view.name; description=view.description;
    extraFilters={...view.filters};filterDate=String(view.filters.target_date??"");
    filterState=Array.isArray(view.filters.state_group)&&view.filters.state_group.length===1?String(view.filters.state_group[0]):"";
    priority = Array.isArray(view.filters.priority) ? [...view.filters.priority] : [];
    shared = view.access === 1;
    editing = true;
    failed = false;
  }

  async function save(event: SubmitEvent, view?: SavedView) {
    event.preventDefault();
    if (busy) return;
    busy = true;
    failed = false;
    try {
      const filters:Record<string,unknown> = {...(view?.filters??extraFilters),priority:priority.length?priority:null};
      if(compat){
        if(filterDate || view?.filters.target_date)filters.target_date=filterDate||null;
        if(filterState || Array.isArray(view?.filters.state_group) && view.filters.state_group.length===1)filters.state_group=filterState?[filterState]:null;
      }
      const saved: SavedView = await apiRequest("web", api + (view ? view.id + "/" : ""), view ? "PATCH" : "POST", {
        name, description,
        access: shared ? 1 : 0,
        ...(!view || Object.keys(filters).some(key=>JSON.stringify(view.filters[key]??null)!==JSON.stringify(filters[key]??null))?{filters}:{}),
      });
      if (view) {
        editing = false;

        revision++;
      } else {
        window.location.assign(path + saved.id + "/");
      }
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }

  async function remove(view: SavedView) {
    if (busy) return;
    busy = true;
    failed = false;
    try {
      await apiRequest("web", api + view.id + "/", "DELETE");
      window.location.assign(path);
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
</script>

{#snippet form(view?: SavedView)}
  <form onsubmit={(event) => save(event, view)} aria-busy={busy}>
    <label>{t("name")} <input name="view_name" bind:value={name} maxlength="255" required /></label>
    <label>{t("description")}<textarea name="view_description" bind:value={description}></textarea></label>
    <fieldset>
      <legend>{t("priority")}</legend>
      {#each ["urgent", "high", "medium", "low", "none"] as value (value)}
        <label class="inline-control"><input type="checkbox" name="view_priority" {value} bind:group={priority} /> {t(value)}</label>
      {/each}
    </fieldset>
    {#if compat}<label>{t("due_date")}<input name="view_due" type="date" bind:value={filterDate}/></label>
      <label>{t("common.state_group")}<select bind:value={filterState}><option value="">{t("common.all")}</option>{#each ["backlog","unstarted","started","completed","cancelled"] as s}<option value={s}>{t("workspace_projects.state."+s)}</option>{/each}</select></label>{/if}
    <label>{t("private") + " / " + t("members")}
      <select name="view_access" bind:value={shared}>
        <option value={false}>{t("private")}</option><option value={true}>{t("members")}</option>
      </select>
    </label>
    <button type="submit" class="project-primary" disabled={busy}>{t(view ? "save_changes" : "common.create")}</button>
    {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
  </form>
{/snippet}

<svelte:head><title>{t("views")} · Backtask</title></svelte:head>
<div class="project-surface">
{#if viewId || builtin}
  {#await detail}<p role="status" class="collection-message">{t("loading")}</p>
  {:then view}
    {#snippet actions()}
      {#if view}
        {#if view.owned_by===actor && !view.is_locked}<button class="quiet" onclick={()=>edit(view)}>{t("edit")}</button>{/if}
        {#if view.owned_by===actor || role===20}<button class="quiet" onclick={()=>confirmDelete=true}>{t("delete")}</button>{/if}
      {/if}
      {#if !project}<button class="project-primary" onclick={create}>{t("workspace_views.add_view")}</button>{/if}
    {/snippet}
    <ViewResults {slug} {project} {actor} {role} {path} {api} {builtin} row={view??undefined} {actions} rows={list}/>
    {#if editing}<ProjectDialog title={t(!adding && view?"edit":"power_k.creation_actions.create_view")} close={()=>editing=false}>{@render form(adding?undefined:view??undefined)}</ProjectDialog>{/if}
    {#if confirmDelete && view}<ProjectDialog title={t("delete")+" · "+view.name} close={()=>confirmDelete=false}>
      <div class="collection-actions"><button class="quiet" onclick={()=>confirmDelete=false}>{t("cancel")}</button><button class="project-primary" onclick={()=>remove(view)} disabled={busy}>{t("confirm")}</button></div>
    </ProjectDialog>{/if}
  {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}
{:else}
  <header class="collection-bar"><div class="collection-heading"><ProjectCrumb/><Icon name="Views"/><h1>{t("views")}</h1></div>
    <button class="project-primary" onclick={create}><span aria-hidden="true">＋ </span>{t("power_k.creation_actions.create_view")}</button>
  </header>
  <div class="view-search"><Icon name="Search"/><input type="search" bind:value={search} placeholder={t("search")} aria-label={t("search")}/></div>
  {#if !project}<ul class="collection-rows">{#each tabs.filter(key=>matches(tabLabel(key))) as key}<li><div class="collection-item"><a data-plane-nav href={path+key+"/"}>{tabLabel(key)}</a></div></li>{/each}</ul>
  {/if}
  {#await list}<p class="collection-message" role="status">{t("loading")}</p>
  {:then views}
    {#if views?.length}<ul class="collection-rows">{#each views.filter(view=>matches(view.name)) as view (view.id)}<li><Icon name="Views"/><div class="collection-item"><a data-plane-nav href={path+view.id+"/"}>{view.name}</a>{#if view.description}<small>{view.description}</small>{/if}</div><span class="group-status">{t(view.access===0?"private":"members")}</span><time datetime={view.updated_at}>{issueDate(view.updated_at,document.documentElement.lang)}</time></li>{/each}</ul>
    {:else if !search}<ProjectEmpty kind="views" scope={project?"project":"workspace"} {create}/>{/if}
  {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}
  {#if editing}<ProjectDialog title={t("power_k.creation_actions.create_view")} close={()=>editing=false}>{@render form()}</ProjectDialog>{/if}
{/if}
{#if failed && !editing}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
</div>
