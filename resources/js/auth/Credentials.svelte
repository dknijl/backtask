<script lang="ts">
  import { t } from "../surface";
  import type { Guard } from "./client";
  import { invitationForSignup } from "../workspace/invitation-link";
  import SessionForm from "./SessionForm.svelte";

  let {
    guard,
    setup = false,
    registration = false,
    checkedEmail,
    smtp = false,
    onEdit,
  }: {
    guard: Guard;
    smtp?: boolean;
    setup?: boolean;
    registration?: boolean;
    checkedEmail?: string;
    onEdit?: () => void;
  } = $props();
  const query = new URLSearchParams(window.location.search);
  const invitation = $derived(guard === "web" && registration ? invitationForSignup(query.get("next_path")) : null);
  let password = $state("");
  let confirmation = $state("");
  let visible = $state(false),
    smtpError = $state(false);
  const creating = $derived(setup || registration);
  const mismatch = $derived(creating && confirmation !== "" && confirmation !== password);
  const title = $derived(
    setup
      ? t("instance_settings.setup")
      : guard === "admin"
        ? t("auth.instance_admin.title")
        : t(registration ? "auth.common.create_account" : "auth.common.login")
  );
  const prefix = $derived(
    guard === "admin" ? "/api/instances/admins/" : guard === "space" ? "/auth/spaces/" : "/auth/"
  );
  const errors: Record<string, string> = {
    PASSWORD_TOO_WEAK: "auth.sign_up.errors.password.strength",
    INVALID_ADMIN_EMAIL: "auth.common.email.errors.invalid",
    INVALID_EMAIL: "auth.common.email.errors.invalid",
  };
</script>
<svelte:head><title>{title} · Plane</title></svelte:head>
{#if guard === "admin"}<h1 class="text-h4-semibold">{title}</h1>{#if !setup}<p class="text-secondary">{t("auth.instance_admin.description")}</p>{/if}{/if}
{#if guard === "admin" && (query.has("error_code") || query.has("error_message"))}
  <p role="alert">{t(errors[query.get("error_message") ?? ""] ?? "something_went_wrong_please_try_again")}</p>
{/if}
<SessionForm {guard} action={prefix + (creating ? "sign-up/" : "sign-in/")} label={t(guard==="admin" ? creating ? "auth.common.create_account" : "auth.common.login" : creating||smtp ? "common.continue" : "common.go_to_workspace")} disabled={mismatch}>
  {#if invitation}
    <input type="hidden" name="invitation_id" value={invitation.id} />
    <input type="hidden" name="invitation_token" value={invitation.token} />
  {/if}
  {#if setup}
    <label>{t("first_name")} <input name="first_name" autocomplete="given-name" required value={query.get("first_name") ?? ""} /></label>
    <label>{t("last_name")} <input name="last_name" autocomplete="family-name" required value={query.get("last_name") ?? ""} /></label>
    <label>{t("instance_settings.company")} <input name="company_name" autocomplete="organization" required value={query.get("company_name") ?? ""} /></label>
  {/if}
  {#if guard === "web" && registration && !query.get("next_path")}<input type="hidden" name="next_path" value="/onboarding/"/>{/if}
  {#if guard !== "admin" && query.get("next_path")}
    <input type="hidden" name="next_path" value={query.get("next_path")} />
  {/if}
  <label>{t("email")} <input id="member-email" name="email" type="email" required autocomplete="username" value={checkedEmail ?? query.get("email") ?? ""} readonly={checkedEmail !== undefined} /></label>
  {#if onEdit}<button type="button" class="toggle" onclick={onEdit}>{t("aria_labels.auth_forms.clear_email")}</button>{/if}
  <label>{t("password")} <input id="member-password" name="password" type={visible ? "text" : "password"} required autocomplete={creating ? "new-password" : "current-password"} minlength={creating ? 8 : undefined} bind:value={password} /></label>
  {#if guard === "admin"}<button type="button" class="w-fit text-accent-primary" aria-pressed={visible} onclick={() => visible = !visible}>{t(visible ? "aria_labels.auth_forms.hide_password" : "aria_labels.auth_forms.show_password")}</button>{/if}
  {#if creating}
    <label>{t("auth.common.password.confirm_password.label")} <input type={visible ? "text" : "password"} required autocomplete="new-password" aria-invalid={mismatch} aria-describedby={mismatch ? "password-mismatch" : undefined} bind:value={confirmation} /></label>
    {#if mismatch}<p id="password-mismatch" role="alert">{t("auth.common.password.errors.match")}</p>{/if}
  {/if}
  {#if guard !== "admin"}<button type="button" class="toggle" aria-pressed={visible} onclick={() => visible = !visible}>
    {t(visible ? "aria_labels.auth_forms.hide_password" : "aria_labels.auth_forms.show_password")}
  </button>{/if}
  {#if guard!=="admin" && !registration}
    {#if smtp}<a href={(guard === "space" ? location.pathname.replace(/\/$/, "") : "") + "/accounts/forgot-password/?" + new URLSearchParams({email:checkedEmail ?? ""})}>{t("auth.common.forgot_password")}</a>
    {:else}<button type="button" class="toggle" onclick={()=>smtpError=true}>{t("auth.common.forgot_password")}</button>{/if}
    {#if smtpError}<p role="alert">{t("auth.forgot_password.errors.smtp_not_enabled")}</p>{/if}
  {/if}
</SessionForm>
