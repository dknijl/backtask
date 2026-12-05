<script lang="ts">
  import { sessionErrorMessage } from "./retry-step";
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

  let busy = $state(false);
  let error = $state("");

  async function submit(event: SubmitEvent) {
    event.preventDefault();
    if (busy || disabled) return;
    const form = event.currentTarget as HTMLFormElement;
    busy = true;
    error = "";
    try {
      const body = new FormData(form);
      const csrf = await getCsrfToken(guard);
      if (!form.isConnected) return;
      const response = await fetch(form.action, {
        method: "POST", body, credentials: "same-origin", redirect: "error",
        headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest", "X-CSRF-TOKEN": csrf },
      });
      const result = await response.json();
      if (!form.isConnected) return;
      if (!response.ok) {
        error = sessionErrorMessage(result.error_message, String(result.error_code), t);
        return;
      }
      if (typeof result.redirect !== "string" || !result.redirect) throw new Error("Missing redirect");
      location.assign(result.redirect);
    } catch {
      error = t("something_went_wrong_please_try_again");
    } finally {
      busy = false;
    }
  }
</script>

<form class:admin-fields={guard === "admin" && !action.endsWith("/sign-out/")} method="POST" {action} onsubmit={submit} aria-busy={busy}>
  {@render children?.()}
  {#if error}<p role="alert">{error}</p>{/if}
  <button class:primary-action={guard === "admin" && !action.endsWith("/sign-out/")} type="submit" disabled={disabled || busy}>{busy ? t("submitting") : label}</button>
</form>
