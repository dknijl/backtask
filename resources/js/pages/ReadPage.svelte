<script lang="ts">
  import { highlightCode } from "../markdown/highlight";
  import { DOMParser as ModelParser, DOMSerializer } from "@tiptap/pm/model";
  import { t } from "../surface";
  import { pageEntities } from "./entities";
  import { bodySchema } from "./schema";
  let { content, html = "", plain, slug, project }: { content: unknown; html?: string; plain: string; slug: string; project: string } = $props();
  let host: HTMLDivElement;
  $effect(() => {
    try {
      let doc;
      try {
        doc = bodySchema.nodeFromJSON(content);
        doc.check();
      } catch {
        const template = document.createElement("template");
        template.innerHTML = html;
        doc = ModelParser.fromSchema(bodySchema).parse(template.content);
      }
      host.replaceChildren(DOMSerializer.fromSchema(bodySchema).serializeFragment(doc.content));
      const entities = pageEntities(slug, project, t);
      for (const node of host.querySelectorAll<HTMLElement>("[data-entity]")) entities.decorate(node);
      for (const input of host.querySelectorAll("input")) input.disabled = true;
    } catch {
      host.textContent = plain;
    }
  });
</script>
<div class="document-body rich-readonly tiptap" bind:this={host} use:highlightCode></div>
