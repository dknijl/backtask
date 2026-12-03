<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  let {name, path, after, action, impactPath}: {impactPath?:string;name:string;path:string;after:string;action:"workspace"|"archive"|"project"} = $props();
  const workspace = $derived(action === "workspace");
  const prefix = $derived(workspace ? "workspace_settings.settings.general." : "project_settings.general."+ (action === "archive" ? "archive_project." : "delete_project."));
  const label = $derived(t(prefix + (workspace ? "delete_workspace" : "title")));
  const description = $derived(t(prefix + (workspace ? "delete_workspace_description" : "description")));
  let dialog:HTMLDialogElement, confirmation=$state(""),busy=$state(false),failed=$state(false);
  let counts=$state<Promise<Record<string,number>>|null>(null);
  function open(){
    failed=false;confirmation="";
    counts=impactPath ? apiRequest("web",impactPath) : null;
    dialog.showModal();
  }
  async function submit(e:SubmitEvent) {
    e.preventDefault();
    if (busy || confirmation !== name) return;
    busy=true;failed=false;
    try {await apiRequest("web",path,action==="archive" ? "POST" : "DELETE");location.assign(after)}
    catch {failed=true;busy=false}
  }
</script>
<div class="settings-row lifecycle"><div><h2>{label}</h2><p>{description}</p></div>
  <button type="button" class="secondary" onclick={open}>{t(action==="archive"?"archive":"delete")}</button>
</div>
<dialog class="member-dialog" bind:this={dialog} aria-label={label}><header><h2>{label}</h2><button type="button" class="secondary" aria-label={t("close")} onclick={()=>dialog.close()}>×</button></header>
  <p>{description}</p>
  {#if counts}{#await counts}<p role="status">{t("loading")}</p>{:then rows}
    <dl>{#each Object.entries({issues:"課題",pages:"ページ",wiki:"Wiki",members:"メンバー",attachments:"添付ファイル"}) as [key,title]}
      <div><dt>{title}</dt><dd>{rows[key]}</dd></div>{/each}</dl>
    {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}{/if}
  <form onsubmit={submit}><label>{t(workspace?"workspace_settings.settings.members.leave_input_label":"project_settings.general.confirm_project_name_label")} <b>{name}</b>
    <input required bind:value={confirmation} autocomplete="off"/></label>
    {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
    <div class="actions"><button type="button" class="secondary" onclick={()=>dialog.close()}>{t("cancel")}</button><button disabled={busy || confirmation!==name}>{label}</button></div>
  </form>
</dialog>

<style>dl{display:flex;gap:1rem;flex-wrap:wrap}dt{font-size:.8rem}dd{margin:0;font-weight:600}</style>
