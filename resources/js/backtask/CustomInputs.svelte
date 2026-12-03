<script lang="ts">
  import type {CustomField,CustomValue} from "./attributes";
  let {fields,issueType,values=$bindable()}:{fields:CustomField[];issueType:string;values:Record<string,CustomValue>}=$props();
  function set(field:CustomField,value:CustomValue){values={...values,[field.id]:value};}
  function toggle(field:CustomField,choice:string,checked:boolean){
    const current=values[field.id],list=Array.isArray(current)?current:[];
    set(field,checked?[...list,choice]:list.filter(v=>v!==choice));
  }
</script>
{#each fields.filter(field=>!field.type_ids.length||field.type_ids.includes(issueType)) as field(field.id)}
  <fieldset class="custom-entry"><legend>{field.name}{field.required?" *":""}</legend>
    {#if field.description}<small>{field.description}</small>{/if}
    {#if field.kind==="radio"||field.kind==="checkbox"}
      {#each field.options as option}<label><input type={field.kind} name={"custom_"+field.id} value={option}
        checked={field.kind==="radio"?values[field.id]===option:Array.isArray(values[field.id])&&(values[field.id] as string[]).includes(option)}
        onchange={e=>field.kind==="radio"?set(field,option):toggle(field,option,e.currentTarget.checked)}/>{option}</label>{/each}
    {:else if field.kind==="select"||field.kind==="multiple"}
      <select multiple={field.kind==="multiple"} name={"custom_"+field.id} aria-label={field.name} aria-required={field.required}
        onchange={e=>set(field,field.kind==="multiple"?Array.from(e.currentTarget.selectedOptions,v=>v.value):e.currentTarget.value)}>
        {#if field.kind==="select"}<option value=""></option>{/if}
        {#each field.options as option}<option value={option} selected={Array.isArray(values[field.id])?(values[field.id] as string[]).includes(option):option===values[field.id]}>{option}</option>{/each}
      </select>
    {:else if field.kind==="paragraph"}<textarea name={"custom_"+field.id} aria-label={field.name} aria-required={field.required} value={String(values[field.id]??"")} oninput={e=>set(field,e.currentTarget.value)}></textarea>
    {:else}<input type={field.kind==="number"?"number":field.kind==="date"?"date":"text"} step={field.kind==="number"?"any":undefined}
      name={"custom_"+field.id} aria-label={field.name} aria-required={field.required} value={String(values[field.id]??"")} oninput={e=>set(field,e.currentTarget.value)}/>
    {/if}
  </fieldset>
{/each}
<style>.custom-entry{min-width:0;display:grid;gap:5px;border:0;padding:4px 0}.custom-entry legend{font-weight:600}.custom-entry label{display:flex;align-items:center;gap:4px}.custom-entry small{color:var(--txt-secondary)}</style>
