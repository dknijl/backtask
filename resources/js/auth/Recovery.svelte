<script lang="ts">
  import { apiRequest } from "./client";
  import { t } from "../surface";
  import AuthFrame from "./AuthFrame.svelte";
  import SessionForm from "./SessionForm.svelte";

  let { guard, reset, home }: { guard: "web" | "space"; reset: boolean; home: string } = $props();
  const query = new URLSearchParams(location.search);
  let signupEnabled = $state(false);
  $effect(() => {
    if (guard === "web")
      apiRequest("web", "/api/instances/")
        .then(({ config }) => (signupEnabled = !!config?.enable_signup))
        .catch(() => {});
  });
  const uid = query.get("uidb64") ?? "",
    token = query.get("token") ?? "";
  const valid = /^[\w-]{1,128}$/.test(uid) && /^[\w-]{1,256}$/.test(token);
  const prefix = $derived(guard === "space" ? "/auth/spaces/" : "/auth/");
  const title = $derived(t(reset ? "auth.reset_password.title" : "auth.forgot_password.title"));
  let email = $state(query.get("email") ?? "");
  let password = $state(""),
    confirmation = $state("");
  let busy = $state(false),
    sent = $state(false),
    failed = $state(false),
    visible = $state(false);
  let resendIn = $state(0);
  const mismatch = $derived(confirmation !== "" && password !== confirmation);
  $effect(() => {
    if (resendIn === 0) return;
    const timer = setTimeout(() => resendIn--, 1000);
    return () => clearTimeout(timer);
  });
  async function send(event: SubmitEvent) {
    event.preventDefault();
    if (busy || resendIn) return;
    busy = true;
    failed = false;
    try {
      await apiRequest(guard, prefix + "forgot-password/", "POST", { email });
      sent = true;
      resendIn = 30;
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
</script>
<svelte:head><title>{title} · Backtask</title></svelte:head>
<AuthFrame {guard} recovery switchMode={signupEnabled}>
<header><h1>{title}</h1><p>{t(reset ? "auth.reset_password.description" : "auth.forgot_password.description")}</p></header>
{#if reset}
  {#if valid}
    <SessionForm {guard} action={prefix + "reset-password/" + uid + "/" + token + "/"} label={t("auth.common.password.submit")} disabled={mismatch}>
      <label>{t("email")} <input type="email" name="email" disabled value={email}/></label>
      <label>{t("auth.common.password.label")} <input name="password" autocomplete="new-password" type={visible ? "text" : "password"} minlength="8" bind:value={password} required /></label>
      <label>{t("auth.common.password.confirm_password.label")} <input autocomplete="new-password" type={visible ? "text" : "password"} bind:value={confirmation} required aria-invalid={mismatch} /></label>
      {#if mismatch}<p role="alert">{t("auth.common.password.errors.match")}</p>{/if}
      <button type="button" class="toggle" aria-pressed={visible} onclick={() => visible = !visible}>{t(visible ? "aria_labels.auth_forms.hide_password" : "aria_labels.auth_forms.show_password")}</button>
    </SessionForm>
  {:else}
    <p role="alert">{t("something_went_wrong_please_try_again")}</p>
    <p><a href={home + "accounts/forgot-password/"}>{t("auth.forgot_password.send_reset_link")}</a></p>
  {/if}
{:else}

  <form onsubmit={send} aria-busy={busy}>
    <label>{t("email")} <input type="email" autocomplete="email" name="email" required bind:value={email} /></label>
    {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
    {#if sent}<p role="status">{t("auth.forgot_password.email_sent")}</p>{/if}
    <button disabled={busy || resendIn > 0}>{busy ? t("submitting") : resendIn ? t("auth.common.resend_in", {seconds:resendIn}) : t("auth.forgot_password.send_reset_link")}</button>
  </form>
{/if}
<a href={home}>{t("auth.common.back_to_sign_in")}</a>

</AuthFrame>
