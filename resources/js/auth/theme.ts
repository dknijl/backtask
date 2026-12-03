/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import { THEME_OPTIONS } from "../../../packages/constants/src/themes";
import { applyCustomTheme, clearCustomTheme } from "../../../packages/utils/src/theme/theme-application";

export { THEME_OPTIONS };
export type Palette = { primary: string; background: string; darkPalette: boolean };
export type ProfileTheme = Partial<Palette> & { theme?: string };
export const defaultPalette: Palette = { primary: "#3f76ff", background: "#1a1a1a", darkPalette: false };
export function palette(value: unknown): Palette | null {
  if (typeof value !== "object" || value === null) return null;
  const { primary, background, darkPalette } = value as Partial<Palette>;
  const hex = /^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/iu;
  return typeof primary === "string" &&
    hex.test(primary) &&
    typeof background === "string" &&
    hex.test(background) &&
    (darkPalette === undefined || typeof darkPalette === "boolean")
    ? { primary, background, darkPalette: darkPalette ?? false }
    : null;
}
export function rememberTheme(theme: ProfileTheme) {
  if (!THEME_OPTIONS.some((item) => item.value === theme.theme)) return;
  localStorage.setItem("theme", theme.theme!);
  const colors = palette(theme);
  if (colors) localStorage.setItem("plane-custom-palette", JSON.stringify(colors));
  applyStoredTheme();
}
export function applyStoredTheme() {
  const value = localStorage.getItem("theme");
  const name = THEME_OPTIONS.find((item) => item.value === value)?.value ?? "system";
  const root = document.documentElement;
  if (name === "custom") {
    let saved = defaultPalette;
    try {
      saved = palette(JSON.parse(localStorage.getItem("plane-custom-palette") ?? "null")) ?? saved;
    } catch {
      /* Use default colors for stale preferences. */
    }
    applyCustomTheme(saved.primary, saved.background, saved.darkPalette ? "dark" : "light");
    root.style.colorScheme = saved.darkPalette ? "dark" : "light";
  } else if (root.dataset.theme === "custom") {
    clearCustomTheme();
    root.style.removeProperty("color-scheme");
  }
  root.dataset.theme =
    name === "system" ? (matchMedia("(prefers-color-scheme: dark)").matches ? "dark" : "light") : name;
}
