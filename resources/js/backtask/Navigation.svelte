<script lang="ts">
  import {bt} from "./text";
  import Icon from "../navigation/Icon.svelte";
  import {t,type Boot} from "../surface";
  import type {NavProject} from "../navigation/project";
  let {boot,base,projects}:{boot:Boot;base:string;projects:NavProject[]}=$props();
  const project=$derived(projects.find(row=>row.id===boot.projectId));
  const scope=$derived(base+"/projects/"+boot.projectId);
  const current=location.pathname.replace(/\/$/u,"");
</script>
<div class="backtask-nav">
  <a data-plane-nav href={base+"/"}><Icon name="Home"/>{bt("dashboard")}</a>
  <a data-plane-nav href={base+"/projects/"}><Icon name="Projects"/>{bt("projects")}</a>
  <a data-plane-nav href={base+"/backtask/search/"} aria-current={boot.screen==="backtask-library"?"page":undefined}><Icon name="Search"/>{bt("librarySearch")}</a>
  {#if projects.length}<label class="bt-picker"><span>{bt("selectProject")}</span>
    <select value={boot.projectId||""} onchange={e=>{if(e.currentTarget.value)location.assign(base+"/projects/"+e.currentTarget.value+"/")}}>
      <option value="">{bt("selectProject")}</option>{#each projects as row}<option value={row.id}>{row.name}</option>{/each}
    </select></label>{/if}
  {#if boot.projectId}
    <div class="bt-nav-name">{boot.projectName || project?.name || boot.projectIdentifier}</div>
    {#each [{path:"home",key:"home",icon:"Home"},{path:"issues/?create=1",key:"add",icon:"AddWorkItem"},{path:"issues",key:"issues",icon:"WorkItems"},{path:"board",key:"board",icon:"Views"},{path:"gantt",key:"gantt",icon:"Calendar"},{path:"wiki",key:"wiki",icon:"Pages"},{path:"pages",key:"docs",icon:"Pages"},{path:"files",key:"files",icon:"Archive"}] as link}
      {#if (link.key!=="files"||boot.projectDisplay?.shared_files!==false) && (link.key!=="gantt"||boot.projectDisplay?.gantt!==false) && (link.key!=="add" || (project?.member_role ?? boot.projectRole ?? 0)>=15) && (link.key!=="docs" || project?.page_view)}
        {@const url=scope+"/"+link.path+(link.path.includes("?")?"":"/")}
        <a data-plane-nav href={url} aria-current={(current===url.slice(0,-1)||current.startsWith(url)||link.key==="issues" && boot.screen==="work-item")?"page":undefined}><Icon name={link.icon}/>{bt(link.key as Parameters<typeof bt>[0])}</a>
      {/if}
    {/each}
    {#if (project?.member_role ?? boot.projectRole ?? 0)>=15}<a data-plane-nav href={base+"/settings/projects/"+boot.projectId+"/"}><Icon name="Settings"/>{bt("settings")}</a>{/if}
  {:else}
    <a data-plane-nav href={base+"/workspace-views/assigned/"}><Icon name="User"/>{t("sidebar.your_work")}</a>
    <a data-plane-nav href={base+"/notifications/"}><Icon name="Inbox"/>{t("notifications")}</a>
    <a data-plane-nav href={base+"/settings/calendar/"}><Icon name="Calendar"/>{bt("subscription")}</a>
    {#if boot.workspaceRole===20}<a data-plane-nav href={base+"/settings/operations/"}><Icon name="Settings"/>{bt("operations")}</a>{/if}
    {#if (boot.workspaceRole??0)>=15}<a data-plane-nav href={base+"/settings/teams/"}><Icon name="Members"/>{bt("teams")}</a>{/if}
  {/if}
</div>
<style>.backtask-nav{display:grid;gap:2px;padding:6px}.backtask-nav a{display:flex;align-items:center;gap:12px;text-decoration:none;color:var(--txt-secondary);padding:9px 12px;border-radius:4px;font-size:14px}.backtask-nav a:hover,.backtask-nav a[aria-current=page]{background:var(--bt-soft);color:var(--bt-accent);font-weight:600}.bt-picker{display:grid;gap:6px;padding:15px 7px 11px;color:var(--txt-tertiary);font-size:11px}.bt-picker select{min-width:0;width:100%;background:var(--bg-canvas);font:inherit;font-size:13px;color:var(--txt-primary);border:1px solid var(--border-subtle);border-radius:5px;padding:7px}.bt-nav-name{padding:12px 10px 5px;font-size:12px;font-weight:650;border-top:1px solid var(--border-subtle)}</style>
