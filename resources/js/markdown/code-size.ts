/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
/** Shiki's document limit counts UTF-16 units; its line limit counts Unicode code points. */
export function fitsHighlightLimits(source: string) {
  if (source.length > 65_536) return false;
  const lineLimit = 4_000;
  for (let start = 0; start + lineLimit <= source.length; ) {
    const newline = source.indexOf("\n", start);
    const end = newline === -1 ? source.length : newline;
    if (end - start >= lineLimit) {
      let points = 0;
      for (const _ of source.slice(start, end)) {
        if (++points === lineLimit) return false;
      }
    }
    start = end + 1;
  }
  return true;
}
