<script lang="ts">
  import Icon from "../navigation/Icon.svelte";
  import { onMount } from "svelte";
  import { get, write } from "./client";
  import { t } from "../surface";
  import issues from "./art/tour/issues.webp?url";
  import cycles from "./art/tour/cycles.webp?url";
  import modules from "./art/tour/modules.webp?url";
  import views from "./art/tour/views.webp?url";
  import pages from "./art/tour/pages.webp?url";

  let { name, slug, role }: { name: string; slug: string; role: number } =
    $props();
  const steps = [
    {
      label: "Work items",
      title: "Plan with work items",
      detail:
        "The work item is the building block of the Plane. Most concepts in Plane are either associated with work items and their properties.",
      image: issues,
    },
    {
      label: "Cycles",
      title: "Move with cycles",
      detail:
        "Cycles help you and your team to progress faster, similar to the sprints commonly used in agile development.",
      image: cycles,
    },
    {
      label: "Modules",
      title: "Break into modules",
      detail:
        "Modules break your big thing into Projects or Features, to help you organize better.",
      image: modules,
    },
    {
      label: "Views",
      title: "Views",
      detail:
        "Create custom filters to display only the work items that matter to you. Save and share your filters in just a few clicks.",
      image: views,
    },
    {
      label: "Pages",
      title: "Document with pages",
      detail:
        "Use Pages to quickly jot down work items when you're in a meeting or starting a day.",
      image: pages,
    },
  ];
  let dialog: HTMLDialogElement;
  let step = $state(-1),
    busy = $state(false),
    error = $state("");
  const current = $derived(steps[step]);
  onMount(() => {
    let active = true;
    get<{ is_tour_completed: boolean }>("/api/users/me/profile/")
      .then((profile) => {
        if (active && !profile.is_tour_completed) dialog.showModal();
      })
      .catch((e) => {
        if (active) error = e.message;
      });
    return () => {
      active = false;
    };
  });
  async function finish(project = false) {
    if (busy) return;
    busy = true;
    try {
      await write("/api/users/me/tour-completed/", "PATCH", {
        is_tour_completed: true,
      });
      dialog.close();
      if (project) location.href = "/" + slug + "/projects/?create=1";
    } catch (e) {
      error = e instanceof Error ? e.message : t("error");
    } finally {
      busy = false;
    }
  }
</script>

<dialog
  bind:this={dialog}
  class:steps={step >= 0}
  class="tour"
  oncancel={(event) => {
    event.preventDefault();
    finish();
  }}
  aria-labelledby="welcome-tour-title"
>
  {#if !current}
    <div class="tour-brand">
      <strong><Icon name="Plane" size={42} />Plane</strong>
    </div>
    <section>
      <h2 id="welcome-tour-title">Welcome to Plane, {name}</h2>
      <p>
        We're glad that you decided to try out Plane. You can now manage your
        projects with ease. Get started by creating a project.
      </p>
      <footer>
        <button class="primary" onclick={() => (step = 0)}
          >Take a Product Tour</button
        ><button class="quiet" disabled={busy} onclick={() => finish()}
          >No thanks, I will explore it myself</button
        >
      </footer>
    </section>
  {:else}
    <button
      class="tour-close"
      aria-label={t("close")}
      disabled={busy}
      onclick={() => finish()}>×</button
    >
    <nav aria-label="Product tour">
      <h3>Let's get started!<br />Get more out of Plane.</h3>
      {#each steps as entry, index}<button
          aria-current={step === index ? "step" : undefined}
          onclick={() => (step = index)}>{entry.label}</button
        >{/each}
    </nav>
    <article>
      <img src={current.image} alt={current.title} />
      <section>
        <h2 id="welcome-tour-title">{current.title}</h2>
        <p>{current.detail}</p>
        <footer>
          {#if step > 0}<button onclick={() => step--}>Back</button
            >{/if}{#if step < steps.length - 1}<button
              class="primary"
              onclick={() => step++}>Next</button
            >{:else}<button
              class="primary"
              disabled={busy}
              onclick={() => finish(role >= 15)}
              >{role >= 15
                ? "Create your first project"
                : t("common.done")}</button
            >{/if}
        </footer>
      </section>
    </article>
  {/if}
  {#if error}<p role="alert">{error}</p>{/if}
</dialog>
