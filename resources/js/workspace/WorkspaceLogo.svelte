<script lang="ts">
  import WorkspaceGeneral from "./WorkspaceGeneral.svelte";
  import { apiRequest } from "../auth/client";
  import { AssetUpload } from "../assets/upload";
  import { t } from "../surface";

  type Workspace = { organization_size?:string; timezone:string; name: string; slug: string; role: number; logo_asset: string | null; logo_url: string | null };
  let { slug, role }: { slug: string; role: number } = $props();
  const assets = $derived("/api/assets/v2/workspaces/" + encodeURIComponent(slug) + "/");
  let revision = $state(0);
  const settings = $derived("/api/workspaces/" + encodeURIComponent(slug) + "/");
  const workspace = $derived.by((): Promise<Workspace> => {
    void revision;
    return apiRequest("web", settings);
  });
  let selected = $state<FileList>(),
    busy = $state(false),
    failed = $state(false),
    removing = $state(false);
  let upload: AssetUpload | undefined;

  async function save(event: SubmitEvent) {
    event.preventDefault();
    if (busy || !selected?.length) return;
    upload ??= new AssetUpload(assets, { entity_type: "WORKSPACE_LOGO" }, selected[0]);
    busy = true;
    failed = false;
    try {
      await upload.submit();
      selected = new DataTransfer().files;
      upload = undefined;
      removing = false;
      revision++;
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }

  async function remove(row: Workspace) {
    if (busy || !row.logo_url) return;
    busy = true;
    failed = false;
    try {
      if (row.logo_asset) {
        await apiRequest("web", assets + encodeURIComponent(row.logo_asset) + "/", "DELETE");
      } else {
        await apiRequest("web", settings, "PATCH", { logo: "" });
      }
      removing = false;
      revision++;
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
</script>

<svelte:head><title>{t("workspace_settings.label")} · Backtask</title></svelte:head>
<div class="settings-panel workspace-profile">
{#await workspace}
  <p role="status">{t("loading")}</p>
{:then row}
  <section aria-label={t("workspace_logo")}>

    {#if row.logo_url}
      <img class="workspace-logo" src={row.logo_url} alt={t("workspace_logo")} width="54" height="54" referrerpolicy="no-referrer"/>
    {:else}
      <span class="workspace-initial" aria-label={row.name}>{[...row.name][0]}</span>
    {/if}
    <div class="workspace-identity"><h1>{row.name}</h1><span>{location.host}/{slug}</span></div>
    {#if role === 20 && row.role === 20}
      <form onsubmit={save} aria-busy={busy}>
        <label>{t(row.logo_url ? "workspace_settings.settings.general.edit_logo" : "workspace_settings.settings.general.upload_logo")}
          <input type="file" name="workspace_logo" accept="image/png,image/jpeg,image/webp,image/gif" required disabled={busy}
            bind:files={selected} onchange={()=>{upload=undefined;failed=false;removing=false;}} />
        </label>
        <button type="submit" disabled={busy || !selected?.length}>{t(busy ? "saving" : "save_changes")}</button>
      </form>
      {#if row.logo_url}
        {#if removing}
          <p>{t("remove")} · {t("workspace_logo")}</p>
          <div class="actions">
            <button disabled={busy} onclick={()=>remove(row)}>{t("confirm")}</button>
            <button class="secondary" disabled={busy} onclick={()=>removing=false}>{t("cancel")}</button>
          </div>
        {:else}
          <button class="secondary" disabled={busy} onclick={()=>removing=true}>{t("remove")}</button>
        {/if}
      {/if}
      {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
    {/if}
  </section>
  <WorkspaceGeneral {row} manage={role===20 && row.role===20} path={settings} saved={()=>revision++}/>
{:catch}
  <p role="alert">{t("something_went_wrong_please_try_again")}</p>
  <button onclick={()=>revision++}>{t("common.retry")}</button>
{/await}
</div>
