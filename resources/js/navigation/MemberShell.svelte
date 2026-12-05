<script lang="ts">
  import { onMount, setContext, type Snippet } from "svelte";
  import { apiRequest } from "../auth/client";
  import { t, type Boot } from "../surface";
  import Icon from "./Icon.svelte";
  import SearchResults from "./SearchResults.svelte";
  import SessionForm from "../auth/SessionForm.svelte";
  import WorkspaceNavigation from "./WorkspaceNavigation.svelte";
  import ProjectSidebar from "./ProjectSidebar.svelte";
  import ProjectLogo from "./ProjectLogo.svelte";
  import SidebarResize from "./SidebarResize.svelte";
  import Favorites from "./Favorites.svelte";
  import {tabKey,type TabPreferences,type NavMode} from "./preferences";
  import { projectTabs, avatarColor, type NavProject, type NavLink } from "./project";
  import { profileSettings, workspaceSettings, projectSettings } from "./settings";
  // eslint-disable-next-line import/no-unassigned-import -- Vite loads the member shell stylesheet here.
  import "../../css/member.css";
  // eslint-disable-next-line import/no-unassigned-import -- Browser style for the sidebar controls.
  import "../../css/sidebar-controls.css";
  import BacktaskNavigation from "../backtask/Navigation.svelte";
  import {bt} from "../backtask/text";
  import {at} from "../backtask/attributes";
  import "../../css/backtask.css";

  let { boot, children }: { boot: Boot; children: Snippet } = $props();
  type Workspace = { id:string; slug:string; name:string; role:number; logo_url?:string };
  let workspaces = $state<Workspace[]>([]), projects = $state<NavProject[]>([]);
  let loadFailed = $state(false), loading = $state(true);
  let drawer = $state(false), collapsed = $state(false), menu = $state(""), search = $state("");
  let width=$state(250),navMode=$state<NavMode>("ACCORDION"),limit=$state(10),projectPrefs=$state<TabPreferences>({}),extraTabs=$state(false);
  let customize=$state(false), favorites=$state<ReturnType<typeof Favorites>>();
  let avatarFailed=$state(false);
  const avatarName=$derived(boot.user?.display_name || boot.user?.email || "");
  const hidden=(path:string)=>projectPrefs.hide_in_more_menu?.includes(tabKey(path))??false;
  let shortcuts=$state<HTMLDialogElement>(null!),shortcutQuery=$state("");
  let unread=$state(0);
  const modifier=/Mac|iPhone|iPad/.test(navigator.platform)?"⌘":"Ctrl";
  let helpButton=$state<HTMLButtonElement>(null!),shortcutTrigger:HTMLElement|null=null;
  function showShortcuts(){
    shortcutTrigger=menu==="help"?helpButton:document.activeElement instanceof HTMLElement?document.activeElement:null;
    if(commands?.open)commands.close();
    menu="";shortcutQuery="";shortcuts.showModal();
  }
  async function noticeCount(){
    if(!base||!boot.backtask)return;
    try{const value:{total_unread_notifications_count:number;mention_unread_notifications_count:number}=await apiRequest("web","/api/workspaces"+base+"/users/notifications/unread/");unread=value.total_unread_notifications_count+value.mention_unread_notifications_count}catch{unread=0}
  }
  let commands=$state<HTMLDialogElement>(null!);
  let toggle = $state<HTMLButtonElement>(null!);
  const base = $derived(boot.workspaceSlug ? "/" + encodeURIComponent(boot.workspaceSlug) : "");
  const currentWorkspace = $derived(workspaces.find((w) => w.slug === boot.workspaceSlug));
  const project = $derived(projects.find((p) => p.id === boot.projectId));
  setContext("backtask-project-display",()=>boot.projectDisplay);
  setContext("backtask-enabled",()=>!!boot.backtask);
  setContext("plane-project-navigation",{actor:()=>boot.user?.id,project:()=>project,projects:()=>joined,slug:()=>base});
  const joined = $derived(projects.filter((p) => p.member_role && !p.archived_at));
  const activeProject = $derived(project ?? joined.find((p) => (p.member_role ?? 0) >= 15));
  const projectBase = $derived(base + "/projects/" + boot.projectId);
  const projectPath = (p: NavProject) => base + "/projects/" + encodeURIComponent(p.id);
  const sequences=$derived([
    ...(base?[{keys:"gh",key:"sidebar.home",href:base+"/"},{keys:"gx",key:"sidebar.inbox",href:base+"/notifications/"}]:[]),
    ...(activeProject && (activeProject.member_role??0)>=15?[{keys:"ni",key:"sidebar.new_work_item",href:projectPath(activeProject)+"/issues/?create=1"}]:[])
  ]);
  const profile = $derived(!base && (boot.screen === "profile" || boot.screen === "api-tokens"));
  const settings = $derived(profile || location.pathname.startsWith(base + "/settings/") || location.pathname === base + "/settings");
  const sectionBase = $derived(profile ? "/settings/profile" : base + "/settings" + (boot.projectId ? "/projects/" + boot.projectId : ""));
  const pathname = location.pathname.replace(/\/$/, "");
  const role = $derived(currentWorkspace?.role ?? boot.workspaceRole ?? 0);
  const personal = $derived([
    { key:"sidebar.home",path:base + "/",icon:"Home" },
    ...(role >= 15 ? [{ key:"sidebar.your_work",path:base + "/profile/" + boot.user?.id + "/",icon:"User" },
      {key:"sidebar.drafts",path:base + "/drafts/",icon:"Drafts"}] : []),
    { key:"sidebar.stickies",path:base + "/stickies/",icon:"MultipleSticky" },
  ]);
  const directory = $derived([
    {key:"projects",path:base + "/projects/",icon:"Projects"},
    {key:"views",path:base + "/workspace-views/all-issues/",icon:"Views"},
    ...(role >= 15 ? [{key:"analytics",path:base + "/analytics/overview/",icon:"Analytics"},
      {key:"archives",path:base + "/projects/archives/",icon:"Archive"}] : []),
  ]);
  const settingLinks = $derived((profile ? profileSettings : boot.projectId ? projectSettings : workspaceSettings)
    .filter(link => {
      if(profile || role===20) return true;
      if(!boot.projectId) return role>=15 && !["billing","webhooks"].includes(link.path);
      const level=project?.member_role ?? 0;
      return level===20 || ["","members"].includes(link.path) || (level>=15 && ["states","labels"].includes(link.path));
    })
    .map(link => ({key:link.key,icon:link.icon,path:sectionBase + (link.path ? "/" + link.path : "") + "/"})));
  const contextToggle = $derived(Boolean(boot.projectId && !settings));
  const settingsLabel = $derived(profile ? t("common.your_profile") : boot.projectId ? t("settings") : t("workspace_settings.label"));
  const backPath = $derived(boot.projectId ? projectBase + "/issues/" : base ? base + "/" : "/");
  function category(path:string) {
    const section = path.slice(sectionBase.length).replace(/^\/|\/$/g,"");
    if (profile) return section === "api-tokens" ? "common.developer" : "common.your_profile";
    if (!boot.projectId) return section === "webhooks" ? "common.developer" : "common.administration";
    if (section.startsWith("features/")) return "common.features";
    if (["states","labels","estimates"].includes(section)) return "common.work_structure";
    return section === "automations" ? "common.execution" : "common.general";
  }
  const commandsList = $derived([
    ...(base ? [...personal,...directory].map(link => ({ label: t(link.key), href: link.path, icon:link.icon })) : []),
    ...(base && (boot.mayCreateProject ?? role>=15) ? [{label:t("create_project"),href:base+"/projects/?create=1",icon:"Add"}]:[]),
    ...(activeProject && (activeProject.member_role??0)>=15 ? [{label:t("sidebar.new_work_item"),href:projectPath(activeProject)+"/issues/?create=1",icon:"AddWorkItem"}]:[]),
    ...joined.map(p => ({label:p.name,href:projectPath(p) + "/issues/",icon:"Projects"})),
    ...workspaces.map(w => ({label:w.name,href:"/" + encodeURIComponent(w.slug) + "/",icon:"Workspace"})),
    {label:t("common.your_profile"),href:"/settings/profile",icon:"User"},
  ].filter(item => item.label.toLocaleLowerCase().includes(search.trim().toLocaleLowerCase())));

  async function load() {
    loading = true; loadFailed = false;
    try {
      [workspaces, projects] = await Promise.all([apiRequest("web","/api/users/me/workspaces/"),
        base ? apiRequest("web","/api/workspaces" + base + "/projects/") : Promise.resolve([])]);
    } catch { loadFailed = true } finally { loading = false }
  }
  function closeDrawer() { drawer = false; requestAnimationFrame(()=>toggle?.focus()) }
  function commandKey(e:KeyboardEvent){
    if(!commands?.open)return;
    if(e.key==="Escape"){e.preventDefault();commands.close();return}
    const links=Array.from(commands.querySelectorAll<HTMLElement>(".command-results a"));
    const index=links.indexOf(document.activeElement as HTMLElement);
    if(e.key==="ArrowDown" || e.key==="ArrowUp"){
      e.preventDefault();
      const next=e.key==="ArrowDown"?index+1:index<0?links.length-1:index-1;
      links[(next+links.length)%links.length]?.focus();
    }
    if(e.key==="Enter" && document.activeElement instanceof HTMLInputElement){e.preventDefault();links[0]?.click()}
  }
  function openCommands() { if(drawer)closeDrawer();menu = ""; search = ""; if (!commands.open) commands.showModal() }
  function toggleNav() {
    if (matchMedia("(max-width: 767px)").matches) { drawer = !drawer; if (drawer) requestAnimationFrame(() => document.querySelector<HTMLElement>(".plane-side button")?.focus()); }
    else { collapsed = !collapsed; localStorage.setItem("plane:sidebar-collapsed", String(collapsed)); localStorage.setItem("app_sidebar_collapsed",String(collapsed)); }
  }
  onMount(() => {
    collapsed = (localStorage.getItem("app_sidebar_collapsed") ?? localStorage.getItem("plane:sidebar-collapsed")) === "true";
    void load();void noticeCount();
    let lastKey="", lastTime=0;
    const narrow = matchMedia("(max-width:767px)");
    function resize(){if(!narrow.matches)drawer=false}
    narrow.addEventListener("change",resize);
    function keydown(e: KeyboardEvent) {
      if (shortcuts.open && e.key==="Escape") {e.preventDefault();shortcuts.close();return}
      if(drawer && e.key==="Tab"){
        const items=Array.from(document.querySelectorAll<HTMLElement>(".plane-side a[href],.plane-side button:not(:disabled),.plane-side summary,.plane-side [tabindex='0']")).filter(el=>el.getClientRects().length>0);
        const first=items[0],last=items.at(-1);
        if(e.shiftKey && document.activeElement===first){e.preventDefault();last?.focus()}
        else if(!e.shiftKey && document.activeElement===last){e.preventDefault();first?.focus()}
      }
      if(e.defaultPrevented || e.isComposing)return;
      if((e.ctrlKey||e.metaKey)&&e.key==="/" && (!document.querySelector("dialog[open]") || commands.open)){e.preventDefault();showShortcuts();return}
      if(!e.ctrlKey&&!e.metaKey&&!e.altKey&&!e.shiftKey&&!drawer&&!document.querySelector("dialog[open]")&&!(e.target instanceof Element&&e.target.closest('input,textarea,select,[contenteditable=true]'))){
        const now=performance.now(),k=e.key.toLowerCase(),dest=now-lastTime<900?sequences.find(x=>x.keys===lastKey+k):undefined;
        lastTime=now;lastKey=dest?"":k;
        if(dest){e.preventDefault();location.assign(dest.href);return}
      }
      commandKey(e);
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "k" && (!document.querySelector("dialog[open]") || commands.open)) { e.preventDefault(); openCommands() }
      if (e.key === "Escape") { menu = ""; if (drawer) closeDrawer() }
    }
    function outside(e: MouseEvent) { if (!(e.target instanceof Element && e.target.closest(".plane-popover"))) menu = "" }
    window.addEventListener("keydown",keydown); document.addEventListener("click",outside);
    window.addEventListener("plane:projects-changed",load);window.addEventListener("plane:notice-updated",noticeCount);window.addEventListener("focus",noticeCount);
    return () => { window.removeEventListener("plane:notice-updated",noticeCount);window.removeEventListener("focus",noticeCount);narrow.removeEventListener("change",resize);window.removeEventListener("keydown",keydown); document.removeEventListener("click",outside); window.removeEventListener("plane:projects-changed",load) };
  });
  function current(path: string) { return pathname === path.replace(/\/$/, "") || (profile && pathname === "/settings/profile" && path.endsWith("/general/")) }
</script>
{#snippet nav(link: NavLink)}
  <a data-plane-nav class="side-link" href={link.path} aria-current={current(link.path) ? "page" : undefined}><Icon name={link.icon}/><span>{t(link.key)}</span></a>
{/snippet}
<div class="plane-shell" class:backtask={boot.backtask} class:settings-shell={settings} class:profile-shell={profile} class:collapsed class:drawer data-navigation={navMode} style:--sidebar-width={width+"px"} style:--bt-accent={boot.projectDisplay?.accent??undefined}>
  {#if !profile}<header class="plane-global" inert={drawer}>
    <div class="plane-leading">
      {#if boot.backtask && base}<a class="bt-wordmark" data-plane-nav href={base+"/"}>Backtask</a>{/if}
      {#if !contextToggle}<button type="button" bind:this={toggle} class="plane-icon-button mobile-toggle" aria-label={t("aria_labels.projects_sidebar.main_sidebar")} aria-expanded={drawer} onclick={toggleNav}><Icon name="LeftSidePane"/></button>{/if}
      <div class="plane-popover">
        <button class="workspace-switch" aria-expanded={menu === "workspace"} onclick={() => menu = menu === "workspace" ? "" : "workspace"}>
          {#if currentWorkspace?.logo_url}<img class="workspace-mark" src={currentWorkspace.logo_url} alt=""/>{:else}<span class="workspace-mark" data-color={currentWorkspace?avatarColor(currentWorkspace.name):undefined}>{#if currentWorkspace}{currentWorkspace.name.trim().split(/\s+/u).slice(0,2).map(word=>Array.from(word)[0]).join("").toUpperCase()}{:else}<Icon name="Plane"/>{/if}</span>{/if}
          <b>{currentWorkspace?.name ?? boot.workspaceSlug ?? "Backtask"}</b><Icon name="ChevronDown" size={12}/>
        </button>
        {#if menu === "workspace"}<div class="plane-menu">
          {#each workspaces as w (w.id)}<a data-plane-nav href={"/" + encodeURIComponent(w.slug) + "/"}><Icon name="Workspace"/>{w.name}</a>{/each}
          <a data-plane-nav href="/?view=workspaces"><Icon name="Workspace"/>{t("workspaces")}</a>
          <a data-plane-nav href="/create-workspace"><Icon name="Add"/>{t("create_workspace")}</a>
          {#if base && role>=15}<a data-plane-nav href={base + "/settings/"}><Icon name="Settings"/>{t("workspace_settings.label")}</a>{/if}
        </div>{/if}
      </div>
    </div>
    {#if boot.backtask && base}<nav class="bt-global-links" aria-label={bt("personalMenu")}>
      <a data-plane-nav href={base+"/backtask/recent/"}>{bt("recentPages")}</a>
      <a data-plane-nav href={base+"/backtask/favorites/"}>{bt("favoritePages")}</a>
      <a data-plane-nav href={base+"/backtask/watching/"}>{bt("watchList")}</a>
    </nav>{/if}
    <button class="plane-command" onclick={openCommands}><Icon name="Search"/><span>{t("power_k.search_menu.search_commands")}</span><kbd>⌘ K</kbd></button>
    <div class="plane-trailing">
      {#if boot.backtask && activeProject && (activeProject.member_role??0)>=15}<a data-plane-nav class="plane-icon-button bt-quick-create" href={projectPath(activeProject)+"/issues/?create=1"} aria-label={bt("add")} title={bt("add")}><Icon name="AddWorkItem" size={18}/></a>{/if}
      {#if base}<a data-plane-nav class="plane-icon-button notice-link" href={base + "/notifications/"} aria-label={t("sidebar.inbox")} title={t("sidebar.inbox")}><Icon name="Inbox" size={18}/>{#if unread}<small class="notice-count">{unread>99?"99+":unread}</small>{/if}</a>{/if}
      <div class="plane-popover"><button class="plane-icon-button" bind:this={helpButton} aria-expanded={menu==="help"} aria-label={t("power_k.group_titles.help")} onclick={()=>menu=menu==="help"?"":"help"}><Icon name="Help"/></button>
      {#if menu==="help"}
        <div class="plane-menu right">
          <a href="https://docs.plane.so/" target="_blank" rel="noopener noreferrer">{t("power_k.help_actions.open_plane_documentation")}</a>
          <button onclick={showShortcuts}>{t("keyboard_shortcuts")}</button>
          {#if document.querySelector('link[rel="alternate"][type="application/gzip"]')}
            <a href="/distribution/plane-native-source.tar.gz" download>{boot.locale==="ja"?"このバージョンのソースコード":"Source code for this version"}</a>
          {/if}
        </div>
      {/if}</div>
      {#if !boot.backtask}<a class="github-star" aria-label={t("home.star_us_on_github")} href="https://github.com/makeplane/plane" target="_blank" rel="noopener noreferrer"><Icon name="Github" size={15}/><span>{t("home.star_us_on_github")}</span></a>{/if}
      <div class="plane-popover"><button class="plane-avatar global-avatar" data-color={avatarColor(avatarName)} aria-label={t("common.your_profile")} aria-expanded={menu === "profile"} onclick={() => menu = menu === "profile" ? "" : "profile"}>{#if boot.user?.avatar_url && !avatarFailed}<img alt="" src={boot.user.avatar_url} onerror={()=>avatarFailed=true}/>{:else}{Array.from(avatarName)[0]?.toUpperCase()}{/if}</button>
        {#if menu === "profile"}<div class="plane-menu right"><b>{boot.user?.display_name || boot.user?.email}</b><a data-plane-nav href="/settings/profile"><Icon name="User"/>{t("common.your_profile")}</a>{#if base && role>=15}<a data-plane-nav href={base + "/settings/"}><Icon name="Settings"/>{t("workspace_settings.label")}</a>{/if}<SessionForm guard="web" action="/auth/sign-out/" label={t("sign_out")}/></div>{/if}
      </div>
    </div>
  </header>{/if}
  <div class="plane-window">
    {#if drawer}<button class="drawer-scrim" aria-label={t("close")} onclick={closeDrawer}></button>{/if}
    <aside class="plane-side" aria-label={t("sidebar.workspace")}>
      {#if !profile}<div class="side-heading">
        {#if settings}<a data-plane-nav class="plane-icon-button" href={backPath} aria-label={t("back_to_workspace")}><Icon name="ArrowLeft"/></a>{/if}
        <b>{settings ? settingsLabel : base ? t("projects") : "Backtask"}</b>
        <div class="sidebar-controls">
          {#if !settings && base && !boot.backtask}<button class="plane-icon-button" aria-label={t("customize_navigation")} title={t("customize_navigation")} onclick={()=>customize=true}><Icon name="Preferences"/></button>{/if}
          <button class="plane-icon-button" aria-label={t("aria_labels.projects_sidebar.collapse_sidebar")} onclick={toggleNav}><Icon name="LeftSidePane"/></button>
        </div>
      </div>{/if}
      <nav class="side-scroll" aria-label={t("sidebar.workspace")}>
        {#if settings}
          {#if profile}
            <div class="plane-popover">
              <button class="side-identity profile-identity" aria-controls="settings-account-menu" aria-expanded={menu==="settings-account"} onclick={()=>menu=menu==="settings-account"?"":"settings-account"}>
                {#if boot.user?.avatar_url}<img class="plane-avatar" alt="" src={boot.user.avatar_url}/>{:else}<span class="plane-avatar">{(boot.user?.display_name ?? boot.user?.email ?? "P").slice(0,1).toUpperCase()}</span>{/if}
                <span><b>{[boot.user?.first_name,boot.user?.last_name].filter(Boolean).join(" ") || boot.user?.display_name}</b><small>{boot.user?.email}</small></span>
              </button>
              {#if menu==="settings-account"}<div class="plane-menu" id="settings-account-menu"><a data-plane-nav href={backPath}><Icon name="ArrowLeft"/>{t("back_to_workspace")}</a><SessionForm guard="web" action="/auth/sign-out/" label={t("sign_out")}/></div>{/if}
            </div>
          {:else}<div class="side-identity"><span class="workspace-mark">{(project?.name ?? currentWorkspace?.name ?? "P").slice(0,1)}</span><div><b>{project?.name ?? currentWorkspace?.name ?? boot.workspaceSlug}</b><small>{t("role_details."+((project?.member_role ?? role)===20 ? "admin":(project?.member_role ?? role)===15?"member":"guest")+".title")}</small></div></div>{/if}
          {#each settingLinks as link,i (link.path)}{#if i===0 || category(link.path)!==category(settingLinks[i-1].path)}<div class="nav-group-title">{t(category(link.path))}</div>{/if}{@render nav(link)}{/each}
          {#if boot.backtask && boot.projectId && (boot.projectRole===20 || role===20)}<a data-plane-nav class="side-link" href={sectionBase+"/integrations/"}><Icon name="Settings"/>{t("integrations")}</a>{/if}
          {#if boot.backtask && boot.projectId}<a data-plane-nav class="side-link" href={sectionBase+"/attributes/"}><Icon name="Preferences"/>{at("title")}</a>{/if}
          {#if boot.backtask && !boot.projectId}<a data-plane-nav class="side-link" href={base+"/settings/calendar/"}><Icon name="Calendar"/>{bt("subscription")}</a>{/if}
          {#if boot.backtask && !boot.projectId && role===20}<a data-plane-nav class="side-link" href={base+"/settings/operations/"}><Icon name="Settings"/>{bt("operations")}</a>{/if}
          {#if boot.backtask && !boot.projectId && role>=15}<a data-plane-nav class="side-link" href={base+"/settings/teams/"}><Icon name="Members"/>{bt("teams")}</a>{/if}
          {#if profile}<div class="nav-group-title">{t("common.workspace")}</div>
            {#each workspaces as w (w.id)}<a data-plane-nav class="side-link" href={"/"+encodeURIComponent(w.slug)+"/"}><span class="settings-workspace-mark">{w.name.slice(0,1)}</span>{w.name}</a>{/each}
            {@render nav({path:"/create-workspace/",key:"create_workspace",icon:"Add"})}
            {@render nav({path:"/invitations/",key:"workspace_invites",icon:"Members"})}
          {/if}
        {:else if base && boot.backtask}<BacktaskNavigation {boot} {base} projects={joined}/>
        {:else if base}
          {#if activeProject && (activeProject.member_role ?? 0) >= 15}<a data-plane-nav class="new-work-item" href={projectPath(activeProject) + "/issues/?create=1"}><Icon name="AddWorkItem"/>{t("sidebar.new_work_item")}</a>{:else}<button class="new-work-item" disabled><Icon name="AddWorkItem"/>{t("sidebar.new_work_item")}</button>{/if}
          <WorkspaceNavigation {base} {personal} {directory} {nav} {role} {project} bind:mode={navMode} bind:limit bind:projectPrefs bind:customize openFavorites={()=>favorites?.openManager()}/>
          {#if role>=15}<Favorites bind:this={favorites} {base} {boot}/>{/if}
          <ProjectSidebar {base} {boot} {joined} {limit} prefs={projectPrefs} mode={navMode} {role} ready={!loading && !loadFailed} favorite={id=>favorites?.toggleProject(id)} isFavorite={id=>Boolean(favorites?.projectFavorite(id))}/>
        {:else}
          {@render nav({path:"/",key:"workspaces",icon:"Workspace"})}
          {@render nav({path:"/settings/profile",key:"common.your_profile",icon:"User"})}
          <details open class="nav-group"><summary>{t("workspaces")}</summary>
            {#each workspaces as w (w.id)}<a data-plane-nav class="side-link" href={"/" + encodeURIComponent(w.slug) + "/"}><Icon name="Workspace"/>{w.name}</a>{/each}
          </details>
        {/if}
        {#if loadFailed}<button class="side-link" onclick={load}>{t("common.retry")}</button>{/if}
      </nav>
      {#if !settings}<div class="plane-edition"><span>Community</span></div>{/if}
      <SidebarResize bind:width/>
    </aside>
    <main id="plane-main" class="plane-main" inert={drawer}>
      {#if contextToggle}<button type="button" bind:this={toggle} class="plane-icon-button mobile-toggle contextual-toggle" aria-label={t("aria_labels.projects_sidebar.main_sidebar")} aria-expanded={drawer} onclick={toggleNav}><Icon name="LeftSidePane"/></button>{/if}
      {#if profile}<button class="plane-icon-button settings-mobile-toggle" bind:this={toggle} onclick={toggleNav} aria-label={t("aria_labels.projects_sidebar.main_sidebar")}><Icon name="Menu"/></button>{/if}
      {#if collapsed}<button class="expand-sidebar plane-icon-button" aria-label={t("aria_labels.projects_sidebar.expand_sidebar")} onclick={toggleNav}><Icon name="LeftSidePane"/></button>{/if}
      {#if settings && !profile}
        {@const currentTab = settingLinks.find(link => current(link.path))}
        <header class="settings-header"><Icon name={currentTab?.icon ?? "Settings"}/>{currentTab ? t(currentTab.key) : t("settings")}</header>
      {/if}
      {#if boot.projectId && !settings && !boot.backtask && (navMode==="TABBED" || !["issues","work-item","archived-issues"].includes(boot.screen))}
        <nav class="project-tabs" aria-label={t("projects")}>
          <div class="plane-popover"><button class="project-switch" aria-expanded={menu === "project"} onclick={() => menu = menu === "project" ? "" : "project"}><ProjectLogo logo={project?.logo_props}/><strong>{project?.name ?? boot.projectIdentifier}</strong><Icon name="ChevronDown" size={12}/></button>
            {#if menu === "project"}<div class="plane-menu">{#each joined as p (p.id)}<a data-plane-nav href={projectPath(p) + "/issues/"}>{p.name}</a>{/each}</div>{/if}
          </div>
          <div class="tab-scroll">{#each projectTabs(project).filter(tab=>!hidden(tab.path)||extraTabs) as tab (tab.path)}<a data-plane-nav href={projectBase + "/" + tab.path + "/"} aria-current={(boot.screen === tab.path || (tab.path === "issues" && ["work-item","archived-issues"].includes(boot.screen)) || (tab.path === "views" && boot.screen === "saved-views") || (tab.path === "pages" && boot.screen === "page")) ? "page" : undefined}><Icon name={tab.icon}/>{t(tab.key)}</a>{/each}{#if projectTabs(project).some(tab=>hidden(tab.path))}<button class="plane-icon-button" aria-label={t("sidebar.more")} aria-expanded={extraTabs} onclick={()=>extraTabs=!extraTabs}><Icon name="MoreHorizontal"/></button>{/if}</div>
          <a data-plane-nav class="plane-icon-button project-settings" href={base + "/settings/projects/" + boot.projectId + "/"} aria-label={t("settings")}><Icon name="Settings"/></a>
        </nav>
      {/if}
      <div class="member-content" class:settings-content={settings} data-screen={boot.screen}>{@render children()}</div>
    </main>
  </div>
  <dialog class="shortcut-list" bind:this={shortcuts} onclose={()=>{if(shortcutTrigger?.isConnected)shortcutTrigger.focus()}} aria-labelledby="keyboard-list"><header><h2 id="keyboard-list">{t("keyboard_shortcuts")}</h2><button aria-label={t("close")} onclick={()=>shortcuts.close()}>×</button></header>
    <input type="search" bind:value={shortcutQuery} aria-label={t("power_k.shortcuts_modal.search_placeholder")}/><dl>{#each [{keys:modifier+" K",key:"power_k.search_menu.search_commands"},{keys:modifier+" /",key:"keyboard_shortcuts"},...sequences.map(s=>({...s,keys:s.keys.toUpperCase().split("").join(" → ")}))].filter(r=>(t(r.key)+r.keys).toLowerCase().includes(shortcutQuery.toLowerCase())) as action}<dt>{t(action.key)}</dt><dd><kbd>{action.keys}</kbd></dd>{/each}</dl></dialog>
  <dialog class="command-dialog" bind:this={commands}><form method="dialog"><Icon name="Search"/><input type="search" aria-label={t("search")} placeholder={t("power_k.search_menu.search_commands")} bind:value={search}/><button aria-label={t("close")}>Esc</button></form>
    <div class="command-results">
      {#each commandsList as item}<a data-plane-nav href={item.href}><Icon name={item.icon}/>{item.label}</a>{/each}
      {#if boot.backtask && base && search.trim()}<a data-plane-nav href={base+"/backtask/search/?"+new URLSearchParams({q:search.trim()})}><Icon name="Search"/>{bt("librarySearch")} · {search.trim()}</a>{/if}
      {#if base && search.trim()}<SearchResults {base} term={search}/>{:else if !commandsList.length}<p>{t("common.search.no_results.title")}</p>{/if}
    </div>
  </dialog>
</div>

<style>.notice-link{position:relative}.notice-count{position:absolute;top:-2px;right:-5px;font-size:9px;background:var(--bt-accent);color:white;padding:1px 3px;border-radius:5px}.shortcut-list{width:min(28rem,94vw);padding:1rem;border:1px solid var(--border-subtle);border-radius:8px;color:var(--txt-primary);background:var(--bg-canvas)}.shortcut-list header{display:flex;justify-content:space-between;align-items:center}.shortcut-list header h2{font-size:1.1rem}.shortcut-list input{width:100%;margin:.6rem 0}.shortcut-list dl{display:grid;grid-template-columns:1fr auto;gap:.55rem}.shortcut-list dd{margin:0}.shortcut-list button{color:inherit}</style>
