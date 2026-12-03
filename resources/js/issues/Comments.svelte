<script lang="ts">
  import { highlightCode } from "../markdown/highlight";
  import { apiRequest, type Guard } from "../auth/client";
  import { AssetUpload } from "../assets/upload";
  import Reactions from "./Reactions.svelte";
  import { t } from "../surface";
  import {onMount,tick} from "svelte";
  import {bt} from "../backtask/text";
  import RichEditor from "./RichEditor.svelte";
  import { supportsHtml } from "./rich-text";
  import { uploadSpaceCommentImage } from "../space/comment-image";

  let {
    path,
    guard = "web",
    mayPost = true, readOnly = false,
    history, reactionPath, viewerId, signInUrl, publicAnchor, canonical,members=[],
  }: { path: string; guard?: Guard; mayPost?: boolean; readOnly?: boolean; history?: string; reactionPath?:(id:string)=>string; viewerId?:string; signInUrl?:string; publicAnchor?:string; canonical?:string;members?:{role:number;member:{id:string;display_name:string}}[] } = $props();
  let filter = $state("all");
  function focusLinkedComment(node:HTMLElement) {
    if (location.hash === '#'+node.id) requestAnimationFrame(()=>{node.focus({preventScroll:true});node.scrollIntoView({block:'center'})});
  }
  type Activity = {
    id: string;
    actor_detail: { display_name: string } | null;
    created_at: string;
    field: string | null;
    verb: string;
    old_value: string | null;
    new_value: string | null;
  };
  const labels: Record<string, string> = {
    name: "title",
    state: "state",
    priority: "priority",
    start_date: "start_date",
    target_date: "due_date",
    description: "description",
    description_html: "description",
    labels: "labels",
    assignees: "assignees",
    parent: "common.parent",
  };
  function activityText(row: Activity) {
    const label = t(labels[row.field ?? ""] ?? "common.work_item");
    if (row.verb === "created" && !row.field) return t("issue.create.success");
    const value = (v: string | null) => (row.field === "priority" && v ? t(v) : v);
    const change =
      labels[row.field ?? ""] && !["description", "description_html"].includes(row.field ?? "")
        ? [value(row.old_value), value(row.new_value)].filter(Boolean).join(" → ")
        : "";
    return change ? label + " · " + change : label;
  }
  type Comment = {
    id: string;
    actor_detail: { display_name: string } | null;
    edited_at?:string|null;
    editor_detail?:{id:string;display_name:string}|null;
    comment_html: string;
    comment_stripped: string;
    created_at: string;
    comment_reactions?: Array<{actor:string;reaction:string}>;
    mayEdit: boolean;
    mayDelete: boolean;
  };
  let revision = $state(0),
    draft = $state(""),
    editing = $state(""),
    editText = $state("");
  let uploadingDraft = $state(false), uploadingEdit = $state(false);
  let hasDraft = $state(false), hasEdit = $state(false);
  function uploader(id?:string) {
    const anchor=publicAnchor;
    if(anchor) return (file:File)=>uploadSpaceCommentImage(anchor,file,id);
    if(!canonical) return;
    const base=path.slice(0,path.indexOf("/issues/")).replace("/api/workspaces/","/api/assets/v2/workspaces/")+"/";
    return (file:File)=>new AssetUpload(base,{entity_type:"COMMENT_DESCRIPTION",entity_identifier:""},file).submit();

  }
  const mentionChoices=$derived(canonical ? members.filter(m=>m.role>=15).map(({member})=>({id:member.id,label:member.display_name,href:"/"+canonical!.split("/")[1]+"/profile/"+member.id+"/"})) : []);
  function mentionedIds(html:string) {
    const links=new Set(Array.from(new DOMParser().parseFromString(html,"text/html").querySelectorAll("a[href]"), a=>a.getAttribute("href")));
    return mentionChoices.filter(m=>links.has(m.href)).map(m=>m.id);
  }
  let copied = $state("");
  async function copyLink(id:string){
    try {await navigator.clipboard.writeText(new URL(canonical+"#comment-"+id,location.origin).href);copied=id;}
    catch {error=true}
  }
  let confirming = $state(""),
    sending = $state(false),
    error = $state(false);
  type ThreadRow = { row: Comment;activity:null } | {row:null; activity:Activity};
  const endpoint=$derived(history ? history+(filter==="all"?"":"?activity_type="+(filter==="comments"?"issue-comment":"issue-property")) : path);
  async function readThread(guard:Guard,url:string):Promise<ThreadRow[]>{
    const data:Array<Comment|Activity>=await apiRequest(guard,url);
    return data.map(row=>"comment_html" in row?{row,activity:null}:{row:null,activity:row});
  }
  let comments=$state.raw<Promise<ThreadRow[]>>(new Promise(()=>{}));
  let generation=0, fingerprint="",refreshing=false;
  $effect(()=>{
    void revision;
    const current=++generation;
    const loading=readThread(guard,endpoint);
    comments=loading;
    loading.then(rows=>{if(current===generation)fingerprint=JSON.stringify(rows);},()=>{});
  });
  let editorRevision=$state(0),notify=$state<string[]>([]);
  let composer=$state<HTMLFormElement>(null!);
  let channel:BroadcastChannel|undefined;
  onMount(()=>{
    const canRefresh=()=>document.visibilityState==="visible" && !sending && !uploadingDraft && !uploadingEdit && !hasDraft && !editing;
    const refresh=async()=>{
      if(refreshing || !canRefresh())return;
      const current=generation;
      refreshing=true;
      try{
        const rows=await readThread(guard,endpoint);
        if(current!==generation || !canRefresh())return;
        const next=JSON.stringify(rows);
        if(next!==fingerprint){fingerprint=next;comments=Promise.resolve(rows);}
      }catch{if(current===generation)revision++;}
      finally{refreshing=false}
    };
    const receive=(event:MessageEvent)=>{if(event.data===path)refresh();};
    if(typeof BroadcastChannel!=="undefined"){
      channel=new BroadcastChannel("plane:issue-comments");
      channel.addEventListener("message",receive);
    }
    const timer=canonical?window.setInterval(refresh,10000):undefined;
    document.addEventListener("visibilitychange",refresh);window.addEventListener("focus",refresh);
    return ()=>{generation++;window.clearInterval(timer);channel?.close();document.removeEventListener("visibilitychange",refresh);window.removeEventListener("focus",refresh)};
  });
  async function quote(row:Comment){
    const content=document.createElement("blockquote"),author=document.createElement("p");
    author.textContent=row.actor_detail?.display_name||t("unknown_user");content.append(author);
    for(const line of row.comment_stripped.split(/\r?\n/)){const text=document.createElement("p");text.textContent=line;content.append(text)}
    draft=(draft||"")+content.outerHTML+"<p></p>";hasDraft=true;editorRevision++;
    await tick();composer?.querySelector<HTMLElement>("[contenteditable]")?.focus();
  }
  async function submit(event: SubmitEvent, id?: string) {
    event.preventDefault();
    const text = id ? editText : draft;
    if (!(id ? hasEdit : hasDraft) || (id ? uploadingEdit : uploadingDraft) || sending) return;
    sending = true;
    error = false;
    try {
      await apiRequest(guard, id ? path + encodeURIComponent(id) + "/" : path, id ? "PATCH" : "POST", {
        comment_html: text, ...(!id && canonical?{notify_ids:notify,mention_ids:mentionedIds(text)}:{}),
      });
      if (id) editing = "";
      else { draft = ""; hasDraft = false;notify=[];editorRevision++; }
      revision++;channel?.postMessage(path);
    } catch {
      error = true;
    } finally {
      sending = false;
    }
  }
  async function remove(id: string) {
    if (sending) return;
    sending = true;
    error = false;
    try {
      await apiRequest(guard, path + encodeURIComponent(id) + "/", "DELETE");
      confirming = "";
      revision++;channel?.postMessage(path);
    } catch {
      error = true;
    } finally {
      sending = false;
    }
  }
</script>
<section>
  {#if history}<div class="issue-thread-tabs" aria-label={t("activity")}>
    {#each ["all","activity","comments"] as kind}<button type="button" aria-pressed={filter===kind} onclick={()=>filter=kind}>{t(kind==="all"?"common.all":kind)}</button>{/each}
  </div>{:else}<h2>{t("comments")}</h2>{/if}
  {#await comments}<p role="status">{t("loading")}</p>
  {:then rows}
    {#each rows as {row,activity} (row?.id??activity?.id)}
      {#if activity}<div class="issue-activity-event" data-activity={activity.id}><span class="issue-avatar">{[...(activity.actor_detail?.display_name??"?")][0]}</span><span><b>{activity.actor_detail?.display_name??t("unknown_user")}</b> · {activityText(activity)}</span><time datetime={activity.created_at}>{new Date(activity.created_at).toLocaleDateString(document.documentElement.lang)}</time></div>
      {:else if row}<article id={"comment-"+row.id} tabindex="-1" data-comment={row.id} use:focusLinkedComment>
        <p><strong>{row.actor_detail?.display_name||t("unknown_user")}</strong> · {#if canonical}<a href={canonical+"#comment-"+row.id}><time datetime={row.created_at}>{new Date(row.created_at).toLocaleString(document.documentElement.lang)}</time></a>{:else}<time datetime={row.created_at}>{new Date(row.created_at).toLocaleString(document.documentElement.lang)}</time>{/if}{#if row.edited_at} · <small>{t("edited")} <time datetime={row.edited_at}>{new Date(row.edited_at).toLocaleString(document.documentElement.lang)}</time>{#if row.editor_detail} · {row.editor_detail.display_name||t("unknown_user")}{/if}</small>{/if}</p>
        {#if editing === row.id}
          <form onsubmit={e=>submit(e,row.id)}>
            <RichEditor bind:busy={uploadingEdit} initial={row.comment_html} name="edit_comment" label={t("common.comment")} upload={uploader(row.id)}
              changed={(html,filled)=>{editText=html;hasEdit=filled;}}/>
            <button type="submit" disabled={sending || uploadingEdit || !hasEdit || editText === row.comment_html}>{t("save_changes")}</button>
            <button type="button" class="secondary" disabled={sending} onclick={()=>editing=""}>{t("cancel")}</button>
          </form>
        {:else}
          <div class="description issue-prose tiptap issue-comment-body" use:highlightCode>{@html row.comment_html}</div>
          {#if reactionPath}<Reactions path={reactionPath(row.id)} {guard} {viewerId} {signInUrl} {readOnly} initial={row.comment_reactions}/>{/if}
          {#if canonical}<button type="button" class="secondary" onclick={()=>copyLink(row.id)}>{copied===row.id?t("link_copied"):t("copy_link")}</button>{/if}
          {#if canonical && mayPost && !readOnly}<button type="button" class="secondary" onclick={()=>quote(row)}>{bt("quoteReply")}</button>{/if}
          {#if !readOnly && row.mayEdit && supportsHtml(row.comment_html)}
            <button class="secondary" type="button" disabled={sending} onclick={()=>{ editing=row.id; editText=row.comment_html; hasEdit=true; confirming=""; }}>{t("edit")}</button>
          {/if}
          {#if !readOnly && row.mayDelete}
            {#if confirming === row.id}
              <button type="button" disabled={sending} onclick={()=>remove(row.id)}>{t("confirm")}</button>
              <button class="secondary" type="button" disabled={sending} onclick={()=>confirming=""}>{t("cancel")}</button>
            {:else}<button type="button" class="secondary" disabled={sending} onclick={()=>confirming=row.id}>{t("remove")}</button>{/if}
          {/if}
        {/if}
      </article>{/if}
    {:else}{#if history && filter==="activity"}<p class="issue-muted">{t("activity_empty_state.no_activity")}</p>{/if}
    {/each}
    {#if !readOnly && mayPost && (!history || filter!=="activity")}<form bind:this={composer} onsubmit={e=>submit(e)} aria-busy={sending}>
      {#key editorRevision}
      <RichEditor bind:busy={uploadingDraft} initial={draft} name="comment" label={t("issue.comments.placeholder")} upload={uploader()} mentions={mentionChoices}
        changed={(html,filled)=>{draft=html;hasDraft=filled;}}/>{/key}
      {#if canonical}<details class="comment-recipients"><summary>{bt("notifyRecipients")} {notify.length||""}</summary>{#each members.filter(m=>m.role>=15) as m}<label><input type="checkbox" name="comment_notify" value={m.member.id} bind:group={notify}/>{m.member.display_name}</label>{/each}</details>{/if}
      <button type="submit" disabled={sending || uploadingDraft || !hasDraft}>{t("issue.comments.placeholder")}</button>
    </form>{/if}
  {:catch}
    <p role="alert">{t("something_went_wrong_please_try_again")}</p><button onclick={()=>revision++}>{t("common.retry")}</button>
  {/await}
  {#if error}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
</section>
