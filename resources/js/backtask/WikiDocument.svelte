<script lang="ts">
  import {apiRequest} from "../auth/client";
  import {t} from "../surface";
  import {bt} from "./text";
  type Report={state:"preview"|"existing"|"copied";source_version?:number;url:string;proof?:string;links?:{title:string;source:string;destination:string}[];attachments?:{name:string;source:string;destination:string}[];warnings?:string[]};
  let {base,id}:{base:string;id:string}=$props(),report=$state<Report>(),busy=$state(false),failed=$state(false);
  async function copy(preview:boolean){if(busy)return;busy=true;failed=false;try{report=await apiRequest("web",base+id+"/copy-document/","POST",{dry_run:preview,...(!preview?{proof:report?.proof}:{})})}catch{report=undefined;failed=true}finally{busy=false}}
</script>
<section class="wiki-document-copy"><h2>Wiki → {bt("docs")}</h2>
  <button class="quiet" disabled={busy} onclick={()=>copy(true)}>{t("preview")}</button>
  {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
  {#if report}
    {#if report.state==="preview"}<div>v{report.source_version} · {t("attachments")} {report.attachments?.length} · {t("formatting_toolbar.link")} {report.links?.length}</div>
      <ul>{#each report.attachments??[] as f}<li><strong>{f.name}</strong><small>{f.source} → {f.destination}</small></li>{/each}{#each report.links??[] as l}<li><strong>{l.title}</strong><small>{l.source} → {l.destination}</small></li>{/each}{#each report.warnings??[] as warning}<li>{t("warning")} · {warning}</li>{/each}</ul>
      <button class="project-primary" disabled={busy} onclick={()=>copy(false)}>{t("common.actions.make_a_copy")}</button>
    {:else}<a href={report.url} data-plane-nav>{bt("docs")}</a>{/if}
  {/if}
</section>
