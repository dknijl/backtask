<script lang="ts">
  import {onMount} from "svelte";
  import {apiRequest} from "../auth/client";
  import {at,type Catalog} from "./attributes";
  let {base,search}:{base:string;search:URLSearchParams}=$props();
  let catalog=$state<Catalog>(),failed=$state(false);
  onMount(()=>{void apiRequest("web",base+"/backtask-attributes/").then(data=>catalog=data).catch(()=>failed=true)});
</script>
{#if failed}<p role="alert">{at("fetchError")}</p>{/if}
{#if catalog}{#each [{key:"type_ids",label:"types",rows:catalog.types},{key:"category_ids",label:"categories",rows:catalog.categories},{key:"version_ids",label:"versions",rows:catalog.versions},{key:"milestone_ids",label:"milestones",rows:catalog.versions}] as field}
  {#if field.rows.length}<fieldset><legend>{at(field.label as "types"|"categories"|"versions"|"milestones")}</legend>
    {#each field.rows as row}<label><input name={field.key} type="checkbox" value={row.id} checked={search.getAll(field.key).flatMap(x=>x.split(",")).includes(row.id)}/>{row.name}</label>{/each}
  </fieldset>{/if}
{/each}{/if}
<style>fieldset{border:0;margin:4px 0;padding:0;display:flex;flex-wrap:wrap;gap:5px 14px}legend{font-weight:600}label{display:flex;align-items:center;gap:5px}input{width:auto}</style>
