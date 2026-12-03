/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

/** Report actual multipart progress. Other credentialed API requests continue through fetch. */
export function transferWithProgress(signal: AbortSignal, changed: (percent: number) => void): typeof fetch {
  return (input, options) => {
    if (!(options?.body instanceof FormData)) return fetch(input, { ...options, signal });
    const body = options.body;
    return new Promise<Response>((resolve, reject) => {
      const xhr = new XMLHttpRequest();
      const abort = () => xhr.abort();
      if (signal.aborted) {
        reject(new DOMException("Cancelled", "AbortError"));
        return;
      }
      signal.addEventListener("abort", abort, { once: true });
      xhr.open("POST", String(input));
      xhr.upload.onprogress = (e) => {
        if (e.lengthComputable) changed(Math.round((100 * e.loaded) / e.total));
      };
      xhr.onload = () => resolve(new Response(null, { status: xhr.status }));
      xhr.onerror = () => reject(new Error("Upload failed"));
      xhr.onabort = () => reject(new DOMException("Cancelled", "AbortError"));
      xhr.onloadend = () => signal.removeEventListener("abort", abort);
      xhr.send(body);
    });
  };
}
