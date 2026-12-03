/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import { getDocument, GlobalWorkerOptions } from "pdfjs-dist";
import workerUrl from "pdfjs-dist/build/pdf.worker.min.mjs?url";

// The worker and its Japanese character maps use the same pinned distribution.
GlobalWorkerOptions.workerSrc = workerUrl;
const resources = import.meta.env.DEV
  ? new URL("/node_modules/pdfjs-dist/", import.meta.url).href
  : new URL(/* @vite-ignore */ "../pdf-resources/", import.meta.url).href;

export function openPdf(data: ArrayBuffer) {
  return getDocument({
    data,
    cMapUrl: resources + "cmaps/",
    cMapPacked: true,
    iccUrl: resources + "iccs/",
    wasmUrl: resources + "wasm/",
    standardFontDataUrl: resources + "standard_fonts/",
    enableXfa: false,
    maxImageSize: 32_000_000,
  });
}
