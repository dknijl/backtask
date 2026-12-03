<script lang="ts">
  import {onMount} from "svelte";
  import {apiRequest} from "../auth/client";
  import {label} from "./files";
  type Box={id:string;name:string;senders:string[];address:string;enabled:boolean};
  type Entry={id:string;created_at:string;outcome:string;issue_id:string|null};
  let {api,issueBase}:{api:string;issueBase:string}=$props();
  const path=$derived(api+"mailboxes/");
  let boxes=$state<Box[]>([]),writers=$state<{id:string;email:string}[]>([]),entries=$state<Entry[]>([]),view=$state(""),name=$state(""),senders=$state<string[]>([]),editing=$state<string|null>(null),port=$state<number|null>(null),error=$state(""),busy=$state(false),loading=$state(true);
  const names:Record<string,[string,string]>={accepted:["登録済み","Accepted"],duplicate:["再送・登録済み","Duplicate"],sender_denied:["差出人に登録権限がありません","Sender permission denied"],sender_mismatch:["差出人が一致しません","Sender mismatch"],invalid_subject:["件名が無効です","Invalid subject"],invalid_attachment:["添付を保存できません","Invalid attachment"],required_custom_field:["必須属性が未入力です","Required field missing"],attachment_storage:["添付の保存失敗","Attachment storage failed"],message_id_required:["Message-ID がありません","Missing message ID"]};
  async function load(){const data=await apiRequest("web",path);boxes=data.items;writers=data.writers;port=data.port}
  async function act(f:()=>Promise<void>){if(busy)return;busy=true;error="";try{await f()}catch{error=label("操作を完了できませんでした。入力内容と権限を確認してください。","Check the input and your access, then retry.")}finally{busy=false;loading=false}}
  onMount(()=>{void act(load)});
  function edit(box?:Box){editing=box?.id??"";name=box?.name??"";senders=box?[...box.senders]:[]}
  async function save(){await act(async()=>{await apiRequest("web",path+(editing?editing+"/":""),editing?"PATCH":"POST",{name,senders});editing=null;await load()})}
  async function modify(box:Box,mode:"rotate"|"enable"|"delete"){
    if(mode!=="enable"&&!confirm(label("このアドレスでの受信を終了しますか？","Stop accepting mail at this address?")))return;
    await act(async()=>{await apiRequest("web",path+box.id+"/"+(mode==="rotate"?"rotate/":""),mode==="rotate"?"POST":mode==="delete"?"DELETE":"PATCH",mode==="enable"?{enabled:!box.enabled}:undefined);await load();if(mode==="delete")view=""})
  }
  async function history(box:Box){await act(async()=>{entries=await apiRequest("web",path+box.id+"/history/");view=box.id})}
</script>
<div><h2>{label("課題登録用メールアドレス","Issue email addresses")}</h2>
<p>{port?label("ローカル受信ポート","Local submission port")+" 127.0.0.1:"+port:label("ローカル受信を使うには PLANE_INBOUND_SMTP_PORT を設定してサーバーを起動してください。","Set PLANE_INBOUND_SMTP_PORT to start the local submission service.")}</p>
<small>{label("SMTP 認証には、許可したメンバーのメールアドレスと本人の個人アクセストークンを使います。","Authenticate with the approved member’s email and personal access token.")}</small>
{#if error}<p role="alert">{error}</p>{/if}
<div class="actions"><button disabled={busy} onclick={()=>edit()}>{label("アドレスを追加","Add address")}</button></div>
{#if editing!==null}<form class="integration-form" onsubmit={e=>{e.preventDefault();void save()}}>
<label>{label("設定名","Name")}<input required maxlength="120" bind:value={name}/></label>
<fieldset><legend>{label("許可する差出人","Permitted senders")}</legend>{#each writers as writer (writer.id)}<label class="check"><input type="checkbox" value={writer.id} bind:group={senders}/>{writer.email}</label>{/each}</fieldset>
<div class="actions"><button disabled={busy||!senders.length} type="submit">{label("保存","Save")}</button><button type="button" onclick={()=>editing=null}>{label("キャンセル","Cancel")}</button></div></form>{/if}
{#each boxes as box (box.id)}<article><h3>{box.name}</h3><label>{label("登録用メールアドレス","Submission address")}<input readonly value={box.address} onclick={e=>e.currentTarget.select()}/></label>
<div class="actions"><button onclick={()=>edit(box)}>{label("編集","Edit")}</button><button disabled={busy} onclick={()=>modify(box,"enable")}>{box.enabled?label("無効化","Disable"):label("有効化","Enable")}</button><button disabled={busy} onclick={()=>modify(box,"rotate")}>{label("再発行","Rotate")}</button><button disabled={busy} onclick={()=>history(box)}>{label("受理ログ","Receipt history")}</button><button disabled={busy} onclick={()=>modify(box,"delete")}>{label("削除","Delete")}</button></div>
{#if view===box.id}<ul aria-label={label("受理ログ","Receipt history")}>{#each entries as entry (entry.id)}<li>{new Date(entry.created_at).toLocaleString()} · {names[entry.outcome]?label(...names[entry.outcome]):entry.outcome} {#if entry.issue_id}<a data-plane-nav href={issueBase+entry.issue_id+"/"}>{label("課題を開く","Open issue")}</a>{/if}</li>{:else}<li>{label("受理履歴はありません。","No messages received.")}</li>{/each}</ul>{/if}</article>{:else}{#if !loading}<p>{label("登録用メールアドレスはありません。","No submission addresses.")}</p>{/if}{/each}
</div>
