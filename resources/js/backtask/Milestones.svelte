<script lang="ts">
  import {apiRequest} from "../auth/client";
  import {t} from "../surface";
  import {bt} from "./text";
  import type {Attribute} from "./attributes";
  let {api,scope}:{api:string;scope:string}=$props();
  type Point={day:string;ideal:number;remaining:number|null;missing:number};
  type Chart={planned:boolean;total:number;timezone:string;points:Point[]};
  const milestones=$derived(apiRequest("web",api+"backtask-attributes/versions/") as Promise<{items:Attribute[]}>);
  let chosen=$state("");
  const data=$derived(chosen?apiRequest("web",api+"milestones/"+chosen+"/burndown/") as Promise<Chart>:null);
  function line(points:Point[],key:"remaining"|"ideal",total:number){
    let move=true;
    return points.map((point,i)=>{const val=point[key];if(val===null){move=true;return ""}const command=move?"M":"L";move=false;return command+(i*100/Math.max(1,points.length-1))+" "+(98-val*94/Math.max(1,total))}).join(" ");
  }
</script>
<article class="bt-milestones"><h2>{bt("milestones")}</h2>
{#await milestones}<p role="status">{t("loading")}</p>{:then {items}}
  {#each items.filter(v=>!v.archived) as v}<a data-plane-nav class="bt-row" href={scope+"issues/?milestone_ids="+v.id}><span>{v.name}</span><progress value={v.progress?.completed??0} max={v.progress?.total||1}></progress><span>{v.progress?.completed??0} / {v.progress?.total??0}</span></a>{:else}<p>{bt("noMilestone")}</p>{/each}
  {#if items.length}<label>{bt("burndown")} <select bind:value={chosen}><option value="">{t("select")}</option>{#each items as v}<option value={v.id}>{v.name}</option>{/each}</select></label>{/if}
  {#if data}{#await data}<p role="status">{t("loading")}</p>{:then chart}
    {#if chart.planned && chart.points.length}<figure><figcaption>{bt("countBasis")} · {chart.timezone}</figcaption>
      <svg viewBox="0 0 100 100" preserveAspectRatio="none" role="img" aria-label={bt("burndown")}><path d={line(chart.points,"ideal",chart.total)} fill="none" stroke="#878f93" stroke-dasharray="4 4" vector-effect="non-scaling-stroke"/><path d={line(chart.points,"remaining",chart.total)} fill="none" stroke="#217654" stroke-width="2.5" vector-effect="non-scaling-stroke"/></svg>
      <div class="bt-chart-labels"><span>{chart.points[0].day}</span><span>{chart.points.at(-1)?.day}</span></div>
      <details><summary>{bt("series")}</summary><table><thead><tr><th>{t("date")}</th><th>{bt("ideal")}</th><th>{bt("remaining")}</th></tr></thead><tbody>{#each chart.points as p}<tr><td>{p.day}</td><td>{p.ideal}</td><td>{p.remaining??(p.missing?bt("missingHistory"):"—")}</td></tr>{/each}</tbody></table></details></figure>
    {:else}<p>{bt("noPlan")}</p>{/if}
  {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}{/if}
{:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}</article>
<style>.bt-milestones progress{max-width:35%}.bt-milestones select{max-width:100%}.bt-milestones figure{margin:.5rem 0}.bt-milestones svg{width:100%;height:9rem;border-bottom:1px solid #929b98}.bt-chart-labels{display:flex;justify-content:space-between}.bt-milestones table{border-collapse:collapse}.bt-milestones td,.bt-milestones th{padding:.25rem .65rem;text-align:start}</style>
