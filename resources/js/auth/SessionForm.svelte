<script lang="ts">
  import { tick } from "svelte";
  import { getCsrfToken, type Guard } from "./client";
  import { t } from "../surface";

  let {
    guard,
    action,
    children,
    label,
    disabled = false,
  }: {
    guard: Guard;
    action: string;
    children?: import("svelte").Snippet;
    label: string;
    disabled?: boolean;
  } = $props();

  let token = $state("");
  let busy = $state(false);
  let failed = $state(false);

  async function submit(event: SubmitEvent) {
    event.preventDefault();
    if (busy || disabled) return;
    const form = event.currentTarget as HTMLFormElement;
    busy = true;
    failed = false;
    try {
      token = await getCsrfToken(guard);
      await tick();
      if (form.isConnected) form.submit();
    } catch {
      failed = true;
      busy = false;
    }
  }
</script>

<form class:admin-fields={guard === "admin" && !action.endsWith("/sign-out/")} method="POST" {action} onsubmit={submit} aria-busy={busy}>
  <input type="hidden" name="csrfmiddlewaretoken" value={token} />
  {@render children?.()}
  {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
  <button class:primary-action={guard === "admin" && !action.endsWith("/sign-out/")} type="submit" disabled={disabled || busy}>{busy ? t("submitting") : label}</button>
</form>
