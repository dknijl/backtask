<script lang="ts">
  import { highlightCode } from "../markdown/highlight";
  import {getContext} from "svelte";
  const projectDisplay=getContext<()=>{wiki_tree:boolean}|undefined>("backtask-project-display");
  import {apiRequest,ApiValidationError} from "../auth/client";
  import {t} from "../surface";
  import {bt} from "./text";
  import {label} from "./files";
  import WikiEditor from "./WikiEditor.svelte";
  import WikiDocument from "./WikiDocument.svelte";
  import WikiImport from "./WikiImport.svelte";
  import WikiVersions from "./WikiVersions.svelte";
  import WikiAttachments from "./WikiAttachments.svelte";
  import {wikiTree,type WikiHome,type WikiPage,type WikiSummary} from "./wiki";
  import "../../css/wiki.css";

  let {slug,project,wikiId,mayWrite,mayImport=false,actor}:{slug:string;project:string;wikiId?:string;mayWrite:boolean;mayImport?:boolean;actor:string}=$props();
  let revision=$state(0),listRevision=$state(0),search=$state(""),tag=$state(""),tab=$state("tree"),mode=$state<"read"|"create"|"edit"|"versions"|"import"|"document">("read");
  let busy=$state(false),error=$state(""),confirm=$state(false),mobileTree=$state(false);
  const path=$derived("/"+encodeURIComponent(slug)+"/projects/"+project+"/wiki/");
  const base=$derived("/api/workspaces"+path);
  const home=$derived.by(():Promise<WikiHome>=>{void revision;void listRevision;return apiRequest("web",base)});
  const filtered=$derived.by(():Promise<WikiHome>=>{void revision;void listRevision;const query=new URLSearchParams();if(search.trim())query.set("q",search.trim());if(tag)query.set("tag",tag);if(tab==="trash")query.set("deleted","1");return query.size?apiRequest("web",base+"?"+query):home});
  const record=$derived.by(():Promise<WikiPage|null>=>{void revision;return wikiId?apiRequest("web",base+wikiId+"/"):Promise.resolve(null)});
  const tabs=$derived(["tree","recent","starred",...(mayWrite?["trash"]:[])]);
  const tabLabel=(v:string)=>t(v==="starred"?"favorites":"project_wiki."+v);
  function changed(){revision++;mode="read";error="";confirm=false}
  function saved(page:WikiPage){if(wikiId===page.id)changed();else location.assign(path+page.id+"/")}
  async function updatePreference(page:WikiPage,field:"starred"|"watching"){
    if(busy)return;busy=true;error="";
    try{await apiRequest("web",base+page.id+"/preferences/","PUT",{[field]:!page[field]});changed()}catch{error="something_went_wrong_please_try_again"}finally{busy=false}
  }
  async function trash(page:WikiSummary,restore=false){
    if(busy)return;busy=true;error="";
    try{await apiRequest("web",base+page.id+(restore?"/restore/":"/"),restore?"POST":"DELETE",{base_version:page.version});
      if(restore && !wikiId){listRevision++;return}location.assign(path+(restore?page.id+"/":"?deleted=1"));
    }catch(reason){error=reason instanceof ApiValidationError && reason.message==="move_children_first"?"project_wiki.move_children":"something_went_wrong_please_try_again"}finally{busy=false;confirm=false}
  }
  if(new URLSearchParams(location.search).get("deleted")==="1")tab="trash";
  const timestamp=(s:string)=>new Date(s.endsWith("Z")||s.includes("+")?s:s.replace(" ","T")+"Z").toLocaleString(document.documentElement.lang);
</script>

<section class="project-wiki">
  <header class="wiki-header"><div><a href={path} data-plane-nav>Wiki</a>{#if wikiId}{#await record then current}{#if current}<span> / </span><b>{current.title}</b>{/if}{:catch}{/await}{/if}</div>
    <nav><button class="quiet wiki-tree-toggle" aria-expanded={mobileTree} onclick={()=>mobileTree=!mobileTree}>{t("project_wiki.tree")}</button>
    {#if mayImport && mode!=="edit" && mode!=="create"}<button class="quiet" aria-expanded={mode==="import"} onclick={()=>mode=mode==="import"?"read":"import"}>{t("common.import")}</button>{/if}
    {#if mayWrite && mode!=="edit" && mode!=="create"}<button class="project-primary" onclick={()=>{mode="create";error="";mobileTree=false}}>{t("wiki_collections.header.add_page")}</button>{/if}</nav>
  </header>
  <div class="wiki-columns">
    <aside class:mobile-open={mobileTree} class:wiki-home-tree={!wikiId && mode==="read"} aria-label={t("project_wiki.tree")}>
      <label class="wiki-search">{t("search")}<input type="search" bind:value={search} placeholder={t("wiki_collections.add_existing_page_modal.search_placeholder")}/></label>
      <div class="wiki-tabs">{#each tabs as entry}<button aria-pressed={tab===entry} onclick={()=>{tab=entry}}>{tabLabel(entry)}</button>{/each}</div>
      {#await home then all}{#if all.tags.length}<label class="wiki-tag-select">{t("project_wiki.tags")}<select bind:value={tag}><option value="">{t("common.all")}</option>{#each all.tags as label}<option value={label}>{label}</option>{/each}</select></label>{/if}{:catch}{/await}
      {#await filtered}<p role="status">{t("loading")}</p>{:then result}
        {@const rows=tab==="recent"?result.recent.filter(item=>result.pages.some(p=>p.id===item.id)).map(page=>({page,depth:0})):wikiTree(tab==="starred"?result.pages.filter(p=>p.starred):result.pages)}
        <ul class="wiki-tree">{#each rows as {page,depth} (page.id)}<li style={'--depth:'+(projectDisplay?.()?.wiki_tree===false?0:Math.min(8,depth))}>
          {#if tab==="trash"}<span>{page.title}</span>{#if page.recoverable_until}<small>{page.may_restore ? label("復元期限","Restore by")+" "+timestamp(page.recoverable_until) : label("復元期限を過ぎています","Recovery period ended")}</small>{/if}
            {#if page.may_edit && page.may_restore}<button disabled={busy} onclick={()=>trash(page,true)}>{t("restore")}</button>{/if}
          {:else}<a data-plane-nav aria-current={wikiId===page.id?"page":undefined} href={path+page.id+"/"}>{page.title}</a>{/if}
        </li>{:else}<li>{t("wiki_collections.list.no_matching_pages")}</li>{/each}</ul>
      {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button onclick={()=>listRevision++}>{t("common.retry")}</button>{/await}
    </aside>
    <section class="wiki-content" aria-label="Wiki">
      {#if error}<p role="alert">{t(error)}</p>{/if}
      {#await record}<p role="status">{t("loading")}</p>{:then page}
        {#if mode==="import" && mayImport}<WikiImport {base} {path} changed={()=>listRevision++}/>
        {:else if mode==="create" || (mode==="edit" && page?.may_edit)}
          {#await home then all}<WikiEditor {actor} {base} pages={all.pages} page={mode==="edit" && page?page:undefined} close={()=>mode="read"} {saved}/>{:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}
        {:else if page}
          <article class="wiki-document">
            <div class="wiki-metadata">{page.visibility==="private"?t("private"):t("common.project")} · v{page.version}{#if page.updated_by} · {page.updated_by.display_name}{/if} · <time datetime={page.updated_at}>{timestamp(page.updated_at)}</time></div>
            <h1>{page.title}</h1>
            {#if page.tags.length}<div class="wiki-tags">{#each page.tags as label}<button onclick={()=>{tag=label;tab="tree";mobileTree=true}}>{label}</button>{/each}</div>{/if}
            <nav class="wiki-actions">
              {#if page.may_edit}<button class="project-primary" onclick={()=>mode="edit"}>{t("edit")}</button>{/if}
              <button aria-pressed={page.starred} disabled={busy} onclick={()=>updatePreference(page,"starred")}>{t(page.starred?"remove_from_favorites":"add_to_favorites")}</button>
              <button aria-pressed={page.watching} disabled={busy} onclick={()=>updatePreference(page,"watching")}>{t(page.watching?"common.actions.unsubscribe":"common.actions.subscribe")}</button>
              <button aria-expanded={mode==="versions"} onclick={()=>mode=mode==="versions"?"read":"versions"}>{t("page_navigation_pane.tabs.info.version_history.label")}</button>
              {#if page.may_copy_document}<button aria-expanded={mode==="document"} onclick={()=>mode=mode==="document"?"read":"document"}>Wiki → {bt("docs")}</button>{/if}
              <a href={base+page.id+"/pdf/"} download>PDF</a>
              {#if page.may_edit}<button onclick={()=>confirm=!confirm}>{t("delete")}</button>{/if}
            </nav>
            {#if confirm}<div class="wiki-confirm" role="group" aria-label={t("delete")}><span>{page.title}</span><button disabled={busy} onclick={()=>trash(page)}>{t("confirm")}</button><button onclick={()=>confirm=false}>{t("cancel")}</button></div>{/if}
            {#if mode==="document" && page.may_copy_document}<WikiDocument {base} id={page.id}/>{:else if mode==="versions"}<WikiVersions {base} {page} changed={changed}/>
            {:else}
              {#if page.headings.length}<nav class="wiki-outline" aria-label={t("page_navigation_pane.tabs.outline.label")}><strong>{t("page_navigation_pane.tabs.outline.label")}</strong>
                {#each page.headings as heading}<a href={"#"+heading.id} style={'--level:'+heading.level}>{heading.text}</a>{/each}</nav>{/if}
              <div class="wiki-prose tiptap" data-wiki-body use:highlightCode>{@html page.html}</div>
              {#if page.links.length}<nav class="wiki-crosslinks" aria-label={t("formatting_toolbar.link")}>{#each page.links as link}<a href={link.url}>{link.title}</a>{/each}</nav>{/if}
              <WikiAttachments {base} {page} changed={changed}/>
            {/if}
          </article>
        {:else}
          <article class="wiki-welcome"><h1>Wiki</h1>{#await home then all}
            {#if !all.pages.length}<h2>{t("wiki_collections.list.no_pages_title")}</h2>
            {:else}<h2>{t("common.order_by.last_updated")}</h2><ul>{#each all.pages.toSorted((a,b)=>b.updated_at.localeCompare(a.updated_at)).slice(0,10) as item}<li><a data-plane-nav href={path+item.id+"/"}>{item.title}</a><small>{item.updated_by?.display_name} · {timestamp(item.updated_at)}</small></li>{/each}</ul>{/if}
          {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}</article>
        {/if}
      {:catch}<p role="alert">{t("wiki_collections.list.restricted_access")}</p><a href={path} data-plane-nav>Wiki</a>{/await}
    </section>
  </div>
</section>
