<script lang="ts">
  import {getContext} from "svelte";
  import {bt} from "../backtask/text";
  import Timeline from "../backtask/Timeline.svelte";
  import { t } from "../surface";
  import { apiRequest } from "../auth/client";
  import IssueStateBadge from "./IssueStateBadge.svelte";
  import IssuePeople from "./IssuePeople.svelte";
  import IssuePriority from "./IssuePriority.svelte";
  import { issueDate, type WorkItem, type IssueState, type IssueMember } from "./presentation";
  let {
    compatibility=false,layout,
    items,
    states,
    identifier,
    members,
    href,
    mayWrite,
    base,
    changed,
  }: {
    compatibility?:boolean;layout: string;
    items: WorkItem[];
    states: IssueState[];
    identifier: string;
    members: IssueMember[];
    href: (item: WorkItem) => string;
    mayWrite: boolean;
    base: string;
    changed: () => void;
  } = $props();
  const navigation=getContext<{actor?:()=>string|undefined}>("plane-project-navigation");
  const preferencesKey=$derived("backtask.board."+navigation?.actor?.()+"."+base);
  let dragged=$state(""),collapsed=$state<string[]>([]),details=$state(true);
  $effect(()=>{if(compatibility){try{const saved=JSON.parse(localStorage.getItem(preferencesKey)||"{}");collapsed=saved.collapsed??[];details=saved.details??true}catch{}}});
  function saveBoard(){localStorage.setItem(preferencesKey,JSON.stringify({collapsed,details}))}
  function toggleLane(id:string){collapsed=collapsed.includes(id)?collapsed.filter(choice=>choice!==id):[...collapsed,id];saveBoard()}
  const today = new Date(),
    language = document.documentElement.lang || "ja";
  let month = $state(new Date(today.getFullYear(), today.getMonth(), 1));
  let saving = $state(""),
    failed = $state(false);
  const days = $derived.by(() => {
    const start = new Date(month.getFullYear(), month.getMonth(), 1);
    start.setDate(1 - start.getDay());
    return Array.from({ length: 42 }, (_, n) => new Date(start.getFullYear(), start.getMonth(), start.getDate() + n));
  });
  const iso = (d: Date) =>
    [d.getFullYear(), String(d.getMonth() + 1).padStart(2, "0"), String(d.getDate()).padStart(2, "0")].join("-");
  function moveMonth(step: number) {
    month = new Date(month.getFullYear(), month.getMonth() + step, 1);
  }
  const dated = $derived(
    items
      .filter((row) => row.start_date || row.target_date)
      .map((row) => ({ row, start: row.start_date || row.target_date!, end: row.target_date || row.start_date! }))
      .toSorted((a, b) => a.start.localeCompare(b.start))
  );
  const unplanned = $derived(items.filter((row) => !row.start_date && !row.target_date));
  const tickDay = (val: string) => Date.parse(val.slice(0, 10) + "T00:00:00Z") / 86400000;
  const minDay = $derived(dated.length ? tickDay(dated[0].start) : 0);
  const maxDay = $derived(dated.reduce((current, entry) => Math.max(current, tickDay(entry.end)), minDay));
  async function reorder(item:WorkItem,peer:WorkItem){
    if(saving || !mayWrite)return;
    saving=item.id;failed=false;
    try{await apiRequest("web",base+"/backtask-chart/"+item.id+"/order/","PATCH",{neighbour:peer.id,state:item.state_id,rank:item.sort_order,neighbour_rank:peer.sort_order});changed()}
    catch{failed=true}finally{saving=""}
  }
  async function move(item: WorkItem, state: string, select?:HTMLSelectElement) {
    if (!mayWrite || saving || item.state_id === state) return;
    saving = item.id;
    failed = false;
    try {
      if(compatibility)await apiRequest("web",base+"/backtask-chart/"+item.id+"/","PATCH",{previous:{state_id:item.state_id},changes:{state_id:state}});
      else await apiRequest("web", base + "/issues/" + item.id + "/", "PATCH", { state_id: state });
      changed();
    } catch {
      if(select)select.value=item.state_id;failed = true;
    } finally {
      saving = "";
    }
  }
</script>

{#if layout==="kanban"}
  {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
  {#if compatibility}<label class="bt-board-details"><input type="checkbox" bind:checked={details} onchange={saveBoard}/>{bt("cardDetails")}</label>{/if}
  <div class="issue-board">
    {#each states.filter(state=>state.group!=="triage") as state (state.id)}
      {@const grouped=items.filter(item=>item.state_id===state.id)}
      {@const rows=compatibility?grouped.toSorted((a,b)=>(a.sort_order??0)-(b.sort_order??0)||a.id.localeCompare(b.id)):grouped}
      <section class="issue-lane" role="group" aria-label={state.name} ondragover={e=>{if(compatibility && dragged && mayWrite)e.preventDefault()}} ondrop={e=>{if(!compatibility||!dragged)return;e.preventDefault();const row=items.find(item=>item.id===dragged);dragged="";if(row)void move(row,state.id)}}>
        <header><IssueStateBadge {state}/><span class="issue-count">{rows.length}</span>{#if compatibility}<button class="bt-lane-collapse" aria-label={state.name} aria-expanded={!collapsed.includes(state.id)} onclick={()=>toggleLane(state.id)}>{collapsed.includes(state.id)?"▸":"▾"}</button>{/if}</header>
        {#each (!compatibility||!collapsed.includes(state.id)?rows:[]) as item, index (item.id)}
          <div class="issue-board-card" role="group" aria-label={item.name} draggable={compatibility && mayWrite} ondragstart={e=>{if(compatibility && mayWrite){dragged=item.id;e.dataTransfer?.setData("text/plain",item.id)}}} ondragend={()=>dragged=""}>
            <div class="issue-card-key"><span>{identifier}-{item.sequence_id}</span><IssuePriority priority={item.priority}/></div>
            <a data-plane-nav href={href(item)}>{item.name}</a>
            {#if !compatibility || details}<IssuePeople ids={item.assignee_ids} {members}/>{/if}
            {#if mayWrite}
              <label>{t("state")}<select disabled={Boolean(saving)} value={item.state_id} onchange={e=>move(item,e.currentTarget.value,e.currentTarget)}>
                {#each states.filter(choice=>choice.group!=="triage") as choice (choice.id)}<option value={choice.id}>{choice.name}</option>{/each}
              </select></label>
              {#if compatibility && rows.length>1}<div class="bt-ranks"><button aria-label={bt("earlier")} disabled={Boolean(saving)||index===0} onclick={()=>reorder(item,rows[index-1])}>↑</button><button aria-label={bt("later")} disabled={Boolean(saving)||index===rows.length-1} onclick={()=>reorder(item,rows[index+1])}>↓</button></div>{/if}
            {/if}
          </div>
        {/each}
      </section>
    {/each}
  </div>
{:else if layout==="calendar"}
  <header class="issue-calendar-head"><h2>{month.toLocaleString(language,{year:"numeric",month:"long"})}</h2>
    <div class="issue-head-actions">
      <button type="button" class="issue-minor" aria-label={t("aria_labels.pagination.previous_page")} onclick={()=>moveMonth(-1)}>‹</button>
      <button type="button" class="issue-minor" onclick={()=>month=new Date(today.getFullYear(),today.getMonth(),1)}>{t("common.today")}</button>
      <button type="button" class="issue-minor" aria-label={t("aria_labels.pagination.next_page")} onclick={()=>moveMonth(1)}>›</button>
    </div>
  </header>
  <div class="issue-calendar-scroll"><div class="issue-calendar">
    {#each days.slice(0,7) as date}<div class="issue-calendar-weekday">{date.toLocaleString(language,{weekday:"short"})}</div>{/each}
    {#each days as date (date.getTime())}
      {@const day=iso(date)}
      <section class:out-month={date.getMonth()!==month.getMonth()} aria-label={issueDate(day,language)}>
        <time class:is-today={day===iso(today)} datetime={day}>{date.getDate()}</time>
        {#each dated.filter(entry=>entry.start<=day && day<=entry.end) as {row} (row.id)}
          <a data-plane-nav href={href(row)} title={identifier+"-"+row.sequence_id+" · "+row.name}>{row.name}</a>
        {/each}
      </section>
    {/each}
  </div></div>
{:else if compatibility && layout==="gantt"}
  <Timeline {items} {identifier} {href} {base}/>
{:else}
  <div class="issue-timeline">
    {#if dated.length}<div class="issue-timeline-range"><span>{issueDate(dated[0].start,language)}</span><span>{issueDate(new Date(maxDay*86400000).toISOString(),language)}</span></div>{/if}
    {#each dated as {row,start,end} (row.id)}
      <div class="issue-timeline-row">
        <div><a data-plane-nav href={href(row)}>{identifier}-{row.sequence_id} · {row.name}</a><small>{issueDate(start,language)} — {issueDate(end,language)}</small></div>
        <div class="issue-timeline-track"><span style:left={100*(tickDay(start)-minDay)/(maxDay-minDay+1)+"%"} style:width={100*(tickDay(end)-tickDay(start)+1)/(maxDay-minDay+1)+"%"}></span></div>
      </div>
    {/each}
  </div>
{/if}
{#if layout!=="kanban" && !(compatibility && layout==="gantt") && unplanned.length}
  <details class="issue-unplanned"><summary>{t("due_date")} · {t("none")} ({unplanned.length})</summary>
    <ul>{#each unplanned as item (item.id)}<li><a data-plane-nav href={href(item)}>{identifier}-{item.sequence_id} · {item.name}</a></li>{/each}</ul>
  </details>
{/if}
