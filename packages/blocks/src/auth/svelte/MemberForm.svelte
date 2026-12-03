<script lang="ts">
  import { onMount, tick, untrack } from "svelte";
  import type { Readable } from "svelte/store";
  import { API_BASE_URL, E_PASSWORD_STRENGTH, SITES_URL, WEB_URL } from "@plane/constants";
  import { getPasswordStrength } from "@plane/utils";
  import type { MemberFormOptions } from "./member-auth";

  let { options }: { options: Readable<MemberFormOptions & { t: (key: string, params?: Record<string, unknown>) => string }> } = $props();
  const t = $derived($options.t);
  const emailStep = $derived($options.step === "EMAIL");
  const passwordStep = $derived($options.step === "PASSWORD");
  const registering = $derived($options.mode === "SIGN_UP");
  let email = $state(untrack(() => $options.email));
  let password = $state("");
  let confirmation = $state("");
  let code = $state("");
  let csrf = $state("");
  let showPassword = $state(false);
  let busy = $state(false);
  let error = $state("");
  let resendIn = $state(0);
  let form: HTMLFormElement;
  const prefix = $derived($options.surface === "space" ? "/auth/spaces/" : "/auth/");
  const action = $derived(API_BASE_URL + prefix + (passwordStep ? "" : "magic-") + (registering ? "sign-up/" : "sign-in/"));
  const forgot = $derived(($options.surface === "space" ? SITES_URL : WEB_URL).replace(/\/$/, "") +
    "/accounts/forgot-password?email=" + encodeURIComponent(email));
  const inputClass = "block w-full rounded-md border border-strong bg-surface-1 px-3 py-2.5 text-body-sm-regular text-primary";
  const secondary = "rounded-md border border-strong px-3 py-2 text-body-sm-medium text-secondary disabled:text-disabled";
  const primary = "w-full rounded-md bg-accent-primary px-4 py-2.5 text-body-sm-medium text-on-color disabled:bg-layer-1-selected disabled:text-disabled";
  const link = "w-fit text-caption-md-medium text-accent-primary";

  onMount(() => {
    form.querySelector<HTMLInputElement>("input:not([type=hidden]):not([readonly])")?.focus();
  });
  $effect(() => {
    if (!resendIn) return;
    const timer = setTimeout(() => resendIn--, 1000);
    return () => clearTimeout(timer);
  });

  async function requestCode(switchStep: boolean) {
    if (busy || resendIn) return;
    busy = true;
    error = "";
    try {
      await $options.requestCode(email);
      if (switchStep) $options.showCode();
      else { code = ""; resendIn = 5; }
    } catch {
      error = "something_went_wrong_please_try_again";
    } finally { busy = false; }
  }

  async function submit(event: SubmitEvent) {
    event.preventDefault();
    if (busy) return;
    busy = true;
    error = "";
    let navigating = false;
    try {
      if (emailStep) {
        await $options.verifyEmail({ email: email.trim() });
      } else {
        if (passwordStep && registering) {
          if (password !== confirmation) { error = "auth.common.password.errors.match"; return; }
          if (getPasswordStrength(password) !== E_PASSWORD_STRENGTH.STRENGTH_VALID) {
            error = "auth.sign_up.errors.password.strength"; return;
          }
        }
        const token = await $options.requestCsrf();
        if (!token?.csrf_token) throw new Error("Missing CSRF token");
        csrf = token.csrf_token;
        await tick();
        if (!form?.isConnected) return;
        form.submit();
        navigating = true;
      }
    } catch {
      error = "something_went_wrong_please_try_again";
    } finally { if (!navigating) busy = false; }
  }
</script>

<form bind:this={form} class="space-y-4" method="POST" action={emailStep ? undefined : action} onsubmit={submit} aria-busy={busy}>
  {#if !emailStep}
    <input type="hidden" name="csrfmiddlewaretoken" value={csrf} />
    {#if $options.nextPath}<input type="hidden" name="next_path" value={$options.nextPath} />{/if}
  {/if}
  <div class="space-y-1">
    <label for="member-email" class="text-body-xs-medium text-secondary">{t("auth.common.email.label")}</label>
    <input id="member-email" class={inputClass} type="email" name="email" required readonly={!emailStep} autocomplete="email"
      placeholder={t("auth.common.email.placeholder")} bind:value={email} />
    {#if !emailStep}
      <button type="button" class={link} disabled={busy} onclick={$options.editEmail}>{t("aria_labels.auth_forms.clear_email")}</button>
    {/if}
  </div>
  {#if passwordStep}
    <div class="space-y-1">
      <label for="member-password" class="text-body-xs-medium text-secondary">{t("auth.common.password.label")}</label>
      <input id="member-password" class={inputClass} type={showPassword ? "text" : "password"} name="password" required
        autocomplete={registering ? "new-password" : "current-password"} bind:value={password} />
      <button class={link} type="button" aria-pressed={showPassword} onclick={() => (showPassword = !showPassword)}>
        {t(showPassword ? "aria_labels.auth_forms.hide_password" : "aria_labels.auth_forms.show_password")}
      </button>
    </div>
    {#if registering}
      <div class="space-y-1">
        <label for="member-confirm" class="text-body-xs-medium text-secondary">{t("auth.common.password.confirm_password.label")}</label>
        <input id="member-confirm" class={inputClass} type={showPassword ? "text" : "password"} name="confirm_password"
          autocomplete="new-password" required bind:value={confirmation} />
      </div>
    {:else if $options.smtp}
      <a href={forgot} class={link}>{t("auth.common.forgot_password")}</a>
    {:else}
      <button type="button" class={link} onclick={() => (error = "auth.forgot_password.errors.smtp_not_enabled")}>{t("auth.common.forgot_password")}</button>
    {/if}
  {:else if !emailStep}
    <div class="space-y-1">
      <label for="member-code" class="text-body-xs-medium text-secondary">{t("auth.common.unique_code.label")}</label>
      <input id="member-code" class={inputClass} name="code" type="text" inputmode="numeric" autocomplete="one-time-code" required
        placeholder={t("auth.common.unique_code.placeholder")} aria-describedby="member-code-hint" bind:value={code} />
      <p id="member-code-hint" class="text-caption-sm-regular text-secondary">{t("auth.common.unique_code.paste_code")}</p>
      <button type="button" class={link} disabled={busy || resendIn > 0} onclick={() => requestCode(false)}>
        {resendIn ? t("auth.common.resend_in", { seconds: resendIn }) : t("common.resend")}
      </button>
    </div>
  {/if}
  {#if error}<p role="alert" class="text-caption-md-medium text-danger-primary">{t(error)}</p>{/if}
  <button class={primary} type="submit" disabled={busy}>
    {t(passwordStep && !registering && !$options.smtp ? "common.go_to_workspace" : "common.continue")}
  </button>
  {#if passwordStep && !registering && $options.smtp && $options.magic}
    <button type="button" class={secondary + " w-full"} disabled={busy} onclick={() => requestCode(true)}>{t("auth.common.sign_in_with_unique_code")}</button>
  {/if}
</form>
