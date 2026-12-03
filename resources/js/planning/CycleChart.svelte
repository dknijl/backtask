<script lang="ts">
  import { t } from "../surface";
  import { issueDate } from "../issues/presentation";
  let { chart,total }:{chart:Record<string,number|null>;total:number}=$props();
  const days=$derived(Object.entries(chart).sort(([a],[b])=>a.localeCompare(b)));
  const maximum=$derived(Math.max(1,total,...days.map(([,count])=>count??0)));
  const x=(index:number)=>26+232*index/Math.max(1,days.length-1);
  const y=(count:number)=>122-112*count/maximum;
  const points=$derived(days.flatMap(([,count],index)=>count===null?[]:[[x(index),y(count)]]));
</script>
<figure class="cycle-chart">
  <svg viewBox="0 0 270 145" role="img" aria-label={t("project_cycles.active_cycle.issue_burndown")}>
    <title>{t("project_cycles.active_cycle.issue_burndown")}</title>
    {#each [...new Set([0,Math.round(maximum/2),maximum])] as value}
      <line x1="26" x2="258" y1={y(value)} y2={y(value)} class="gridline"/><text x="17" y={y(value)+3} text-anchor="end">{value}</text>
    {/each}
    {#if points.length}<polygon points={x(0)+",122 "+points.map(p=>p.join(",")).join(" ")+" "+points.at(-1)![0]+",122"} fill="var(--chart-line)" opacity=".15"/><polyline points={points.map(p=>p.join(",")).join(" ")} fill="none" stroke="var(--chart-line)" stroke-width="2"/>{/if}
    <line x1="26" x2="258" y1={y(total)} y2="122" class="ideal"/>
    {#if days.length}<text x="26" y="139">{issueDate(days[0][0],document.documentElement.lang)}</text><text x="258" y="139" text-anchor="end">{issueDate(days.at(-1)![0],document.documentElement.lang)}</text>{/if}
  </svg>
  <figcaption><span><i></i>{t("project_cycles.active_cycle.issue_burndown")}</span><span><i class="ideal-key"></i>{t("project_cycles.active_cycle.ideal")}</span></figcaption>
</figure>
<style>
  .cycle-chart{--chart-line:var(--txt-accent-primary,#5269da);margin:8px 0;min-width:0}.cycle-chart svg{display:block;width:100%;height:auto}.cycle-chart text{fill:var(--txt-tertiary);font-size:8px}.gridline{stroke:var(--border-subtle)}.ideal{stroke:var(--txt-tertiary);stroke-dasharray:4 3}.cycle-chart figcaption,.cycle-chart figcaption span{display:flex;align-items:center;justify-content:center;gap:6px}.cycle-chart figcaption{gap:12px;font-size:10px;flex-wrap:wrap;color:var(--txt-secondary)}.cycle-chart i{width:12px;border-top:2px solid var(--chart-line)}.cycle-chart .ideal-key{border-top:1px dashed var(--txt-tertiary)}
</style>
