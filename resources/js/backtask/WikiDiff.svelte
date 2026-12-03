<script lang="ts">
  import {wikiDiff} from "./wiki";
  let {before,after}:{before:string;after:string}=$props();
  const lines=$derived(wikiDiff(before,after));
</script>
<pre class="wiki-diff">{#each lines as line}<span data-change={line.kind}><b aria-hidden="true">{line.kind==="add"?"+":line.kind==="remove"?"−":" "}</b>{line.text||" "}</span>{/each}</pre>

<style>
.wiki-diff {white-space:pre-wrap;overflow-wrap:anywhere;max-height:55vh;overflow:auto;font-family:ui-monospace,monospace}.wiki-diff span {display:block}.wiki-diff b {display:inline-block;width:1.6em;text-align:center}.wiki-diff [data-change=add] {background:#13834b22}.wiki-diff [data-change=remove] {background:#c7374022}
</style>
