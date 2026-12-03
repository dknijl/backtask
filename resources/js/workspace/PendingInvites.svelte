<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  let { path, revision, revoked }: { path: string; revision: number; revoked: (id: string) => void } = $props();
  type Invitation = { id: string; email: string; role: number };
  let open = $state(true),
    confirming = $state(""),
    busy = $state(false),
    failed = $state(false),
    retry = $state(0);
  const invitations = $derived.by((): Promise<Invitation[]> | undefined => {
    void revision;
    void retry;
    return open ? apiRequest("web", path) : undefined;
  });
  async function remove(id: string) {
    if (busy) return;
    busy = true;
    failed = false;
    try {
      await apiRequest("web", path + encodeURIComponent(id) + "/", "DELETE");
      confirming = "";
      revoked(id);
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
</script>
<details class="pending-roster" open ontoggle={event=>{open=event.currentTarget.open; confirming="";}}>
  <summary>{t("workspace_settings.settings.members.pending_invites")}</summary>
  {#if invitations}
    {#await invitations}<p role="status">{t("loading")}</p>
    {:then rows}
      {#if !rows.length}<p>{t("no_pending_invites")}</p>{/if}
      <ul>{#each rows as row (row.id)}<li>
        <span class="people-avatar">{row.email[0]?.toUpperCase()}</span> {row.email}<small>{t("common.pending")}</small><span>{t("role_details."+({20:"admin",15:"member",5:"guest"}[row.role]||"guest")+".title")}</span>
        {#if confirming === row.id}
          <button type="button" disabled={busy} onclick={()=>remove(row.id)}>{t("confirm")}</button>
          <button type="button" class="secondary" disabled={busy} onclick={()=>confirming=""}>{t("cancel")}</button>
        {:else}<button type="button" class="secondary" onclick={()=>confirming=row.id}>{t("remove")}</button>{/if}
      </li>{/each}</ul>
    {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>
      <button onclick={()=>retry++}>{t("common.retry")}</button>
    {/await}
  {/if}
  {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
</details>
