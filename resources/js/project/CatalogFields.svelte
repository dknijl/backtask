<script lang="ts">
  import { untrack } from "svelte";
  import { apiRequest, ApiValidationError } from "../auth/client";
  import { t } from "../surface";
  import { catalogChanges, parentLabels, stateGroups, type CatalogEntry, type CatalogKind } from "./catalog";
  let {
    kind,
    initialGroup="backlog",
    path,
    row,
    rows,
    saved,
    cancel,
  }: {
    kind: CatalogKind;
    initialGroup?:string;
    path: string;
    row?: CatalogEntry;
    rows: CatalogEntry[];
    saved: () => void;
    cancel: () => void;
  } = $props();
  const initial = untrack(() => row);
  let name = $state(initial?.name ?? "");
  let description = $state(initial?.description ?? "");
  let color = $state(initial ? (initial.color ?? "") : "#60646c");
  let group = $state(initial?.group ?? untrack(()=>initialGroup));
  let parent = $state(initial?.parent ?? "");
  let pending = $state(false),
    error = $state("");
  async function submit(event: SubmitEvent) {
    event.preventDefault();
    if (pending) return;
    pending = true;
    error = "";
    try {
      const data = {
        name: name.trim(),
        description,
        color,
        ...(kind === "states" ? { group } : { parent: parent || null }),
      };
      await apiRequest(
        "web",
        path + (row ? encodeURIComponent(row.id) + "/" : ""),
        row ? "PATCH" : "POST",
        catalogChanges(data, row)
      );
      saved();
    } catch (failure) {
      error = failure instanceof ApiValidationError ? failure.message : t("something_went_wrong_please_try_again");
    } finally {
      pending = false;
    }
  }
</script>
<form onsubmit={submit} aria-busy={pending} data-taxonomy-form>
  <label>{t("name")} <input name="name" required maxlength="255" bind:value={name} /></label>
  <label>{t("description")} <textarea name="description" bind:value={description}></textarea></label>
  <div class="color-controls">
    <label>{t("aria_labels.color_picker.open")} <input type="color" value={/^#[\da-f]{6}$/i.test(color) ? color : "#60646c"} oninput={e=>color=e.currentTarget.value} /></label>
    <label>{t("background_color")} <input name="color" required={kind === "states"} maxlength="255" bind:value={color}/></label>
  </div>
  {#if kind === "states"}
    <label>{t("common.state_group")} <select name="group" bind:value={group}>
      {#each stateGroups as key (key)}<option value={key}>{t("workspace_projects.state."+key)}</option>{/each}
    </select></label>
  {:else}
    <label>{t("common.parent")} <select name="parent" bind:value={parent}>
      <option value="">—</option>
      {#each parentLabels(rows,row?.id) as choice (choice.id)}<option value={choice.id}>{choice.name}</option>{/each}
    </select></label>
  {/if}
  {#if error}<p role="alert">{error}</p>{/if}
  <div class="actions">
    <button disabled={pending || !name.trim()}>{t(pending ? "saving" : row ? "save_changes" : "common.create")}</button>
    <button type="button" class="secondary" disabled={pending} onclick={cancel}>{t("cancel")}</button>
  </div>
</form>
