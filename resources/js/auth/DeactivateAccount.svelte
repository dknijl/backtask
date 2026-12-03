<script lang="ts">
  import { t } from "../surface";
  import { ApiValidationError, apiRequest } from "./client";
  let dialog = $state<HTMLDialogElement>(),
    busy = $state(false),
    error = $state("");
  async function deactivate() {
    if (busy) return;
    busy = true;
    error = "";
    try {
      await apiRequest("web", "/api/users/me/", "DELETE");
      location.replace("/");
    } catch (e) {
      error = e instanceof ApiValidationError ? e.message : t("something_went_wrong_please_try_again");
    } finally {
      busy = false;
    }
  }
</script>
<div class="settings-control"><div>{t("deactivate_account")}<small>{t("deactivate_account_description")}</small></div><button class="danger" onclick={()=>{error="";dialog?.showModal()}}>{t("deactivate_account")}</button></div>
<dialog class="profile-dialog" bind:this={dialog}><h2>{t("deactivate_your_account")}</h2><p>{t("deactivate_your_account_description")}</p>
{#if error}<p role="alert">{error}</p>{/if}
<div class="profile-actions"><button type="button" disabled={busy} onclick={()=>dialog?.close()}>{t("cancel")}</button><button class="danger" disabled={busy} onclick={deactivate}>{t(busy?"deactivating":"confirm")}</button></div></dialog>
