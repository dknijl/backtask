<script lang="ts">
  import {apiRequest} from "../auth/client";
  import {t} from "../surface";
  import {SUPPORTED_LANGUAGES} from "../../../packages/i18n/src/constants/language";
  let {path,manage,project=false}:{path:string;manage:boolean;project?:boolean}=$props();
  let revision=$state(0),busy=$state(false),message=$state("");
  const url=$derived(path+(project?"text-format/":"backtask-preferences/"));
  const data=$derived.by(()=>{void revision;return apiRequest("web",url)});
  async function change(key:string,value:string|number){
    busy=true;message="";
    try {await apiRequest("web",url,"PATCH",{[key]:value});message=t("saved")}
    catch {message=t("something_went_wrong_please_try_again")}
    finally {busy=false;revision++}
  }
</script>
<section class="project-settings-fields" aria-label={project?"プロジェクトの整形ルール":"スペースの基本設定"}>
  {#await data then prefs}
    {#if !project}
      <label>新規メンバーの既定言語<select name="default_language" value={prefs.default_language} disabled={!manage||busy}
        onchange={e=>change("default_language",e.currentTarget.value)}>{#each SUPPORTED_LANGUAGES as option (option.value)}<option value={option.value}>{option.label}</option>{/each}</select></label>
      <label>プロジェクトの作成権限<select name="project_creation_role" value={prefs.project_creation_role} disabled={!manage||busy}
        onchange={e=>change("project_creation_role",Number(e.currentTarget.value))}><option value={15}>管理者とメンバー</option><option value={20}>管理者のみ</option></select></label>
    {/if}
    <label>Wikiのテキスト整形ルール<select name="text_format" value={prefs.text_format} disabled={!manage||busy}
      onchange={e=>change("text_format",e.currentTarget.value)}>{#if project}<option value="inherit">スペースの設定を使う</option>{/if}
      <option value="markdown">Markdown</option><option value="backlog">Backlog記法</option></select></label>
  {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button onclick={()=>revision++}>{t("common.retry")}</button>{/await}
  {#if message}<p role="status">{message}</p>{/if}
</section>
