<script lang="ts">
  import {apiRequest} from "../auth/client";
  import {t} from "../surface";
  import Icon from "../navigation/Icon.svelte";
  import inbox from "../../images/inbox.svg?url";
  let {email}:{email:string}=$props();
  const path="/api/users/me/workspaces/invitations/";
  type Invite={id:string;role:number;workspace:{id:string;slug:string;name:string;logo_url?:string}};
  let revision=$state(0), selected=$state<string[]>([]),busy=$state(false),failed=$state(false);
  const data=$derived.by(():Promise<Invite[]>=>{void revision;return apiRequest("web",path)});
  async function join(rows:Invite[]){
    if(busy||!selected.length)return;busy=true;failed=false;
    try{const target=rows.find(row=>selected.includes(row.id))!;await apiRequest("web",path,"POST",{invitations:selected});location.assign("/"+encodeURIComponent(target.workspace.slug)+"/")}
    catch{failed=true}finally{busy=false}
  }
</script>
<main class="invite-overview">
<header><a href="/" aria-label="Backtask"><Icon name="Plane" size={40}/></a><span>{email}</span></header>
{#await data}<p role="status">{t("loading")}</p>{:then rows}
  {#if rows.length}<form onsubmit={e=>{e.preventDefault();void join(rows)}}><p>{t("we_see_that_someone_has_invited_you_to_join_a_workspace")}</p><h1>{t("join_a_workspace")}</h1>
    <div class="invitations-list">{#each rows as row}<label><span>{row.workspace.name.slice(0,1)}</span><strong>{row.workspace.name}<small>{t("role_details."+(row.role===20?"admin":row.role===5?"guest":"member")+".title")}</small></strong><input type="checkbox" bind:group={selected} value={row.id}/></label>{/each}</div>
    <button disabled={busy||!selected.length}>{t("accept_and_join")}</button> <a href="/">{t("go_home")}</a></form>
  {:else}<section><img src={inbox} width="150" height="160" alt=""/><h1>{t("no_pending_invites")}</h1><p>{t("you_can_see_here_if_someone_invites_you_to_a_workspace")}</p><a class="invite-primary" href="/">{t("back_to_home")}</a></section>{/if}
{:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button onclick={()=>revision++}>{t("common.retry")}</button>{/await}
{#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}</main>
<style>
.invite-overview{position:relative;min-height:100dvh;display:grid;align-content:center;justify-items:center;width:100%;max-width:none;margin:0;background:var(--bg-layer-1);padding:92px 20px 28px}
.invite-overview header{position:absolute;inset:38px 5% auto;display:flex;align-items:center;justify-content:space-between;font-size:13px}.invite-overview header a{color:var(--txt-primary)}
section{text-align:center}section img{object-fit:contain}section h1{font-size:18px;margin:14px 0 7px}section p{color:var(--txt-secondary);font-size:14px;margin:0 0 18px}
.invite-primary{display:inline-block;padding:6px 12px;background:var(--button-bg,#126b94);color:var(--button-fg,white);border-radius:5px;text-decoration:none}
form{width:min(500px,100%)}.invitations-list label{display:flex;align-items:center;gap:12px;padding:13px;margin:8px 0;border:1px solid var(--border-subtle);border-radius:5px}.invitations-list label>span{padding:8px;border-radius:5px;background:var(--bg-layer-2)}.invitations-list strong{flex:1}.invitations-list small{display:block;color:var(--txt-secondary)}
</style>
