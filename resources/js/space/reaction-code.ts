/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
export function reactionEmoji(raw: string): string {
  if (!/^\d{1,7}(-\d{1,7})*$/.test(raw)) return raw;
  const values = raw.split("-").map(Number);
  return values.every((value) => value > 0 && value <= 0x10ffff && (value < 0xd800 || value > 0xdfff))
    ? String.fromCodePoint(...values)
    : raw;
}

export function reactionCode(emoji: string): string {
  return Array.from(emoji, (char) => char.codePointAt(0)).join("-");
}

export function reactionIdentity(raw: string): string {
  return reactionEmoji(raw).replace(/[\ufe0e\ufe0f]/gu, "");
}
