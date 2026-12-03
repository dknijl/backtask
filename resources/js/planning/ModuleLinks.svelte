<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  import Icon from "../navigation/Icon.svelte";
  import ProjectDialog from "../project/ProjectDialog.svelte";
  type Link={id:string;title:string|null;url:string};
  let {path,mayWrite}:{path:string;mayWrite:boolean}=$props();
  let revision=$state(0),editing=$state(false),id=$state(""),url=$state(""),title=$state(""),deleting=$state("");
  let pending=$state(false),failed=$state(false);
  const links=$derived.by(():Promise<Link[]>=>{void revision;return apiRequest("web",path)});
  function edit(link?:Link) {
    id=link?.id??"";url=link?.url??"";title=link?.title??"";editing=true;deleting="";failed=false;
  }
  function href(raw:string){
    try {const parsed=new URL(raw);if(["http:","https:"].includes(parsed.protocol))return parsed.href;}catch{}
    return undefined;
  }
  async function submit(event?:SubmitEvent){
    event?.preventDefault();
    if(pending)return;
    pending=true;failed=false;
    try{
      if(deleting)await apiRequest("web",path+deleting+"/","DELETE");
      else await apiRequest("web",path+(id?id+"/":""),id?"PATCH":"POST",{title,url});
      deleting="";editing=false;revision++;
    }catch{failed=true}finally{pending=false}
  }
</script>
<section class="module-links">
  <header><h3>{t("common.links")}</h3>{#if mayWrite}<button type="button" aria-label={t("issue.add.link")} onclick={()=>edit()}><Icon name="Add"/></button>{/if}</header>
  {#await links then rows}{#each rows as link (link.id)}<div class="module-link">
    {#if href(link.url)}<a href={href(link.url)} target="_blank" rel="noopener noreferrer">{link.title||link.url}</a>{:else}<span>{link.title||link.url}</span>{/if}
    {#if mayWrite}<button type="button" aria-label={t("edit")+" · "+(link.title||link.url)} onclick={()=>edit(link)}>{t("edit")}</button>
      {#if deleting===link.id}<button type="button" disabled={pending} onclick={()=>submit()}>{t("confirm")}</button><button type="button" onclick={()=>deleting=""}>{t("cancel")}</button>
      {:else}<button type="button" aria-label={t("remove")+" · "+(link.title||link.url)} onclick={()=>{deleting=link.id;failed=false}}><Icon name="Close" size={12}/></button>{/if}
    {/if}
  </div>{/each}{:catch}<button type="button" onclick={()=>revision++}>{t("common.retry")}</button>{/await}
  {#if failed && !editing}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
</section>
{#if editing}<ProjectDialog title={t(id?"edit":"issue.add.link")} close={()=>editing=false}>
  <form onsubmit={submit}>
    <label>{t("links.modal.url.text")}<input name="url" type="url" required maxlength="200" bind:value={url}/></label>
    <label>{t("links.modal.title.text")}<input name="title" maxlength="255" bind:value={title}/></label>
    {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
    <button class="project-primary" type="submit" disabled={pending}>{t("save_changes")}</button>
  </form>
</ProjectDialog>{/if}
<style>
  .module-links{margin-top:18px;padding-top:10px;border-top:1px solid var(--border-subtle)}.module-link,.module-links header,.module-links button{display:flex;align-items:center;gap:6px}.module-links header,.module-link{justify-content:space-between}.module-links h3{margin:0;font-size:13px}.module-link{font-size:12px;margin-top:8px}.module-link>a,.module-link>span{flex:1;overflow-wrap:anywhere}.module-links button{background:transparent;color:var(--txt-secondary);border:0;padding:3px;font:inherit}
</style>
