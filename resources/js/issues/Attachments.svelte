<script lang="ts">
  import { isPreviewDocument } from "../assets/document-preview";
  import DocumentPreviewButton from "../assets/DocumentPreviewButton.svelte";
  import { apiRequest } from "../auth/client";
  import {onDestroy} from "svelte";
  import {transferWithProgress} from "../assets/transfer";
  import { t } from "../surface";
  import FilePicker from "../assets/FilePicker.svelte";
  import { fileDrop } from "../assets/file-drop";
  import { AssetUpload } from "../assets/upload";

  type Attachment = { id: string; attributes: { name: string;type:string }; asset_url: string;mayDelete:boolean };
  let { slug, project, issue, mayWrite }: { slug: string; project: string; issue: string; mayWrite: boolean } = $props();
  const path = $derived(
    "/api/assets/v2/workspaces/" +
      encodeURIComponent(slug) +
      "/projects/" +
      encodeURIComponent(project) +
      "/issues/" +
      encodeURIComponent(issue) +
      "/attachments/"
  );
  let revision = $state(0);
  const attachments = $derived.by((): Promise<Attachment[]> => {
    void revision;
    return apiRequest("web", path);
  });
  let selected = $state<File[]>([]);
  function addFiles(files:File[]) { if (!busy && mayWrite) selected=[...selected,...files]; }
  let busy = $state(false),
    failed = $state(false);
  let pending: AssetUpload | undefined;
  function removeSelected(file:File) {
    if(busy)return;
    if(selected[0]===file){pending=undefined;failed=false}
    selected=selected.filter(item=>item!==file);
  }

  let progress=$state(0),cancel=$state<AbortController>(),confirming=$state(""), preview=$state(""),image=$state(""),previewText=$state("");
  function closePreview(){if(image)URL.revokeObjectURL(image);image="";preview="";previewText=""}
  onDestroy(()=>{cancel?.abort();closePreview()});
  async function openPreview(row:Attachment){
    closePreview();failed=false;preview=row.id;
    try{const response=await fetch(row.asset_url,{credentials:"same-origin"});if(!response.ok)throw Error();
      const blob=await response.blob();if(preview!==row.id)return;
      if(["image/png","image/jpeg","image/webp","image/gif"].includes(row.attributes.type))image=URL.createObjectURL(blob);
      else previewText=await blob.slice(0,65536).text();
    }catch{closePreview();failed=true}
  }
  async function remove(row:Attachment){if(busy)return;busy=true;try{await apiRequest("web",path+row.id+"/","DELETE");confirming="";revision++}catch{failed=true}finally{busy=false}}
  async function submit(event: SubmitEvent) {
    event.preventDefault();
    if (!mayWrite || !selected.length || busy) return;
    busy = true;
    failed = false;
    try {
      cancel=new AbortController();progress=0;
      while(selected.length){
        pending ??= new AssetUpload(path,{entity_type:"ISSUE_ATTACHMENT",entity_identifier:issue},selected[0]);
        progress=0;
        await pending.submit(transferWithProgress(cancel.signal,n=>progress=n));
        pending=undefined;
        selected=selected.slice(1);
        revision++;
      }
    } catch {
      failed = !cancel?.signal.aborted;
    } finally {
      busy = false;cancel=undefined;
    }
  }
</script>
<section use:fileDrop={{enabled:mayWrite && !busy, select:addFiles}} class="issue-attachments" aria-label={t("attachments")}>
  {#await attachments}
    <p role="status">{t("loading")}</p>
  {:then rows}
    {#if rows.length}<h2>{t("attachments")}</h2><ul>{#each rows as attachment (attachment.id)}
      <li><a href={attachment.asset_url} download={attachment.attributes.name}>{attachment.attributes.name}</a>
       {#if isPreviewDocument(attachment.attributes.name, attachment.attributes.type)}
         <DocumentPreviewButton name={attachment.attributes.name} href={attachment.asset_url}/>
       {:else if /^(image\/(png|jpeg|webp|gif)|text\/)/.test(attachment.attributes.type)}<button class="issue-minor" type="button" onclick={()=>openPreview(attachment)}>{t("preview")}</button>{/if}
       {#if attachment.mayDelete}{#if confirming===attachment.id}<button type="button" disabled={busy} onclick={()=>remove(attachment)}>{t("confirm")}</button><button type="button" onclick={()=>confirming=""}>{t("cancel")}</button>{:else}<button class="issue-minor" aria-label={t("delete")+" · "+attachment.attributes.name} onclick={()=>confirming=attachment.id}>{t("delete")}</button>{/if}{/if}
       {#if preview===attachment.id}<div class="attachment-preview">{#if image}<img src={image} alt={attachment.attributes.name}/>{:else}<pre>{previewText}</pre>{/if}<button type="button" onclick={closePreview}>{t("close")}</button></div>{/if}
      </li>
    {/each}</ul>{/if}
  {:catch}
    <p role="alert">{t("something_went_wrong_please_try_again")}</p>
    <button type="button" onclick={() => revision++}>{t("common.retry")}</button>
  {/await}
  {#if mayWrite}
    <form onsubmit={submit} aria-busy={busy}>
      <FilePicker label={t("attachments")} name="attachment" disabled={busy} select={addFiles} files={selected} remove={removeSelected}/>
      {#if busy && cancel}<progress max="100" value={progress}></progress><button type="button" onclick={()=>cancel?.abort()}>{t("cancel")}</button>{/if}
      {#if failed}<p role="alert">{t("attachment.error")}</p>{/if}
      {#if selected?.length}<button type="submit" disabled={busy}>{t(busy ? "saving" : "common.add")}</button>{/if}
    </form>
  {/if}
</section>

<style>.attachment-preview img{max-width:100%;max-height:40vh}.attachment-preview pre{overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere;max-height:18rem}</style>
