<script lang="ts">
  import { isPreviewDocument } from "../assets/document-preview";
  import DocumentPreview from "../assets/DocumentPreview.svelte";
  import { apiRequest, getCsrfToken } from "../auth/client";
  import FilePicker from "../assets/FilePicker.svelte";
  import { fileDrop } from "../assets/file-drop";
  import { t } from "../surface";
  import { bt } from "./text";
  import { byteSize, directoryRoot, folderPath, label, type Directory, type SharedFile, type Named } from "./files";

  let {slug, project, mayWrite}: {slug:string; project?:string; mayWrite:boolean} = $props();
  const scope = $derived("/" + encodeURIComponent(slug) + "/projects/" + project + "/");
  const api = $derived("/api/workspaces" + scope + "shared-files/");
  let parent = $state(new URLSearchParams(location.search).get("folder") || directoryRoot);
  let search = $state(""), order = $state("name"), descending = $state(false), revision = $state(0);
  const data = $derived.by(() => {
    void revision;
    return apiRequest("web", api+"?"+new URLSearchParams({parent, q:search,order,direction:descending?"desc":"asc"})) as Promise<Directory>;
  });
  let dialog = $state<HTMLDialogElement>();
  let documentFile = $state<SharedFile | null>(null);
  let action = $state<"folder"|"file"|"edit"|"delete"|"preview">("folder");
  let row = $state<SharedFile|null>(null), name = $state(""), destination = $state(directoryRoot);
  let queued = $state<File[]>([]), uploaded = false, submitting = $state(false), error = $state(""), percent = $state(0);
  let request = $state<XMLHttpRequest|null>(null), relatedIssue = $state(""), relatedPage = $state(""), term = $state("");
  const related = $derived.by(() => {
    if (action !== "edit" || !row || !mayWrite) return Promise.resolve({issue:[] as Named[],page:[] as Named[]});
    return apiRequest("web","/api/workspaces/"+encodeURIComponent(slug)+"/entity-search/?"+new URLSearchParams({
      query_type:"issue,page",project_id:project ?? "",query:term,count:"20"
    })) as Promise<{issue:Named[];page:Named[]}>;
  });
  function open(which: typeof action, item: SharedFile|null = null) {
    if (which === "preview" && item && isPreviewDocument(item.name, item.mime_type)) {
      documentFile = item;
      return;
    }
    action = which; row = item; name = item?.name ?? ""; destination = parent; queued = []; uploaded=false;
    relatedIssue = item?.issue?.id ?? ""; relatedPage = item?.page?.id ?? ""; term = ""; error = ""; percent = 0;
    dialog?.showModal();
  }
  function select(files:File[]){
    if(!mayWrite || submitting || !dialog || (dialog.open && action!=="file"))return;
    if(!dialog.open)open("file");
    queued=[...queued,...files];
  }
  let openedDeepLink=false;
  $effect(()=>{
    if(openedDeepLink || !dialog)return;
    const id=new URLSearchParams(location.search).get("file");if(!id)return;
    const pending=data;let active=true;
    void pending.then(directory=>{if(!active)return;openedDeepLink=true;const item=directory.items.find(item=>item.id===id);
      if(item)open("preview",item);else error=t("common.search.no_results.title")}).catch(()=>{});
    return ()=>{active=false};
  });
  function navigate(id:string,push=true) {
    parent = id; search = ""; error = "";
    if(push){const url = new URL(location.href); if(id===directoryRoot) url.searchParams.delete("folder");else url.searchParams.set("folder",id); history.pushState(null,"",url);}
  }
  async function upload(file: File) {
    const csrf = await getCsrfToken("web");
    const form = new FormData(); form.set("kind","file"); form.set("file",file);form.set("parent",parent);
    await new Promise<void>((resolve,reject)=>{
      const xhr = new XMLHttpRequest();request=xhr;
      xhr.open("POST",api);xhr.setRequestHeader("Accept","application/json");xhr.setRequestHeader("X-CSRF-TOKEN",csrf);
      xhr.upload.onprogress=e=>{if(e.lengthComputable)percent=Math.round(e.loaded/e.total*100)};
      xhr.onload=()=>xhr.status===201?resolve():reject(new Error(String(xhr.status)));
      xhr.onerror=()=>reject(new Error("network"));xhr.onabort=()=>reject(new Error("aborted"));
      xhr.send(form);
    });
  }
  async function submit(event: SubmitEvent) {
    event.preventDefault(); if (submitting) return;
    submitting = true; error = "";
    try {
      if(action==="file"){
        if(!mayWrite || !queued.length)return;
        while(queued.length){
          percent=0;
          await upload(queued[0]);
          queued=queued.slice(1); uploaded=true;
        }
      }
      else if(action==="folder") await apiRequest("web",api,"POST",{kind:"folder",parent,name});
      else if(row && action==="edit") await apiRequest("web",api+row.id+"/","PATCH",{name,parent:destination,issue:relatedIssue||null,page:relatedPage||null});
      else if(row && action==="delete") await apiRequest("web",api+row.id+"/?recursive=1","DELETE");
      uploaded=false;revision++; dialog?.close();
    } catch(e) {
      const reason = e instanceof Error ? e.message : "";
      error = reason.includes("409") ? label("同じ名前があるか、移動先がこのフォルダの中にあります。","Name already in use or destination is inside the folder.") :
        reason==="aborted" ? label("アップロードを取り消しました。","Upload canceled.") : t("something_went_wrong_please_try_again");
    } finally {submitting=false;request=null}
  }
  function options(rows:Named[],current:Named|null) { return current && !rows.some(row=>row.id===current.id)?[current,...rows]:rows; }
</script>
<svelte:window onpopstate={()=>navigate(new URLSearchParams(location.search).get("folder") || directoryRoot,false)}/>
<section use:fileDrop={{enabled:mayWrite && !submitting,select}} class="bt-files">
  <header><h1>{bt("files")}</h1>{#if mayWrite}<div><button onclick={()=>open("folder")}>{label("フォルダを作成","New folder")}</button><button class="primary" onclick={()=>open("file")}>{label("アップロード","Upload")}</button></div>{/if}</header>
  {#await data}<p role="status">{t("loading")}</p>{:then directory}
    <nav aria-label={label("フォルダ階層","Folder path")}><button onclick={()=>navigate(directoryRoot)}>{bt("files")}</button>{#each directory.breadcrumbs as crumb}<span>/</span><button onclick={()=>navigate(crumb.id)}>{crumb.name}</button>{/each}</nav>
    <div class="tools"><input type="search" aria-label={label("フォルダ内を検索","Search this folder")} placeholder={label("フォルダ内を検索","Search this folder")} value={search} onchange={e=>search=e.currentTarget.value}/><select aria-label={bt("sort")} bind:value={order}><option value="name">{t("name")}</option><option value="size">{label("サイズ","Size")}</option><option value="updated_at">{label("更新日","Updated")}</option></select><button aria-label={label("順序を反転","Reverse order")} onclick={()=>descending=!descending}>{descending?"↓":"↑"}</button><small>{label("使用容量","Storage used")} {byteSize(directory.used_bytes)}</small></div>
    {#if mayWrite}<p class="drop-hint">{t("attachmentComponent.uploader.drag_and_drop")}</p>{/if}
    <div class="rows">
      {#each directory.items as item (item.id)}
        <article><div><button class="entry" onclick={()=>item.kind==="folder" ? navigate(item.id) : open("preview",item)}><span aria-hidden="true">{item.kind==="folder"?"▸":"▤"}</span> {item.name}</button>
          {#if item.issue}<a href={scope+"issues/"+item.issue.id+"/"}>{bt("issues")} · {item.issue.name}</a>{/if}
          {#if item.page}<a href={scope+"pages/"+item.page.id+"/"}>{bt("docs")} · {item.page.name}</a>{/if}
        </div><small>{item.kind==="file"?byteSize(item.size):""}</small><small>{item.updated_at?.slice(0,10)}</small><div class="actions">
          {#if item.kind==="file"}<a download href={api+item.id+"/content/?download=1"}>{label("取得","Download")}</a>{/if}
          {#if mayWrite}<button onclick={()=>open("edit",item)}>{t("edit")}</button><button onclick={()=>open("delete",item)}>{t("delete")}</button>{/if}
        </div></article>
      {:else}<p>{label("ファイルやフォルダはありません。","No files or folders.")}</p>{/each}
    </div>
    <dialog use:fileDrop={{enabled:mayWrite && !submitting && action==="file",select}} bind:this={dialog} onclose={()=>{if(uploaded){uploaded=false;revision++}}} aria-labelledby="shared-file-heading" oncancel={e=>{if(submitting)e.preventDefault()}}>
      <h2 id="shared-file-heading">{action==="preview" ? row?.name : action==="file" ? label("ファイルをアップロード","Upload file") : action==="folder" ? label("フォルダを作成","New folder") : action==="edit" ? t("edit") : t("delete")}</h2>
      {#if action==="preview" && row}
        {#if row.preview}<img src={api+row.id+"/content/"} alt={row.name}/>
        {:else}<p>{label("この形式はダウンロードして開いてください。","Download this file to open it.")}</p>{/if}
        <footer><a download href={api+row.id+"/content/?download=1"}>{label("ダウンロード","Download")}</a><button onclick={()=>dialog?.close()}>{t("close")}</button></footer>
      {:else}<form onsubmit={submit}>
        {#if action==="file"}<FilePicker name="shared_files" label={bt("files")} disabled={submitting} {select} files={queued} remove={file=>{queued=queued.filter(item=>item!==file);error=""}}/>
          {#if submitting}<progress max="100" value={percent}></progress>{/if}
        {:else if action==="delete"}<p>{row?.name} — {row?.kind==="folder"?label("中にあるファイルとフォルダも削除します。","All files and folders inside will be deleted."):label("このファイルを削除しますか？","Delete this file?")}</p>
        {:else}<label>{t("name")}<input bind:value={name} required maxlength="255"/></label>
          {#if action==="edit" && row}<label>{label("移動先","Move to")}<select bind:value={destination}><option value={directoryRoot}>{bt("files")}</option>{#each directory.folders.filter(f=>f.id!==row?.id) as folder}<option value={folder.id}>{folderPath(folder,directory.folders)}</option>{/each}</select></label>
            {#if row.kind==="file"}<label>{label("関連先を検索","Find related items")}<input type="search" bind:value={term}/></label>{#await related then lists}
            <label>{label("関連課題","Related issue")}<select bind:value={relatedIssue}><option value="">—</option>{#each options(lists.issue,row.issue) as item}<option value={item.id}>{item.name}</option>{/each}</select></label>
            <label>{label("関連ドキュメント","Related document")}<select bind:value={relatedPage}><option value="">—</option>{#each options(lists.page,row.page) as item}<option value={item.id}>{item.name}</option>{/each}</select></label>
            {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}{/if}
          {/if}
        {/if}
        {#if error}<p role="alert">{error}</p>{/if}
        <footer><button type="button" disabled={submitting&&!request} onclick={()=>request ? request.abort() : dialog?.close()}>{t("cancel")}</button>
          <button class="primary" disabled={submitting || (action==="file" && !queued.length)}>{action==="delete"?t("delete"):action==="file"?label("アップロード","Upload"):t("save")}</button></footer>
      </form>{/if}
    </dialog>
    {#if documentFile}
      <DocumentPreview name={documentFile.name} href={api+documentFile.id+"/content/"} downloadHref={api+documentFile.id+"/content/?download=1"} close={()=>documentFile=null}/>
    {/if}
  {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button onclick={()=>navigate(directoryRoot)}>{bt("files")}</button><button onclick={()=>revision++}>{t("common.retry")}</button>{/await}
</section>
<style>
  .drop-hint{color:var(--txt-secondary);font-size:.8rem}
  .bt-files{max-width:1150px;padding:28px;margin:auto;color:var(--txt-primary)}header,.tools,nav,.actions,footer,header>div{display:flex;align-items:center;gap:10px;flex-wrap:wrap}header{justify-content:space-between;border-bottom:1px solid var(--border-subtle);padding-bottom:18px}h1{font-size:24px;font-weight:650}h2{font-size:18px;font-weight:600;margin-bottom:16px}button,.actions a,footer a,select,input{font:inherit;border:1px solid var(--border-subtle);border-radius:5px;padding:5px 9px;background:var(--bg-surface-1);color:inherit}.primary{background:var(--bg-accent-primary);color:var(--txt-on-color)}nav,.tools{margin:16px 0}nav button,.entry{border:0;padding:2px;color:var(--txt-accent-primary)}.tools small{margin-inline-start:auto}small{font-size:12px;color:var(--txt-secondary)}article{padding:10px 4px;border-bottom:1px solid var(--border-subtle);display:grid;grid-template-columns:minmax(0,1fr) auto auto auto;align-items:center;gap:16px}article>div:first-child{display:grid;justify-items:start}a{color:var(--txt-accent-primary)}.entry{text-align:start;overflow-wrap:anywhere}.actions,.actions a{font-size:12px}dialog{margin:auto;width:min(530px,94vw);max-height:86dvh;overflow:auto;border:1px solid var(--border-subtle);border-radius:10px;padding:20px;background:var(--bg-surface-1);color:inherit}dialog::backdrop{background:#0006}dialog form,dialog label{display:grid;gap:8px}dialog form{gap:14px}dialog img{display:block;max-width:100%;max-height:60vh;margin:auto}footer{justify-content:flex-end;margin-top:12px}@media(max-width:640px){.bt-files{padding:16px}article{grid-template-columns:minmax(0,1fr) auto}article>small{display:none}}
</style>
