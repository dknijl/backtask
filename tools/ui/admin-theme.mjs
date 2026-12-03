/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
// Run against the compiled reference Admin to refresh the offline Laravel stylesheet.
import { readFileSync, readdirSync, realpathSync, writeFileSync } from "node:fs";
import { createRequire } from "node:module";
import { join } from "node:path";

const require = createRequire(realpathSync("apps/admin-svelte/node_modules/@tailwindcss/postcss/dist/index.js"));
const postcss = require("postcss");
const assets = "apps/admin-svelte/build/_admin-svelte/immutable/assets";
const original = postcss.parse(readFileSync(join(assets, readdirSync(assets).find((name) => /^0\..*\.css$/.test(name))), "utf8"));
const directories = ["resources/js/admin", "resources/js/auth", "resources/js/space"];
const sources = directories.flatMap((dir) => readdirSync(dir).filter((name) => name.endsWith(".svelte")).map((name) => join(dir, name)));
sources.push("resources/js/Admin.svelte", "resources/js/workspace/WorkspaceCreate.svelte");
const names = new Set(["hidden", "admin-fields", "primary-action", ...sources.flatMap((file) => readFileSync(file, "utf8").match(/[A-Za-z0-9@:_./!=#[\]%-]+/g) ?? [])]);
const scope = postcss.atRule({ name: "scope", params: "(.plane-original)" });
const tokens = [];
const deps = new Set();
function variables(value) { for (const m of value.matchAll(/var\((--[\w-]+)/g)) deps.add(m[1]); }
for (const file of ["auth", "admin", "profile", "space", "onboarding"]) {
  const path = "resources/css/" + file + ".css";
  if (readdirSync("resources/css").includes(file + ".css")) variables(readFileSync(path,"utf8"));
}
function include(rule) {
  const selectors = rule.selector.replaceAll("\\", "");
  if (selectors.includes(":root") && rule.nodes.some((n) => n.prop?.startsWith("--"))) {
    tokens.push(rule);
    return false;
  }
  const className = rule.selector.match(/^\.((?:\\.|[\w-])+)/)?.[1]?.replaceAll("\\", "");
  return !className || names.has(className);
}
function select(node) {
  if (node.type === "rule") {
    if (!include(node)) return;
    const rule = node.clone();
    rule.selector = rule.selector.replace(/:root|:host|\bhtml\b|\bbody\b/g, ":scope");
    rule.selectors = rule.selectors.map((selector) => selector.startsWith(":scope") ? selector : ":scope " + selector);
    rule.walkDecls((d) => variables(d.value));
    return rule;
  }
  if (node.type !== "atrule" || !["media","supports","layer"].includes(node.name)) return;
  const inner = node.nodes?.map(select).filter(Boolean) ?? [];
  if (node.name === "layer") return inner;
  if (inner.length) return node.clone({ nodes: inner.flat() });
}
for (const node of original.nodes.flatMap(select).flat().filter(Boolean)) scope.append(node);
let previous = -1;
while (previous !== deps.size) {
  previous = deps.size;
  for (const rule of tokens) for (const d of rule.nodes) if (deps.has(d.prop)) variables(d.value);
}
const declarations = tokens.flatMap((r) => {
  const values = r.nodes.filter((d) => deps.has(d.prop));
  if (!values.length) return [];
  return r.clone({ selector: r.selector.replaceAll(":root", ":scope").replaceAll(":host", ":scope"), nodes: values.map((d) => d.clone()) });
});
scope.prepend(...declarations);
const reset = ':scope :where(main,aside,header,nav,section,button,input,select,fieldset,form,label,a,h1,h2,h3,p,ul,li){all:revert}';
const defaults = [];
original.walkAtRules("property", (property) => {
  const initial = property.nodes?.find((node) => node.prop === "initial-value");
  if (initial && deps.has(property.params)) defaults.push(property.params + ":" + initial.value);
});
const css = '/* Generated from the reference Admin Svelte build by tools/ui/admin-theme.mjs. */\n'+scope.toString().replace('{','{'+reset+':scope {'+defaults.join(';')+'}').replaceAll('}', '}\n');
writeFileSync("resources/css/plane-reference.css",css);
