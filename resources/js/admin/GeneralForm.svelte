<script lang="ts">
  import { t } from "../surface";
  import { untrack } from "svelte";
  import { adminRequest } from "./configuration";
  interface GeneralSettings {
    instance: { instance_name: string; instance_id: string };
    contactEmail: string;
  }

  let { settings }: { settings: GeneralSettings } = $props();
  const initial = untrack(() => settings.instance);
  let savedName = $state(initial.instance_name ?? "");
  let name = $state(initial.instance_name ?? "");
  let dirty = $derived(name !== savedName);
  let pending = $state(false);
  let feedback = $state<"success" | "error" | null>(null);

  async function save(event: SubmitEvent) {
    event.preventDefault();
    if (!dirty || pending) return;
    pending = true;
    feedback = null;
    try {
      const updated = await adminRequest("/api/instances/", "PATCH", { instance_name: name });
      name = savedName = updated.instance_name ?? "";
      feedback = "success";
    } catch {
      feedback = "error";
    } finally {
      pending = false;
    }
  }
</script>

<div class="space-y-1 border-b border-subtle pb-4">
  <h1 class="text-h5-semibold">{t("general_settings")}</h1>
</div>

<form onsubmit={save} oninput={() => (feedback = null)} class="space-y-8">
  <section class="space-y-4">
    <h2 class="text-body-md-medium">{t("instance_settings.details")}</h2>
    <div class="grid grid-cols-1 gap-8 md:grid-cols-2 lg:grid-cols-3">
      <label>{t("instance_settings.name")} <span aria-hidden="true">*</span>
        <input required bind:value={name} disabled={pending} placeholder={t("instance_settings.name")} />
      </label>
      <label>{t("email")} <input type="email" value={settings.contactEmail} disabled /></label>
      <label>{t("instance_settings.id")} <input value={settings.instance.instance_id} disabled /></label>
    </div>
  </section>
  <div class="flex flex-wrap items-center gap-3">
    <button type="submit" disabled={!dirty || pending} class="rounded-md bg-accent-primary px-3 py-1.5 text-body-sm-medium text-on-color enabled:hover:bg-accent-primary-hover disabled:bg-layer-1-selected disabled:text-disabled">
      {pending ? t("saving") : t("save_changes")}
    </button>
    <span role="status" class="text-body-sm-regular">{feedback === "success" ? t("instance_settings.saved") : ""}</span>
    {#if feedback === "error"}<p role="alert" class="text-body-sm-regular text-danger-primary">{t("something_went_wrong_please_try_again")}</p>{/if}
  </div>
</form>

<style>
  label { font-size: 0.875rem; font-weight: 500; }
  label input {
    display: block; width: 100%; min-width: 0; margin-top: 0.375rem; padding: 0.5rem 0.75rem;
    border: 1px solid var(--border-subtle); border-radius: 0.375rem; background: var(--bg-surface-1);
  }
  label input:disabled { background: var(--bg-layer-1); color: var(--txt-tertiary); }
</style>
