<script lang="ts">
  import { getContext } from "svelte";
  import Icon from "./Icon.svelte";
  import type { NavProject } from "./project";
  import ProjectLogo from "./ProjectLogo.svelte";
  const shell = getContext<{ project: () => NavProject | undefined; slug: () => string }>("plane-project-navigation");
  const project = $derived(shell?.project());
</script>
{#if project}<a class="project-crumb" data-plane-nav href={shell.slug()+"/projects/"+project.id+"/"}>
  <ProjectLogo logo={project.logo_props}/>
  <span>{project.name}</span></a><Icon name="ChevronRight" size={12}/>{/if}
