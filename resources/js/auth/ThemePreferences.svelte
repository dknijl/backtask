<script lang="ts">
  import { untrack } from "svelte";
  import { t } from "../surface";
  import { apiRequest } from "./client";
  import { THEME_OPTIONS, palette, defaultPalette, rememberTheme, type ProfileTheme } from "./theme";

  let { saved }: { saved: ProfileTheme } = $props();
  let theme = $state(untrack(() => saved?.theme ?? localStorage.getItem("theme") ?? "system"));
  let colors = $state(untrack(() => palette(saved) ?? { ...defaultPalette }));
  let pending = $state(false),
    message = $state(""),
    input = $state<HTMLInputElement>();
  const swatch = $derived.by(() => {
    const selected = THEME_OPTIONS.find((item) => item.value === theme) ?? THEME_OPTIONS[0];
    return "linear-gradient(135deg," + selected.icon.color1 + " 50%," + selected.icon.color2 + " 50%)";
  });
  async function save(value: string, next = colors) {
    if (pending) return;
    pending = true;
    message = "";
    try {
      const data: ProfileTheme = { ...saved, ...next, theme: value };
      await apiRequest("web", "/api/users/me/profile/", "PATCH", { theme: data });
      theme = value;
      colors = { ...next };
      rememberTheme(data);
      message = t("success");
    } catch {
      message = t("failed_to_update_the_theme");
    } finally {
      pending = false;
    }
  }
  async function importConfig(event: Event) {
    const field = event.currentTarget as HTMLInputElement,
      file = field.files?.[0];
    if (!file) return;
    try {
      const value = palette(JSON.parse(await file.text()));
      if (!value) throw Error();
      await save("custom", value);
    } catch {
      message = t("failed_to_update_the_theme");
    }
    field.value = "";
  }
  function download() {
    const url = URL.createObjectURL(
      new Blob([JSON.stringify({ version: "1.0", themeName: "Custom Theme", ...colors }, null, 2)], {
        type: "application/json",
      })
    );
    const link = document.createElement("a");
    link.href = url;
    link.download = "plane-theme-" + Date.now() + ".json";
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }
</script>
<div class="settings-control"><label for="theme">{t("theme")}<small>{t("select_or_customize_your_interface_color_scheme")}</small></label>
<div class="theme-choice"><i aria-hidden="true" style:background={swatch}></i><select id="theme" value={theme} disabled={pending} onchange={e=>save(e.currentTarget.value)}>{#each THEME_OPTIONS as option (option.value)}<option value={option.value}>{t(option.key)}</option>{/each}</select></div></div>
{#if theme==="custom"}<form class="custom-theme" onsubmit={event=>{event.preventDefault();void save("custom")}}>
  <header><h3>{t("customize_your_theme")}</h3><input bind:this={input} type="file" accept=".json,application/json" hidden onchange={importConfig}/><button type="button" onclick={()=>input?.click()} disabled={pending}>Import config</button></header>
  <fieldset disabled={pending}><legend>Choose color mode<span aria-hidden="true">*</span></legend><label><input type="radio" name="darkPalette" value={false} bind:group={colors.darkPalette}/> Light mode</label><label><input type="radio" name="darkPalette" value={true} bind:group={colors.darkPalette}/> Dark mode</label></fieldset>
  <div class="colors">{#each ["background","primary"] as key (key)}{@const name=key as "background"|"primary"}
    <label>{key==="background" ? "Neutral color" : "Brand color"}<b aria-hidden="true">*</b><span class="theme-color" style:background-color={colors[name]}><input type="color" aria-label={key} value={colors[name]} oninput={e=>colors[name]=e.currentTarget.value}/><input aria-label={key+" hex"} name={key} bind:value={colors[name]} pattern="#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})" required/></span></label>
  {/each}</div>
  <footer><button type="submit" class="primary-action" disabled={pending}>{t("set_theme")}</button><button type="button" onclick={download}>Download config</button></footer>
</form>{/if}
{#if message}<p role="status">{message}</p>{/if}
<style>
  .theme-choice{position:relative}.theme-choice i{position:absolute;left:.6rem;top:50%;transform:translateY(-50%);width:16px;height:16px;border:1px solid #aaa8;border-radius:50%;pointer-events:none}.theme-choice select#theme{min-width:0;padding-left:1.9rem;width:auto}

  .custom-theme{padding:1rem;border:1px solid var(--border-subtle);border-radius:.5rem;background:var(--bg-layer-1)}
  header,footer,.colors,fieldset{display:flex;align-items:center;gap:.75rem;flex-wrap:wrap}header,footer{justify-content:space-between}h3{font-size:.94rem;margin:0}
  fieldset{border:0;padding:0;margin:1.25rem 0}legend,.colors>label{font-weight:500;font-size:.82rem}
  .colors>label{flex:1;min-width:10rem}.colors span{display:flex;align-items:center;gap:.25rem}.colors input[type=color]{width:2.2rem;height:2rem;padding:.15rem}
  .colors input:not([type=color]){width:7.25rem}footer{margin-top:1rem}
  :global(.account-settings) form.custom-theme{width:100%;max-width:none;box-sizing:border-box;display:block;padding:12px 16px;margin:0}
  .custom-theme header,.custom-theme footer{padding:0;margin:0;min-height:28px}
  .custom-theme h3,.custom-theme legend,.custom-theme .colors>label{font-weight:500}
  .custom-theme fieldset{display:flex;align-items:flex-start;justify-content:flex-start;margin:18px 0;gap:.75rem;min-inline-size:0}
  .custom-theme legend{padding-bottom:.45rem}
  .custom-theme legend span,.custom-theme label>b{color:#d43937;font-weight:500}
  .custom-theme fieldset label{display:inline-flex;flex-direction:row;align-items:center;gap:.35rem;border:1px solid var(--border-subtle);border-radius:8px;padding:8px 12px;font-size:14px;font-weight:400}
  .custom-theme fieldset input{margin:0;width:14px;height:14px}
  .custom-theme .colors{align-items:flex-start;gap:1rem;margin:0}
  .custom-theme .colors>label{display:block}
  .custom-theme .theme-color{display:flex;position:relative;height:32px;margin-top:8px;border-radius:6px;border:1px solid var(--border-subtle);overflow:hidden}
  .custom-theme .theme-color input:not([type=color]){order:-1;width:100%;height:100%;padding:3px 10px;box-sizing:border-box;background:transparent;color:white;border:0}
  .custom-theme .theme-color input[type=color]{position:absolute;right:.4rem;top:.4rem;width:18px;height:18px;border:0;opacity:0;z-index:1;cursor:pointer}
  .custom-theme .theme-color::after{content:"";position:absolute;right:.4rem;top:.4rem;width:16px;height:16px;border-radius:50%;background:conic-gradient(#ef5530,#f4e44d,#46c473,#238df9,#a461dd,#ef5530);pointer-events:none}
  .custom-theme footer{margin-top:20px}
  .custom-theme :is(header,footer) button{min-height:28px;height:28px;font-size:13px;font-weight:500;border-radius:6px;line-height:18px;padding:4px 10px}
  .custom-theme button[type=button]{background:transparent;color:var(--txt-primary);border:1px solid var(--border-subtle)}
</style>
