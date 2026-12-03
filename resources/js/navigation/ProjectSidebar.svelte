<script lang="ts">
  import { onMount } from "svelte";
  import { apiRequest } from "../auth/client";
  import { t, type Boot } from "../surface";
  import ProjectDialog from "../project/ProjectDialog.svelte";
  import Publication from "../workspace/Publication.svelte";
  import Icon from "./Icon.svelte";
  import ProjectLogo from "./ProjectLogo.svelte";
  import { projectTabs, type NavProject } from "./project";
  import { tabKey, type NavMode, type TabPreferences } from "./preferences";
  let {
    base,
    boot,
    joined,
    limit,
    prefs,
    mode,
    role,
    ready,
    favorite,
    isFavorite,
  }: {
    base: string;
    boot: Boot;
    joined: NavProject[];
    limit: number;
    prefs: TabPreferences;
    mode: NavMode;
    role: number;
    ready: boolean;
    favorite: (id: string) => void;
    isFavorite: (id: string) => boolean;
  } = $props();
  let open = $state(true),
    all = $state(false),
    expanded = $state<Record<string, boolean>>({});
  let moreTabs = $state<Record<string, boolean>>({});
  let menu = $state(""),
    message = $state(""),
    publication = $state<NavProject | null>(null),
    leaving = $state<NavProject | null>(null),
    busy = $state(false);
  const visible = $derived(
    joined.filter((p, i) => all || i < limit || p.id === boot.projectId),
  );
  const prefix = (p: NavProject) => base + "/projects/" + p.id;
  const isOpen = (id: string) => expanded[id] ?? id === boot.projectId;
  const hidden = (p: NavProject, path: string) =>
    p.id === boot.projectId && prefs.hide_in_more_menu?.includes(tabKey(path));
  const selected = (p: NavProject, path: string) =>
    p.id === boot.projectId &&
    ((location.pathname.replace(/\/+$/, "") + "/").startsWith(prefix(p) + "/" + path + "/") ||
      (path === "issues" && boot.screen === "work-item"));
  function closeMenu(focus = false) {
    if (focus && menu) document.getElementById("project-menu-" + menu)?.focus();
    menu = "";
    message = "";
  }
  onMount(() => {
    open =
      Boolean(boot.projectId) ||
      localStorage.getItem("isAllProjectsListOpen") !== "false";
    function outside(e: MouseEvent) {
      if (!(e.target instanceof Element && e.target.closest(".project-row")))
        closeMenu();
    }
    function escape(e: KeyboardEvent) {
      if (e.key === "Escape" && menu) {
        e.stopImmediatePropagation();
        closeMenu(true);
      }
    }
    document.addEventListener("click", outside);
    window.addEventListener("keydown", escape, true);
    return () => {
      document.removeEventListener("click", outside);
      window.removeEventListener("keydown", escape, true);
    };
  });
  function activate(e: MouseEvent, p: NavProject) {
    if (
      mode !== "ACCORDION" ||
      e.ctrlKey ||
      e.metaKey ||
      e.shiftKey ||
      e.altKey
    )
      return;
    e.preventDefault();
    expanded[p.id] = !isOpen(p.id);
  }
  async function copy(p: NavProject) {
    try {
      await navigator.clipboard.writeText(
        new URL(prefix(p) + "/", location.href).href,
      );
      message = t("common.copied");
    } catch {
      message = t("something_went_wrong_please_try_again");
    }
  }
  async function leave(p: NavProject) {
    busy = true;
    message = "";
    try {
      await apiRequest(
        "web",
        "/api/workspaces" + prefix(p) + "/members/leave/",
        "POST",
        {},
      );
      location.assign(base + "/projects/");
    } catch {
      message = t("something_went_wrong_please_try_again");
    } finally {
      busy = false;
    }
  }
</script>

<section class="project-nav-group nav-group" aria-label={t("projects")}>
  <div class="project-nav-heading">
    <button
      class="group-disclosure"
      aria-expanded={open}
      onclick={() => {
        open = !open;
        localStorage.setItem("isAllProjectsListOpen", String(open));
      }}
    >
      {t("projects")}<Icon
        name={open ? "ChevronDown" : "ChevronRight"}
        size={12}
      />
    </button>
    {#if ready && (boot.mayCreateProject ?? role >= 15)}<a
        data-plane-nav
        class="plane-icon-button group-add"
        href={base + "/projects/?create=1"}
        title={t("create_project")}
        aria-label={t("aria_labels.projects_sidebar.create_new_project")}
        ><Icon name="Add" size={14} /></a
      >{/if}
  </div>
  {#if open}
    {#each visible as p (p.id)}
      <div class="project-row" class:menu-open={menu === p.id}>
        <a
          data-plane-nav={mode === "TABBED" ? true : undefined}
          class="side-link project-link"
          href={prefix(p) + "/"}
          aria-expanded={mode === "ACCORDION" ? isOpen(p.id) : undefined}
          aria-current={p.id === boot.projectId && mode === "TABBED"
            ? "page"
            : undefined}
          onclick={(e) => activate(e, p)}
        >
          <ProjectLogo logo={p.logo_props} /><span>{p.name}</span>
        </a>
        <div class="project-row-tools">
          <button
            id={"project-menu-" + p.id}
            class="plane-icon-button"
            aria-label={t(
              "aria_labels.projects_sidebar.toggle_quick_actions_menu",
            )}
            aria-expanded={menu === p.id}
            onclick={() => {
              menu = menu === p.id ? "" : p.id;
              message = "";
            }}><Icon name="MoreHorizontal" size={14} /></button
          >
          {#if mode === "ACCORDION"}<button
              class="plane-icon-button"
              aria-expanded={isOpen(p.id)}
              aria-label={t(
                "aria_labels.projects_sidebar." +
                  (isOpen(p.id) ? "close_project_menu" : "open_project_menu"),
              )}
              onclick={() => (expanded[p.id] = !isOpen(p.id))}
              ><Icon
                name={isOpen(p.id) ? "ChevronDown" : "ChevronRight"}
                size={14}
              /></button
            >{/if}
        </div>
        {#if menu === p.id}<div class="plane-menu project-quick-menu">
            {#if p.member_role === 20}<button
                onclick={() => {
                  closeMenu();
                  publication = p;
                }}>{t("publish_project")}</button
              >{/if}
            {#if role >= 15}<button
                onclick={() => {
                  favorite(p.id);
                  closeMenu();
                }}
                ><Icon name="Star" />{t(
                  isFavorite(p.id)
                    ? "remove_from_favorites"
                    : "add_to_favorites",
                )}</button
              >{/if}
            <button onclick={() => copy(p)}
              ><Icon name="Link" />{t("copy_link")}</button
            >
            {#if (p.member_role ?? 0) >= 15}<a
                data-plane-nav
                href={prefix(p) + "/archives/issues/"}
                ><Icon name="Archive" />{t("archives")}</a
              >{/if}
            <a data-plane-nav href={base + "/settings/projects/" + p.id + "/"}
              ><Icon name="Settings" />{t("settings")}</a
            >
            {#if p.member_role === 5}<button
                onclick={() => {
                  closeMenu();
                  leaving = p;
                }}>{t("leave_project")}</button
              >{/if}
            {#if message}<small role="status">{message}</small>{/if}
          </div>{/if}
      </div>
      {#if mode === "ACCORDION" && isOpen(p.id)}<div class="project-tree">
          {#each projectTabs(p).filter((tab) => moreTabs[p.id] || !hidden(p, tab.path)) as tab (tab.path)}
            <a
              class="side-link"
              data-plane-nav
              href={prefix(p) + "/" + tab.path + "/"}
              aria-current={selected(p, tab.path) ? "page" : undefined}
              ><Icon name={tab.icon} />{t(tab.key)}</a
            >
          {/each}
          {#if projectTabs(p).some((tab) => hidden(p, tab.path))}<button
              class="side-link"
              aria-expanded={Boolean(moreTabs[p.id])}
              onclick={() => (moreTabs[p.id] = !moreTabs[p.id])}
              ><Icon name="MoreHorizontal" />{t(
                moreTabs[p.id] ? "sidebar.hide" : "sidebar.more",
              )}</button
            >{/if}
        </div>{/if}
    {/each}
    {#if joined.length > limit}<button
        class="side-link"
        aria-expanded={all}
        onclick={() => (all = !all)}
        ><Icon name="MoreHorizontal" />{t(
          all ? "sidebar.hide" : "sidebar.more",
        )}</button
      >{/if}
  {/if}
  {#if ready && !joined.length && (boot.mayCreateProject ?? role >= 15)}<a
      data-plane-nav
      class="side-link"
      href={base + "/projects/?create=1"}
      ><Icon name="Add" />{t("add_project")}</a
    >{/if}
</section>
{#if publication}<ProjectDialog
    title={t("publish_project")}
    close={() => (publication = null)}
  >
    <div class="sidebar-options">
      <Publication
        slug={boot.workspaceSlug!}
        projectId={publication.id}
        spacePath={boot.spacePath ?? "/spaces"}
        expanded
      />
    </div>
  </ProjectDialog>{/if}
{#if leaving}<ProjectDialog
    title={t("leave_project")}
    close={() => {
      leaving = null;
      message = "";
    }}
  >
    <div class="sidebar-options">
      <p>{leaving.name}</p>
      <button
        class="project-primary"
        disabled={busy}
        onclick={() => leaving && leave(leaving)}>{t("leave_project")}</button
      >{#if message}<p role="alert">{message}</p>{/if}
    </div>
  </ProjectDialog>{/if}
