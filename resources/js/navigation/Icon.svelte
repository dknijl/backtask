<script lang="ts">
  import sprite from "../../images/plane-navigation.svg?url";
  let { name, size = 16 }: { name: string; size?: number } = $props();
</script>
<svg aria-hidden="true" width={size} height={size} class="plane-icon" focusable="false"><use href={sprite + "#" + name} /></svg>
