<script lang="ts">
  import { onMount, tick } from "svelte";
  import type { Readable } from "svelte/store";
  import { E_PASSWORD_STRENGTH } from "@plane/constants";
  import { getPasswordStrength } from "@plane/utils";
  import type { AccountLabels, PasswordOptions } from "./account";

  let { options }: { options: Readable<PasswordOptions & AccountLabels> } = $props();
  const t = $derived($options.t);
  const setup = $derived($options.mode === "set");
  let current = $state("");
  let password = $state("");
  let confirmation = $state("");
  let visible = $state(false);
  let busy = $state(false);
  let error = $state("");
  let newField: HTMLInputElement;
  const strong = $derived(getPasswordStrength(password) === E_PASSWORD_STRENGTH.STRENGTH_VALID);
  const reused = $derived($options.currentRequired && !!current && password === current);
  const mismatch = $derived(!!confirmation && password !== confirmation);
  const valid = $derived(strong && password === confirmation && !reused && (!$options.currentRequired || !!current.trim()));
  const field = "mt-1 block w-full rounded-md border border-strong bg-surface-1 px-3 py-2.5 text-body-sm-regular text-primary";
  onMount(() => { if ($options.mode === "set") newField.focus(); });

  async function save(event: SubmitEvent) {
    event.preventDefault();
    if (busy || !valid) return;
    error = "";
    busy = true;
    try {
      await $options.submit(password, $options.currentRequired ? current : undefined);
      current = password = confirmation = "";
      visible = false;
    } catch (reason) {
      error = reason instanceof Error ? reason.message : t("common.errors.default.message");
    } finally {
      busy = false;
      await tick();
      if (error && newField.isConnected) newField.focus();
    }
  }
</script>

<form class="space-y-4" aria-busy={busy} onsubmit={save}>
  {#if setup}
    <label class="block text-body-sm-medium">{t("auth.common.email.label")}
      <input class={field} name="email" type="email" value={$options.email || ""} autocomplete="email" disabled />
    </label>
  {/if}
  {#if $options.currentRequired}
    <label class="block text-body-sm-medium">{t("auth.common.password.current_password.label")}
      <input class={field} id="old_password" name="old_password" type={visible ? "text" : "password"}
        required autocomplete="current-password" readonly={busy} bind:value={current} />
    </label>
  {/if}
  <label class="block text-body-sm-medium">{t(setup ? "auth.common.password.label" : "auth.common.password.new_password.label")}
    <input class={field} id={setup ? "password" : "new_password"} name={setup ? "password" : "new_password"}
      bind:this={newField} type={visible ? "text" : "password"} autocomplete="new-password" minlength="8"
      required readonly={busy} aria-describedby="account-password-strength" aria-invalid={reused || !!error}
      bind:value={password} oninput={() => error = ""} />
  </label>
  <p id="account-password-strength" aria-live="polite" class="text-caption-md-regular text-secondary">
    {reused ? t("new_password_must_be_different_from_old_password") :
      password ? t(strong ? "auth.common.password.errors.strength.strong" : "auth.common.password.errors.strength.weak") : ""}
  </p>
  <label class="block text-body-sm-medium">{t("auth.common.password.confirm_password.label")}
    <input class={field} name="confirm_password" id="confirm_password" type={visible ? "text" : "password"} required
      readonly={busy} autocomplete="new-password" aria-describedby="account-password-match" aria-invalid={mismatch}
      bind:value={confirmation} />
  </label>
  <p id="account-password-match" class="text-caption-md-regular text-danger-primary">{mismatch ? t("auth.common.password.errors.match") : ""}</p>
  <button type="button" class="block text-body-sm-medium text-accent-primary" aria-pressed={visible} onclick={() => visible = !visible}>
    {t(visible ? "aria_labels.auth_forms.hide_password" : "aria_labels.auth_forms.show_password")}
  </button>
  {#if error}<p role="alert" class="text-sm text-danger-primary">{error}</p>{/if}
  <button type="submit" class="rounded-md bg-accent-primary px-4 py-2 text-on-color disabled:bg-layer-1-selected disabled:text-disabled"
    disabled={busy || !valid}>
    {busy ? t("submitting") : t(setup ? "common.continue" : "auth.common.password.change_password.label.default")}
  </button>
</form>
