<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  import type { WorkItem } from "../issues/presentation";
  import CycleChart from "./CycleChart.svelte";
  import type { Group } from "./presentation";
  let {row,path,slug,identifier}:{row:Group;path:string;slug:string;identifier:string}=$props();
  type Distribution={assignees:Array<{assignee_id:string;display_name:string|null;total_issues:number}>;labels:Array<{label_id:string;label_name:string|null;total_issues:number}>;completion_chart:Record<string,number|null>};
  const images=import.meta.glob("../../images/active-cycle/*.webp",{eager:true,query:"?url",import:"default"}) as Record<string,string>;
  let tab=$state<"priority_issue"|"assignees"|"labels">("priority_issue"),retry=$state(0);
  const groups=["backlog","unstarted","started","completed","cancelled"];
  const result=$derived.by(()=>{
    void retry;
    const root=path+row.id+"/";
    return Promise.all([
      apiRequest("web",root+"progress/") as Promise<Record<string,number>>,
      apiRequest("web",root+"analytics/?type=issues") as Promise<Distribution>,
      apiRequest("web",root+"cycle-issues/?priority=urgent,high&per_page=30") as Promise<{results:WorkItem[]}>,
    ]);
  });

</script>
{#snippet empty(asset:string, label:string)}
  <div class="cycle-empty-card"><img class="empty-light" alt="" src={images["../../images/active-cycle/"+asset+"-light.webp"]}/><img class="empty-dark" alt="" src={images["../../images/active-cycle/"+asset+"-dark.webp"]}/><span>{t("active_cycle.empty_state."+label+".title")}</span></div>
{/snippet}
<div class="cycle-summary">
{#await result}<p role="status">{t("loading")}</p>{:then [counts,distribution,prioritized]}
  <section><h3>{t("project_cycles.active_cycle.progress")}</h3>
    {#if counts.total_issues}<div class="segments" aria-label={t("project_cycles.active_cycle.progress")}>{#each groups as group}{#if counts[group+"_issues"]}<i data-group={group} style:flex-grow={counts[group+"_issues"]}></i>{/if}{/each}</div>
      {#each groups as group}<div class="stat"><span>{t("workspace_projects.state."+group)}</span><b>{counts[group+"_issues"]}</b></div>{/each}
    {:else}{@render empty("progress","progress")}{/if}
  </section>
  <section><h3>{t("project_cycles.active_cycle.issue_burndown")}</h3>
    {#if counts.total_issues && Object.keys(distribution.completion_chart).length}
      <CycleChart chart={distribution.completion_chart} total={counts.total_issues}/>
    {:else}{@render empty("chart","chart")}{/if}
  </section>
  <section><div class="cycle-stat-tabs">{#each ["priority_issue","assignees","labels"] as key}<button aria-pressed={key===tab} onclick={()=>tab=key as typeof tab}>{t("project_cycles.active_cycle."+key)}</button>{/each}</div>
    {#if tab==="priority_issue"}
      {#each prioritized.results as item}<a class="stat" data-plane-nav href={"/"+encodeURIComponent(slug)+"/browse/"+encodeURIComponent(identifier+"-"+item.sequence_id)+"/"}><small>{identifier}-{item.sequence_id}</small> {item.name}</a>{:else}{@render empty("priority","priority_issue")}{/each}
    {:else if tab==="assignees"}
      {#each distribution.assignees as person}<div class="stat"><span>{person.display_name || t("no_assignee")}</span><b>{person.total_issues}</b></div>{:else}{@render empty("assignee","assignee")}{/each}
    {:else}
      {#each distribution.labels as label}<div class="stat"><span>{label.label_name || t("none")}</span><b>{label.total_issues}</b></div>{:else}{@render empty("label","label")}{/each}
    {/if}
  </section>
{:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button onclick={()=>retry++}>{t("common.retry")}</button>{/await}
</div>
<style>
  .cycle-summary{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;padding:12px 20px 22px}.cycle-summary section{min-width:0;border:1px solid var(--border-subtle);border-radius:7px;padding:12px;min-height:176px}.cycle-summary h3,.cycle-stat-tabs{font-size:13px;font-weight:600;margin:0 0 12px}.cycle-empty-card{display:grid;gap:10px;justify-items:center;align-content:center;min-height:116px;font-size:12px;color:var(--txt-tertiary);text-align:center}.cycle-empty-card img{width:57px;height:57px;object-fit:contain}.cycle-empty-card .empty-dark{display:none}:global(.dark) .empty-light{display:none}:global(.dark) .empty-dark{display:block}.stat,.segments,.cycle-stat-tabs{display:flex;align-items:center;gap:8px}.stat{justify-content:space-between;padding:3px 0;font-size:12px;color:var(--txt-secondary)}.segments{gap:2px;height:7px;margin-bottom:9px}.segments i{height:100%;background:#959a9f;border-radius:2px}.segments [data-group=started]{background:#e69b1b}.segments [data-group=completed]{background:#44a76d}.cycle-stat-tabs{flex-wrap:wrap;gap:3px}.cycle-stat-tabs button{background:transparent;color:inherit;padding:3px 5px;border:0;font-size:12px}.cycle-stat-tabs button[aria-pressed=true]{background:var(--bg-layer-1);border-radius:4px}
  @media(max-width:1000px){.cycle-summary{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:660px){.cycle-summary{grid-template-columns:1fr;padding:10px 14px}}
</style>
