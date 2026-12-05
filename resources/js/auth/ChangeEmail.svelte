<script lang="ts">
  import { apiRequest } from "./client";
  import { t } from "../surface";
  let dialog = $state<HTMLDialogElement>(),
    email = $state(""),
    code = $state(""),
    sent = $state(false),
    busy = $state(false),
    error = $state("");
  async function submit(e: SubmitEvent) {
    e.preventDefault();
    if (busy) return;
    busy = true;
    error = "";
    try {
      if (sent) {
        await apiRequest("web", "/api/users/me/email/", "PATCH", { email, code });
        // Changing the email address revokes the current member session.
        location.replace("/sign-in/?" + new URLSearchParams({email, next_path: location.pathname}));
      } else {
        await apiRequest("web", "/api/users/me/email/generate-code/", "POST", { email });
        sent = true;
      }
    } catch {
      error = t("something_went_wrong_please_try_again");
    } finally {
      busy = false;
    }
  }
</script>
<button class="settings-link" type="button" onclick={()=>{email="";code="";sent=false;error="";dialog?.showModal()}}>{t("account_settings.profile.change_email_modal.title")}</button>
<dialog class="profile-dialog" bind:this={dialog}><h2>{t("account_settings.profile.change_email_modal.title")}</h2>
<form onsubmit={submit}><label>{t("email")}<input type="email" required bind:value={email} readonly={sent}/></label>
{#if sent}<label>{t("auth.common.unique_code.label")}<input autocomplete="one-time-code" name="code" required bind:value={code}/></label>{/if}
<div class="profile-actions"><button disabled={busy}>{t(sent?"save_changes":"common.continue")}</button><button type="button" onclick={()=>dialog?.close()}>{t("cancel")}</button></div>
{#if error}<p role="alert">{error}</p>{/if}</form></dialog>
