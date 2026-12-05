<script lang="ts">
  import { apiRequest, type Account } from "./client";
  import ThemePreferences from "./ThemePreferences.svelte";
  import { changeLanguage, t } from "../surface";
  import { SUPPORTED_LANGUAGES } from "../i18n/constants/language";
  let { user }: { user: Account } = $props();
  let status = $state(""),
    busy = $state(false),
    reload = $state(0);
  let retry = $state<{ field: string; value: string }>();
  const preferences = $derived.by(() => {
    void reload;
    return apiRequest("web", "/api/users/me/profile/");
  });
  const zones = Intl.supportedValuesOf("timeZone");
  async function save(field: string, value: string) {
    busy = true;
    retry = undefined;
    status = "";
    try {
      if (field === "timezone") await apiRequest("web", "/api/users/me/", "PATCH", { user_timezone: value });
      else {
        await apiRequest("web", "/api/users/me/profile/", "PATCH", {
          [field]: field === "start_of_the_week" ? Number(value) : value,
        });
        if (field === "language") {
          await changeLanguage(value);
        }
      }
      status = t("success");
    } catch {
      retry = { field, value };
      status = t("something_went_wrong_please_try_again");
    } finally {
      busy = false;
    }
  }
</script>
<h1>{t("account_settings.preferences.heading")}</h1><p>{t("account_settings.preferences.description")}</p>
{#await preferences then prefs}
<ThemePreferences saved={prefs.theme}/>
<h2>{t("language_and_time")}</h2>
<div class="settings-control"><label for="timezone">{t("timezone")}<small>{t("timezone_setting")}</small></label><select id="timezone" value={user.user_timezone||"UTC"} disabled={busy} onchange={e=>save("timezone",e.currentTarget.value)}>{#each [...new Set(["UTC",user.user_timezone??"UTC",...zones])] as zone (zone)}<option>{zone}</option>{/each}</select></div>
<div class="settings-control"><label for="language">{t("language")}<small>{t("language_setting")}</small></label><select id="language" value={prefs.language||"ja"} disabled={busy} onchange={e=>save("language",e.currentTarget.value)}>{#each SUPPORTED_LANGUAGES as lang (lang.value)}<option value={lang.value}>{lang.label}</option>{/each}</select></div>
<div class="settings-control"><label for="first-day">{t("power_k.preferences_actions.update_start_of_week")}</label><select id="first-day" value={String(prefs.start_of_the_week??0)} disabled={busy} onchange={e=>save("start_of_the_week",e.currentTarget.value)}>{#each [0,1,2,3,4,5,6] as i (i)}<option value={String(i)}>{new Intl.DateTimeFormat(document.documentElement.lang,{weekday:"long",timeZone:"UTC"}).format(Date.UTC(2024,0,7+i))}</option>{/each}</select></div>
{:catch}<p role="alert">{t("instance_settings.load_error")}</p><button onclick={()=>reload++}>{t("common.retry")}</button>{/await}<p role="status">{status}</p>

{#if retry}<button type="button" onclick={()=>retry && save(retry.field,retry.value)}>{t("common.retry")}</button>{/if}
