<script lang="ts">
  import { t } from "../surface";
  import { apiRequest } from "./client";
  import SessionForm from "./SessionForm.svelte";
  let {
    guard,
    email,
    registration,
    next,
    onEdit,
  }: {
    guard: "web" | "space";
    email: string;
    registration: boolean;
    next: string | null;
    onEdit: () => void;
  } = $props();
  const prefix = $derived(guard === "space" ? "/auth/spaces/" : "/auth/");
  let sending = $state(false),
    failure = $state(false),
    cooldown = $state(5);
  let code = $state("");
  $effect(() => {
    if (cooldown === 0) return;
    const timer = setTimeout(() => cooldown--, 1000);
    return () => clearTimeout(timer);
  });
  async function resend() {
    if (sending || cooldown) return;
    sending = true;
    failure = false;
    try {
      await apiRequest(guard, prefix + "magic-generate/", "POST", { email });
      code = "";
      cooldown = 5;
    } catch {
      failure = true;
    } finally {
      sending = false;
    }
  }
</script>

<SessionForm {guard} action={prefix + (registration ? "magic-sign-up/" : "magic-sign-in/")} label={t("common.continue")}>
  <label>{t("email")} <input name="email" value={email} readonly /></label>
  <button type="button" class="toggle" onclick={onEdit}>{t("aria_labels.auth_forms.clear_email")}</button>
  {#if !next && registration && guard==="web"}<input type="hidden" name="next_path" value="/onboarding/"/>{/if}
  {#if next}<input type="hidden" name="next_path" value={next} />{/if}
  <label>{t("auth.common.unique_code.label")} <input id="member-code" name="code" inputmode="numeric" pattern={"[0-9]{8}"} autocomplete="one-time-code" bind:value={code} required /></label>
  <p>{t("auth.common.unique_code.paste_code")}</p>
  <button type="button" class="secondary" disabled={sending || cooldown > 0} onclick={resend}>
    {t(cooldown ? "auth.common.resend_in" : "common.resend", {seconds:cooldown})}
  </button>
  {#if failure}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
</SessionForm>
