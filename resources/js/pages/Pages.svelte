<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  import { documentDiffText } from "./markdown";
  import { newPageSnapshot } from "./document";
  import ProjectEmpty from "../project/ProjectEmpty.svelte";
  import Icon from "../navigation/Icon.svelte";
  import ProjectCrumb from "../navigation/ProjectCrumb.svelte";
  import ProjectDialog from "../project/ProjectDialog.svelte";
  import { issueDate } from "../issues/presentation";
  import "../../css/page-editor.css";
  import DocumentLibrary from "./DocumentLibrary.svelte";
  import PageActions from "./PageActions.svelte";
  import ReadPage from "./ReadPage.svelte";
  import PagePane from "./PagePane.svelte";
  import LivePage from "./LivePage.svelte";

  type Page = {
    id: string;
    name: string;
    owned_by: string;
    access: number;
    updated_at: string;
    archived_at?: string | null;
    description_html?: string;
    mayWrite?: boolean;
    canonicalReady?: boolean;
    is_locked: boolean;
    mayChangeAccess: boolean;
    mayDuplicate: boolean;
    mayArchive: boolean;
    mayToggleLock: boolean;
    description_json?: unknown;
  };
  let {
    slug,
    project,
    pageId,
    actor,
    mayWrite,
    socketPath,compatibility=false,
  }: { slug: string; project: string; pageId?: string; actor: string; mayWrite: boolean; socketPath: string; compatibility?:boolean } = $props();
  const path = $derived(
    "/api/workspaces/" + encodeURIComponent(slug) + "/projects/" + encodeURIComponent(project) + "/pages/"
  );
  const root = $derived("/" + encodeURIComponent(slug) + "/projects/" + encodeURIComponent(project) + "/pages/");
  let revision = $state(0),
    saved = $state(false),
    editor = $state<LivePage>();
  let paper = $state<HTMLElement>(),
    pane = $state(paneTab());
  function paneTab() {
    const value = new URL(location.href).searchParams.get("paneTab");
    return value && ["outline", "assets", "info", "version_history"].includes(value) ? value : "";
  }
  function openPane(value: string) {
    const url = new URL(location.href);
    if (value) url.searchParams.set("paneTab", value);
    else url.searchParams.delete("paneTab");
    history.pushState(history.state, "", url);
    pane = value;
  }
  function preferences() {
    try {
      return JSON.parse(localStorage.getItem("pages_config") ?? "{}") ?? {};
    } catch {
      return {};
    }
  }
  let config = $state<Record<string, unknown>>(preferences());
  function changePref(key: string, value: boolean) {
    config = { ...preferences(), [key]: value };
    localStorage.setItem("pages_config", JSON.stringify(config));
  }
  function refresh() {
    saved = false;
    revision++;
  }
  const details = $derived.by((): Promise<Page[]> => {
    void revision;
    return pageId
      ? apiRequest("web", path + encodeURIComponent(pageId) + "/").then((row) => [row])
      : apiRequest("web", path);
  });
  let search = $state(""),
    orderBy = $state("updated_at");
  function pageOrder(first: Page, second: Page) {
    if (orderBy === "name") return first.name.localeCompare(second.name, document.documentElement.lang);
    return second.updated_at.localeCompare(first.updated_at);
  }
  let creating = $state(false),
    tab = $state<"public" | "private" | "archives">("public");
  function openCreate() {
    name = "";
    access = tab === "private" ? 1 : 0;
    failed = false;
    creating = true;
  }
  let name = $state(""),
    access = $state(0),
    saving = $state(false),
    failed = $state(false);
  async function create(event: SubmitEvent) {
    event.preventDefault();
    if (saving) return;
    saving = true;
    failed = false;
    try {
      const page = await apiRequest("web", path, "POST", { name, access, description_binary: newPageSnapshot(name) });
      if (typeof page.id !== "string") throw new Error("Missing page identifier");
      location.assign(root + encodeURIComponent(page.id) + "/");
    } catch {
      failed = true;
      saving = false;
    }
  }
  function plainText(html: string) {
    const inert = document.createElement("template");
    inert.innerHTML = html;
    return inert.content.textContent ?? "";
  }
</script>
<svelte:window onpopstate={()=>pane=paneTab()}/>
<svelte:head><title>{t("pages")} · Backtask</title></svelte:head>
{#if compatibility && !pageId}<DocumentLibrary {path} {root} {slug} {project} {mayWrite} {actor}/>{:else}
<div class="project-surface">
  {#await details}<p class="collection-message" role="status">{t("loading")}</p>
  {:then rows}
    <header class="collection-bar">
      <div class="collection-heading"><ProjectCrumb/><Icon name="Pages"/>
        {#if pageId}<a data-plane-nav href={root}>{t("pages")}</a><span aria-hidden="true">/</span><strong>{rows[0].name}</strong>
        {:else}<h1>{t("pages")}</h1>{/if}
      </div>
      {#if pageId}<PageActions row={rows[0]} path={path+pageId+"/"} {root} {slug} {project} {saved} {refresh} {openPane} {pane} {config} {changePref}/>{:else if mayWrite}<button class="project-primary" onclick={openCreate}><span aria-hidden="true">＋ </span>{t("power_k.creation_actions.create_page")}</button>{/if}
    </header>
    {#if pageId}
      <div class="page-workspace" class:with-pane={Boolean(pane)}><article class="page-paper" bind:this={paper} class:page-wide={Boolean(config.full_width)} class:page-sticky={config.sticky_toolbar!==false}>
        {#if rows[0].mayWrite && rows[0].canonicalReady}
          <LivePage bind:this={editor} bind:saved {project} id={pageId} {slug} {actor} {socketPath} initialTitle={rows[0].name} initialText={plainText(rows[0].description_html ?? "")} />
        {:else}
          <h1>{rows[0].name}</h1>
          <p role="status">{t("page_navigation_pane.tabs.version_history.view_only")}</p>
          <ReadPage {slug} {project} content={rows[0].description_json} html={rows[0].description_html} plain={plainText(rows[0].description_html ?? "")}/>
        {/if}
      </article>{#if pane && paper}<PagePane currentText={()=>editor?.comparisonText()??documentDiffText(rows[0].description_json,plainText(rows[0].description_html??""))} {paper} {slug} {project} tab={pane} change={openPane} path={path+pageId+"/versions/"} restore={rows[0].mayWrite && saved && editor ? (snapshot)=>editor!.restore(snapshot):undefined} />{/if}</div>
    {:else}
      <nav class="collection-tabs" aria-label={t("pages")}>{#each ["public","private","archives"] as section}
        <button aria-current={tab===section?"page":undefined} onclick={()=>tab=section as typeof tab}>{t(section)}</button>{/each}
        <div class="collection-tools"><input type="search" bind:value={search} aria-label={t("search")} placeholder={t("search")}/>
          <select bind:value={orderBy} aria-label={t("common.order_by.label")}><option value="updated_at">{t("common.order_by.last_updated")}</option><option value="name">{t("name")}</option></select>
        </div></nav>
      {@const visible=rows.filter(row=>(tab==="archives"?Boolean(row.archived_at):!row.archived_at && row.access===(tab==="public"?0:1)) && row.name.toLocaleLowerCase().includes(search.trim().toLocaleLowerCase())).toSorted(pageOrder)}
      {#if visible.length}
        <ul class="collection-rows">{#each visible as row (row.id)}<li><Icon name="Pages"/>
          <div class="collection-item"><a data-plane-nav href={root+row.id+"/"}>{row.name}</a></div>
          <span>{t(row.access===1?"private":"public")}</span><time title={t("project_view.sort_by.updated_at")} datetime={row.updated_at}>{issueDate(row.updated_at,document.documentElement.lang)}</time>
          <PageActions {row} path={path+row.id+"/"} {root} {slug} {project} saved={true} {refresh} {openPane} {pane} {config} {changePref} detail={false}/>
        </li>{/each}</ul>
      {:else if search.trim()}<p class="collection-message">{t("common.search.no_results.title")}</p>{:else if tab==="archives"}<div class="project-empty"><div><header><h2>{t("project_empty_state.archive_pages.title")}</h2><p>{t("project_empty_state.archive_pages.description")}</p></header></div></div>
      {:else}<ProjectEmpty kind="pages" create={mayWrite?openCreate:undefined}/>{/if}
      {#if creating && mayWrite}
        <ProjectDialog title={t("power_k.creation_actions.create_page")} close={()=>creating=false}>
          <form onsubmit={create} aria-busy={saving}>
            <label>{t("name")}<input name="name" required maxlength="255" bind:value={name}/></label>
            <label>{t("workspace_projects.network.label")}<select name="access" bind:value={access}><option value={0}>{t("common.project")}</option><option value={1}>{t("private")}</option></select></label>
            {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
            <button class="project-primary" disabled={saving}>{t(saving?"saving":"common.create")}</button>
          </form>
        </ProjectDialog>
      {/if}
    {/if}
  {:catch}<p class="collection-message" role="alert">{t("something_went_wrong_please_try_again")}</p><button onclick={()=>revision++}>{t("common.retry")}</button>{/await}
</div>
{/if}
