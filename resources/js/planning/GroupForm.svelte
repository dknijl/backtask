<script lang="ts">
  import { untrack } from "svelte";
  import { selectionChanged } from "../project/catalog";
  import type { IssueMember } from "../issues/presentation";
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  import { moduleStatuses, groupStatus, type Kind, type Group } from "./presentation";
  let { path, kind, group, saved }: { path: string; kind: Kind; group?: Group; saved: () => void } = $props();
  let name = $state(untrack(() => group?.name ?? "")),
    description = $state(untrack(() => group?.description ?? ""));
  let start = $state(untrack(() => group?.start_date?.slice(0, 10) ?? "")),
    end = $state(untrack(() => (group?.end_date ?? group?.target_date)?.slice(0, 10) ?? ""));
  let status = $state(untrack(() => group?.status ?? "backlog")),
    busy = $state(false),
    error = $state(false);
  const members=$derived(kind==="modules"?apiRequest("web",path.split("/modules/")[0]+"/members/") as Promise<IssueMember[]>:undefined);
  let lead=$state(untrack(()=>group?.lead_id??"")),selected=$state<string[]>(untrack(()=>[...(group?.member_ids??[])]));
  async function submit(event: SubmitEvent) {
    event.preventDefault();
    if (busy) return;
    busy = true;
    error = false;
    try {
      const data: Record<string, unknown> = { name, description };
      if (!group || group.start_date?.slice(0, 10) !== (start || undefined)) data.start_date = start || null;
      const endField = kind === "cycles" ? "end_date" : "target_date";
      if (!group || group[endField]?.slice(0, 10) !== (end || undefined)) data[endField] = end || null;
      if (kind === "modules"){
        data.status=status;
        if(lead!==(group?.lead_id??""))data.lead_id=lead||null;
        if(selectionChanged(selected,group?.member_ids??[]))data.member_ids=selected;
      }
      await apiRequest("web", path, group ? "PATCH" : "POST", data);
      saved();
    } catch {
      error = true;
    } finally {
      busy = false;
    }
  }
</script>
<form onsubmit={submit} aria-busy={busy}>
  <label>{t("name")}<input required maxlength="255" name="name" bind:value={name} /></label>
  <label>{t("description")}<textarea name="description" rows="4" bind:value={description}></textarea></label>
  <div class="project-fields">
    <label>{t("start_date")}<input type="date" name="start_date" bind:value={start} max={end||undefined}/></label>
    <label>{t(kind==="cycles"?"project_cycles.end_date":"target_date")}<input type="date" name="end_date" bind:value={end} min={start||undefined}/></label>
  </div>
  {#if kind==="modules"}<label>{t("common.status")}<select name="status" bind:value={status}>
    {#each moduleStatuses as value}<option {value}>{t(groupStatus(kind,value))}</option>{/each}</select></label>{/if}
  {#if members}{#await members then roster}
    <label>{t("lead")}<select name="lead_id" bind:value={lead}><option value="">{t("none")}</option>{#each roster as row}<option value={row.member.id}>{row.member.display_name}</option>{/each}</select></label>
    <label>{t("members")}<select multiple name="member_ids" bind:value={selected}>{#each roster as row}<option value={row.member.id}>{row.member.display_name}</option>{/each}</select></label>
  {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}{/if}
  {#if error}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
  <button class="project-primary" type="submit" disabled={busy}>{t(busy?"saving":group?"save_changes":"common.create")}</button>
</form>
