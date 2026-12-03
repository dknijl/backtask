<script lang="ts">
  import { API_BASE_URL } from "@plane/constants";
  import { page } from "$app/state";
  import { t } from "$lib/i18n";
  import type { PageProps } from "./$types";

  let { data }: PageProps = $props();
  let password = $state("");
  let confirmation = $state("");
  let visible = $state(false);
  let submitting = $state(false);
  let mismatch = $derived(data.setup && confirmation !== "" && confirmation !== password);
  let title = $derived(t(data.setup ? "instance_settings.setup" : "auth.instance_admin.title"));
  const authErrors = new Map([
    ["PASSWORD_TOO_WEAK", "auth.sign_up.errors.password.strength"],
    ["INVALID_ADMIN_EMAIL", "auth.common.email.errors.invalid"],
  ]);
  let errorKey = $derived(authErrors.get(page.url.searchParams.get("error_message") ?? "") ?? "something_went_wrong_please_try_again");
  function submit(event: SubmitEvent) {
    if (mismatch || submitting) event.preventDefault();
    else submitting = true;
  }
</script>

<svelte:head><title>{title} · Plane</title></svelte:head>
<main class="mx-auto flex min-h-dvh max-w-md flex-col justify-center gap-5 p-6">
  <h1 class="text-h4-semibold">{title}</h1>
  {#if !data.setup}<p class="text-secondary">{t("auth.instance_admin.description")}</p>{/if}
  {#if page.url.searchParams.has("error_code") || page.url.searchParams.has("error_message")}
    <p role="alert">{t(errorKey)}</p>
  {/if}
  <form class="admin-fields" method="POST" action={API_BASE_URL + "/api/instances/admins/" + (data.setup ? "sign-up/" : "sign-in/")} onsubmit={submit}>
    <input type="hidden" name="csrfmiddlewaretoken" value={data.csrf} />
    {#if data.setup}
      <label>{t("first_name")}<input name="first_name" autocomplete="given-name" value={page.url.searchParams.get("first_name") ?? ""} required /></label>
      <label>{t("last_name")}<input name="last_name" autocomplete="family-name" value={page.url.searchParams.get("last_name") ?? ""} required /></label>
      <label>{t("instance_settings.company")}<input name="company_name" autocomplete="organization" value={page.url.searchParams.get("company_name") ?? ""} required /></label>
    {/if}
    <label>{t("email")}<input name="email" type="email" autocomplete="username" value={page.url.searchParams.get("email") ?? ""} required /></label>
    <label>{t("password")}<input name="password" type={visible ? "text" : "password"} autocomplete={data.setup ? "new-password" : "current-password"} minlength={data.setup ? 8 : undefined} bind:value={password} required /></label>
    <button type="button" aria-pressed={visible} class="w-fit text-accent-primary" onclick={() => visible = !visible}>{t(visible ? "aria_labels.auth_forms.hide_password" : "aria_labels.auth_forms.show_password")}</button>
    {#if data.setup}
      <label>{t("auth.common.password.confirm_password.label")}<input type={visible ? "text" : "password"} autocomplete="new-password" bind:value={confirmation} required /></label>
      {#if mismatch}<p role="alert">{t("auth.common.password.errors.match")}</p>{/if}
    {/if}
    <button class="primary-action" type="submit" disabled={mismatch || submitting}>
      {t(submitting ? "submitting" : data.setup ? "auth.common.create_account" : "auth.common.login")}
    </button>
  </form>
</main>
