<script lang="ts">
  import {untrack} from "svelte";
  import {t} from "../surface";
  import {webhookEvents,type EventName,type Webhook,type WebhookInput} from "./webhook";
  let {row,save,cancel}:{row?:Webhook;save:(data:WebhookInput)=>Promise<void>;cancel?:()=>void}=$props();
  const initial=untrack(()=>row), prefix="workspace_settings.settings.webhooks.";
  const keys=Object.keys(webhookEvents) as EventName[];
  let url=$state(initial?.url??""),active=$state(initial?!!initial.is_active:true);
  let events=$state<EventName[]>(initial?keys.filter(k=>initial[k]):[...keys]);
  let mode=$state(initial && keys.some(k=>!initial[k])?"individual":"all"),busy=$state(false),failed=$state(false),done=$state(false);
  async function submit(e:SubmitEvent) {
    e.preventDefault();if(busy)return;busy=true;failed=false;done=false;
    try {const flags=Object.fromEntries(keys.map(k=>[k,mode==="all"||events.includes(k)])) as Record<EventName,boolean>;await save({url,is_active:active,...flags});done=true}
    catch {failed=true} finally {busy=false}
  }
</script>
<form class="hook-form" onsubmit={submit}><label>{t(prefix+"modal.payload")}<input name="url" required type="url" bind:value={url}/></label>
<fieldset><legend>{t(prefix+"modal.question")}</legend>
<label class="inline-control"><input type="radio" name="events" bind:group={mode} value="all"/>{t(prefix+"options.all")}</label>
<label class="inline-control"><input type="radio" name="events" bind:group={mode} value="individual"/>{t(prefix+"options.individual")}</label>
{#if mode==="individual"}<div class="event-options">{#each keys as k}<label class="inline-control"><input type="checkbox" bind:group={events} value={k}/>{t(webhookEvents[k])}</label>{/each}</div>{/if}</fieldset>
<label class="inline-control"><input type="checkbox" bind:checked={active}/>{t("common.enabled")}</label>
{#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{:else if row && done}<p role="status">{t(prefix+"toasts.updated.title")}</p>{/if}
<div class="actions">{#if cancel}<button class="secondary" type="button" onclick={cancel}>{t("cancel")}</button>{/if}<button disabled={busy}>{t(row?"update":"common.create")}</button></div></form>
<style>.hook-form{max-width:100%;display:grid;gap:22px}.hook-form fieldset{display:grid;gap:7px;border:0;padding:0}.event-options{display:grid;grid-template-columns:1fr 1fr;gap:8px;padding:12px}.hook-form .actions{justify-content:flex-start}</style>
