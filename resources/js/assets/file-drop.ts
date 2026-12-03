/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
type FileDropOptions = { enabled: boolean; select: (files: File[], event: DragEvent) => void };

export function fileDrop(node: HTMLElement, options: FileDropOptions | undefined) {
  const hasFiles = (event: DragEvent) => event.dataTransfer?.types.includes("Files");
  function over(event: DragEvent) {
    if (!options || !hasFiles(event) || !event.dataTransfer) return;
    event.preventDefault();
    event.stopPropagation();
    event.dataTransfer.dropEffect = options.enabled ? "copy" : "none";
    node.toggleAttribute("data-file-drop-active", options.enabled);
  }
  function leave(event: DragEvent) {
    if (!(event.relatedTarget instanceof Node) || !node.contains(event.relatedTarget)) {
      node.removeAttribute("data-file-drop-active");
    }
  }
  function drop(event: DragEvent) {
    if (!options || !hasFiles(event) || !event.dataTransfer) return;
    event.preventDefault();
    event.stopPropagation();
    node.removeAttribute("data-file-drop-active");
    const files = Array.from(event.dataTransfer.files);
    if (options.enabled && files.length) options.select(files, event);
  }
  node.addEventListener("dragover", over);
  node.addEventListener("dragleave", leave);
  node.addEventListener("drop", drop);
  return {
    update(next: FileDropOptions | undefined) {
      options = next;
      if (!next?.enabled) node.removeAttribute("data-file-drop-active");
    },
    destroy() {
      node.removeEventListener("dragover", over);
      node.removeEventListener("dragleave", leave);
      node.removeEventListener("drop", drop);
    },
  };
}
