<script lang="ts">
  import {onMount} from "svelte";
  import {apiRequest} from "../auth/client";
  import {label} from "./files";
  type Hook={id:string;destination:string;events:string[];enabled:boolean};
  type Attempt={id:string;event_type:string;response_status:string;created_at:string};
  let {api}:{api:string}=$props();
  const path=$derived(api+"webhooks/"),kinds=["issue","issue_comment","project","cycle","module"];
  const titles:Record<string,[string,string]>={issue:["課題","Issue"],issue_comment:["コメント","Comment"],project:["プロジェクト","Project"],cycle:["サイクル","Cycle"],module:["モジュール","Module"]};
  let hooks=$state<Hook[]>([]),attempts=$state<Attempt[]>([]),queued=$state(0),view=$state(""),editing=$state<string|null>(null),url=$state(""),events=$state<string[]>([]),secret=$state(""),busy=$state(false),loading=$state(true),error=$state("");
  async function load(){hooks=await apiRequest("web",path)}
  async function act(f:()=>Promise<void>){if(busy)return;busy=true;error="";try{await f()}catch{error=label("送信先、選択したイベントと権限を確認してください。","Check the destination, selected events and permissions.")}finally{busy=false;loading=false}}
  onMount(()=>{void act(load)});
  function edit(h?:Hook){editing=h?.id??"";events=h?[...h.events]:["issue"];url="";secret=""}
  async function save(){await act(async()=>{const result=await apiRequest("web",path+(editing?editing+"/":""),editing?"PATCH":"POST",{events,...url?{url}:{}});secret=result.secret??"";editing=null;await load()})}
  async function history(id:string){const data=await apiRequest("web",path+id+"/history/");queued=data.queued;attempts=data.attempts;view=id}
  async function change(h:Hook,action:"test"|"enable"|"delete"){
    if(action==="delete"&&!confirm(label("Webhookを削除しますか？","Delete this webhook?")))return;
    await act(async()=>{await apiRequest("web",path+h.id+"/"+(action==="test"?"test/":""),action==="test"?"POST":action==="delete"?"DELETE":"PATCH",action==="enable"?{enabled:!h.enabled}:undefined);await load();if(action==="test")await history(h.id)})
  }
</script>
<div><h2>{label("プロジェクトWebhook","Project webhooks")}</h2>
{#if error}<p role="alert">{error}</p>{/if}
<div class="actions"><button disabled={busy} onclick={()=>edit()}>{label("Webhookを追加","Add webhook")}</button></div>
{#if editing!==null}<form class="integration-form" onsubmit={e=>{e.preventDefault();void save()}}>
<label>{editing?label("送信先URLを変更","Replace destination URL"):label("送信先URL","Destination URL")}<input type="url" autocomplete="off" required={!editing} bind:value={url}/></label>
<fieldset><legend>{label("配信するイベント","Subscribed events")}</legend>{#each kinds as kind}<label class="check"><input type="checkbox" value={kind} bind:group={events}/>{label(...titles[kind])}</label>{/each}</fieldset>
<div class="actions"><button disabled={busy||!events.length} type="submit">{label("保存","Save")}</button><button type="button" onclick={()=>editing=null}>{label("キャンセル","Cancel")}</button></div></form>{/if}
{#if secret}<label>{label("署名シークレット（一度だけ表示）","Signing secret (shown once)")}<input readonly value={secret} onclick={e=>e.currentTarget.select()}/></label>{/if}
{#each hooks as hook (hook.id)}<article><h3>{hook.destination}</h3><span>{hook.events.map(e=>label(...titles[e])).join(" · ")}</span>
<div class="actions"><button onclick={()=>edit(hook)}>{label("編集","Edit")}</button><button disabled={busy} onclick={()=>change(hook,"enable")}>{hook.enabled?label("無効化","Disable"):label("有効化","Enable")}</button><button disabled={busy||!hook.enabled} onclick={()=>change(hook,"test")}>{label("テスト配信","Test delivery")}</button><button disabled={busy} onclick={()=>act(()=>history(hook.id))}>{label("配信履歴","Delivery history")}</button><button disabled={busy} onclick={()=>change(hook,"delete")}>{label("削除","Delete")}</button></div>
{#if view===hook.id}<p>{label("配信待ち","Pending")} {queued}</p><ul aria-label={label("配信履歴","Delivery history")}>{#each attempts as e (e.id)}<li>{new Date(e.created_at).toLocaleString()} · {e.event_type} · HTTP {e.response_status}</li>{:else}<li>{label("配信履歴はありません。","No deliveries yet.")}</li>{/each}</ul>{/if}</article>{:else}{#if !loading}<p>{label("Webhookは登録されていません。","No webhooks configured.")}</p>{/if}{/each}</div>
