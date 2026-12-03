/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
export function chartPoints(values: number[], maximum: number) {
  const denominator = Math.max(1, maximum);
  return values.map((value, i) => [
    values.length === 1 ? 300 : 36 + (i * 540) / (values.length - 1),
    155 - (value / denominator) * 140,
  ]);
}
