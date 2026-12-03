<script lang="ts">
  import { isPreviewDocument } from "../assets/document-preview";
  import DocumentPreviewButton from "../assets/DocumentPreviewButton.svelte";
  import {apiRequest,getCsrfToken} from "../auth/client";
  import FilePicker from "../assets/FilePicker.svelte";
  import { fileDrop } from "../assets/file-drop";
  import {t} from "../surface";
  import type {WikiPage} from "./wiki";
  let {page,base,changed}:{page:WikiPage;base:string;changed:()=>void}=$props();
  let busy=$state(false),failed=$state(false),confirm=$state("");
  const collection=$derived(base+page.id+"/attachments/");
  let queue=$state<File[]>([]);
  let completed=$state<WikiPage["attachments"]>([]);
  function select(files:File[]){if(!busy && page.may_edit){queue=[...queue,...files];void upload()}}
  async function upload(){
    if(busy || !page.may_edit || !queue.length)return;
    busy=true;failed=false;
    try{
      const token=await getCsrfToken("web");
      while(queue.length){
        const form=new FormData();form.set("file",queue[0]);
        const response=await fetch(collection,{method:"POST",credentials:"same-origin",headers:{Accept:"application/json","X-CSRF-TOKEN":token},body:form});
        if(!response.ok)throw new Error(String(response.status));
        completed=[...completed,await response.json()];
        queue=queue.slice(1);
      }
      changed();
    }catch{failed=true}finally{busy=false}
  }
  async function remove(id:string){if(busy)return;busy=true;failed=false;try{await apiRequest("web",collection+id+"/","DELETE");changed()}catch{failed=true}finally{busy=false;confirm=""}}
</script>
<section class="wiki-attachments" use:fileDrop={{enabled:page.may_edit && !busy,select}}><h2>{t("attachments")}</h2>
  {#each [...page.attachments,...completed.filter(row=>!page.attachments.some(saved=>saved.id===row.id))] as file (file.id)}<div class="wiki-file">
    {#if file.mime_type.startsWith("image/")}<a href={file.url} target="_blank" rel="noreferrer"><img src={file.url} alt={file.name} loading="lazy"/></a>{/if}
    <a href={file.download_url} download={file.name}>{file.name}</a><small>{new Intl.NumberFormat(document.documentElement.lang).format(file.size)} B</small>
    {#if isPreviewDocument(file.name, file.mime_type)}<DocumentPreviewButton name={file.name} href={file.url} downloadHref={file.download_url}/>{/if}
    {#if page.may_edit}<button aria-label={t("delete")+" "+file.name} onclick={()=>confirm=file.id}>{t("delete")}</button>{/if}
    {#if confirm===file.id}<button disabled={busy} onclick={()=>remove(file.id)}>{t("confirm")}</button><button onclick={()=>confirm=""}>{t("cancel")}</button>{/if}
  </div>{/each}
  {#if page.may_edit}
    <FilePicker label={t("workspace_settings.settings.applications.upload_attachments")} name="wiki_attachment" disabled={busy} {select} files={queue} remove={file=>{queue=queue.filter(item=>item!==file);if(!queue.length)failed=false}}/>
    {#if busy && queue.length}<p role="status">{t("loading")} · {queue[0].name}</p>{/if}
    {#if failed && queue.length}<button onclick={upload}>{t("common.retry")}</button><button onclick={()=>{queue=[];failed=false}}>{t("cancel")}</button>{/if}
  {/if}
  {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
</section>
