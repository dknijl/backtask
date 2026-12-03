<script lang="ts">
  import {apiRequest} from "../auth/client";import {t} from "../surface";import {label} from "./files";
  let {slug}:{slug:string}=$props(),version=$state(0),busy=$state(false),error=$state("");
  const api=$derived("/api/workspaces/"+encodeURIComponent(slug)+"/backtask-operations/calendar/");
  const data=$derived.by(()=>{void version;return apiRequest("web",api) as Promise<{url:string|null}>});
  async function change(method:string) {
    if(busy)return;busy=true;error="";
    try{await apiRequest("web",api,method);version++}catch{error=t("something_went_wrong_please_try_again")}finally{busy=false}
  }
</script>
<section class="bt-calendar"><h1>{label("カレンダー購読","Calendar subscription")}</h1><p>{label("担当課題の期限と、参加プロジェクトのマイルストーンを外部カレンダーに表示します。","Subscribe to due dates for your assigned issues and the milestones of your projects.")}</p>
{#await data}<p role="status">{t("loading")}</p>{:then state}
{#if state.url}<label>{label("購読URL","Subscription URL")}<input readonly value={state.url} onclick={e=>e.currentTarget.select()}/></label><small>{label("このURLを知っている人は予定を読めます。再発行すると以前のURLは失効します。","Anyone with the URL can read these events. Issuing another URL revokes the previous one.")}</small>
<div><button disabled={busy} onclick={()=>change("POST")}>{label("URLを再発行","Rotate URL")}</button><button disabled={busy} onclick={()=>change("DELETE")}>{label("購読を停止","Revoke subscription")}</button></div>
{:else}<button disabled={busy} onclick={()=>change("POST")}>{label("購読URLを発行","Issue subscription URL")}</button>{/if}
{:catch}<button onclick={()=>version++}>{t("common.retry")}</button>{/await}{#if error}<p role="alert">{error}</p>{/if}</section>
<style>.bt-calendar{max-width:780px;padding:28px;margin:auto;display:grid;gap:12px;justify-items:start}.bt-calendar h1{font-size:24px;font-weight:650}.bt-calendar label,.bt-calendar input{width:100%}.bt-calendar label{display:grid;gap:4px}.bt-calendar input,.bt-calendar button{border:1px solid var(--border-subtle);border-radius:6px;padding:7px 10px}.bt-calendar button{margin-inline-end:8px}.bt-calendar small{color:var(--txt-secondary)}</style>
