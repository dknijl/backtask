<script lang="ts">
  import { highlightCode } from "../markdown/highlight";
  import {getContext,type Snippet} from "svelte";
  import TransferActions from "../backtask/TransferActions.svelte";
  import IssueAttributeSummary from "../backtask/IssueAttributeSummary.svelte";
  const backtask=getContext<()=>boolean>("backtask-enabled")??(()=>false);
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  import IssueStateBadge from "./IssueStateBadge.svelte";
  import IssuePeople from "./IssuePeople.svelte";
  import IssuePriority from "./IssuePriority.svelte";
  import IssueDialog from "./IssueDialog.svelte";
  import Reactions from "./Reactions.svelte";
  import Comments from "./Comments.svelte";
  import { supportsHtml } from "./rich-text";
  import {bt} from "../backtask/text";
  import IssueSubscription from "./IssueSubscription.svelte";
  import IssueRelated from "./IssueRelated.svelte";
  import Attachments from "./Attachments.svelte";
  import { issueDate, type WorkItem, type IssueMember, type IssueLabel, type IssueState } from "./presentation";
  let {
    item,
    identifier,
    slug,
    project,
    states,
    members,
    labels,
    mayWrite,
    mayArchive,
    mayDelete,
    back,
    full,neighbors,
    changed,
  }: {
    item: WorkItem;
    identifier: string;
    slug: string;
    project: string;
    states: IssueState[];
    members: IssueMember[];
    labels: IssueLabel[];
    mayWrite: boolean;
    mayArchive: boolean;
    mayDelete: boolean;
    back: string;
    full?: string;neighbors?: {previous?:string|null;next?:string|null};
    changed: () => void;
  } = $props();
  const path = $derived(
    "/api/workspaces/" + encodeURIComponent(slug) + "/projects/" + project + "/issues/" + item.id + "/"
  );
  const currentState = $derived(states.find((option) => option.id === item.state_id));
  const tags = $derived(labels.filter((label) => item.label_ids?.includes(label.id)));
  let edit = $state(false),
    confirm = $state(false),
    busy = $state(false),
    failed = $state(false);
  let editField=$state("name");
  function editAt(field:string){editField=field;edit=true;}
  const display=getContext<()=>{shared_files?:boolean}|undefined>("backtask-project-display");
  const shared=$derived.by(():Promise<{id:string;parent_id:string;name:string}[]>|null=>backtask() && display?.()?.shared_files!==false?apiRequest("web","/api/workspaces/"+encodeURIComponent(slug)+"/projects/"+project+"/shared-files/?issue="+item.id):null);
  const canonical=$derived("/"+encodeURIComponent(slug)+"/browse/"+encodeURIComponent(identifier+"-"+item.sequence_id)+"/");
  let metaRevision=$state(0),copied=$state(false);
  type Meta={favorite_id:string|null;may_star:boolean;previous?:{sequence_id:number};next?:{sequence_id:number}};
  const meta=$derived.by(():Promise<Meta>=>{void metaRevision;return apiRequest("web",path+"meta/")});
  async function star(row:Meta){
    if(busy)return;busy=true;failed=false;
    try{const stars="/api/workspaces/"+encodeURIComponent(slug)+"/user-favorites/";
       if(row.favorite_id)await apiRequest("web",stars+row.favorite_id+"/","DELETE");
       else await apiRequest("web",stars,"POST",{entity_type:"issue",entity_identifier:item.id,project_id:project});
       metaRevision++;window.dispatchEvent(new Event("plane:favorites-changed"));
    }catch{failed=true}finally{busy=false}
  }
  async function copyKey(){try{await navigator.clipboard.writeText(identifier+"-"+item.sequence_id);copied=true}catch{failed=true}}
  async function remove(archive: boolean) {
    busy = true;
    failed = false;
    try {
      await apiRequest("web", path + (archive ? "archive/" : ""), archive ? "POST" : "DELETE");
      location.assign(
        archive ? "/" + encodeURIComponent(slug) + "/projects/" + project + "/archives/issues/" + item.id + "/" : back
      );
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
</script>
{#snippet property(label:string,field:string,value:Snippet)}
  {#if mayWrite}<button type="button" aria-label={t("edit")+" · "+t(label)} title={t(label)} onclick={()=>editAt(field)}>{@render value()}</button>
  {:else}<span title={t(label)}>{@render value()}</span>{/if}
{/snippet}
<div class="issue-detail">
  <div class="issue-detail-head">
    <button type="button" class="issue-detail-key" aria-label={bt("copyKey")} title={bt("copyKey")} onclick={copyKey}>{identifier}-{item.sequence_id}{copied?" ✓":""}</button>
    <div class="issue-head-actions">
      {#await meta then row}{#each ["previous","next"] as direction}{@const step=direction==="previous"?"previous":"next"}{@const href=neighbors?neighbors[step]:row[step]?"/"+encodeURIComponent(slug)+"/browse/"+identifier+"-"+row[step].sequence_id+"/":null}
        {#if href}<a data-plane-nav class="issue-minor" href={href} aria-label={bt(step==="previous"?"previousIssue":"nextIssue")}>{step==="previous"?"‹":"›"}</a>{/if}{/each}
        {#if row.may_star}<button class="issue-minor" type="button" aria-pressed={!!row.favorite_id} aria-label={t(row.favorite_id?"remove_from_favorites":"add_to_favorites")} onclick={()=>star(row)} disabled={busy}>{row.favorite_id?"★":"☆"}</button>{/if}
      {:catch}<button type="button" onclick={()=>metaRevision++}>{t("common.retry")}</button>{/await}
      <IssueSubscription path={path+"subscribe/"} canToggle={mayArchive}/>
      {#if full}<a data-plane-nav class="issue-action-link" href={full}>{t("common.details")}</a>{/if}
      {#if backtask() && mayWrite}<TransferActions {item} base={path.split("/issues/")[0]}/>{/if}
      {#if mayWrite}<button class="issue-minor" type="button" onclick={()=>editAt("name")}>{t("issue.edit")}</button>{/if}
      {#if mayArchive && currentState && ["completed","cancelled"].includes(currentState.group)}
        <button class="issue-minor" disabled={busy} onclick={()=>remove(true)}>{t("archive")}</button>
      {/if}
      {#if mayDelete}
        {#if confirm}
          <button class="issue-danger" disabled={busy} onclick={()=>remove(false)}>{t("confirm")}</button>
          <button class="issue-minor" disabled={busy} onclick={()=>confirm=false}>{t("cancel")}</button>
        {:else}
          <button class="issue-minor" onclick={()=>confirm=true}>{t("delete")}</button>
        {/if}
      {/if}
    </div>
  </div>
  {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
  <div class="issue-detail-grid">
    <div class="issue-discussion">
      <h1 class="issue-headline">{item.name}</h1>
      <div class="issue-quick-props" aria-label={t("common.properties")}>
        {#snippet stateValue()}<IssueStateBadge state={currentState}/>{/snippet}{@render property("state","state_id",stateValue)}
        {#snippet priorityValue()}<IssuePriority priority={item.priority}/>{/snippet}{@render property("priority","priority",priorityValue)}
        {#snippet peopleValue()}<IssuePeople {members} ids={item.assignee_ids}/>{/snippet}{@render property("assignees","assignee_ids",peopleValue)}
        {#each [{key:"start_date",value:item.start_date},{key:"due_date",value:item.target_date}] as date}
          {#snippet dateValue()}<span class="issue-quick-date">{date.value?issueDate(date.value,document.documentElement.lang):t(date.key)}</span>{/snippet}{@render property(date.key,date.key==="due_date"?"target_date":"start_date",dateValue)}
        {/each}
      </div>
      <section class="issue-description" aria-label={t("description")}>
        {#if item.description_display_html && item.description_display_html !== "<p></p>"}
          <div class="issue-prose tiptap" use:highlightCode>{@html item.description_display_html}</div>
          {#if mayWrite && item.description_editable && supportsHtml(item.description_html ?? "")}
            <button type="button" class="issue-minor" onclick={()=>editAt("description")}>{t("edit")} · {t("description")}</button>
          {/if}
        {:else if mayWrite && item.description_editable}<button class="issue-empty-description" onclick={()=>editAt("description")}>{t("common.click_to_add_description")}</button>{/if}
      </section>
      <Reactions path={path+"reactions/"}/>
      <Attachments {slug} {project} issue={item.id} {mayWrite}/>
      {#if shared}{#await shared then files}{#if files?.length}<section class="issue-shared"><h2>{bt("sharedFiles")}</h2>{#each files as f}<a data-plane-nav href={"/"+encodeURIComponent(slug)+"/projects/"+project+"/files/?"+new URLSearchParams({folder:f.parent_id,file:f.id})}>{f.name}</a>{/each}</section>{/if}{:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}{/if}
      <Comments {canonical} {members} path={path+"comments/"} history={path+"history/"} reactionPath={id=>"/api/workspaces/"+encodeURIComponent(slug)+"/projects/"+project+"/comments/"+id+"/reactions/"}/>
    </div>
    <aside class="issue-props" aria-label={t("common.properties")}>
      <h2>{t("common.properties")}</h2>
      <dl>
        <dt>{t("common.project")}</dt><dd><a data-plane-nav href={back}>{identifier}</a></dd>
        <dt>{t("labels")}</dt><dd>{#each tags as tag (tag.id)}<span class="issue-tag"><i style:background-color={tag.color}></i>{tag.name}</span>{:else}—{/each}</dd>
        {#if item.parent_id}<dt>{t("common.parent")}</dt><dd><a data-plane-nav href={"/"+encodeURIComponent(slug)+"/projects/"+project+"/issues/"+item.parent_id+"/"}>{t("common.work_item")}</a></dd>{/if}
        {#if item.created_by}<dt>{t("common.created_by")}</dt><dd><IssuePeople {members} ids={[item.created_by]}/></dd>{/if}
        {#if item.created_at}<dt>{t("common.created_on")}</dt><dd><time datetime={item.created_at}>{issueDate(item.created_at,document.documentElement.lang)}</time></dd>{/if}
        {#if item.updated_at}<dt>{t("common.updated_at")}</dt><dd><time datetime={item.updated_at}>{issueDate(item.updated_at,document.documentElement.lang)}</time></dd>{/if}
      </dl>
      {#if backtask()}<IssueAttributeSummary base={path.slice(0,path.indexOf("/issues/"))} values={item}/>{/if}
  <IssueRelated {path} {slug} {project} issue={item.id} parentId={item.parent_id} mayManage={mayWrite && mayArchive}/>
    </aside>
  </div>
  {#if edit}<IssueDialog {path} focus={editField} issue={item} {states} {labels} {members} closed={()=>edit=false} saved={changed}/>{/if}
</div>
