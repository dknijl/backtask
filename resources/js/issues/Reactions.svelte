<script lang="ts">
  import { apiRequest, type Guard } from "../auth/client";
  import { t } from "../surface";
  import ReactionPicker from "../space/ReactionPicker.svelte";
  import { reactionCode, reactionEmoji } from "../space/reaction-code";
  type Reaction = { reaction: string; actor: string; mine?: boolean; display_name?: string; actor_detail?: {display_name:string} };
  let {path,guard="web",viewerId,signInUrl,readOnly=false,initial=[]}:{
    path:string;guard?:Guard;viewerId?:string;signInUrl?:string;readOnly?:boolean;initial?:Reaction[];
  }=$props();
  let revision=$state(0),busy=$state(false),failed=$state(false);
  const rows=$derived.by(():Promise<Reaction[]>=>{
    void revision;
    return guard==="space" && !viewerId ? Promise.resolve(initial) : apiRequest(guard,path);
  });
  function isMine(row:Reaction) { return row.mine || (!!viewerId && row.actor===viewerId); }
  async function toggle(code:string, saved:Reaction[]) {
    if(busy) return;
    busy=true; failed=false;
    const mine=saved.find(row=>isMine(row) && reactionEmoji(row.reaction)===reactionEmoji(code));
    try { await apiRequest(guard,mine?path+encodeURIComponent(mine.reaction)+"/":path,mine?"DELETE":"POST",mine?undefined:{reaction:code}); revision++; }
    catch {failed=true} finally {busy=false}
  }
</script>
<div class="reactions">
  {#await rows then entries}
    {#each [...new Set(entries.map(row=>reactionEmoji(row.reaction)))] as symbol}
      {@const participants=entries.filter(row=>reactionEmoji(row.reaction)===symbol)}
      <button type="button" class="reaction-pill" aria-pressed={participants.some(isMine)} disabled={readOnly || busy || (guard==="space"&&!viewerId)}
        title={participants.map(row=>row.display_name || row.actor_detail?.display_name).filter(Boolean).join(", ")}
        onclick={()=>toggle(reactionCode(symbol),entries)}>{symbol} <small>{participants.length}</small></button>
    {/each}
    {#if !readOnly && (guard==="web" || viewerId)}<ReactionPicker disabled={busy} onSelect={code=>toggle(code,entries)}/>
    {:else if !readOnly && signInUrl}<a href={signInUrl}>{t("auth.common.login")}</a>{/if}
  {:catch}<button class="secondary" onclick={()=>revision++}>{t("common.retry")}</button>{/await}
  {#if failed}<span role="alert">{t("something_went_wrong_please_try_again")}</span>{/if}
</div>
<style>
  .reactions{display:flex;align-items:center;flex-wrap:wrap;gap:5px;margin:7px 0}.reaction-pill{color:var(--txt-secondary);background:var(--bg-canvas);border:1px solid var(--border-subtle);padding:2px 7px;border-radius:12px;font-size:14px}.reaction-pill[aria-pressed=true]{background:var(--bg-accent-subtle);border-color:var(--border-accent-strong)}.reactions a,.reactions span{font-size:12px}
</style>
