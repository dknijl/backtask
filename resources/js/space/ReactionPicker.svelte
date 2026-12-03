<script lang="ts">
  import { tick } from "svelte";
  import { t } from "../surface";
  import { reactionCode } from "./reaction-code";
  let {
    onSelect,
    disabled = false,
    label,
    trigger,
  }: { onSelect: (code: string) => void; disabled?: boolean; label?: string; trigger?: string } = $props();
  type Emoji = { label: string; hexcode: string; tags?: string[]; group?: number; order?: number; skins?: Emoji[] };
  type Catalog = { entries: Emoji[]; groups: { order: number; message: string }[]; tones: { message: string }[] };
  let button: HTMLButtonElement, panel: HTMLDivElement, search: HTMLInputElement;
  let open = $state(false),
    query = $state(""),
    tone = $state(0),
    catalog = $state<Catalog>(),
    failed = $state(false);
  const shown = $derived(
    (catalog?.entries ?? []).filter(
      (item) =>
        item.label.toLowerCase().includes(query.toLowerCase()) ||
        glyph(item).includes(query) ||
        item.tags?.some((tag) => tag.toLowerCase().includes(query.toLowerCase()))
    )
  );
  function glyph(item: Emoji) {
    const chosen =
      tone && item.skins
        ? item.skins.find((s) => s.hexcode.split("-").includes((0x1f3fa + tone).toString(16).toUpperCase()))
        : null;
    return String.fromCodePoint(...(chosen ?? item).hexcode.split("-").map((hex) => parseInt(hex, 16)));
  }
  function position() {
    if (!open || !button || !panel) return;
    const rect = button.getBoundingClientRect();
    panel.style.left = Math.max(4, Math.min(innerWidth - panel.offsetWidth - 4, rect.left)) + "px";
    panel.style.top =
      (innerHeight - rect.bottom >= panel.offsetHeight + 8
        ? rect.bottom + 6
        : Math.max(4, rect.top - panel.offsetHeight - 6)) + "px";
  }
  async function toggle() {
    if (open) {
      panel.hidePopover();
      return;
    }
    query = "";
    open = true;
    panel.showPopover();
    position();
    search.focus();
    if (catalog) return;
    failed = false;
    try {
      const [data, messages] = document.documentElement.lang.startsWith("ja")
        ? await Promise.all([import("emojibase-data/ja/compact.json"), import("emojibase-data/ja/messages.json")])
        : await Promise.all([import("emojibase-data/en/compact.json"), import("emojibase-data/en/messages.json")]);
      catalog = {
        entries: data.default
          .filter((item) => item.order !== undefined && item.group !== 2)
          .sort((a, b) => (a.order ?? 0) - (b.order ?? 0)),
        groups: messages.default.groups,
        tones: [
          { message: t("common.default") },
          ...["light", "medium-light", "medium", "medium-dark", "dark"].map((key) =>
            messages.default.skinTones.find((item) => item.key === key)!
          ),
        ],
      };
      await tick();
      position();
    } catch {
      failed = true;
    }
  }
  function choose(item: Emoji) {
    onSelect(reactionCode(glyph(item)));
    panel.hidePopover();
    button.focus();
  }
</script>
<svelte:window onresize={position} />
<button type="button" class="reaction-add" bind:this={button} {disabled} aria-label={label ?? t("common.actions.add_reaction")} aria-expanded={open} onclick={toggle}>{#if trigger}{trigger}{:else}☺<sup>+</sup>{/if}</button>
<div class="reaction-picker" role="dialog" aria-label={label ?? t("common.actions.add_reaction")} bind:this={panel} popover="auto" ontoggle={e=>open=e.newState==="open"}>
  <div class="reaction-search"><input type="search" bind:this={search} bind:value={query} aria-label={t("common.search.label")} placeholder={t("common.search.label")}/>
    {#if catalog}<select aria-label="Skin tone" bind:value={tone}>{#each catalog.tones as item, i (i)}<option value={i}>{["✋","✋🏻","✋🏼","✋🏽","✋🏾","✋🏿"][i]} {item.message}</option>{/each}</select>{/if}
  </div>
  {#if failed}<button onclick={()=>{panel.hidePopover(); void tick().then(toggle)}}>{t("common.retry")}</button>
  {:else if catalog}<div class="reaction-scroll">{#each catalog.groups as group (group.order)}
    {@const entries=shown.filter(item=>item.group===group.order)}
    {#if entries.length}<section><h4>{group.message}</h4><div class="reaction-grid">{#each entries as item (item.hexcode)}<button title={item.label} aria-label={item.label+" "+glyph(item)} onclick={()=>choose(item)}>{glyph(item)}</button>{/each}</div></section>{/if}
  {/each}{#if !shown.length}<p>{t("no_results_found")}</p>{/if}</div>{:else}<p role="status">{t("loading")}</p>{/if}
</div>
<style>
  .reaction-add{display:inline-flex;align-items:center;justify-content:center;width:2rem;height:1.65rem;border:1px solid #8885;border-radius:.375rem;font-size:1.05rem;color:inherit;background:transparent}
  .reaction-add sup{font-size:.65rem}
  .reaction-picker:popover-open{display:flex;flex-direction:column;position:fixed;inset:auto;margin:0;width:min(19.25rem,calc(100vw - 8px));height:min(21rem,calc(100dvh - 16px));padding:.5rem;border:1px solid #8885;border-radius:.5rem;background:var(--bg-surface-1,Canvas);color:var(--text-primary,CanvasText);box-shadow:0 8px 28px #0003;box-sizing:border-box}
  .reaction-search{display:flex;gap:.25rem;padding-bottom:.35rem;border-bottom:1px solid #8885}.reaction-search input{flex:1;min-width:0}.reaction-search select{width:3.4rem}
  .reaction-scroll{min-height:0;overflow:auto}.reaction-grid{display:grid;grid-template-columns:repeat(9,minmax(0,1fr))}
  .reaction-grid button{background:transparent;border:0;padding:0;height:2rem;font-size:1.3rem;cursor:pointer}.reaction-grid button:hover,.reaction-grid button:focus-visible{background:#8882;border-radius:.3rem}
  .reaction-scroll h4{font-size:.75rem;margin:.5rem .25rem}
</style>
