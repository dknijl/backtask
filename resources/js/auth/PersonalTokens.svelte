<script lang="ts">
  import { apiRequest } from "./client";
  import { t } from "../surface";

  type Token = { id: string; label: string; expired_at: string | null; last_used: string | null; is_active: boolean };
  let dialog:HTMLDialogElement;
  const path = "/api/users/api-tokens/";
  const labelKey = "workspace_settings.settings.api_tokens.";
  let revision = $state(0), label = $state(""), expires = $state(""), issued = $state(""), issuedId = $state(""), confirm = $state("");
  let busy = $state(false), failed = $state(false);
  const rows = $derived.by((): Promise<Token[]> => {
    void revision;
    return apiRequest("web", path);
  });

  async function create(event: SubmitEvent) {
    event.preventDefault();
    if (busy) return;
    busy = true;
    failed = false;
    issued = "";
    try {
      const result = await apiRequest("web", path, "POST", { label, expired_at: expires ? new Date(expires).toISOString() : null });
      issued = result.token;
      issuedId = result.id;
      label = "";
      expires = "";
      revision++;
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
  async function revoke(id: string) {
    if (busy) return;
    busy = true;
    failed = false;
    try {
      await apiRequest("web", path + id + "/", "DELETE");
      if (issuedId === id) issued = "";
      confirm = "";
      revision++;
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
</script>
<svelte:head><title>{t(labelKey + "heading")} · Backtask</title></svelte:head>
<section class="settings-panel token-settings">
  <div class="settings-title"><div><h1>{t(labelKey+"heading")}</h1><p>{t(labelKey+"description")}</p></div>
  <button onclick={()=>{issued="";label="";expires="";failed=false;dialog.showModal()}}>{t(labelKey+"add_token")}</button></div>
<dialog class="member-dialog" bind:this={dialog}><header><h2>{t(labelKey+"create_token")}</h2><button class="secondary" aria-label={t("close")} onclick={()=>dialog.close()}>×</button></header>
{#if !issued}<form onsubmit={create}>
  <label>{t("name")} <input name="token_label" bind:value={label} required maxlength="255" /></label>
  <label>{t(labelKey + "columns.expires")} <input type="datetime-local" name="token_expiry" bind:value={expires} /></label>
  <button disabled={busy}>{t(labelKey + "create_token")}</button>
</form>
{:else}<label>{t("instance_settings.api_key")}<input name="issued_token" readonly value={issued} onclick={e=>e.currentTarget.select()}/></label><p>{t("workspace_settings.key_created")}</p>
<button onclick={()=>{issued="";dialog.close()}}>{t("common.done")}</button>{/if}
{#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}</dialog>
{#await rows}
  <p role="status">{t("loading")}</p>
{:then tokens}
  <ul class="token-list">{#each tokens as token (token.id)}
    <li class="settings-row">
      <strong>{token.label}</strong> · {token.is_active ? (token.expired_at ? new Date(token.expired_at).toLocaleDateString() : t(labelKey + "never_expires")) : t(labelKey + "expired")}
      <span>{t(labelKey+"columns.last_used")} · {token.last_used ? new Date(token.last_used).toLocaleString() : "—"}</span>
      {#if confirm === token.id}
        <p>{t(labelKey + "delete.description")}</p>
        <button disabled={busy} onclick={() => revoke(token.id)}>{t("confirm")}</button>
        <button onclick={() => confirm = ""}>{t("cancel")}</button>
      {:else}
        <button onclick={() => confirm = token.id}>{t("delete")}</button>
      {/if}
    </li>
  {:else}<li class="catalog-empty">{t("workspace_settings.empty_state.api_tokens.title")}</li>{/each}</ul>
{:catch}
  <p role="alert">{t("something_went_wrong_please_try_again")}</p>
  <button onclick={() => revision++}>{t("common.retry")}</button>
{/await}
{#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}

</section>
