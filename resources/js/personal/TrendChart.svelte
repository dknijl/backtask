<script lang="ts">
  import {t} from '../surface';
  import {chartPoints} from './trend';
  let {periods}:{periods:{name:string;created_issues:number|string;completed_issues:number|string}[]}=$props();
  const series=$derived([periods.map(p=>Number(p.created_issues)),periods.map(p=>Number(p.completed_issues))]);
  const max=$derived(Math.max(10,...series.flat()));
  const colors=['#45a8ec','#41ad6a'];
  const labels=$derived([t('profile.stats.created'),t('workspace_projects.state.completed')]);
</script>
{#if periods.length}<figure class="period-trend"><svg viewBox="0 0 610 180" role="img" aria-label={t('workspace_analytics.created_vs_resolved')}>
  {#each [0,.1,.2,.3,.4,.5,.6,.7,.8,.9,1] as fraction}<line x1="35" x2="579" y1={155-140*fraction} y2={155-140*fraction}/><text x="30" y={159-140*fraction} text-anchor="end">{Number((max*fraction).toFixed(1))}</text>{/each}
  {#each series as values,index}{@const coords=chartPoints(values,max)}
    {#if coords.length>1}<polygon fill={colors[index]} opacity=".10" points={coords[0][0]+',155 '+coords.map(p=>p.join(',')).join(' ')+' '+coords.at(-1)![0]+',155'}/><polyline fill="none" stroke={colors[index]} stroke-width="2.5" points={coords.map(p=>p.join(',')).join(' ')}/>{/if}
    {#each coords as [x,y],i}<circle cx={x} cy={y} r={coords.length>48?1:3} fill={colors[index]}><title>{periods[i].name} · {labels[index]} {values[i]}</title></circle>{/each}
  {/each}<text x={periods.length===1?300:35} text-anchor={periods.length===1?"middle":"start"} y="175">{periods[0].name}</text>{#if periods.length>1}<text x="577" y="175" text-anchor="end">{periods.at(-1)!.name}</text>{/if}
</svg>
<details><summary>{t('issue.layouts.spreadsheet')}</summary><table><thead><tr><th>{t('date')}</th>{#each labels as label}<th>{label}</th>{/each}</tr></thead><tbody>{#each periods as p}<tr><th>{p.name}</th><td>{p.created_issues}</td><td>{p.completed_issues}</td></tr>{/each}</tbody></table></details><figcaption>{#each labels as label,i}<span><i style:background={colors[i]}></i>{label}</span>{/each}</figcaption></figure>{:else}<p>{t('workspace_analytics.empty_state.created_vs_resolved.title')}</p>{/if}
<style>.period-trend{margin:0}.period-trend svg{width:100%;max-height:240px;display:block}.period-trend line{stroke:var(--border-subtle)}.period-trend text{fill:var(--txt-secondary);font-size:10px}.period-trend figcaption{display:flex;justify-content:flex-start;gap:16px}.period-trend figcaption span{display:flex;align-items:center;gap:5px}.period-trend i{width:9px;height:9px;border-radius:50%}.period-trend details{margin:.6rem 0}.period-trend summary{cursor:pointer}.period-trend td,.period-trend th{padding:.3rem .8rem;text-align:left}</style>
