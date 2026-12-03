<script lang="ts">
  import { t } from "../surface";
  let { label, name, disabled = false, select, files = [], remove }: {
    label: string; name: string; disabled?: boolean; select: (files: File[]) => void; files?:File[]; remove?:(file:File)=>void;
  } = $props();
</script>
<label class="file-picker" class:disabled>
  <strong>{label}</strong>
  <span>{t("workspace.members_import.dropzone.inactive")}</span>
  <input type="file" multiple {name} {disabled} aria-label={label} onchange={event => {
    const input = event.currentTarget;
    const files = Array.from(input.files ?? []);
    input.value = "";
    if (files.length) select(files);
  }}/>
</label>
{#if files.length}<ul class="selected-files" aria-live="polite">{#each files as file}
  <li><span>{file.name}</span>{#if remove}<button type="button" {disabled} aria-label={t("remove")+" · "+file.name} onclick={()=>remove?.(file)}>{t("remove")}</button>{/if}</li>
{/each}</ul>{/if}

<style>
  .file-picker{position:relative;display:flex;gap:.3rem .65rem;align-items:center;flex-wrap:wrap;padding:.5rem .75rem;border:1px dashed var(--border-subtle);border-radius:.4rem;cursor:pointer;font-size:.8rem}
  .selected-files{list-style:none;padding:0;margin:.3rem 0}.selected-files li{display:flex;align-items:center;gap:.5rem;font-size:.8rem}.selected-files span{overflow-wrap:anywhere}
  .file-picker span{color:var(--txt-secondary)}.file-picker.disabled{cursor:default}
  .file-picker input{position:absolute;inset:0;width:100%;height:100%;opacity:0;cursor:inherit}
  .file-picker:focus-within,:global([data-file-drop-active]){outline:2px solid var(--txt-accent-primary);outline-offset:2px}
</style>
