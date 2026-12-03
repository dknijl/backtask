<script lang="ts">
  import { highlightCode } from "../markdown/highlight";
  import { onMount, tick, untrack } from "svelte";
  import {apiRequest,ApiStatusError,ApiValidationError} from "../auth/client";
  import {t} from "../surface";
  import WikiDiff from "./WikiDiff.svelte";
  import {wikiDraft,wikiTree,markdownLink,type WikiPage,type WikiSummary,type WikiDraft,type WikiLink,type WikiRendered} from "./wiki";
  let {base,page,pages,actor,close,saved}:{base:string;page?:WikiPage;pages:WikiSummary[];actor:string;close:()=>void;saved:(record:WikiPage)=>void}=$props();
  const storageKey=untrack(()=>"backtask.wiki."+actor+"."+base+"."+(page?.id??"new"));
  const original=untrack(()=>wikiDraft(page));
  function previousDraft():(WikiDraft & {baseline?:WikiDraft})|undefined{
    try{const value=JSON.parse(localStorage.getItem(storageKey)??"null");if(value && typeof value.body==="string" && typeof value.title==="string" && Array.isArray(value.tags))return value}catch{}
  }
  const stored=untrack(previousDraft);
  const restored=stored ? Object.fromEntries(Object.keys(original).map(k=>[k,stored[k as keyof WikiDraft]])) as WikiDraft:undefined;
  let draft=$state<WikiDraft>(structuredClone(restored??original)),tags=$state((restored??original).tags.join(", "));
  let dirty=$derived(JSON.stringify(draft)!==JSON.stringify(original)||tags!==(restored??original).tags.join(", "));
  let baseline=$state<WikiDraft>(structuredClone(stored?.baseline??original));
  let comparing=$state<WikiPage>(), preview=$state<WikiRendered>(), busy=$state(false),error=$state(""), showLinks=$state(false),term=$state(""), freed=false;
  let body=$state<HTMLTextAreaElement>(null!);
  let cursor=0, notify=$state(false), accessLost=$state(false);
  $effect(()=>{const next={...draft,baseline,tags:tags.split(/[,、]/u).map(tag=>tag.trim()).filter(Boolean)};if(!freed){try{if(dirty)localStorage.setItem(storageKey,JSON.stringify(next));else localStorage.removeItem(storageKey)}catch{}}});
  onMount(()=>{
    function warn(event:BeforeUnloadEvent){if(dirty && !freed){event.preventDefault();event.returnValue=""}}
    function navigation(event:MouseEvent){
      const anchor=event.target instanceof Element?event.target.closest<HTMLAnchorElement>("a[href]"):null;
      if(!anchor||anchor.target==="_blank"||event.metaKey||event.ctrlKey||event.shiftKey||!dirty||freed)return;
      if(!window.confirm(t("project_wiki.discard"))){event.preventDefault();event.stopImmediatePropagation()}else discardStorage();
    }
    window.addEventListener("beforeunload",warn);document.addEventListener("click",navigation,true);
    return ()=>{window.removeEventListener("beforeunload",warn);document.removeEventListener("click",navigation,true)};
  });
  function rebase(latest:WikiPage){
    const server=wikiDraft(latest),current={...draft,tags:tags.split(/[,、]/u).map(tag=>tag.trim()).filter(Boolean)};
    const carried=Object.fromEntries(Object.keys(server).map(key=>{
      const name=key as keyof WikiDraft;
      return [key,JSON.stringify(current[name])===JSON.stringify(baseline[name])?server[name]:current[name]];
    })) as WikiDraft;
    draft={...carried,base_version:server.base_version};tags=carried.tags.join(", ");baseline=server;comparing=undefined;error="";
  }
  function comparison(item:WikiDraft){return [item.title,item.tags.join(", "),t(item.visibility==="private"?"private":"common.project"),pages.find(p=>p.id===item.parent_id)?.title??"Wiki",String(item.position),"",item.body].join("\n")}
  function discardStorage(){freed=true;try{localStorage.removeItem(storageKey)}catch{}}
  function cancel(){if(dirty&&!window.confirm(t("project_wiki.discard")))return;discardStorage();close()}
  const linkChoices=$derived.by(():Promise<{pages:WikiLink[];issues:WikiLink[]}>|null=>showLinks?apiRequest("web",base+"links/?q="+encodeURIComponent(term)):null);
  async function insert(text:string){draft.body=draft.body.slice(0,cursor)+text+draft.body.slice(cursor);showLinks=false;preview=undefined;await tick();body.focus();body.setSelectionRange(cursor+text.length,cursor+text.length)}
  function requestError(reason:unknown) {
    if (reason instanceof ApiStatusError && [401,403,404].includes(reason.status)) {
      accessLost=true;
      showLinks=false;
      preview=undefined;
      error=reason.status===404?"common_empty_state.not_found.title":"you_do_not_have_the_permission_to_access_this_page";
    } else {
      error="something_went_wrong_please_try_again";
    }
  }
  async function submit(event:SubmitEvent){event.preventDefault();if(busy||accessLost)return;busy=true;error="";
    try{const all={...draft,tags:[...new Set(tags.split(/[,、]/u).map(s=>s.trim()).filter(Boolean))]};const values=page?Object.fromEntries(Object.entries(all).filter(([key,v])=>JSON.stringify(v)!==JSON.stringify(baseline[key as keyof WikiDraft]))):all;const record=await apiRequest("web",base+(page?page.id+"/":""),page?"PATCH":"POST",{...values,base_version:draft.base_version,notify});
      discardStorage();saved(record)
    }catch(reason){if(page && reason instanceof ApiValidationError && reason.message==="version_conflict"){
      try{comparing=await apiRequest("web",base+page.id+"/");error="project_wiki.conflict"}catch(error){requestError(error)}
    }else requestError(reason)}finally{busy=false}}
  async function togglePreview(){if(preview){preview=undefined;return}busy=true;error="";try{preview=await apiRequest("web",base+"preview/","POST",{body:draft.body,...(page?{page_id:page.id}:{})})}catch(reason){requestError(reason)}finally{busy=false}}
  const choices=$derived.by(()=>{const rows=wikiTree(pages),blocked=new Set<string>();if(page){blocked.add(page.id);for(const {page:p} of rows)if(p.parent_id && blocked.has(p.parent_id))blocked.add(p.id)}return rows.filter(({page:p})=>!blocked.has(p.id) && p.visibility===draft.visibility);});
</script>
<form class="wiki-editor" onsubmit={submit}>
  <header><h2>{t(page?"edit":"wiki_collections.menu.create_new_page")}</h2><button type="button" class="quiet" onclick={cancel}>{t("cancel")}</button></header>
  <label>{t("title")}<input name="wiki_title" bind:value={draft.title} required maxlength="255"/></label>
  <div class="wiki-edit-tools">
    <button type="button" class="quiet" aria-pressed={Boolean(preview)} disabled={busy||accessLost} onclick={togglePreview}>{t(preview?"edit":"preview")}</button>
    <button type="button" class="quiet" aria-expanded={showLinks} disabled={accessLost} onclick={()=>{cursor=body?.selectionStart??draft.body.length;showLinks=!showLinks}}>{t("formatting_toolbar.link")}</button>
  </div>
  {#if showLinks}<div class="wiki-links"><input type="search" bind:value={term} aria-label={t("search")} placeholder={t("search")}/>
    {#await linkChoices}<p>{t("loading")}</p>{:then records}{#each [...(records?.pages??[]),...(records?.issues??[])] as item}
      <button type="button" onclick={()=>insert(markdownLink(item.title,item.url))}>{item.title}</button>{/each}
    {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}</div>{/if}
  {#if preview}<article class="wiki-prose tiptap" data-wiki-preview use:highlightCode>{@html preview.html}</article>
  {:else}<label>Markdown<textarea name="wiki_body" bind:this={body} bind:value={draft.body} rows="14"></textarea></label>{/if}
  {#if page?.attachments?.length}<div class="wiki-edit-tools">{#each page.attachments as asset}
    <button class="quiet" type="button" disabled={accessLost} onclick={()=>{cursor=body?.selectionStart??draft.body.length;void insert(markdownLink(asset.name,asset.url,asset.mime_type.startsWith("image/")))}}>{asset.name}</button>
  {/each}</div>{/if}
  <div class="wiki-fields">
    <label>{t("project_wiki.tags")}<input name="wiki_tags" bind:value={tags} placeholder="UI, API"/></label>
    <label>{t("common.parent")}<select name="wiki_parent" bind:value={draft.parent_id}><option value={null}>Wiki</option>{#each choices as entry}<option value={entry.page.id}>{"　".repeat(Math.min(entry.depth,10))}{entry.page.title}</option>{/each}</select></label>
    <label>{t("project_wiki.position")}<input type="number" name="wiki_position" min="0" bind:value={draft.position}/></label>
    <label>{t("project_wiki.visibility")}<select name="wiki_visibility" disabled={page && !page.may_change_visibility} bind:value={draft.visibility}><option value="project">{t("common.project")}</option><option value="private">{t("private")}</option></select></label>
  </div>
  <label class="wiki-notify"><input type="checkbox" bind:checked={notify}/> {t("project_wiki.notify")}</label>
  {#if error}<p role="alert">{t(error)}</p>{/if}
  {#if comparing}<section><h3>{t("project_wiki.compare")}</h3><WikiDiff before={comparison(wikiDraft(comparing))} after={comparison({...draft,tags:tags.split(/[,、]/u).map(s=>s.trim()).filter(Boolean)})}/>
    <button type="button" class="quiet" onclick={()=>rebase(comparing!)}>{t("project_wiki.continue_draft")}</button></section>{/if}
  <footer><button type="submit" class="project-primary" disabled={busy||accessLost||!draft.title.trim()||!!comparing}>{t(busy?"saving":"save")}</button></footer>
</form>
