<script lang="ts">
  import type { Snippet } from "svelte";
  import Icon from "../navigation/Icon.svelte";
  import { t } from "../surface";
  import { apiRequest } from "../auth/client";
  import ProjectDialog from "../project/ProjectDialog.svelte";
  import IssueDialog from "./IssueDialog.svelte";
  import IssuePriority from "./IssuePriority.svelte";
  import IssueStateBadge from "./IssueStateBadge.svelte";
  import { issueDate, type WorkItem, type IssueState, type IssueMember, type IssueLabel } from "./presentation";
  let {items,identifier,states,members,labels,properties,byState,base,href,mayWrite,allowCreate=true,create,changed,cycles,modules,unassign}:{
    items:WorkItem[];identifier:string;states:IssueState[];members:IssueMember[];labels:IssueLabel[];
    properties:Record<string,boolean>; byState:boolean; base:string;href:(item:WorkItem)=>string;
    mayWrite:boolean;allowCreate?:boolean;create:()=>void;changed:()=>void;cycles:boolean;modules:boolean;unassign?:(id:string)=>void;
  }=$props();
  type Group={id:string;name:string;end_date?:string|null;archived_at?:string|null};
  type GroupKind = "cycles" | "modules";
  async function catalog(project: string, kind: GroupKind): Promise<Group[]> {
    const data = await apiRequest("web", project + "/" + kind + "/");
    return Array.isArray(data) ? data : data.results;
  }
  let names = $state<Record<GroupKind, Map<string, string>>>({cycles:new Map(), modules:new Map()});
  $effect(() => {
    const project = base;
    const enabled = {cycles, modules};
    let current = true;
    names = {cycles:new Map(), modules:new Map()};
    for (const kind of ["cycles", "modules"] as const) {
      if (!enabled[kind]) continue;
      catalog(project, kind).then(groups => {
        if (current) names[kind] = new Map(groups.map(group => [group.id, group.name]));
      }).catch(() => { /* Keep the issue list available while the planning service is unavailable. */ });
    }
    return () => {current = false};
  });
  function assignedNames(item:WorkItem, kind:GroupKind) {
    const ids = kind === "cycles" ? (item.cycle_id ? [item.cycle_id] : []) : item.module_ids ?? [];
    return ids.map(id => names[kind].get(id)).filter((name):name is string => !!name);
  }
  let folded=$state<string[]>([]), editing=$state<WorkItem|null>(null), field=$state("name");
  let assignment=$state<{item:WorkItem;kind:"cycles"|"modules"}|null>(null), busy=$state(false),failed=$state(false);
  let menu=$state<string|null>(null);
  const groups=$derived(byState?states.map(state=>({id:state.id,state,rows:items.filter(item=>item.state_id===state.id)})).filter(group=>group.rows.length):[{id:"all",state:null,rows:items}]);
  const options=$derived.by(():Promise<Group[]>=>{
    if (!assignment) return Promise.resolve([]);
    return catalog(base, assignment.kind);
  });
  function edit(item:WorkItem,key:string) {editing=item;field=key;menu=null;}
  function openAssignment(item:WorkItem,kind:"cycles"|"modules"){failed=false;assignment={item,kind};}
  function linked(item:WorkItem,kind:"cycles"|"modules",id:string) {
    return kind==="cycles" ? item.cycle_id===id : item.module_ids?.includes(id);
  }
  async function assign(group:Group) {
    if (busy || !assignment) return;
    busy=true;failed=false;
    const {item,kind}=assignment, remove=linked(item,kind,group.id);
    const root=base+"/"+kind+"/"+group.id+"/"+(kind==="cycles"?"cycle-issues":"issues")+"/";
    try {await apiRequest("web",root+(remove?item.id+"/":""),remove?"DELETE":"POST",remove?undefined:{issues:[item.id]});assignment=null;changed()}
    catch {failed=true} finally {busy=false}
  }
</script>
<svelte:window onkeydown={e=>{if(e.key==="Escape")menu=null}} onclick={e=>{if(e.target instanceof Element && !e.target.closest(".row-options"))menu=null}}/>
<div class="compact-list" aria-label={t("work_items")}>
  {#each groups as group (group.id)}
    <div class="list-group-head">
      <button class="group-name" aria-expanded={!folded.includes(group.id)} onclick={()=>folded=folded.includes(group.id)?folded.filter(id=>id!==group.id):[...folded,group.id]}>
        {#if group.state}<IssueStateBadge state={group.state}/>{:else}<i></i>{t("default_global_view.all_issues")}{/if}
        <span>{group.rows.length}</span>
      </button>
      {#if mayWrite && allowCreate}<button aria-label={t("add_work_item")} onclick={create}><Icon name="Add"/></button>{/if}
    </div>
    {#if !folded.includes(group.id)}
    {#each group.rows as item (item.id)}
      <div class="compact-issue" data-issue={item.id}>
        <span class="issue-row-title"><a data-plane-nav href={href(item)} aria-label={identifier+"-"+item.sequence_id+" · "+item.name}>
          {#if properties.key!==false}<small>{identifier}-{item.sequence_id}</small>{/if}<strong>{item.name}</strong>
        </a></span>
        <div class="row-properties">
          {#snippet chip(key:string, field:string, name:string, value:Snippet)}
            {#if properties[key]!==false}
              {#if mayWrite}<button type="button" class="row-chip" aria-label={name} title={name} onclick={()=>edit(item,field)}>{@render value()}</button>
              {:else}<span class="row-chip" title={name}>{@render value()}</span>{/if}
            {/if}
          {/snippet}
          {#snippet stateValue()}<IssueStateBadge state={states.find(state=>state.id===item.state_id)}/>{/snippet}
          {@render chip("state","state_id",t("state"),stateValue)}
          {#snippet priorityValue()}<IssuePriority priority={item.priority}/>{/snippet}
          {@render chip("priority","priority",t("priority"),priorityValue)}
          {#snippet startValue()}<Icon name="Calendar" size={13}/>{item.start_date?issueDate(item.start_date,document.documentElement.lang):t("start_date")}{/snippet}
          {@render chip("start_date","start_date",t("start_date"),startValue)}
          {#snippet dueValue()}<Icon name="Calendar" size={13}/>{item.target_date?issueDate(item.target_date,document.documentElement.lang):t("due_date")}{/snippet}
          {@render chip("due_date","target_date",t("due_date"),dueValue)}
          {#snippet personValue()}{#if item.assignee_ids?.length}{#each item.assignee_ids.slice(0,3) as actor}{@const person=members.find(r=>r.member.id===actor)?.member}<span class="row-avatar" title={person?.display_name}>{(person?.display_name || "·").slice(0,1).toUpperCase()}</span>{/each}{:else}<Icon name="User" size={14}/>{/if}{/snippet}
          {@render chip("assignee","assignee_ids",t("assignee"),personValue)}
          {#each [{kind:"modules" as const,show:modules,key:"module",icon:"Module"},{kind:"cycles" as const,show:cycles,key:"cycle",icon:"Cycles"}] as groupType}
            {#if groupType.show && properties[groupType.key]!==false}
              {@const assigned=assignedNames(item,groupType.kind)}
              {@const description=assigned.join(", ") || t(groupType.kind)}
              {#snippet value()}<Icon name={groupType.icon} size={14}/>{#if assigned.length}<span class="assignment-name">{assigned[0]}</span>{#if assigned.length>1}<span>+{assigned.length-1}</span>{/if}{/if}{/snippet}
              {#if mayWrite}<button class="row-chip" aria-label={t(groupType.kind)} title={description} onclick={()=>openAssignment(item,groupType.kind)}>{@render value()}</button>
              {:else}<span class="row-chip" title={description}>{@render value()}</span>{/if}
            {/if}
          {/each}
          {#snippet labelValue()}<Icon name="Labels" size={14}/>{#if item.label_ids?.length}{labels.find(label=>label.id===item.label_ids?.[0])?.name}{/if}{/snippet}
          {@render chip("labels","label_ids",t("labels"),labelValue)}
        </div>
        <div class="row-options">
          <button aria-label={t("sidebar.more")} aria-expanded={menu===item.id} onclick={()=>menu=menu===item.id?null:item.id}><Icon name="MoreHorizontal"/></button>
          {#if menu===item.id}<div class="row-menu"><a data-plane-nav href={href(item)}>{t("common.details")}</a>{#if mayWrite}<button onclick={()=>edit(item,"name")}>{t("edit")}</button>
            {#if unassign}<button onclick={()=>{menu=null;unassign?.(item.id)}}>{t("remove")}</button>{/if}{/if}<button onclick={async()=>{try{await navigator.clipboard.writeText(new URL(href(item),location.href).href);menu=null}catch{menu=null}}}>{t("copy_link")}</button></div>{/if}
        </div>
      </div>
    {/each}
    {/if}
  {/each}
</div>
{#if editing}<IssueDialog path={base+"/issues/"+editing.id+"/"} issue={editing} {states} {labels} {members} focus={field} closed={()=>editing=null} saved={changed}/>{/if}
{#if assignment}<ProjectDialog title={t(assignment.kind)} close={()=>assignment=null}>
  {#await options}<p role="status">{t("loading")}</p>{:then choices}<div class="assignment-choices">
    {#each choices as group}<button type="button" class="secondary" disabled={busy || (assignment.kind==="cycles" && !!group.end_date && new Date(group.end_date)<new Date())}
      aria-pressed={!!linked(assignment.item,assignment.kind,group.id)} onclick={()=>assign(group)}>{group.name}{linked(assignment.item,assignment.kind,group.id)?" ✓":""}</button>{:else}<p>{t("common.search.no_results.title")}</p>{/each}
  </div>{:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}{#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
</ProjectDialog>{/if}
<style>
  .assignment-name{max-width:12ch;overflow:hidden;text-overflow:ellipsis}
  .compact-list{color:var(--txt-primary)}.list-group-head,.compact-issue{display:flex;align-items:center;gap:12px;border-bottom:1px solid var(--border-subtle);padding:0 19px;min-height:47px}.list-group-head{background:var(--bg-layer-1);justify-content:space-between}
  .compact-list button,.row-menu a{background:transparent;color:inherit;min-width:0;font:inherit;padding:4px;border:0;text-decoration:none}.list-group-head .group-name{display:inline-flex;align-items:center;gap:10px;font-size:14px;font-weight:600}.group-name span{font-weight:450;color:var(--txt-secondary)}.group-name i{border:1.5px dashed currentColor;border-radius:100%;width:14px;height:14px}
  .compact-issue{min-height:48px;gap:10px;position:relative}.compact-issue:hover{background:var(--bg-layer-1)}.compact-issue .issue-row-title{min-width:90px;flex:1}.issue-row-title a{display:flex;align-items:center;gap:14px;color:inherit;text-decoration:none;min-width:0}.issue-row-title small{color:var(--txt-secondary);font-size:12px;white-space:nowrap}.issue-row-title strong{font-size:14px;font-weight:500;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .row-properties,.compact-list .row-chip,.row-options>button{display:inline-flex;align-items:center;justify-content:center;gap:5px}.row-properties{gap:7px;flex-wrap:wrap;justify-content:flex-end}.compact-list .row-chip{border:1px solid var(--border-subtle);padding:2px 6px;border-radius:5px;min-height:23px;font-size:12px;line-height:1.2;white-space:nowrap;color:var(--txt-secondary)}.row-chip:has(.row-avatar){border:0;padding:1px}.row-chip :global(.issue-state),.row-chip :global(.issue-priority){font-size:12px}.row-avatar{background:#5842a7;color:white;font-size:10px;width:19px;height:19px;border-radius:50%;display:grid;place-items:center}
  .compact-list button:hover,.row-menu a:hover{background:var(--bg-layer-2)}.row-options{position:relative}.row-menu{position:absolute;top:100%;right:0;z-index:5;min-width:130px;padding:5px;background:var(--bg-canvas);border:1px solid var(--border-subtle);border-radius:5px;box-shadow:0 4px 15px #181a201c}.row-menu button,.row-menu a{display:block;width:100%;text-align:start;font-size:13px;padding:6px 9px}.assignment-choices{display:grid;gap:4px}
  @media(max-width:1050px){.compact-issue{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:9px 5px;padding:12px 18px}.row-properties{grid-column:1/-1;grid-row:2;justify-content:flex-start}.row-options{grid-column:2;grid-row:1}.row-options>button{border:1px solid var(--border-subtle);border-radius:5px}.compact-list .row-chip{min-height:24px}}
</style>
