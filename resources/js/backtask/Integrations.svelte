<script lang="ts">
  import HookSettings from "./HookSettings.svelte";
  import MailboxSettings from "./MailboxSettings.svelte";
  import { label } from "./files";
  let {slug,project}:{slug:string;project:string}=$props();
  const api=$derived("/api/workspaces/"+encodeURIComponent(slug)+"/projects/"+project+"/backtask-integrations/");
  let tab=$state<"mail"|"hooks">("mail");
</script>
<section class="bt-integrations">
  <h1>{label("インテグレーション","Integrations")}</h1>
  <div class="tabs" aria-label={label("連携の種類","Integration type")}>
    <button aria-pressed={tab==="mail"} onclick={()=>tab="mail"}>{label("メールによる課題登録","Email to issue")}</button>
    <button aria-pressed={tab==="hooks"} onclick={()=>tab="hooks"}>Webhook</button>
  </div>
  {#if tab==="mail"}<MailboxSettings {api} issueBase={"/"+encodeURIComponent(slug)+"/projects/"+project+"/issues/"}/>
  {:else}<HookSettings {api}/>{/if}
</section>
<style>
  .bt-integrations{max-width:850px;margin:0 auto;padding:24px;display:grid;gap:16px}
  .bt-integrations h1{font-weight:650;font-size:24px}.tabs{display:flex;gap:12px;border-bottom:1px solid var(--border-subtle)}.tabs button{padding:8px 0}.tabs button[aria-pressed=true]{border-bottom:2px solid var(--bg-accent-primary)}
  .bt-integrations :global(.integration-form),.bt-integrations :global(article){display:grid;gap:10px;border:1px solid var(--border-subtle);border-radius:8px;padding:16px;margin:12px 0}
  .bt-integrations :global(h2){font-size:18px;font-weight:600}.bt-integrations :global(label){display:grid;gap:4px}.bt-integrations :global(fieldset){display:flex;gap:8px;flex-wrap:wrap}
  .bt-integrations :global(.check){display:inline-flex;align-items:center;gap:4px}.bt-integrations :global(input:not([type=checkbox])){display:block;min-width:0;width:100%;border:1px solid var(--border-subtle);padding:6px 8px;border-radius:4px}
  .bt-integrations :global(.actions){display:flex;gap:8px;flex-wrap:wrap}.bt-integrations :global(.actions button){border:1px solid var(--border-subtle);padding:4px 9px;border-radius:4px}
  .bt-integrations :global(small){color:var(--txt-secondary)}.bt-integrations :global(ul){padding:0;list-style:none}.bt-integrations :global(li){padding:3px 0;overflow-wrap:anywhere}
</style>
