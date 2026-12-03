<script lang="ts">
  import {apiRequest} from "../auth/client";
  import {label} from "./files";
  let {slug}:{slug:string}=$props();
  type Notice={id:string;title:string;body:string};
  const notices=$derived(apiRequest("web","/api/workspaces/"+encodeURIComponent(slug)+"/backtask-operations/announcements/") as Promise<Notice[]>);
</script>
{#await notices then rows}{#if rows.length}<section class="bt-announcements"><h2>{label("管理者からのお知らせ","Announcements")}</h2>{#each rows as row}<article><h3>{row.title}</h3><p>{row.body}</p></article>{/each}</section>{/if}
{:catch}<p role="alert">{label("お知らせを読み込めませんでした。","Announcements could not be loaded.")}</p>{/await}
<style>.bt-announcements{margin:20px 28px;padding:16px 20px;border:1px solid var(--border-subtle);border-inline-start:3px solid var(--bt-accent,#247455);border-radius:8px}.bt-announcements h2{font-size:16px;font-weight:600}.bt-announcements h3{font-size:14px;font-weight:550}.bt-announcements article{margin-top:10px}.bt-announcements p{white-space:pre-wrap;overflow-wrap:anywhere}</style>
