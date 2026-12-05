<script lang="ts">
  import {t} from "../surface";
  import notFound from "../../images/404-error.svg?url";
  import denied from "../../images/no-access.svg?url";
  import {bt} from "../backtask/text";
  let {screen,reference}:{screen:string;reference?:string}=$props();
  const status=$derived(screen==="web-forbidden"?403:screen==="web-not-found"?404:screen==="web-maintenance"?503:500);
  const message=$derived(status===403?t("you_do_not_have_the_permission_to_access_this_page"):status===404?t("common_empty_state.not_found.title"):status===503?bt("maintenance"):t("common_empty_state.server_error.title"));
</script>
<svelte:head><title>{status} · Backtask</title><meta name="robots" content="noindex,nofollow"/></svelte:head>
<main class="error-page"><img alt="" src={status===403 ? denied : notFound} width="160" height="160"/><h1>{message}</h1><p>{status}</p>{#if reference}<small>{bt("supportId")} <code>{reference}</code></small>{/if}<button onclick={()=>location.reload()}>{t("common.retry")}</button><a href="/">{t("go_home")}</a></main>
<style>
  .error-page{min-height:100dvh;display:flex;align-items:center;justify-content:center;gap:8px;flex-direction:column;padding:24px;text-align:center;background:var(--bg-surface-1);color:var(--txt-primary)}h1{font-size:22px;margin:8px 0 0}p{margin:0;color:var(--txt-secondary)}a{margin-top:12px;background:var(--button-bg);color:var(--button-fg);padding:8px 16px;border-radius:6px;text-decoration:none}
</style>
