/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { svelte } from "@sveltejs/vite-plugin-svelte";
import laravel from "laravel-vite-plugin";
import { readFileSync, readdirSync } from "node:fs";
import { defineConfig, type Plugin } from "vite";

function pdfResources(): Plugin {
  return {
    name: "pdf-reader-resources",
    apply: "build",
    generateBundle() {
      for (const folder of ["cmaps", "iccs", "standard_fonts", "wasm"]) {
        const directory = "node_modules/pdfjs-dist/" + folder;
        for (const file of readdirSync(directory)) {
          this.emitFile({type: "asset", fileName: "pdf-resources/" + folder + "/" + file, source: readFileSync(directory + "/" + file)});
        }
      }
    },
  };
}

export default defineConfig({
  build: {
    license: { fileName: "third-party-licenses.md" },
    rolldownOptions: {
      output: {
        // Some production servers only assign a JavaScript MIME type to .js files.
        assetFileNames: asset => asset.names.includes("pdf.worker.min.mjs")
          ? "assets/pdf.worker.min-[hash].js"
          : "assets/[name]-[hash][extname]",
      },
    },
  },
  plugins: [laravel({ input: ["resources/js/web.ts", "resources/js/admin.ts", "resources/js/space.ts"] }), svelte(), pdfResources()],
});
