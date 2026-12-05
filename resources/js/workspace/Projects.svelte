<script lang="ts">
  import { apiRequest } from "../auth/client";
  import NewProject from "./NewProject.svelte";
  import { onMount } from "svelte";
  import emptyProject from "../../images/project.svg?url";
  import Icon from "../navigation/Icon.svelte";
  import { projectEmoji, type Logo } from "../navigation/project";

  import { t } from "../surface";

  type Project = {
    network: number; favorite_id?:string|null;
    logo_props?: Logo;
    cover_image_url?: string;
    archived_at?: string | null;
    total_members?: number;
    lead_name?:string; created_at:string; sort_order?:number;
    can_join?: boolean;
    member_role?: number;
    page_view?: boolean;
    issue_views_view?: boolean;
    cycle_view?: boolean;
    module_view?: boolean;
    id: string;
    identifier: string;
    name: string;
  };
  let { slug, role, mayCreate, archived = false, settings = false, compatibility=false }: { slug: string; role: number; mayCreate?:boolean; archived?: boolean; settings?: boolean; compatibility?:boolean } = $props();
  let creating=$state(false);
  const requestedScope=new URLSearchParams(location.search).get("scope");
  let query = $state(""), membership = $state(requestedScope === "mine" || requestedScope === "favorites" ? requestedScope : "all");
  let showSearch=$state(false),networkFilter=$state("all"),order=$state("created_at");
  let filterMenu:HTMLDetailsElement,sortMenu:HTMLDetailsElement;
  const orderKeys=["created_at","name","members_length","manual"];
  function sortProjects(a:Project,b:Project) {
    if(order==="name")return a.name.localeCompare(b.name);
    if(order==="members_length")return (b.total_members??0)-(a.total_members??0);
    if(order==="manual")return (a.sort_order??0)-(b.sort_order??0);
    return a.created_at.localeCompare(b.created_at);
  }
  onMount(() => { const stored=localStorage.getItem("plane:projects:order");if(stored && orderKeys.includes(stored))order=stored;if (new URLSearchParams(location.search).get("create") === "1" && (mayCreate ?? role >= 15) && !archived) creating=true });
  const ui = $derived("/" + encodeURIComponent(slug));
  let restoring = $state(""), restoreError = $state("");
  async function restore(id:string) {
    if(restoring) return;
    restoring=id; restoreError="";
    try { await apiRequest("web",path + id + "/archive/","DELETE"); revision++; window.dispatchEvent(new Event("plane:projects-changed")); }
    catch {restoreError=id} finally {restoring=""}
  }
  const path = $derived("/api/workspaces/" + encodeURIComponent(slug) + "/projects/");
  let joining=$state(""),joinError=$state("");
  let revision = $state(0);
  const projects = $derived.by((): Promise<Project[]> => {
    void revision;
    return apiRequest("web", path);
  });
  async function star(project:Project) {
    if (joining) return; joining=project.id; joinError="";
    const api="/api/workspaces/"+encodeURIComponent(slug)+"/user-favorites/";
    try {
      if(project.favorite_id) await apiRequest("web",api+project.favorite_id+"/","DELETE");
      else await apiRequest("web",api,"POST",{entity_type:"project",entity_identifier:project.id,project_id:project.id});
      revision++;
    } catch {joinError=project.id} finally {joining=""}
  }


  async function join(id: string) {
    if (joining) return;
    joining = id;
    joinError = "";
    try {
      await apiRequest("web", "/api/users/me/workspaces/" + encodeURIComponent(slug) + "/projects/invitations/", "POST", {
        project_ids: [id],
      });
      revision++;
      window.dispatchEvent(new Event("plane:projects-changed"));
    } catch {
      joinError = id;
    } finally {
      joining = "";
    }
  }

</script>
<svelte:head><title>{t(archived ? "archives":"projects")} · Backtask</title></svelte:head>
<header class="list-toolbar directory-toolbar">{#if compatibility && role>=15}<a data-plane-nav href={ui+(archived?"/projects/":"/projects/archives/")}>{t(archived?"projects":"archives")}</a>{/if}<h1><Icon name={archived ? "Archive":"Projects"} />{t(archived ? "archives" : "projects")}</h1>
  <button class="plane-icon-button" aria-label={t("search")} aria-expanded={showSearch} onclick={()=>{showSearch=!showSearch;if(showSearch)requestAnimationFrame(()=>document.getElementById("project-search")?.focus());else query=""}}><Icon name="Search"/></button>
  {#if showSearch}<input id="project-search" class="directory-search" type="search" aria-label={t("search")} placeholder={t("search")} bind:value={query}/>{/if}
  <details class="directory-menu" bind:this={sortMenu}><summary>{t("workspace_projects.sort."+order)}</summary><div>{#each orderKeys as key}<button aria-pressed={order===key} onclick={()=>{order=key;localStorage.setItem("plane:projects:order",key);sortMenu.open=false}}>{t("workspace_projects.sort."+key)}</button>{/each}</div></details>
  <details class="directory-menu" bind:this={filterMenu}><summary>{t("common.filters")}</summary><div>
    <label>{t("projects")}<select bind:value={membership} onchange={e=>{if(compatibility){const url=new URL(location.href);url.searchParams.set("scope",e.currentTarget.value);history.replaceState(history.state,"",url)}}}><option value="all">{t("workspace_analytics.all_projects")}</option><option value="mine">{t("workspace_projects.scope.my_projects")}</option>{#if compatibility}<option value="favorites">{t("favorites")}</option>{/if}</select></label>
    <label>{t("workspace_projects.network.label")}<select bind:value={networkFilter}><option value="all">{t("common.all")}</option><option value="0">{t("workspace_projects.network.private.title")}</option><option value="2">{t("workspace_projects.network.public.title")}</option></select></label>
    <button onclick={()=>filterMenu.open=false}>{t("common.done")}</button></div></details>
  {#if (mayCreate ?? role >= 15) && !archived}<button class="directory-create" aria-label={t("add_project")} onclick={() => creating=true}><span class="full-caption">{t("add_project")}</span><span class="short-caption">{t("common.project")}</span></button>{/if}
</header>
{#await projects}<p role="status">{t("loading")}</p>
{:then rows}
  {@const visible = rows.filter(p => !!p.archived_at === archived && (membership !== "mine" || p.member_role) && (membership !== "favorites" || p.member_role && p.favorite_id) && (networkFilter==="all" || String(p.network)===networkFilter) && (p.name + " " + p.identifier).toLocaleLowerCase().includes(query.trim().toLocaleLowerCase())).sort(sortProjects)}
  <ul class="project-grid" class:settings-list={settings}>{#each visible as project (project.id)}
    <li class="project-card">
      <div class="project-cover">
        {#if project.cover_image_url}<img src={project.cover_image_url} referrerpolicy="no-referrer" alt=""/>{/if}
        <span class="project-mark">{#if projectEmoji(project.logo_props)}{projectEmoji(project.logo_props)}{:else}<Icon name="Projects" size={20}/>{/if}</span>
        {#if project.member_role && !archived}<a data-plane-nav class="card-settings" href={ui + "/settings/projects/" + project.id + "/"} aria-label={t("settings")} title={t("settings")}><Icon name="Settings"/></a>{/if}
      </div>
      <div class="project-summary">
        <h2>{#if project.member_role && (!archived || compatibility)}<a data-plane-nav href={settings ? ui + "/settings/projects/" + project.id + "/" : ui + "/projects/" + project.id + "/"}>{project.name}</a>{:else}{project.name}{/if}</h2>
        <div>{project.identifier} {#if project.network === 0}<Icon name="Lock" size={12}/>{/if}</div>
        <div class="project-lead"><Icon name="User" size={13}/>{project.lead_name || t("workspace_projects.card.no_lead")}</div>
      </div>
      <footer>
        {#if compatibility && role>=15 && !archived && project.member_role}<button disabled={!!joining} aria-pressed={!!project.favorite_id} aria-label={t(project.favorite_id?"remove_from_favorites":"add_to_favorites")} onclick={()=>star(project)}>{project.favorite_id?"★":"☆"}</button>{/if}
        {#if archived}<span>{t("workspace_projects.card.archived")}</span>{#if role===20 || (project.member_role ?? 0) >= (compatibility?20:15)}<button class="secondary" disabled={!!restoring} onclick={() => restore(project.id)}>{t("restore")}</button>{/if}
        {:else if project.member_role}<span class="joined">{t("workspace_projects.card.joined")}</span>
        {:else if project.can_join}<button disabled={!!joining} onclick={() => join(project.id)}>{t("common.join")}</button>{/if}
        {#if project.total_members !== undefined}<span title={t("members")}><Icon name="Members"/> {project.total_members}</span>{/if}
      </footer>
      {#if joinError === project.id || restoreError === project.id}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
    </li>{/each}</ul>
  {#if !visible.length}<div class="directory-empty"><img src={emptyProject} alt="" width="160" height="160"/><h2>{t(!archived && !query && !rows.length ? "workspace_projects.empty_state.general.title":"common.search.no_results.title")}</h2></div>{/if}
{:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button onclick={() => revision++}>{t("common.retry")}</button>{/await}
{#if (mayCreate ?? role >= 15) && !archived && creating}
  <NewProject {slug} close={()=>creating=false} changed={()=>{revision++;window.dispatchEvent(new Event("plane:projects-changed"))}}/>
{/if}
