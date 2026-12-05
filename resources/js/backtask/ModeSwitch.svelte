<script lang="ts">
  import WorkspacePreferences from "./WorkspacePreferences.svelte";
  import {apiRequest} from "../auth/client";
  import {getUpdateSurface,t} from "../surface";
  import {bt} from "./text";
  let {path,manage}:{path:string;manage:boolean}=$props();
  const updateSurface=getUpdateSurface();
  let revision=$state(0),busy=$state(false),failed=$state(false);
  const read=$derived.by(()=>{void revision;return apiRequest("web",path+"backtask-mode/") as Promise<{enabled:boolean}>});
  async function change(enabled:boolean){
    if(busy)return;
    busy=true;failed=false;
    try{const mode=await apiRequest("web",path+"backtask-mode/","PATCH",{enabled});updateSurface({backtask:mode.enabled});revision++}
    catch{failed=true}finally{busy=false}
  }
</script>
<section class="compat-setting">{#await read then mode}
  <div><strong>{bt("mode")}</strong><p>{bt("modeHelp")}</p></div>
  {#if manage}<button type="button" role="switch" aria-label={bt("mode")} aria-checked={mode.enabled} disabled={busy} onclick={()=>change(!mode.enabled)}><span></span></button>
  {:else}<span>{t(mode.enabled?"common.enabled":"common.disabled")}</span>{/if}

{:catch}<button onclick={()=>revision++}>{t("common.retry")}</button>{/await}
{#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}</section>
{#await read then mode}{#if mode.enabled}<WorkspacePreferences {path} {manage}/>{/if}{:catch}{/await}
<style>.compat-setting{display:flex;align-items:center;justify-content:space-between;gap:16px;margin:18px 0;padding:18px 0;border-block:1px solid var(--border-subtle)}.compat-setting p{font-size:13px;margin:3px 0;color:var(--txt-secondary)}button[role=switch]{padding:2px;background:var(--txt-tertiary,#747e85);border:0;border-radius:20px;width:36px;height:20px;flex:none}button[role=switch] span{display:block;width:16px;height:16px;border-radius:50%;background:white}button[aria-checked=true]{background:#19785f}button[aria-checked=true] span{margin-left:auto}</style>
