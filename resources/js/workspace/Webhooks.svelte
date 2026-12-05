<script lang="ts">
  import {apiRequest} from "../auth/client";
  import {t} from "../surface";
  import Icon from "../navigation/Icon.svelte";
  import WebhookFields from "./WebhookFields.svelte";
  import {webhookEvents,type EventName,type Webhook,type WebhookInput} from "./webhook";
  let {slug,id}:{slug:string;id?:string}=$props();
  const api=$derived("/api/workspaces/"+encodeURIComponent(slug)+"/webhooks/");
  const base=$derived("/"+encodeURIComponent(slug)+"/settings/webhooks/");
  const prefix="workspace_settings.settings.webhooks.";
  let dialog:HTMLDialogElement,revision=$state(0),busy=$state(false),failed=$state(false);
  let secret=$state(""),created=$state(""),mode=$state<"create"|"secret"|"regenerate"|"delete">("create");
  const data=$derived.by(():Promise<Webhook[]>=>{void revision;return id?apiRequest("web",api+id+"/").then(r=>[r]):apiRequest("web",api)});
  function open(view:typeof mode){mode=view;secret="";failed=false;dialog.showModal()}
  async function save(input:WebhookInput){
    const result=await apiRequest("web",api+(id?id+"/":""),id?"PATCH":"POST",input);
    if(!id){secret=result.secret_key;created=result.id;mode="secret";revision++}
  }
  async function action(){
    if(busy||!id)return;busy=true;failed=false;
    try{if(mode==="delete"){await apiRequest("web",api+id+"/","DELETE");location.assign(base)}
      else {const row=await apiRequest("web",api+id+"/regenerate/","POST");created=id;secret=row.secret_key;mode="secret"}
    }catch{failed=true}finally{busy=false}
  }
</script>
<svelte:head><title>{t(prefix+(id?"modal.details":"title"))} · Backtask</title></svelte:head>
<div class="settings-panel"><div class="settings-title"><div><h1>{t(prefix+(id?"modal.details":"heading"))}</h1>{#if !id}<p>{t(prefix+"description")}</p>{/if}</div>
{#if !id}<button onclick={()=>open("create")}><Icon name="Add"/>{t(prefix+"add_webhook")}</button>{/if}</div>
{#await data}<p role="status">{t("loading")}</p>{:then rows}
  {#if id && rows[0]}<WebhookFields row={rows[0]} {save}/>
    <div class="settings-row"><div><h2>{t(prefix+"secret_key.title")}</h2><p>{t(prefix+"secret_key.message")}</p></div><button class="secondary" onclick={()=>open("regenerate")}>{t("workspace_settings.settings.api_tokens.generate_token")}</button></div>
    <div class="settings-row lifecycle"><h2>{t("delete")} · Webhook</h2><button class="secondary" onclick={()=>open("delete")}>{t("delete")}</button></div>
  {:else}{#each rows as row}<div class="settings-row"><div><a data-plane-nav href={base+row.id+"/"}><Icon name="Webhooks"/> {row.url}</a><p>{(Object.keys(webhookEvents) as EventName[]).filter(k=>row[k]).map(k=>t(webhookEvents[k])).join(" · ")}</p></div>
    <span>{t(row.is_active?"common.enabled":"common.disabled")}</span></div>{:else}<div class="catalog-empty"><h2>{t("workspace_settings.empty_state.webhooks.title")}</h2><p>{t("workspace_settings.empty_state.webhooks.description")}</p></div>{/each}{/if}
{:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button onclick={()=>revision++}>{t("common.retry")}</button>{/await}</div>
<dialog class="member-dialog" bind:this={dialog}><header><h2>{t(mode==="create"?prefix+"modal.title":mode==="delete"?"delete":prefix+"secret_key.title")}</h2><button class="secondary" aria-label={t("close")} onclick={()=>dialog.close()}>×</button></header>
{#if mode==="create"}<WebhookFields {save} cancel={()=>dialog.close()}/>
{:else if mode==="secret"}<label>{t(prefix+"secret_key.title")}<input readonly value={secret} onclick={e=>e.currentTarget.select()}/></label><a data-plane-nav href={base+created+"/"}>{t("common.done")}</a>
{:else}<p>{mode==="delete"?t("delete")+" · Webhook":t(prefix+"secret_key.message")}</p><div class="actions"><button class="secondary" onclick={()=>dialog.close()}>{t("cancel")}</button><button disabled={busy} onclick={action}>{t("confirm")}</button></div>{/if}
{#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
</dialog>
