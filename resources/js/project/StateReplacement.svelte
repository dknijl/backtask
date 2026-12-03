<script lang="ts">
  import { apiRequest, ApiValidationError } from "../auth/client";
  import { t } from "../surface";
  import type { CatalogEntry } from "./catalog";
  let { path,row,saved,cancel }:{path:string;row:CatalogEntry;saved:()=>void;cancel:()=>void}=$props();
  type Preview = {counts:{active:number;archived:number;deleted:number;drafts:number};default:boolean;requires_replacement:boolean;
    confirmation:string;choices:Array<{id:string;name:string}>};
  let revision=$state(0), replacement=$state(""), pending=$state(false), error=$state("");
  const url=$derived(path+encodeURIComponent(row.id)+"/replacement/");
  const preview=$derived.by(():Promise<Preview>=>{void revision;return apiRequest("web",url);});
  async function remove(data:Preview) {
    if(pending) return;
    pending=true;error="";
    try {
      await apiRequest("web",url,"POST",{confirmation:data.confirmation,replacement:replacement||null});
      saved();
    } catch(failure) {
      error=failure instanceof ApiValidationError?failure.message:t("something_went_wrong_please_try_again");
      revision++;
    } finally {pending=false;}
  }
</script>
<section class="state-replacement" aria-label={row.name+"の状態を削除"}>
  {#await preview}<p role="status">{t("loading")}</p>
  {:then data}
    <p><strong>{row.name}</strong> の使用状況</p>
    <dl>
      <div><dt>課題</dt><dd>{data.counts.active}</dd></div>
      <div><dt>アーカイブ</dt><dd>{data.counts.archived}</dd></div>
      <div><dt>ごみ箱</dt><dd>{data.counts.deleted}</dd></div>
      <div><dt>下書き</dt><dd>{data.counts.drafts}</dd></div>
    </dl>
    {#if data.requires_replacement}
      <label>置換先の状態<select bind:value={replacement} disabled={pending}>
        <option value="">選んでください</option>
        {#each data.choices as choice}<option value={choice.id}>{choice.name}</option>{/each}
      </select></label>
      {#if data.default}<p>置換先を新しい課題のデフォルトにします。</p>{/if}
      {#if !data.choices.length}<p role="status">先に、置換先として使う状態を追加してください。</p>{/if}
    {/if}
    <p>削除した状態は復元できません。変更前の状態名は課題の履歴に残ります。</p>
    <button type="button" onclick={()=>remove(data)} disabled={pending || (data.requires_replacement && !replacement)}>
      {data.requires_replacement?"置換して削除":"状態を削除"}
    </button>
  {:catch}
    <p role="alert">使用状況を取得できませんでした。</p><button type="button" onclick={()=>revision++}>{t("common.retry")}</button>
  {/await}
  {#if error}<p role="alert">{error}</p>{/if}
  <button type="button" class="secondary" onclick={cancel} disabled={pending}>{t("cancel")}</button>
</section>

<style>
  .state-replacement{width:100%;padding:12px;border:1px solid var(--border-color,#ccc);border-radius:6px}
  p{margin:4px 0 8px} dl{display:flex;gap:16px;flex-wrap:wrap;margin:8px 0} dd{font-weight:600;margin:0}
  label{display:flex;align-items:center;gap:8px;margin:8px 0;flex-wrap:wrap} button{margin-right:6px}
</style>
