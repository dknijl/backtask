/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { fileURLToPath } from "node:url";
import { svelte } from "@sveltejs/vite-plugin-svelte";
import laravel from "laravel-vite-plugin";
import { defineConfig } from "vite";

export default defineConfig({
  build: { license: { fileName: "third-party-licenses.md" } },
  resolve: {
    alias: {
      "@plane/i18n/client": fileURLToPath(new URL("./packages/i18n/src/client.ts", import.meta.url)),
    },
  },
  plugins: [laravel({ input: ["resources/js/web.ts", "resources/js/admin.ts", "resources/js/space.ts"] }), svelte()],
});
