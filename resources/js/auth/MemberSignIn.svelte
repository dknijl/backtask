<script lang="ts">
  import { onMount, tick, untrack } from "svelte";
  import { apiRequest, type Guard } from "./client";
  import { t } from "../surface";
  import AuthFrame from "./AuthFrame.svelte";
  import MagicForm from "./MagicForm.svelte";
  import Credentials from "./Credentials.svelte";
  import MemberProviders from "./MemberProviders.svelte";
  import { retryStep } from "./retry-step";

  let { guard }: { guard: Exclude<Guard, "admin"> } = $props();
  let signupEnabled = $state(false),
    smtp = $state(false);
  const methods = apiRequest("web", "/api/instances/").then((result) => {
    signupEnabled = !!result.config.enable_signup;
    smtp = !!result.config.is_smtp_configured;
    return result.config;
  });

  const query = new URLSearchParams(location.search);
  let email = $state(query.get("email") ?? "");
  const signupPage = untrack(() => guard === "space" || /\/sign-up\/?$/.test(location.pathname));
  const retry = query.get("email") ? retryStep(query.get("error_code")) : undefined;
  let registration = $state(retry?.registration ?? signupPage);
  let checked = $state(Boolean(retry));
  let magic = $state(retry?.magic ?? false);
  let showError = $state(query.has("error_code") || query.has("error_message"));
  let busy = $state(false);
  let failed = $state(false);
  let password = $state<HTMLElement>();
  let emailInput = $state<HTMLInputElement>();

  onMount(() => {
    void methods
      .then(async () => {
        await tick();
        if (checked) password?.querySelector<HTMLInputElement>(magic ? "[name=code]" : "[name=password]")?.focus();
        else emailInput?.focus();
      })
      .catch(() => {});
  });

  async function check(event: SubmitEvent) {
    event.preventDefault();
    if (busy) return;
    busy = true;
    failed = false;
    try {
      const data = await apiRequest(
        guard,
        guard === "space" ? "/auth/spaces/email-check/" : "/auth/email-check/",
        "POST",
        { email }
      );
      if (typeof data.existing !== "boolean" || !["MAGIC_CODE", "CREDENTIAL"].includes(data.status))
        throw new Error("Unknown authentication method");
      magic = data.status === "MAGIC_CODE";
      if (magic) await requestCode();
      registration = !data.existing;
      checked = true;
      await tick();
      password?.querySelector<HTMLInputElement>(magic ? "[name=code]" : "[name=password]")?.focus();
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
  function requestCode() {
    return apiRequest(guard, (guard === "space" ? "/auth/spaces/" : "/auth/") + "magic-generate/", "POST", { email });
  }
  async function switchToMagic() {
    if (busy) return;
    busy = true;
    failed = false;
    try {
      await requestCode();
      magic = true;
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
  async function editEmail() {
    checked = false;
    showError = false;
    email = "";
    await tick();
    emailInput?.focus();
  }
</script>
<svelte:head><title>{t("auth.sign_in.header.step.email.header")} · Backtask</title></svelte:head>
<AuthFrame {guard} signup={registration} switchMode={guard === "web" && signupEnabled} legal>
  {#if showError}<div role="alert" class="auth-failure">
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" aria-hidden="true"><circle cx="8" cy="8" r="6.5"/><path d="M8 7v4m0-7v1"/></svg>
    <span>{retry?.message ?? t("something_went_wrong_please_try_again")}</span>
    <button type="button" aria-label={t("close")} onclick={()=>showError=false}><svg width="14" height="14" viewBox="0 0 14 14" stroke="currentColor" aria-hidden="true"><path d="m3 3 8 8m0-8-8 8"/></svg></button>
  </div>{/if}
  <h1 class="auth-title">{guard === "space" ? registration ? "View, comment, and do more" : "Sign in to upvote or comment" : "Work in all dimensions."}
    <span>{guard === "space" ? registration ? "Sign up or log in to work with Backtask work items and Pages." : "Contribute in nudging the features you want to get built." : registration ? "Create your Backtask account." : "Welcome back to Backtask."}</span></h1>
{#await methods then flags}
  {@const emailAuth = Boolean(flags.is_email_password_enabled || flags.is_magic_login_enabled)}
  <MemberProviders {flags} {guard} signup={registration} compact={checked && !magic} divider={emailAuth} next={query.get("next_path")}/>
  {#if emailAuth}
{#if checked}
  <section bind:this={password}>
    {#if magic}
      <MagicForm {guard} {email} {registration} next={query.get("next_path")} onEdit={editEmail} />
    {:else}
    <Credentials {guard} {registration} {smtp} checkedEmail={email} onEdit={editEmail} />
    {/if}
  </section>
{:else}

  <form onsubmit={check} aria-busy={busy}>
    <label>{t("email")} <input id="member-email" name="email" bind:this={emailInput} type="email" placeholder={t("auth.common.email.placeholder")} bind:value={email} autocomplete="username" required /></label>
    {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
    <button disabled={busy || !email}>{t(busy ? "loading" : "common.continue")}</button>
  </form>
{/if}

  {#if checked && !magic && !registration && flags?.is_smtp_configured}
    {#if flags.is_magic_login_enabled}
      <button class="secondary" disabled={busy} onclick={switchToMagic}>{t("auth.common.sign_in_with_unique_code")}</button>
      {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
    {/if}
  {/if}
  {/if}
{:catch}
  <p role="alert">{t("instance_settings.load_error")}</p>
{/await}

</AuthFrame>
