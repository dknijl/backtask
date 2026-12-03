<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  let {
    path,
    members,
    manage,
  }: {
    path: string;
    members: { role: number; member: { id: string; display_name: string; email?: string } }[];
    manage: boolean;
  } = $props();
  let busy = $state(false),
    error = $state(false),
    revision = $state(0);
  const project = $derived.by(() => {
    void revision;
    return apiRequest("web", path);
  });
  const fields = [
    ["project_lead", "Project Lead", "Select the project lead for the project."],
    ["default_assignee", "Default Assignee", "Select the default assignee for the project."],
  ] as const;
  async function save(key: string, value: string | null | boolean) {
    if (busy) return;
    busy = true;
    error = false;
    try {
      await apiRequest("web", path, "PATCH", { [key]: value });
    } catch {
      error = true;
    } finally {
      busy = false;
      revision++;
    }
  }
</script>
{#await project then data}
  <div class="roster-defaults">{#each fields as [key,title,description]}<label><span><b>{title}</b><small>{description}</small></span>
    <select disabled={!manage||busy} value={data[key]??""} onchange={e=>save(key,e.currentTarget.value||null)}><option value="">{t("common.none")}</option>
      {#each members.filter(row=>key!=="project_lead"||row.role>=15) as row (row.member.id)}<option value={row.member.id}>{row.member.display_name||row.member.email}</option>{/each}</select></label>{/each}
    <div><span><b>Guest access</b><small>This will allow guests to have view access to all the project work items.</small></span>
      <button type="button" role="switch" aria-label="Guest access" aria-checked={!!data.guest_view_all_features} disabled={!manage||busy} onclick={()=>save("guest_view_all_features",!data.guest_view_all_features)}><i></i></button></div></div>
{:catch}<p role="alert">{t("instance_settings.load_error")}</p>{/await}
{#if error}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
