<script lang="ts">
  let { checked, label, disabled = false, onclick }: { checked: boolean; label: string; disabled?: boolean; onclick: () => void } = $props();
</script>
<button type="button" role="switch" aria-label={label} aria-checked={checked} {disabled} {onclick} class="provider-switch"><span></span></button>
