<script lang="ts">
  import { untrack } from "svelte";
  import { ApiStatusError, apiRequest, type Account } from "../auth/client";
  import { t } from "../surface";
  import { readInvitation, loginForInvitation, forgetInvitation } from "./invitation-link";

  let { user, kind="workspace" }: { user?: Account | null; kind?: "project"|"workspace" } = $props();
  const invitation = untrack(()=>readInvitation(kind));
  const path =
    invitation && "/api/workspaces/" + encodeURIComponent(invitation.slug) + (invitation.project ? "/projects/" + invitation.project + "/join/" + invitation.id + "/" : "/invitations/" + invitation.id + "/join/");
  let pending = $state(false);
  let failed = $state(false);
  let detail = $state(path ? apiRequest("web", path) : null);

  async function respond(accepted: boolean) {
    if (!invitation || !path || pending) return;
    if (!user) return loginForInvitation(kind, invitation);
    pending = true;
    try {
      await apiRequest("web", path, "POST", { token: invitation.token, accepted });
      forgetInvitation(kind, invitation.id);
      location.assign(accepted ? "/" + encodeURIComponent(invitation.slug) + "/projects/" + (kind==="project" ? invitation.project+"/issues/" : "") : "/");
    } catch {
      failed = true;
      pending = false;
    }
  }
</script>
<svelte:head><title>{t(kind==="project"?"invitations":"workspace_invites")} · Backtask</title></svelte:head>
<main class="invitation-page"><section>
<h1>{t(kind==="project"?"invitations":"workspace_invites")}</h1>
{#await detail}
  <p role="status">{t("loading")}</p>
{:then invitationInfo}
  {#if invitationInfo && !invitationInfo.responded_at}
    <p>{(invitationInfo.workspace ?? invitationInfo.project).name}{#if invitationInfo.email} · {invitationInfo.email}{/if}</p>
    {#if user}
      <button disabled={pending} onclick={() => respond(true)}>{t("accept_and_join")}</button>
      <button class="secondary" disabled={pending} onclick={() => respond(false)}>{t("decline")}</button>
    {:else}
      <button onclick={() => respond(true)}>{t("auth.common.login")}</button>
    {/if}
    {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
  {:else}
    <p>{t("no_pending_invites")}</p>
    <a href="/">{t("go_home")}</a>
  {/if}
{:catch cause}
  <p role="alert">{cause instanceof ApiStatusError && cause.status===410 ? "この招待は期限切れです。管理者に再発行を依頼してください。" : cause instanceof ApiStatusError && cause.status===404 ? t("no_pending_invites") : t("something_went_wrong_please_try_again")}</p>
  {#if path}<button onclick={() => detail = apiRequest("web", path!)}>{t("common.retry")}</button>{/if}
{/await}
</section></main>
