<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  import type { Group,Kind } from "./presentation";
  import CycleChart from "./CycleChart.svelte";
  let {row,kind,path}:{row:Group;kind:Kind;path:string}=$props();
  const groups=["backlog","unstarted","started","completed","cancelled"] as const;
  let retry=$state(0);
  const distribution=$derived.by(():Promise<{completion_chart:Record<string,number|null>}>|undefined=>{
    void retry;
    if(kind==="cycles" && row.start_date && row.end_date && row.total_issues)
      return apiRequest("web",path+"analytics/?type=issues");
  });
  const percentage=$derived(Math.round(100*row.completed_issues/Math.max(1,row.total_issues)));
</script>
<section class="group-progress-summary">
  <h3>{t("common.progress")}</h3>
  <strong>{percentage}%</strong> <span>{row.completed_issues} / {row.total_issues} {t("work_items")}</span>
  <div class="segments">{#each groups as state}{#if row[state+"_issues" as keyof Group]}<i data-group={state} style:flex-grow={Number(row[state+"_issues" as keyof Group])}></i>{/if}{/each}</div>
  <dl>{#each groups as state}<div><dt><i data-group={state}></i>{t("workspace_projects.state."+state)}</dt><dd>{row[state+"_issues" as keyof Group]??0}</dd></div>{/each}</dl>
  {#if distribution}{#await distribution then data}<h3>{t("project_cycles.active_cycle.issue_burndown")}</h3><CycleChart chart={data.completion_chart} total={row.total_issues}/>{:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button type="button" onclick={()=>retry++}>{t("common.retry")}</button>{/await}{/if}
</section>
<style>
  .group-progress-summary{border-top:1px solid var(--border-subtle);margin-top:22px;padding-top:14px;font-size:12px}.group-progress-summary h3{font-size:13px;margin:0 0 12px}.group-progress-summary>strong{font-size:17px}.group-progress-summary>span{color:var(--txt-secondary)}
  .segments{display:flex;height:5px;border-radius:3px;overflow:hidden;background:var(--bg-layer-1);gap:2px;margin:8px 0}.group-progress-summary i{background:#9aa1a8}.group-progress-summary [data-group=unstarted]{background:#637184}.group-progress-summary [data-group=started]{background:#e7a33e}.group-progress-summary [data-group=completed]{background:#448a64}.group-progress-summary [data-group=cancelled]{background:#c9cbd1}.group-progress-summary dl{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px;margin:14px 0 20px}.group-progress-summary dl div,.group-progress-summary dt{display:flex;align-items:center;gap:5px}.group-progress-summary dd{margin-left:auto}.group-progress-summary dt i{width:7px;height:7px;border-radius:50%}
</style>
