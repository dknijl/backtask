/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

const documentMimeTypes = new Set([
  "application/pdf", "application/msword", "application/vnd.ms-excel", "application/vnd.ms-powerpoint",
  "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
  "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
  "application/vnd.openxmlformats-officedocument.presentationml.presentation",
]);

export function isPreviewDocument(name: string, mime = "") {
  return documentMimeTypes.has(mime) || /\.(pdf|docx?|xlsx?|pptx?)$/i.test(name);
}

export function previewUrl(href: string, origin: string) {
  const url = new URL(href, origin);
  if (url.origin !== origin) throw new Error("Expected a local attachment");
  // Use the Laravel route directly, before Apache can redirect to its upstream origin.
  url.pathname = url.pathname.replace(/\/+$/, "");
  url.searchParams.delete("download");
  url.searchParams.set("preview", "1");
  return url.href;
}
