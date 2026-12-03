/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import assert from "node:assert/strict";
import { writeFile } from "node:fs/promises";
import { relative } from "node:path";
import { build } from "vite";

const output = process.argv[2];
assert.ok(output, "Pass the output JSON path");
const result = await build({ build: { write: false }, logLevel: "error" });
const chunks = (Array.isArray(result) ? result : [result])
  .flatMap((bundle) => bundle.output)
  .filter((entry) => entry.type === "chunk")
  .map((entry) => ({
    filename: entry.fileName,
    entry: entry.facadeModuleId ? relative(process.cwd(), entry.facadeModuleId) : null,
    imports: entry.imports,
    dynamicImports: entry.dynamicImports,
    modules: entry.moduleIds.map((id) => id.replace(process.cwd() + "/", "")).sort(),
  }));
for (const surface of ["web", "admin", "space"]) {
  assert.ok(chunks.some((chunk) => chunk.entry === "resources/js/" + surface + ".ts"), surface);
}
const reference = chunks.flatMap((chunk) => chunk.modules).filter((id) =>
  /(?:^|\/)node_modules\/(?:react|react-dom|next|@react-router\/node)(?:\/|$)|(?:^|\/)apps\/(?:web|space|admin)\//u.test(id));
assert.deepEqual(reference, []);
await writeFile(output, JSON.stringify(chunks, null, 2) + "\n");
console.log(chunks.length + " generated chunks, " + new Set(chunks.flatMap((entry) => entry.modules)).size + " modules");
