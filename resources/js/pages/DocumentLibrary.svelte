<script lang="ts">
  import {t} from "../surface";
  import {apiRequest} from "../auth/client";
  import {newPageSnapshot} from "./document";
  import {bt} from "../backtask/text";
  import ProjectDialog from "../project/ProjectDialog.svelte";
  import PageActions from "./PageActions.svelte";
  type Entry={id:string;name:string;parent:string|null;sort_order:number;access:number;owned_by:string;updated_at:string;archived_at?:string|null;is_locked:boolean;mayOrganize:boolean;mayArchive:boolean;mayDuplicate:boolean;mayToggleLock:boolean;mayChangeAccess:boolean};
  let {path,root,slug,project,mayWrite,actor}:{path:string;root:string;slug:string;project:string;mayWrite:boolean;actor:string}=$props();
  let search=$state(""),archive=$state(false),revision=$state(0),mode=$state<"create"|"move"|null>(null),source=$state<Entry>(),parent=$state(""),name=$state(""),access=$state(0),position=$state(0),busy=$state(false),failed=$state(false);
  const all=$derived.by(():Promise<Entry[]>=>{void revision;return apiRequest("web",path+"?include_nested=1&order_by=sort_order")});
  const result=$derived.by(():Promise<Entry[]>=>{void revision;return search.trim()?apiRequest("web",path+"?include_nested=1&order_by=sort_order&q="+encodeURIComponent(search.trim())):all});
  function tree(rows:Entry[]){const nodes=new Map(rows.map(row=>[row.id,row]));
    const lineage=(row:Entry)=>{const parts=[row],seen=new Set([row.id]);let p=row.parent;
      while(p&&nodes.has(p)&&!seen.has(p)){const item=nodes.get(p)!;parts.unshift(item);seen.add(p);p=item.parent}return parts};
    return rows.map(row=>({row,parts:lineage(row)})).sort((a,b)=>{for(let i=0;i<Math.min(a.parts.length,b.parts.length);i++){const l=a.parts[i],r=b.parts[i];if(l.id!==r.id)return l.sort_order-r.sort_order||l.name.localeCompare(r.name)||l.id.localeCompare(r.id)}return a.parts.length-b.parts.length})}
  function open(row?:Entry){source=row;mode=row?"move":"create";name=row?.name??"";parent=row?.parent??"";position=row?.sort_order??65535;access=row?.access??0;failed=false}
  async function submit(e:SubmitEvent){e.preventDefault();if(busy)return;busy=true;failed=false;
    try{const values={parent:parent||null,sort_order:position};if(mode==="move"&&source){await apiRequest("web",path+source.id+"/","PATCH",values);mode=null;revision++}
      else{const page=await apiRequest("web",path,"POST",{...values,name,access,description_binary:newPageSnapshot(name)});location.assign(root+page.id+"/")}}
    catch{failed=true}finally{busy=false}}
</script>
<section class="document-library"><header class="collection-bar"><h1>{bt("docs")}</h1>{#if mayWrite}<button class="project-primary" onclick={()=>open()}>{t("wiki_collections.header.add_page")}</button>{/if}</header>
 <div class="collection-tabs"><button aria-pressed={!archive} onclick={()=>archive=false}>{t("project_wiki.tree")}</button><button aria-pressed={archive} onclick={()=>archive=true}>{t("archives")}</button>
   <input type="search" aria-label={t("search")} bind:value={search} placeholder={t("search")}/></div>
 {#await result}<p class="collection-message" role="status">{t("loading")}</p>{:then list}
   <ul class="collection-rows">{#each tree(list.filter(p=>Boolean(p.archived_at)===archive)) as {row,parts} (row.id)}
   <li class="doc-library-row"><div style={'padding-inline-start:'+Math.min(parts.length-1,8)+'em'}><a data-plane-nav href={root+row.id+"/"}>{row.name||t("wiki_collections.list.untitled")}</a></div><small>{t(row.access===1?"private":"common.project")}</small>
   {#if row.mayOrganize}<button class="quiet" aria-label={t("wiki_collections.add_existing_page_modal.submit")+" "+row.name} onclick={()=>open(row)}>{t("wiki_collections.add_existing_page_modal.submit")}</button>{/if}
   <PageActions {row} path={path+row.id+"/"} {root} {slug} {project} saved={true} refresh={()=>revision++} openPane={()=>{}} pane="" config={{}} changePref={()=>{}} detail={false}/></li>
   {:else}<li>{t("wiki_collections.list.no_matching_pages")}</li>{/each}</ul>
 {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}
 {#if mode}<ProjectDialog title={mode==="create"?t("wiki_collections.menu.create_new_page"):t("wiki_collections.add_existing_page_modal.submit")+" · "+source?.name} close={()=>mode=null}>
 <form onsubmit={submit}>{#if mode==="create"}<label>{t("title")}<input name="document_name" required bind:value={name}/></label><label>{t("project_wiki.visibility")}<select name="document_access" bind:value={access} onchange={()=>parent=""}><option value={0}>{t("common.project")}</option><option value={1}>{t("private")}</option></select></label>{/if}
 <label>{t("common.parent")}<select name="document_parent" bind:value={parent}><option value="">{bt("docs")}</option>{#await all then list}{#each tree(list) as {row,parts}}{#if row.mayOrganize && !parts.some(item=>item.id===source?.id) && (row.access===0 || (access===1 && row.owned_by===(source?.owned_by??actor)))}<option value={row.id}>{"　".repeat(parts.length-1)}{row.name}</option>{/if}{/each}{:catch}{/await}</select></label>
 <label>{t("project_wiki.position")}<input type="number" min="0" max="2147483647" name="document_position" bind:value={position} required/></label>
 {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}<button disabled={busy}>{t("save")}</button></form></ProjectDialog>{/if}
</section>
