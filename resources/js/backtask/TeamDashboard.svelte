<script lang="ts">
  import {t} from '../surface';
  import {get,workspaceApi,type Page} from '../personal/client';
  import {bt} from './text';
  import type {Library,LibraryItem} from './library';
  let {slug,actor}:{slug:string;actor:string}=$props();
  const root=$derived('/'+encodeURIComponent(slug)+'/'),api=$derived(workspaceApi(slug));
  let revision=$state(0);
  type Row={id:string;name:string;project_id:string;sequence_id:number;identifier?:string};
  type Counts={assigned_issues_count:number;pending_issues_count:number;completed_issues_count:number;issues_due_week_count:number};
  const summary=$derived.by(async()=>{
    void revision;
    const lib=api+'backtask-library/';
    const [joined,stars,assigned,updated,counts]=await Promise.all([
      get<Library>(lib+'search/?kind=project&per_page=6'),get<Library>(lib+'favorites/?kind=project&per_page=6'),
      get<Page<Row>>(api+'user-issues/'+actor+'/?type=assigned&order_by=target_date&per_page=6'),
      get<Library>(lib+'search/?kind=issue&per_page=6'),get<Counts>('/api/users/me/workspaces/'+encodeURIComponent(slug)+'/dashboard/')
    ]);
    const entry=(r:LibraryItem)=>({title:r.title,url:r.url,hint:r.number?r.identifier+'-'+r.number:r.identifier});
    return {counts,groups:[
      {id:'projects',title:t('workspace_projects.scope.my_projects'),rows:joined.results.map(entry),all:root+'projects/?scope=mine'},
      {id:'favorites',title:t('favorites'),rows:stars.results.map(entry),all:root+'projects/?scope=favorites'},
      {id:'assigned',title:t('profile.stats.assigned'),rows:assigned.results.map(r=>({title:r.name,url:root+'projects/'+r.project_id+'/issues/'+r.id+'/',hint:(r.identifier??'')+'-'+r.sequence_id})),all:root+'workspace-views/assigned/'},
      {id:'updated',title:bt('changes'),rows:updated.results.map(entry),all:root+'backtask/search/?kind=issue'}]};
  });
</script>
<section class="team-dashboard"><header><h1>{bt('dashboard')}</h1><a data-plane-nav href={root+'backtask/search/'}>{bt('librarySearch')}</a></header>
{#await summary}<p role="status">{t('loading')}</p>{:then data}
  <div class="team-counts"><a data-plane-nav href={root+'workspace-views/assigned/'}>{t('profile.stats.assigned')} <b>{data.counts.assigned_issues_count}</b></a><span>{t('workspace_projects.state.completed')} <b>{data.counts.completed_issues_count}</b></span><span>{bt('dueThisWeek')} <b>{data.counts.issues_due_week_count}</b></span></div>
  <div class="team-cards">{#each data.groups as group}<section data-team-card={group.id}><header><h2>{group.title}</h2><a data-plane-nav href={group.all}>{bt('seeAll')}</a></header><ul>{#each group.rows as row}<li><a data-plane-nav href={row.url}><small>{row.hint}</small> {row.title}</a></li>{:else}<li class="team-empty">{t('common.search.no_results.title')}</li>{/each}</ul></section>{/each}</div>
{:catch}<p role="alert">{t('something_went_wrong_please_try_again')}</p><button onclick={()=>revision++}>{t('common.retry')}</button>{/await}</section>
<style>.team-dashboard{max-width:78rem;margin:auto;padding:clamp(1rem,3vw,2.5rem)}.team-dashboard header{display:flex;align-items:baseline;justify-content:space-between;gap:12px}.team-dashboard h1{font-size:1.5rem;margin:0}.team-dashboard h2{font-size:1rem;margin:0}.team-dashboard header a{color:var(--bt-accent);font-size:.85rem;white-space:nowrap}.team-counts{display:flex;flex-wrap:wrap;gap:12px;margin:1rem 0}.team-counts>*{padding:.5rem .8rem;background:var(--bt-soft);border-radius:5px}.team-counts b{margin-left:.5rem}.team-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,20rem),1fr));gap:1rem}.team-cards section{border:1px solid var(--border-subtle);border-radius:6px;padding:1rem}.team-cards ul{list-style:none;margin:.6rem 0 0;padding:0}.team-cards li{border-top:1px solid var(--border-subtle);padding:.45rem 0;overflow-wrap:anywhere}.team-cards small,.team-empty{color:var(--txt-secondary)}</style>
