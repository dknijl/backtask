<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  let { path, canToggle }: { path: string; canToggle: boolean } = $props();
  let revision = $state(0),
    toggling = $state(false),
    error = $state(false);
  const status = $derived.by((): Promise<{ subscribed: boolean }> => {
    void revision;
    return apiRequest("web", path);
  });
  async function toggle(value: boolean) {
    if (toggling) return;
    toggling = true;
    error = false;
    try {
      await apiRequest("web", path, value ? "DELETE" : "POST");
      revision++;
    } catch {
      error = true;
    } finally {
      toggling = false;
    }
  }
</script>
{#await status then value}<button type="button" class="issue-minor issue-subscribe" aria-pressed={value.subscribed} disabled={toggling || !canToggle} onclick={()=>toggle(value.subscribed)}>{t(value.subscribed?"common.actions.unsubscribe":"common.actions.subscribe")}</button>
{:catch}<button class="issue-minor" onclick={()=>revision++}>{t("common.retry")}</button>{/await}
{#if error}<span role="alert">{t("something_went_wrong_please_try_again")}</span>{/if}
