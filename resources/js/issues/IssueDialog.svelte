<script lang="ts">
  import { onMount,getContext } from "svelte";
  import { t } from "../surface";
  import IssueForm from "./IssueForm.svelte";
  import type { WorkItem, IssueState, IssueMember, IssueLabel } from "./presentation";
  let {
    path,
    issue,
    states,
    labels,
    members,
    focus="name",
    closed,
    saved,
  }: {
    path: string;
    issue?: WorkItem;
    states: IssueState[];
    labels: IssueLabel[];
    members: IssueMember[];
    focus?:string;
    closed: () => void;
    saved: () => void;
  } = $props();
  const nav=getContext<{projects:()=>Array<{id:string;name:string;member_role?:number}>}>("plane-project-navigation");
  const projectId=$derived(path.split("/projects/")[1]?.split("/")[0]);
  let selected=$state(""), submitting=$state(false);
  const target=$derived(!issue && selected && selected!==projectId?path.replace("/projects/"+projectId+"/","/projects/"+selected+"/"):path);
  const metadata=$derived.by(async()=>{
    if(target===path)return {states,members,labels};
    const {apiRequest}=await import("../auth/client"), root=target.slice(0,-"issues/".length);
    const [nextStates,nextMembers,nextLabels]=await Promise.all(["states/","members/","issue-labels/"].map(endpoint=>apiRequest("web",root+endpoint)));
    return {states:nextStates as IssueState[],members:nextMembers as IssueMember[],labels:nextLabels as IssueLabel[]};
  });
  let dialog= $state<HTMLDialogElement>(null!);
  onMount(() => {
    dialog.showModal();
    (dialog.querySelector<HTMLElement>('[name="'+CSS.escape(focus)+'"]')??dialog.querySelector<HTMLElement>("[name=name]"))?.focus();
  });
  let createdMore=false;
  function complete() {
    createdMore=false;
    dialog.close();
    saved();
  }
</script>
<dialog class="issue-dialog" class:create-dialog={!issue} bind:this={dialog} aria-labelledby="issue-dialog-title" oncancel={e=>{if(submitting)e.preventDefault()}} onclose={()=>{if(createdMore)saved();else closed()}}>
  <header><h2 id="issue-dialog-title">{t(issue?"issue.edit":"create_new_issue")}</h2>
    <button type="button" class="issue-close" disabled={submitting} aria-label={t("close")} onclick={()=>dialog.close()}>×</button>
  </header>
  {#if !issue && nav}<select class="dialog-project" disabled={submitting} aria-label={t("project")} value={selected||projectId} onchange={e=>selected=e.currentTarget.value}>{#each nav.projects().filter(p=>(p.member_role??0)>=15) as p}<option value={p.id}>{p.name}</option>{/each}</select>{/if}
  {#if target===path}<IssueForm {path} {issue} {states} {members} {labels} saved={complete} pendingChanged={value=>submitting=value} queued={()=>createdMore=true}/>
  {:else}{#await metadata}<p role="status">{t("loading")}</p>{:then options}{#key target}<IssueForm path={target} {...options} saved={complete} pendingChanged={value=>submitting=value} queued={()=>createdMore=true}/>{/key}{:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}{/if}
</dialog>
