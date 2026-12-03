<script lang="ts">
  import {onMount} from 'svelte';
  import {apiRequest} from '../auth/client';
  import {t} from '../surface';
  import WorkspaceCharts from '../personal/WorkspaceCharts.svelte';
  import '../personal/personal.css';
  let {base,title,filters='',mayReadStats,close}:{base:string;title:string;filters?:string;mayReadStats:boolean;close:()=>void}=$props();
  let panel:HTMLDialogElement, fullscreen=$state(false),revision=$state(0);
  const api=$derived(base.endsWith('/')?base:base+'/');
  const totals=$derived.by(():Promise<Record<string,{count:number}>>=>{
    void revision;
    return mayReadStats?apiRequest('web',api+'advance-analytics/?tab=work-items&'+filters):Promise.resolve({});
  });
  onMount(()=>{panel.showModal()});
</script>
<dialog bind:this={panel} class="analysis-drawer" class:fullscreen aria-labelledby="project-analysis-title" onclose={close} onclick={e=>{if(e.target===panel){const r=panel.getBoundingClientRect();if(e.clientX<r.left || e.clientY<r.top || e.clientY>r.bottom)panel.close()}}}>
  <header><h2 id="project-analysis-title">{title} · {t('analytics')}</h2><button type="button" aria-pressed={fullscreen} aria-label={t('common.full_screen')} onclick={()=>fullscreen=!fullscreen}>⛶</button><button aria-label={t('close')} onclick={()=>panel.close()}>×</button></header>
  <div class="panel-body"><div class="metric-grid">
  {#await totals}<p role="status">{t('loading')}</p>{:then data}{#each Object.entries(data) as [key,value]}<div><span>{t('workspace_analytics.'+(key==='total_work_items'?'total':key),{entity:t('sidebar.work_items')})}</span><strong>{value.count}</strong></div>{/each}{:catch}<p role="alert">{t('something_went_wrong_please_try_again')}</p><button onclick={()=>revision++}>{t('common.retry')}</button>{/await}</div>
  <WorkspaceCharts base={api} section="work-items" {filters} projectMode={true} {mayReadStats}/></div>
</dialog>
<style>.analysis-drawer{position:fixed;inset:var(--global-height,40px) 0 0 auto;width:72vw;max-width:100vw;height:calc(100dvh - var(--global-height,40px));max-height:100dvh;margin:0;padding:0;border:0;border-left:1px solid var(--border-subtle);color:var(--txt-primary);background:var(--bg-surface-1);box-shadow:-4px 0 16px #17284112}.analysis-drawer.fullscreen{width:100vw;inset:0;height:100dvh}.analysis-drawer::backdrop{background:transparent}.analysis-drawer>header{position:sticky;top:0;z-index:2;display:flex;align-items:center;gap:6px;padding:.8rem 1.2rem;background:var(--bg-surface-1);border-bottom:1px solid var(--border-subtle)}.analysis-drawer>header h2{flex:1;font-size:1rem;margin:0}.analysis-drawer>header button{background:var(--bg-surface-1);color:inherit;border:0;border-radius:4px;width:32px;height:32px}.panel-body{padding:1rem clamp(12px,2vw,26px)}.panel-body .metric-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));margin:0;gap:.7rem}.panel-body .metric-grid>div{background:transparent;border:0;padding:.55rem 0;min-height:4.4rem}.panel-body :global(.chart-section){margin:1.8rem 0;border:0;border-radius:0;padding:0;background:transparent}.panel-body :global(.chart-section header){display:flex;align-items:center;gap:.5rem;flex-wrap:wrap}.panel-body :global(.stats-table){overflow-x:auto}@media(max-width:700px){.analysis-drawer{width:100vw;inset:0;height:100dvh}.analysis-drawer>header button[aria-pressed]{display:none}}</style>
