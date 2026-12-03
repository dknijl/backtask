<script lang="ts">
  import {apiRequest} from "../auth/client";
  import {at,type Catalog,type Selection} from "./attributes";
  let {base,values}:{base:string;values:Partial<Selection>}=$props();
  const catalog=$derived(apiRequest("web",base+"/backtask-attributes/") as Promise<Catalog>);
  const list=(ids:string[]|undefined,rows:Array<{id:string;name:string}>)=>rows.filter(row=>ids?.includes(row.id)).map(row=>row.name).join("、");
</script>
{#await catalog then data}<dl>
  {#if values.type_id}<dt>{at("types")}</dt><dd>{data.types.find(row=>row.id===values.type_id)?.name??at("unnamed")}</dd>{/if}
  {#each [{name:"categories",text:list(values.category_ids,data.categories)},{name:"versions",text:list(values.version_ids,data.versions)},{name:"milestones",text:list(values.milestone_ids,data.versions)}] as entry}
    {#if entry.text}<dt>{at(entry.name as "categories"|"versions"|"milestones")}</dt><dd>{entry.text}</dd>{/if}
  {/each}
  {#each data.custom_fields as field}{@const value=values.custom_fields?.[field.id]}{#if value!==undefined&&value!==null}<dt>{field.name}</dt><dd>{Array.isArray(value)?value.join("、"):value}</dd>{/if}{/each}
</dl>{:catch}<p role="alert">{at("fetchError")}</p>{/await}
<style>dl{display:grid;grid-template-columns:max-content minmax(0,1fr);gap:5px 16px;font-size:13px}dt{color:var(--txt-secondary)}dd{margin:0;white-space:pre-wrap;overflow-wrap:anywhere}</style>
