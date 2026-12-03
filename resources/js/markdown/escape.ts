/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
/** Preserve literal text when writing a CommonMark label or paragraph. */
export function markdownText(value: string) {
  return value
    .replace(/[\\`*_{}[\]<>#!~|&]/gu, "\\$&")
    .replace(/^( {0,3})([-+])/gmu, "$1\\$2")
    .replace(/^( {0,3}\d{1,9})([.)])(?=\s|$)/gmu, "$1\\$2");
}

/** Destinations and quoted titles have different escaping rules from visible text. */
export function markdownDestination(href: string, title?: string | null) {
  const destination = "<" + href.replace(/[\\<>&]/gu, "\\$&") + ">";
  return title == null ? destination : destination + ' "' + title.replace(/[\\"&]/gu, "\\$&") + '"';
}
