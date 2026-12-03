<script lang="ts">
  import { onMount } from "svelte";
  import { HocuspocusProvider } from "@hocuspocus/provider";
  import type { EditorView } from "@tiptap/pm/view";
  import { IndexeddbPersistence } from "y-indexeddb";
  import * as Y from "yjs";
  import { t } from "../surface";
  import { pageBackup, binaryBase64, DocumentUnavailable } from "./backup";
  import { pageEntities } from "./entities";
  import { fileDrop } from "../assets/file-drop";
  import EditorTools from "./EditorTools.svelte";
  import { documentDiffText } from "./markdown";
  import { pageEditor, versionContent } from "./editor";

  let {
    id,
    project,
    saved = $bindable(false),
    slug,
    actor,
    socketPath,
    initialTitle,
    initialText,
  }: {
    id: string;
    project: string;
    saved?: boolean;
    slug: string;
    actor: string;
    socketPath: string;
    initialTitle: string;
    initialText: string;
  } = $props();
  let titleHost = $state<HTMLDivElement>(),
    bodyHost = $state<HTMLDivElement>();
  let status = $state("common.connecting");
  let ready = $state(false);
  let blocked = $state(false);
  let body = $state.raw<EditorView>(),
    title: EditorView | undefined,
    tools = $state<EditorTools>();
  let uploading = $state(false);
  let selection = $state(0);
  $effect(() => {
    saved = ready && (sessionOpen || backupOpen) && !blocked && !unsaved;
  });
  export function comparisonText() {
    return body ? documentDiffText(body.state.doc.toJSON(),body.state.doc.textContent) : initialText;
  }
  export function restore(snapshot: string) {
    if (!body || !title || !saved) throw new Error("Editor is unavailable");
    const prior = versionContent(snapshot);
    if (!prior.body) throw new Error("Missing version");
    body.dispatch(body.state.tr.replaceWith(0, body.state.doc.content.size, prior.body.content));
    if (prior.title) title.dispatch(title.state.tr.replaceWith(0, title.state.doc.content.size, prior.title.content));
  }
  let unsaved = $state(false);
  let sessionOpen = $state(false),
    backupOpen = $state(false);

  onMount(() => {
    function warn(event:BeforeUnloadEvent){if(unsaved){event.preventDefault();event.returnValue=""}}
    function confirmLeave(event:MouseEvent){if(!unsaved || event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey)return;
      const link=event.target instanceof Element?event.target.closest<HTMLAnchorElement>("a[data-plane-nav]"):null;
      if(link && !link.target && !window.confirm(t("project_wiki.discard"))){event.preventDefault();event.stopImmediatePropagation()}}
    window.addEventListener("beforeunload",warn);document.addEventListener("click",confirmLeave,true);
    const doc = new Y.Doc();
    // Preserve pending edits written by the legacy editor on this same origin.
    const storage = new IndexeddbPersistence(id, doc);
    let closed = false;
    let provider: HocuspocusProvider | undefined;

    const endpoint = new URL(socketPath, location.origin);
    endpoint.protocol = location.protocol === "https:" ? "wss:" : "ws:";
    endpoint.search = new URLSearchParams({ documentType: "project_page", workspaceSlug: slug }).toString();

    function startEditor() {
      if (!ready && titleHost && bodyHost) {
        title = pageEditor(titleHost, doc, "title", t("common.title"));
        body = pageEditor(bodyHost, doc, "default", t("description"), {
          slash: () => void tools?.showBlocks(),
          mention: () => tools?.showMention(),
          selection: () => selection++,
          nodeViews: pageEntities(slug, project, t).nodeViews,
        });
        ready = true;
      }
    }
    const backupPath =
      "/api/workspaces/" +
      encodeURIComponent(slug) +
      "/projects/" +
      encodeURIComponent(project) +
      "/pages/" +
      encodeURIComponent(id) +
      "/description/";
    const backupOrigin = Symbol("http");
    let sending = false,
      revision = 0,
      storageReady = false,
      lastBackup = -1;
    doc.on("update", (_update: Uint8Array, origin: unknown) => {
      if (origin !== backupOrigin) {
        revision++;
        if (!sessionOpen) unsaved = true;
      }
    });
    async function synchronizeBackup() {
      if (closed || blocked || sessionOpen || sending || !storageReady) return;
      sending = true;
      try {
        const snapshot = await pageBackup(backupPath, { initialize: true });
        if (closed || blocked || sessionOpen || !snapshot.description_binary) return;
        Y.applyUpdate(
          doc,
          Uint8Array.from(atob(snapshot.description_binary), (c) => c.charCodeAt(0)),
          backupOrigin
        );
        startEditor();
        backupOpen = true;
        const stamp = revision;
        if (lastBackup !== stamp) {
          await pageBackup(backupPath, { description_binary: binaryBase64(Y.encodeStateAsUpdate(doc)) });
          lastBackup = stamp;
        }
        if (!closed && !sessionOpen) {
          unsaved = revision !== stamp;
          status = unsaved ? "saving" : "common.connected";
        }
      } catch (error) {
        if (closed || sessionOpen) return;
        if (error instanceof DocumentUnavailable) stopEditing();
        else {
          backupOpen = false;
          status = "common.connecting";
        }
      } finally {
        sending = false;
      }
    }
    const interval = window.setInterval(() => void synchronizeBackup(), 3000);
    function stopEditing() {
      blocked = true;
      backupOpen = false;
      sessionOpen = false;
      status = "page_navigation_pane.tabs.version_history.view_only";
      title?.setProps({ editable: () => false });
      body?.setProps({ editable: () => false });
      provider?.disconnect();
    }
    async function connect() {
      await storage.whenSynced;
      storageReady = true;
      if (closed) return;
      provider = new HocuspocusProvider({
        name: id,
        url: endpoint.href,
        token: JSON.stringify({ id: actor }),
        document: doc,
        onAuthenticated: ({ scope }) => {
          if (scope !== "read-write") stopEditing();
        },
        onAuthenticationFailed: stopEditing,
        onClose: ({ event }) => {
          if (closed || blocked) return;
          if (event.code === 1008) {
            stopEditing();
            return;
          }
          sessionOpen = false;
          if (backupOpen) return;
          status = "common.connecting";
        },
        onSynced: ({ state }) => {
          if (!state || closed || blocked || !provider?.isAuthenticated || !titleHost || !bodyHost) return;
          sessionOpen = true;
          backupOpen = false;
          startEditor();
          status = provider.hasUnsyncedChanges ? "saving" : "common.connected";
        },
        onUnsyncedChanges: ({ number }) => {
          if (closed || blocked) return;
          if (!sessionOpen && backupOpen) return;
          unsaved = number > 0;
          if (sessionOpen) status = unsaved ? "saving" : "common.connected";
        },
      });
    }
    void connect().catch(stopEditing);
    return () => {
      window.removeEventListener("beforeunload",warn);document.removeEventListener("click",confirmLeave,true);
      closed = true;
      clearInterval(interval);
      title?.destroy();
      body?.destroy();
      provider?.destroy();
      doc.destroy();
    };
  });
</script>
<p role="status" data-document-transport={sessionOpen?"socket":backupOpen?"http":"connecting"} data-document-status={blocked ? "unavailable" : ready && (sessionOpen||backupOpen) && !unsaved ? "saved" : "pending"}>{t(status)}</p>
{#if blocked}<p role="alert">{t("editor_is_not_ready_to_discard_changes")}</p>{/if}
{#if !ready}<h1>{initialTitle}</h1><p class="description">{initialText}</p>{/if}
<div class="document-title" bind:this={titleHost}></div>
{#if ready && !blocked && body}
  <EditorTools bind:this={tools} bind:uploading view={body} {selection} {id} {slug} {project} assetPath={"/api/assets/v2/workspaces/"+encodeURIComponent(slug)+"/projects/"+encodeURIComponent(project)+"/"}/>
{/if}
<div class="document-body" use:fileDrop={{enabled:ready && !blocked && !uploading && !!tools, select:(files,event)=>void tools?.insertFiles(files,event)}} bind:this={bodyHost}></div>
