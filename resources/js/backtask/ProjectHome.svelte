<script lang="ts">
  import {apiRequest} from "../auth/client";
  import {t,type Boot} from "../surface";
  import Milestones from "./Milestones.svelte";
  import {bt} from "./text";
  import IssueStateBadge from "../issues/IssueStateBadge.svelte";
  import type {IssueState,IssuePage} from "../issues/presentation";
  let {boot}:{boot:Boot}=$props(),revision=$state(0);
  const scope=$derived("/"+encodeURIComponent(boot.workspaceSlug!)+"/projects/"+boot.projectId+"/");
  const api=$derived("/api/workspaces"+scope);
  const data=$derived.by(()=>{void revision;return Promise.all([apiRequest("web",api) as Promise<{description:string}>,apiRequest("web",api+"states/") as Promise<IssueState[]>,apiRequest("web",api+"issues/?order_by=-updated_at&per_page=10") as Promise<IssuePage>,apiRequest("web",api+"backtask-summary/") as Promise<Record<string,number>>])});
</script>
<section class="bt-home"><header><h1>{boot.projectName}</h1>{#if boot.mayWrite}<a class="project-primary" data-plane-nav href={scope+"issues/?create=1"}>{bt("add")}</a>{/if}</header>
{#await data}<p role="status">{t("loading")}</p>{:then [project,states,items,totals]}
{#if project.description}<p>{project.description}</p>{/if}
<div class="bt-panels"><article><h2>{bt("status")}</h2>{#each states.filter(s=>s.group!=="triage") as state}<a class="bt-row" data-plane-nav href={scope+"issues/?state="+state.id}><IssueStateBadge {state}/><strong>{totals[state.id]||0}</strong></a>{/each}</article>
<article><h2>{bt("changes")}</h2>{#each items.results as item}<a data-plane-nav class="bt-row" href={"/"+encodeURIComponent(boot.workspaceSlug!)+"/browse/"+boot.projectIdentifier+"-"+item.sequence_id+"/"}><span><small>{boot.projectIdentifier}-{item.sequence_id}</small> {item.name}</span></a>{:else}<p>{bt("none")}</p>{/each}</article><Milestones {api} {scope}/></div>
{:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button onclick={()=>revision++}>{t("common.retry")}</button>{/await}</section>
