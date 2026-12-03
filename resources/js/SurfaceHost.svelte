<script lang="ts">
  import { onMount, tick, untrack, type Component } from "svelte";
  import type { Boot } from "./surface";

  let { initial, Page }: { initial: Boot; Page: Component<{ boot: Boot }> } = $props();
  let boot = $state(untrack(() => initial));
  let identity = $state(0);

  onMount(() => {
    let pending: AbortController | null = null;
    async function visit(url: URL, push: boolean) {
      pending?.abort();
      const controller = new AbortController();
      pending = controller;
      try {
        const response = await fetch(url, {
          signal: controller.signal,
          headers: { Accept: "text/html" },
          cache: "no-store",
          credentials: "same-origin",
        });
        if (!response.ok || new URL(response.url).origin !== location.origin) throw new Error("Navigation failed");
        const document = new DOMParser().parseFromString(await response.text(), "text/html");
        const source = document.getElementById("plane-boot")?.textContent;
        if (!source) throw new Error("Missing page boot data");
        const next = JSON.parse(source) as Boot;
        if (controller.signal.aborted) return;
        const destination = new URL(response.url);
        destination.hash = url.hash;
        if (push) history.pushState(null, "", destination);
        else history.replaceState(null, "", destination);
        boot = next;
        identity++;
        await tick();
        const heading = window.document.querySelector("main h1");
        if (heading instanceof HTMLElement) {
          heading.tabIndex = -1;
          heading.focus({ preventScroll: true });
        }
        if (destination.hash)
          window.document.getElementById(decodeURIComponent(destination.hash.slice(1)))?.scrollIntoView();
        else window.scrollTo(0, 0);
      } catch {
        if (!controller.signal.aborted) location.assign(url);
      }
    }
    function click(event: MouseEvent) {
      if (
        event.button !== 0 ||
        event.altKey ||
        event.ctrlKey ||
        event.metaKey ||
        event.shiftKey ||
        event.defaultPrevented
      )
        return;
      const link = event.target instanceof Element && event.target.closest("a[data-plane-nav]");
      if (
        !(link instanceof HTMLAnchorElement) ||
        link.hasAttribute("download") ||
        link.target ||
        link.origin !== location.origin
      )
        return;
      event.preventDefault();
      void visit(new URL(link.href), true);
    }
    const back = () => void visit(new URL(location.href), false);
    document.addEventListener("click", click);
    window.addEventListener("popstate", back);
    return () => {
      pending?.abort();
      document.removeEventListener("click", click);
      window.removeEventListener("popstate", back);
    };
  });
</script>
{#key identity}<Page {boot} />{/key}
