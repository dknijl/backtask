/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { fileURLToPath } from "node:url";
import adapter from "@sveltejs/adapter-static";
import { sveltekit } from "@sveltejs/kit/vite";
import { defineConfig, loadEnv } from "vite";

export default defineConfig(({ mode, command, isPreview }) => {
  const envDir = fileURLToPath(new URL("../admin", import.meta.url));
  const env = loadEnv(mode, envDir, "VITE_");
  const devApi = env.VITE_API_BASE_URL || "http://127.0.0.1:8000";
  const publicEnv = command === "serve" && !isPreview ? { ...env, VITE_API_BASE_URL: "" } : env;
  const base = (env.VITE_ADMIN_BASE_PATH ?? "/god-mode").replace(/\/+$/, "");
  if (base !== "" && !base.startsWith("/")) throw new Error("VITE_ADMIN_BASE_PATH must start with /");
  return {
    envDir,
    server: {
      host: "127.0.0.1",
      port: 3001,
      strictPort: true,
      proxy: { "/api": devApi, "/auth": devApi },
    },
    define: { "process.env": JSON.stringify(publicEnv) },
    plugins: [
      sveltekit({
        adapter: adapter({ fallback: "index.html" }),
        appDir: "_admin-svelte",
        paths: { base: base as "" | `/${string}`, relative: false },
      }),
    ],
  };
});
