<script lang="ts">
  import { t } from "../surface";
  let {
    states,
    labels,
    applied = false,
  }: { states: { id: string; name: string }[]; labels: { id: string; name: string }[]; applied?: boolean } = $props();
  let search = $state("");
  const params = new URLSearchParams(location.search);
  const groups = $derived([
    {
      key: "priority",
      name: t("priority"),
      options: ["urgent", "high", "medium", "low", "none"].map((id) => ({ id, name: t(id) })),
    },
    { key: "states", name: t("state"), options: states },
    { key: "labels", name: t("labels"), options: labels },
  ]);
  const selected = (key: string) =>
    (params.get(key) ?? (key === "states" ? params.get("state") : "") ?? "").split(",").filter(Boolean);
  function change(key?: string, id?: string) {
    const url = new URL(location.href);
    url.searchParams.delete("peekId");
    if (key) {
      const all = selected(key);
      const values = !id ? [] : all.includes(id) ? all.filter((value) => value !== id) : [...all, id];
      if (key === "states") url.searchParams.delete("state");
      if (values.length) url.searchParams.set(key, values.join(","));
      else url.searchParams.delete(key);
    } else {
      for (const name of ["states", "state", "priority", "labels"]) url.searchParams.delete(name);
    }
    return url.pathname + url.search;
  }
</script>
{#if applied}
  {#if groups.some(group => selected(group.key).length)}
    <div class="space-active-filters">
      {#each groups.filter(group => selected(group.key).length) as group (group.key)}
        <div><span>{group.name}</span>
          {#each selected(group.key) as id (id)}
            {@const name = group.options.find(option => option.id === id)?.name ?? id}
            <a data-plane-nav href={change(group.key,id)} aria-label={t("common.remove")+" "+name}>{name} ×</a>
          {/each}
          <a data-plane-nav href={change(group.key)} aria-label={t("common.remove")+" "+group.name}>×</a>
        </div>
      {/each}
      <a data-plane-nav href={change()}>{t("common.clear_all")} ×</a>
    </div>
  {/if}
{:else}
  <details class="space-filter"><summary><svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" aria-hidden="true"><path d="M2 3.5h12M4 8h8m-6 4.5h4" stroke-linecap="round"/></svg>Filters</summary>
    <div class="space-popover"><input type="search" aria-label={t("search")} placeholder={t("search")} bind:value={search}/>
      {#each groups as group (group.key)}{#if group.options.length}
        <fieldset><legend>{group.name}</legend>{#each group.options.filter(item=>item.name.toLowerCase().includes(search.toLowerCase())) as item (item.id)}
          <a data-plane-nav href={change(group.key,item.id)} aria-current={selected(group.key).includes(item.id) ? "true" : undefined}><span>{selected(group.key).includes(item.id) ? "☑" : "□"}</span>{item.name}</a>
        {/each}</fieldset>
      {/if}{/each}
    </div>
  </details>
{/if}

<style>
  .space-active-filters,.space-active-filters div{display:flex;gap:.5rem;align-items:center;flex-wrap:wrap}
  .space-active-filters{padding:1rem;border-bottom:1px solid var(--border-subtle,#dedee3);font-size:.75rem}
  .space-active-filters div,.space-active-filters>a{border:1px solid var(--border-subtle,#dedee3);border-radius:.375rem;padding:.25rem .5rem}
  .space-active-filters div a{padding:.125rem .25rem;border-radius:.25rem;background:var(--bg-layer-1,#8881)}
</style>
