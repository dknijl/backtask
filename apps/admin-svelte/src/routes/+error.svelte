<script lang="ts">
  import { t } from "$lib/i18n";
  import { page } from "$app/state";
</script>

<main class="mx-auto max-w-xl space-y-4 p-8">
  <h1 class="text-h5-semibold">{page.status === 404 ? t("instance_settings.load_error") : page.error?.message}</h1>
  <button class="rounded border border-strong px-3 py-2" onclick={() => window.location.reload()}>{t("common.retry")}</button>
</main>
