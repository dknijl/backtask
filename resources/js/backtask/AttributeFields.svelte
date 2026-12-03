<script lang="ts">
  import CustomInputs from "./CustomInputs.svelte";
  import {onMount} from "svelte";
  import {apiRequest} from "../auth/client";
  import {at,type Catalog,type Selection,type Attribute} from "./attributes";
  let {base,value=$bindable(),applyType}:{base:string;value:Selection;applyType:(type:Attribute)=>void}=$props();
  let catalog=$state<Catalog>(),failed=$state(false);
  onMount(()=>{void apiRequest("web",base+"/backtask-attributes/").then(data=>catalog=data).catch(()=>failed=true)});
</script>
{#if failed}<p role="alert">{at("fetchError")}</p>{/if}
{#if catalog}
  {#if catalog.types.length}<label>{at("types")}<select name="type_id" value={value.type_id} onchange={e=>{const type=catalog?.types.find(x=>x.id===e.currentTarget.value);if(type){value.type_id=type.id;const visible=new Set(catalog?.custom_fields.filter(f=>!f.type_ids.length||f.type_ids.includes(type.id)).map(f=>f.id));value.custom_fields=Object.fromEntries(Object.entries(value.custom_fields).filter(([id])=>visible.has(id)));applyType(type)}}}>
    <option value="" disabled>{at("unnamed")}</option>{#each catalog.types as row}<option value={row.id}>{row.name}</option>{/each}
  </select></label>{/if}
  {#each [{key:"category_ids",label:"categories",rows:catalog.categories},{key:"version_ids",label:"versions",rows:catalog.versions},{key:"milestone_ids",label:"milestones",rows:catalog.versions}] as field}
    {@const key=field.key as "category_ids"|"version_ids"|"milestone_ids"}
    {@const rows=field.rows.filter(row=>!row.archived||value[key].includes(row.id))}
    {#if rows.length}<details class="attribute-choice"><summary>{at(field.label as "categories"|"versions"|"milestones")} {value[key].length||""}</summary><div>
      {#each rows as row}<label><input name={key} type="checkbox" value={row.id} checked={value[key].includes(row.id)} onchange={e=>{value[key]=e.currentTarget.checked?[...value[key],row.id]:value[key].filter(id=>id!==row.id)}}/>{row.name}</label>{/each}
    </div></details>{/if}
  {/each}
  <CustomInputs fields={catalog.custom_fields} issueType={value.type_id||catalog.types.find(r=>r.is_default)?.id||""} bind:values={value.custom_fields}/>
{/if}
<style>.attribute-choice>div{display:grid;gap:5px;padding:6px}.attribute-choice label{display:flex;gap:6px}.attribute-choice input{width:auto}label select{max-width:16rem}</style>
