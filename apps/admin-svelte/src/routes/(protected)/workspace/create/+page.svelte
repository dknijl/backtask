<script lang="ts">
  import { base } from "$app/paths";
  import { ORGANIZATION_SIZE, RESTRICTED_URLS } from "@plane/constants";
  import { InstanceWorkspaceService } from "@plane/services";
  import { t } from "$lib/i18n";
  let name = $state("");
  let slug = $state("");
  let customSlug = $state(false);
  let size = $state("");
  let pending = $state(false);
  let message = $state("");
  async function create(event: SubmitEvent) {
    event.preventDefault();
    if (pending) return;
    pending = true;
    message = "";
    try {
      const service = new InstanceWorkspaceService();
      if (RESTRICTED_URLS.includes(slug) || !(await service.slugCheck(slug)).status) {
        message = t("workspace_creation.errors.validation.url_already_taken");
        return;
      }
      await service.create({name, slug, organization_size: size});
      window.location.assign(base + "/workspace/");
    } catch { message = t("workspace_creation.toast.error.message"); }
    finally { pending = false; }
  }
</script>
<svelte:head><title>{t("create_workspace")} · Plane</title></svelte:head>
<h1 class="text-h5-semibold">{t("create_workspace")}</h1>
<form onsubmit={create} class="admin-fields">
  <fieldset disabled={pending} class="grid gap-4">
    <label>{t("workspace_creation.form.name.label")}
      <input bind:value={name} maxlength="80" required oninput={(e) => {
        if (!customSlug) slug = e.currentTarget.value.toLowerCase().trim().replace(/\s+/g,"-").replace(/[^a-z0-9_-]/g,"").slice(0,48);
      }} />
    </label>
    <label>{t("workspace_creation.form.url.label")}<input bind:value={slug} pattern="[a-z0-9_\-]+" maxlength="48" required oninput={() => customSlug = true} /></label>
    <label>{t("workspace_creation.form.organization_size.label")}
      <select bind:value={size} required><option value="">{t("workspace_creation.form.organization_size.placeholder")}</option>
        {#each ORGANIZATION_SIZE as option (option)}<option value={option}>{option === "Just myself" ? "1" : option}</option>{/each}
      </select>
    </label>
    <button class="primary-action">{t(pending ? "workspace_creation.button.loading" : "create_workspace")}</button>
  </fieldset>
</form>
<p role="status">{message}</p>
