<script lang="ts">
  import { untrack } from "svelte";
  import { adminRequest, saveConfiguration, type Field, type Values } from "./configuration";
  import { t } from "../surface";

  let { config, fields, smtp = false }: { config: Values; fields: Field[]; smtp?: boolean } = $props();
  let saved = $state(untrack(() => ({ ...config })));
  let draft = $state(untrack(() => ({ ...config })));
  let enabled = $derived(draft.ENABLE_SMTP === "1");
  let security = $derived(draft.EMAIL_USE_TLS === "1" ? "TLS" : draft.EMAIL_USE_SSL === "1" ? "SSL" : "");
  let dirty = $derived(Object.entries(draft).some(([key, value]) => value !== saved[key as keyof Values]));
  let pending = $state(false);
  let message = $state("");
  let receiver = $state("");

  async function save(event: SubmitEvent) {
    event.preventDefault();
    if (pending || !dirty) return;
    pending = true;
    message = "";
    try {
      if (smtp && !enabled) {
        await adminRequest("/api/instances/configurations/disable-email-feature/", "DELETE");
        for (const field of fields) draft[field.key] = "";
      } else {
        const changes: Values = {};
        for (const key of Object.keys(draft) as (keyof Values)[]) {
          if (draft[key] !== saved[key]) changes[key] = draft[key];
        }
        Object.assign(draft, await saveConfiguration(changes));
      }
      saved = { ...draft };
      message = t("instance_settings.saved");
    } catch {
      message = t("something_went_wrong_please_try_again");
    } finally {
      pending = false;
    }
  }

  async function testEmail(event: SubmitEvent) {
    event.preventDefault();
    if (pending) return;
    pending = true;
    try {
      await adminRequest("/api/instances/email-credentials-check/", "POST", { receiver_email: receiver });
      message = t("success");
    } catch {
      message = t("something_went_wrong_please_try_again");
    } finally {
      pending = false;
    }
  }
</script>

<form class="admin-fields" onsubmit={save} oninput={() => message = ""}>
  <fieldset disabled={pending} class="grid gap-4">
    {#if smtp}
      <label><input type="checkbox" checked={enabled} onchange={(e) => draft.ENABLE_SMTP = e.currentTarget.checked ? "1" : "0"} /> SMTP</label>
    {/if}
    {#if !smtp || enabled}
      {#each fields as field (field.key)}
        {#if field.type === "checkbox"}
          <label><input type="checkbox" checked={draft[field.key] === "1"} onchange={(e) => draft[field.key] = e.currentTarget.checked ? "1" : "0"} /> {t(field.label)}</label>
        {:else}
          <label>{t(field.label)}
            <input type={field.type ?? "text"} required={field.required} value={draft[field.key] ?? ""}
              min={field.type === "number" ? 1 : undefined} max={field.type === "number" ? 65535 : undefined}
              autocomplete={field.type === "password" ? "new-password" : "off"}
              oninput={(e) => draft[field.key] = e.currentTarget.value} />
          </label>
        {/if}
      {/each}
      {#if smtp}
        <label>{t("security")}
          <select value={security} onchange={(e) => {
            draft.EMAIL_USE_TLS = e.currentTarget.value === "TLS" ? "1" : "0";
            draft.EMAIL_USE_SSL = e.currentTarget.value === "SSL" ? "1" : "0";
          }}>
            <option value="">{t("common.disabled")}</option><option>TLS</option><option>SSL</option>
          </select>
        </label>
      {/if}
    {/if}
    <button class="primary-action" disabled={!dirty || pending}>{t(pending ? "saving" : "save_changes")}</button>
  </fieldset>
</form>
{#if smtp && enabled && saved.ENABLE_SMTP === "1"}
  <form class="admin-fields border-t border-subtle pt-4" onsubmit={testEmail}>
    <label>{t("email")}<input type="email" bind:value={receiver} required /></label>
    <button class="primary-action" disabled={dirty || pending}>{t("instance_settings.test_email")}</button>
  </form>
{/if}
<p role="status">{message}</p>
