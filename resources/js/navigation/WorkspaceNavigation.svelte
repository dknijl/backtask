<script lang="ts">
  import { type Snippet } from "svelte";
  import Icon from "./Icon.svelte";
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  import type { NavLink, NavProject } from "./project";
  import { projectTabs } from "./project";
  import { sortedLinks, tabKey, type SidebarItems, type NavMode, type TabPreferences } from "./preferences";
  import ProjectDialog from "../project/ProjectDialog.svelte";
  let {
    base,
    personal,
    directory,
    nav,
    role,
    project,
    mode = $bindable(),
    limit = $bindable(),
    projectPrefs = $bindable(),
    customize = $bindable(false),
    openFavorites,
  }: {
    base: string;
    personal: NavLink[];
    directory: NavLink[];
    nav: Snippet<[NavLink]>;
    role: number;
    project?: NavProject;
    mode: NavMode;
    limit: number;
    projectPrefs: TabPreferences;
    customize?: boolean;
    openFavorites: () => void;
  } = $props();
  const api = $derived("/api/workspaces" + base + "/");
  const links = $derived(
    [
      ...personal.slice(1),
      ...directory.slice(1),
      ...(role >= 15 ? [{ path: base + "/active-cycles/", key: "active_cycles", icon: "Cycles" }] : []),
    ].map((link) => ({ key:link.key, icon:link.icon, path:link.path, pref:link.key.replace("sidebar.", "") }))
  );
  let preferences = $state<SidebarItems>({}),
    ready = $state(false),
    more = $state(false),
    busy = $state(false),
    failed = $state(false);
  let projectValues: Record<string, unknown> = {};
  const ordered = $derived(sortedLinks(links, preferences));
  function pinned(link: { pref: string }) {
    return preferences[link.pref]?.is_pinned ?? ["your_work", "drafts", "stickies"].includes(link.pref);
  }
  let lastRead = 0;
  async function load() {
    const current = ++lastRead;
    ready = false;
    failed = false;
    try {
      const [items, settings, p] = await Promise.all([
        apiRequest("web", api + "sidebar-preferences/"),
        apiRequest("web", api + "user-properties/"),
        project ? apiRequest("web", api + "projects/" + project.id + "/user-properties/") : null,
      ]);
      if (current !== lastRead) return;
      preferences = items;
      mode = settings.navigation_control_preference;
      limit = settings.navigation_project_limit;
      projectValues = p?.preferences ?? {};
      projectPrefs = p?.preferences?.navigation ?? {};
      ready = true;
    } catch {
      if (current === lastRead) failed = true;
    }
  }
  // Project membership arrives after the workspace shell's first paint.
  $effect(() => {
    void base;
    void project?.id;
    void load();
  });
  async function mutate(path: string, data: Record<string, unknown> | Array<Record<string, unknown>>) {
    if (busy) return;
    busy = true;
    failed = false;
    try {
      await apiRequest("web", api + path, "PATCH", data);
      await load();
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
  function pin(link: { pref: string }) {
    void mutate("sidebar-preferences/", [{ key: link.pref, is_pinned: !pinned(link) }]);
  }
  function reorder(key: string, rank: number) {
    if (!Number.isInteger(rank) || rank < 1 || rank > ordered.length) return;
    const keys = ordered.map((link) => link.pref).filter((pref) => pref !== key);
    keys.splice(rank - 1, 0, key);
    void mutate(
      "sidebar-preferences/",
      keys.map((pref, i) => ({ key: pref, sort_order: 65535 + 10000 * i }))
    );
  }
  function saveTabs(change: TabPreferences) {
    if (project)
      void mutate("projects/" + project.id + "/user-properties/", {
        preferences: { ...projectValues, navigation: { ...projectPrefs, ...change } },
      });
  }
  function toggleHidden(path: string) {
    const key = tabKey(path),
      hidden = projectPrefs.hide_in_more_menu ?? [];
    saveTabs({ hide_in_more_menu: hidden.includes(key) ? hidden.filter((tab) => tab !== key) : [...hidden, key] });
  }
</script>
{@render nav(personal[0])}
{#each ordered.filter(link=>personal.some(item=>item.key===link.key)&&pinned(link)) as link (link.key)}{@render nav(link)}{/each}
<details open class="nav-group"><summary>{t("sidebar.workspace")}</summary>
  {@render nav(directory[0])}
  {#each ordered.filter(link=>!personal.some(item=>item.key===link.key)&&pinned(link)) as link (link.key)}{@render nav(link)}{/each}
  <button class="side-link" aria-expanded={more} onclick={()=>more=!more}><Icon name="MoreHorizontal"/>{t(more?"sidebar.hide":"sidebar.more")}</button>
  {#if more}
    {#each ordered.filter(link=>!pinned(link)) as link (link.key)}{@render nav(link)}{/each}
    <a data-plane-nav class="side-link" href={base+"/settings/"}><Icon name="Settings"/>{t("workspace_settings.label")}</a>
    {#if role>=15}<button class="side-link" onclick={openFavorites}><Icon name="Star"/>{t("favorites")}</button>{/if}
  {/if}
</details>
{#if failed && !customize}<button class="side-link" onclick={load}>{t("common.retry")}</button>{/if}
{#if customize}
  <ProjectDialog title={t("customize_navigation")} close={()=>customize=false}>
    <div class="sidebar-options">
      {#if !ready && !failed}<p role="status">{t("loading")}</p>{/if}
      <fieldset disabled={busy||!ready}><legend>{t("sidebar.workspace")}</legend>
      {#each ordered as link,i (link.pref)}<div class="sidebar-option">
        <span><Icon name={link.icon}/>{t(link.key)}</span>
        <input type="checkbox" aria-label={t("pin")+" · "+t(link.key)} checked={pinned(link)} onchange={()=>pin(link)}/>
        <input class="sidebar-rank" type="number" min="1" max={ordered.length} aria-label={t("common.order_by.label")+" · "+t(link.key)} value={i+1} onchange={e=>reorder(link.pref,e.currentTarget.valueAsNumber)}/>
      </div>{/each}</fieldset>
      <fieldset disabled={busy||!ready}><legend>{t("projects")}</legend>
        <select aria-label={t("customize_navigation")} value={mode} onchange={e=>mutate("user-properties/",{navigation_control_preference:e.currentTarget.value})}><option value="ACCORDION">{t("accordion_navigation_control")}</option><option value="TABBED">{t("horizontal_navigation_bar")}</option></select>
        <label>{t("show_limited_projects_on_sidebar")}<input type="number" name="navigation_project_limit" min="1" step="1" value={limit} onchange={e=>{const n=e.currentTarget.valueAsNumber;if(Number.isSafeInteger(n)&&n>0)void mutate("user-properties/",{navigation_project_limit:n});}}/></label>
      </fieldset>
      {#if project}
        <fieldset disabled={busy||!ready}><legend>{project.name}</legend>
          {#each projectTabs(project) as tab (tab.path)}<label class="sidebar-option"><span><Icon name={tab.icon}/>{t(tab.key)}</span><input type="checkbox" checked={!(projectPrefs.hide_in_more_menu??[]).includes(tabKey(tab.path))} onchange={()=>toggleHidden(tab.path)}/></label>{/each}
          <label>{t("common.default")}<select name="default_tab" value={projectPrefs.default_tab??"work_items"} onchange={e=>saveTabs({default_tab:e.currentTarget.value})}>{#each projectTabs(project) as tab (tab.path)}<option value={tabKey(tab.path)}>{t(tab.key)}</option>{/each}</select></label>
        </fieldset>
      {/if}
      {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button onclick={load}>{t("common.retry")}</button>{/if}
    </div>
  </ProjectDialog>
{/if}
