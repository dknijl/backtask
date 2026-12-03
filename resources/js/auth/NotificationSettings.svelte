<script lang="ts">
  import { apiRequest } from "./client";
  import { t } from "../surface";
  const base = "/api/users/me/notification-preferences/";
  const fields = {
    property_change: "property_changes",
    state_change: "state_change",
    issue_completed: "issue_completed",
    comment: "comments",
    mention: "mentions",
  };
  let revision = $state(0),
    pending = $state(false),
    status = $state("");
  const data = $derived.by(() => {
    void revision;
    return apiRequest("web", base);
  });
  async function save(key: string, value: boolean|number) {
    pending = true;
    try {
      await apiRequest("web", base, "PATCH", { [key]: value });
      revision++;
      status = t("email_notification_setting_updated_successfully");
    } catch {
      status = t("failed_to_update_email_notification_setting");
    } finally {
      pending = false;
    }
  }
</script>
<h1>{t("account_settings.notifications.heading")}</h1><p>{t("account_settings.notifications.description")}</p>
{#await data then prefs}
<div class="settings-control"><label for="digest-frequency">メールの配信頻度</label>
  <select id="digest-frequency" value={prefs.digest_minutes} disabled={pending} onchange={e=>save("digest_minutes",Number(e.currentTarget.value))}>
    <option value={5}>5分ごと</option><option value={60}>1時間ごと</option><option value={1440}>1日ごと（UTC）</option>
  </select></div>
{#each Object.entries(fields) as [key,label]}
  <div class="settings-control"><div>{t(label)}<small>{t(label+"_description")}</small></div>
    <button class="setting-switch" type="button" role="switch" aria-label={t(label)} aria-checked={!!prefs[key]} disabled={pending} onclick={()=>save(key,!prefs[key])}><span></span></button>
  </div>
{/each}
{:catch}<p role="alert">{t("instance_settings.load_error")}</p><button onclick={()=>revision++}>{t("common.retry")}</button>{/await}<p role="status">{status}</p>

<p><a href="/settings/profile/general/">{t("account_settings.profile.change_email_modal.title")}</a></p>
