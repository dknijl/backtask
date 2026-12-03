<script lang="ts">
  import { apiRequest } from "./client";
  import { t } from "../surface";
  import AuthFrame from "./AuthFrame.svelte";
  let {
    standalone = false,
    currentRequired = true,
    email = "",
  }: { standalone?: boolean; currentRequired?: boolean; email?: string } = $props();
  let current = $state(""),
    password = $state(""),
    confirm = $state(""),
    visible = $state(false),
    pending = $state(false),
    status = $state("");
  const initializing = $derived(standalone || !currentRequired);
  const mismatch = $derived(confirm !== "" && password !== confirm);
  async function submit(e: SubmitEvent) {
    e.preventDefault();
    if (pending || mismatch) return;
    pending = true;
    try {
      await apiRequest(
        "web",
        "/auth/" + (initializing ? "set-password" : "change-password") + "/",
        "POST",
        initializing ? { password } : { new_password: password, old_password: current }
      );
      current = password = confirm = "";
      status = t("auth.common.password.toast.change_password.success.message");
      if (standalone) location.assign("/");
    } catch {
      status = t("auth.common.password.toast.change_password.error.message");
    } finally {
      pending = false;
    }
  }
</script>
{#snippet fields()}
  <h1>{t(standalone ? "auth.set_password.title" : "auth.common.password.change_password.label.default")}</h1>
  {#if standalone}<p>{t("auth.set_password.description")}</p>{/if}
  <form onsubmit={submit} class="account-fields">
    {#if standalone && email}<label>{t("email")}<input type="email" value={email} disabled/></label>{/if}
    {#if !standalone && currentRequired}<label>{t("auth.common.password.current_password.label")}<input name="old_password" type={visible?"text":"password"} bind:value={current} autocomplete="current-password" required></label>{/if}
    <label>{t("auth.common.password.new_password.label")}<input name="new_password" type={visible?"text":"password"} bind:value={password} autocomplete="new-password" minlength="8" required></label>
    <label>{t("auth.common.password.confirm_password.label")}<input name="confirm_password" type={visible?"text":"password"} bind:value={confirm} autocomplete="new-password" required aria-invalid={mismatch}></label>
    {#if mismatch}<p role="alert">{t("auth.common.password.errors.match")}</p>{/if}
    <button type="button" class="toggle" aria-pressed={visible} onclick={()=>visible=!visible}>{t(visible?"aria_labels.auth_forms.hide_password":"aria_labels.auth_forms.show_password")}</button>
    <button disabled={pending||mismatch}>{t(standalone?"auth.common.password.set_password":"auth.common.password.change_password.label.default")}</button>
    <p role="status">{status}</p>
  </form>
{/snippet}
{#if standalone}<AuthFrame guard="web">{@render fields()}</AuthFrame>{:else}{@render fields()}{/if}
