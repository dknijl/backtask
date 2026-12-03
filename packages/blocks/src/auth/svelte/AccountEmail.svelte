<script lang="ts">
  import { onMount, tick } from "svelte";
  import type { Readable } from "svelte/store";
  import { checkEmailValidity } from "@plane/utils";
  import type { AccountLabels, EmailOptions } from "./account";

  let { options }: { options: Readable<EmailOptions & AccountLabels> } = $props();
  const label = (key: string) => $options.t("account_settings.profile.change_email_modal." + key);
  let email = $state("");
  let code = $state("");
  let confirming = $state(false);
  let busy = $state(false);
  let error = $state("");
  let emailField: HTMLInputElement;
  let codeField = $state<HTMLInputElement>();
  const field = "mt-1 block w-full rounded-md border border-strong bg-surface-1 px-3 py-2.5 text-body-sm-regular text-primary";
  onMount(() => emailField.focus());

  async function save(event: SubmitEvent) {
    event.preventDefault();
    if (busy) return;
    error = "";
    if (!confirming && !checkEmailValidity(email.trim())) {
      error = label(email.trim() ? "form.email.errors.invalid" : "form.email.errors.required");
      emailField.focus();
      return;
    }
    if (confirming && !code.trim()) {
      error = label("form.code.errors.required");
      codeField?.focus();
      return;
    }
    busy = true;
    try {
      if (confirming) await $options.confirm(email.trim(), code.trim());
      else {
        await $options.requestCode(email.trim());
        confirming = true;
        await tick();
        codeField?.focus();
      }
    } catch (reason) {
      error = reason instanceof Error ? reason.message : label(confirming ? "form.code.errors.invalid" : "form.email.errors.validation_failed");
      (confirming ? codeField : emailField)?.focus();
    } finally {
      busy = false;
    }
  }
</script>

<form class="space-y-4" novalidate aria-busy={busy} onsubmit={save}>
  <label class="block text-body-sm-medium">{label("form.email.label")}
    <input class={field} name="email" type="email" autocomplete="email" bind:this={emailField} bind:value={email}
      readonly={confirming || busy} aria-invalid={!confirming && !!error} aria-describedby={!confirming && error ? "account-email-message" : undefined}
      placeholder={label("form.email.placeholder")} />
  </label>
  {#if confirming}
    <label class="block text-body-sm-medium">{label("form.code.label")}
      <input class={field} name="code" type="text" inputmode="numeric" autocomplete="one-time-code" bind:this={codeField}
        bind:value={code} readonly={busy} aria-invalid={!!error} aria-describedby="account-email-message" />
    </label>
  {/if}
  <div id="account-email-message" aria-live="polite">
    {#if error}<p role="alert" class="text-danger-primary">{error}</p>
    {:else if confirming}<p class="text-secondary">{label("form.code.helper_text")}</p>{/if}
  </div>
  <div class="flex justify-end gap-2">
    <button type="button" class="rounded border border-strong px-4 py-2" onclick={$options.cancel}>{label("actions.cancel")}</button>
    <button type="submit" class="rounded bg-accent-primary px-4 py-2 text-on-color disabled:bg-layer-1-selected disabled:text-disabled" disabled={busy}>
      {label(busy ? "states.sending" : confirming ? "actions.confirm" : "actions.continue")}
    </button>
  </div>
</form>
