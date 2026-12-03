<script lang="ts">
  import DeactivateAccount from "./DeactivateAccount.svelte";
  import ProfileImage from "./ProfileImage.svelte";
  import ChangeEmail from "./ChangeEmail.svelte";
  import { untrack } from "svelte";
  import { t } from "../surface";
  import { apiRequest, type Account } from "./client";

  let { user }: { user: Account } = $props();
  const seed = untrack(() => user);
  let firstName = $state(seed.first_name ?? ""),
    lastName = $state(seed.last_name ?? "");
  let displayName = $state(seed.display_name ?? "");
  let busy = $state(false),
    failed = $state(false),
    saved = $state(false);
  async function save(event: SubmitEvent) {
    event.preventDefault();
    if (busy) return;
    busy = true;
    saved = false;
    failed = false;
    try {
      await apiRequest("web", "/api/users/me/", "PATCH", {
        first_name: firstName,
        last_name: lastName,
        display_name: displayName,
      });
      saved = true;
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
</script>
<ProfileImage {user}/>
<form class="profile-name-form" onsubmit={save} aria-busy={busy}>
  <label><span>{t("first_name")} <span class="required" aria-hidden="true">*</span></span> <input required placeholder="Enter your first name" name="first_name" autocomplete="given-name" maxlength="50" bind:value={firstName}/></label>
  <label>{t("last_name")} <input placeholder="Enter your last name" name="last_name" autocomplete="family-name" maxlength="50" bind:value={lastName}/></label>
  <label><span>{t("display_name")} <span class="required" aria-hidden="true">*</span></span> <input name="display_name" required maxlength="50" bind:value={displayName}/></label>
  <label><span>{t("email")} <span class="required" aria-hidden="true">*</span></span> <input type="email" name="email" disabled value={user.email}/></label>
  {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
  {#if saved}<p role="status">{t("success")}</p>{/if}
  <button disabled={busy}>{t(busy ? "saving" : "save_changes")}</button>
</form>
{#await apiRequest("web","/api/instances/") then instance}{#if instance.config.is_smtp_configured}<ChangeEmail/>{/if}{/await}

<DeactivateAccount/>
