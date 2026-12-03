<script lang="ts">
  import { tick, untrack } from "svelte";
  import type { Readable } from "svelte/store";
  import { E_PASSWORD_STRENGTH } from "@plane/constants";
  import { checkEmailValidity, getPasswordStrength } from "@plane/utils";
  import type { RecoveryOptions } from "./recovery";

  let { options }: { options: Readable<RecoveryOptions> } = $props();
  const t = $derived($options.t);
  const reset = $derived($options.mode === "reset");
  let email = $state(untrack(() => $options.email));
  let password = $state("");
  let confirmation = $state("");
  let visible = $state(false);
  let csrf = $state("");
  let busy = $state(false);
  let sent = $state(false);
  let resendIn = $state(0);
  let error = $state(untrack(() => $options.error || ""));
  const strong = $derived(getPasswordStrength(password) === E_PASSWORD_STRENGTH.STRENGTH_VALID);
  const mismatch = $derived(confirmation !== "" && confirmation !== password);
  const field = "block w-full rounded-md border border-strong bg-surface-1 px-3 py-2.5 text-body-sm-regular text-primary";

  $effect(() => {
    if (!resendIn) return;
    const timer = setTimeout(() => resendIn--, 1000);
    return () => clearTimeout(timer);
  });

  async function submit(event: SubmitEvent) {
    event.preventDefault();
    if (busy || resendIn) return;
    const form = event.currentTarget as HTMLFormElement;
    busy = true;
    error = "";
    try {
      if (reset) {
        if (!strong || confirmation !== password || !$options.action) {
          busy = false;
          return;
        }
        const token = await $options.requestCsrf();
        if (!token.csrf_token) throw new Error("Missing CSRF token");
        csrf = token.csrf_token;
        await tick();
        if (form.isConnected) form.submit();
        return;
      }
      await $options.requestEmail(email.trim());
      sent = true;
      resendIn = 30;
    } catch {
      error = t("auth.forgot_password.toast.error.message");
    }
    busy = false;
  }
</script>

<section class="mx-auto flex w-full max-w-[22.5rem] flex-col gap-6" aria-labelledby="recovery-title">
  <header>
    <h1 id="recovery-title" class="text-h4-semibold text-primary">
      {t(reset ? "auth.reset_password.title" : "auth.forgot_password.title")}
    </h1>
    <p class="mt-1 text-body-sm-regular text-secondary">
      {t(reset ? "auth.reset_password.description" : "auth.forgot_password.description")}
    </p>
  </header>
  {#if error}<p role="alert" class="text-body-sm-medium text-danger-primary">{error}</p>{/if}
  {#if reset && !$options.action}
    <a class="text-accent-primary" href={$options.home + "accounts/forgot-password/"}>
      {t("auth.forgot_password.send_reset_link")}
    </a>
  {:else}
    <form class="space-y-4" method="POST" action={$options.action} onsubmit={submit} aria-busy={busy}>
      <label class="block text-body-sm-medium">{t("auth.common.email.label")}
        <input class={field} type="email" name="email" required autocomplete="email" bind:value={email}
          disabled={reset} readonly={busy || resendIn > 0} />
      </label>
      {#if reset}
        <input type="hidden" name="csrfmiddlewaretoken" value={csrf} />
        <label class="block text-body-sm-medium">{t("auth.common.password.label")}
          <input class={field} type={visible ? "text" : "password"} name="password" required minlength="8"
            autocomplete="new-password" aria-describedby="recovery-strength" bind:value={password} />
        </label>
        <p id="recovery-strength" class="text-caption-md-regular text-secondary">
          {password ? t(strong ? "auth.common.password.errors.strength.strong" : "auth.common.password.errors.strength.weak") : ""}
        </p>
        <label class="block text-body-sm-medium">{t("auth.common.password.confirm_password.label")}
          <input class={field} type={visible ? "text" : "password"} name="confirm_password" required
            autocomplete="new-password" aria-invalid={mismatch} aria-describedby="recovery-match" bind:value={confirmation} />
        </label>
        <p id="recovery-match" class="text-caption-md-regular text-danger-primary">{mismatch ? t("auth.common.password.errors.match") : ""}</p>
        <button type="button" class="text-accent-primary" aria-pressed={visible} onclick={() => visible = !visible}>
          {t(visible ? "aria_labels.auth_forms.hide_password" : "aria_labels.auth_forms.show_password")}
        </button>
      {/if}
      {#if sent}<p role="status">{t("auth.forgot_password.email_sent")}</p>{/if}
      <button class="w-full rounded-md bg-accent-primary px-4 py-2.5 text-on-color disabled:bg-layer-1-selected disabled:text-disabled"
        type="submit" disabled={busy || resendIn > 0 || (reset ? !strong || confirmation !== password : !checkEmailValidity(email.trim()))}>
        {busy ? t("submitting") : resendIn ? t("auth.common.resend_in", { seconds: resendIn }) :
          t(reset ? "auth.common.password.submit" : "auth.forgot_password.send_reset_link")}
      </button>
    </form>
  {/if}
  <a class="text-center text-accent-primary" href={$options.home}>{t("auth.common.back_to_sign_in")}</a>
</section>
