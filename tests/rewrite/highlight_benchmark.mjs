/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import assert from "node:assert/strict";
import { createHash } from "node:crypto";
import { mkdtemp, readFile, rm, writeFile } from "node:fs/promises";
import { arch, cpus, platform, release, tmpdir, totalmem } from "node:os";
import { join, resolve } from "node:path";
import { build } from "vite";
import { launchBrowser } from "../frontend/browser/engines.mjs";

// Run from the repository root: node tests/rewrite/highlight_benchmark.mjs
// With locally installed Chrome: PLANE_TEST_BROWSER_CHANNEL=chrome node tests/rewrite/highlight_benchmark.mjs
// Both bundles use the production Svelte action and Shiki. Only the baseline size check is substituted.
const tmp = await mkdtemp(join(tmpdir(), "plane-highlight-benchmark-"));
const rounds = 24;
const original = "export function fitsHighlightLimits(s) { return s.length <= 65536 && !/[^\\n]{4000}/u.test(s); }";
const limits = resolve("resources/js/markdown/code-size.ts");
const entry = resolve("resources/js/markdown/highlight.ts");
const css = await readFile("resources/css/code-highlight.css", "utf8");
const fixtures = [];
for (const [path, lang] of [
  ["resources/js/issues/IssueAnalytics.svelte", "svelte"],
  ["resources/js/backtask/text.ts", "typescript"],
  ["resources/js/pages/editor.ts", "typescript"],
  ["resources/css/page-editor.css", "css"],
]) {
  const source = await readFile(path, "utf8");
  fixtures.push({ path, lang, source, sha256: createHash("sha256").update(source).digest("hex") });
}

async function render({ side, fixture, round, dark }) {
  const { highlightCode } = await import("/" + side + "/highlight.js");
  const revision = "更新 " + round;
  const comment = fixture.lang === "svelte" ? "<!-- " + revision + " -->" : "/* " + revision + " */";
  const source = comment + "\n" + fixture.source;
  const container = document.createElement("article");
  const pre = document.createElement("pre");
  const code = document.createElement("code");
  code.className = "language-" + fixture.lang;
  code.textContent = source;
  pre.append(code);
  container.append(pre);
  document.documentElement.dataset.theme = dark ? "dark" : "light";
  document.body.replaceChildren(container);
  const ready = new Promise((resolve, reject) => {
    const timeout = setTimeout(() => reject(new Error("Highlight did not complete")), 20000);
    const observer = new MutationObserver(() => {
      if (pre.classList.contains("plane-highlighted-code")) {
        observer.disconnect();
        clearTimeout(timeout);
        resolve();
      }
    });
    observer.observe(pre, { attributes: true });
  });
  const start = performance.now();
  const action = highlightCode(container);
  await ready;
  const height = pre.offsetHeight; // Include style recalculation and layout.
  const ms = performance.now() - start;
  action.destroy();
  if (code.textContent !== source) throw new Error("Highlighted code changed the source");
  const tokens = [...code.querySelectorAll("span")];
  const contrasting = tokens.find(
    (node) => node.style.getPropertyValue("--code-light") !== node.style.getPropertyValue("--code-dark")
  );
  if (!contrasting || !height || !tokens.length) throw new Error("Missing themed tokens or layout");
  return { ms, height, color: getComputedStyle(contrasting).color, tokenCount: tokens.length, html: code.innerHTML };
}

function stats(values) {
  const sorted = values.toSorted((a, b) => a - b);
  const at = (fraction) => Number(sorted[Math.ceil(sorted.length * fraction) - 1].toFixed(2));
  return { p50: at(0.5), p95: at(0.95) };
}

let browser;
try {
  for (const side of ["baseline", "candidate"]) {
    let overridden = false;
    await build({
      configFile: false,
      publicDir: false,
      logLevel: "error",
      base: "/" + side + "/",
      plugins:
        side === "baseline"
          ? [
              {
                name: "retained-highlight-limit",
                enforce: "pre",
                transform(_code, id) {
                  if (id === limits) {
                    overridden = true;
                    return original;
                  }
                },
              },
            ]
          : [],
      build: {
        outDir: join(tmp, side),
        rolldownOptions: {
          input: entry,
          preserveEntrySignatures: "strict",
          output: { entryFileNames: "highlight.js" },
        },
      },
    });
    assert.equal(overridden, side === "baseline");
  }
  browser = await launchBrowser();
  const page = await browser.newPage({ viewport: { width: 1280, height: 800 } });
  await page.route("http://highlight.test/**", async (route) => {
    const path = new URL(route.request().url()).pathname;
    if (path === "/")
      return route.fulfill({
        contentType: "text/html",
        body: "<!doctype html><style>" + css + "</style><body></body>",
      });
    const file = join(tmp, path);
    if (!file.startsWith(tmp + "/")) throw new Error("Invalid fixture path");
    await route.fulfill({ path: file });
  });
  await page.goto("http://highlight.test/");
  const samples = Object.fromEntries(
    fixtures.map((f) => [f.path, { baseline: [], candidate: [], paired: [], colors: new Set() }])
  );
  for (let round = -2; round < rounds; round++) {
    for (const [index, fixture] of fixtures.entries()) {
      const order = (round + index) % 2 === 0 ? ["baseline", "candidate"] : ["candidate", "baseline"];
      const pair = {};
      for (const side of order) {
        const { ms, html, ...rest } = await page.evaluate(render, { side, fixture, round, dark: round % 2 === 0 });
        pair[side] = { ms, signature: { ...rest, sha256: createHash("sha256").update(html).digest("hex") } };
      }
      assert.deepEqual(pair.baseline.signature, pair.candidate.signature);
      if (round >= 0) {
        const row = samples[fixture.path];
        for (const side of order) row[side].push(pair[side].ms);
        row.paired.push(pair.baseline.ms - pair.candidate.ms);
        row.colors.add(pair.candidate.signature.color);
      }
    }
  }
  const inputs = [
    "package-lock.json",
    "resources/js/markdown/code-size.ts",
    "resources/js/markdown/tokens.ts",
    "resources/js/markdown/highlight.ts",
    "resources/css/code-highlight.css",
    "tests/rewrite/highlight_benchmark.mjs",
  ];
  const sourceHashes = Object.fromEntries(
    await Promise.all(
      inputs.map(async (path) => [
        path,
        createHash("sha256")
          .update(await readFile(path))
          .digest("hex"),
      ])
    )
  );
  const dependencies = {};
  for (const name of ["shiki", "vite", "playwright-core"])
    dependencies[name] = JSON.parse(await readFile("node_modules/" + name + "/package.json", "utf8")).version;
  const report = {
    recordedAt: new Date().toISOString(),
    browser: browser.version(),
    node: process.version,
    cpu: cpus()[0].model,
    logicalCpus: cpus().length,
    memoryGiB: totalmem() / 2 ** 30,
    system: [platform(), release(), arch()].join(" "),
    dependencies,
    sourceHashes,
    command:
      "PLANE_TEST_BROWSER_CHANNEL=chrome PLANE_PERFORMANCE_RECEIPT=highlight.json node tests/rewrite/highlight_benchmark.mjs",
    method: {
      baseline: original,
      warmupPairsPerFile: 2,
      measuredPairsPerFile: rounds,
      viewport: "1280x800",
      order: "Baseline/candidate order alternates by round and file. Each pair uses the same revised source and theme.",
      timed:
        "Production highlightCode starts, tokenizes the entire new code block in both themes, replaces the DOM and flushes style and layout.",
      excluded:
        "Browser startup, bundle and grammar loading, creating the plain code element, correctness checks, and presentation to the physical screen.",
      checks:
        "Original text on both sides; identical SHA-256 of token HTML, computed token color, token count and layout height for every pair. Each file displays different computed light and dark colors.",
    },
    rounds,
    fixtures: {},
  };
  for (const fixture of fixtures) {
    const row = samples[fixture.path];
    assert.equal(row.colors.size, 2, "Both color schemes must render visibly different token colors");
    report.fixtures[fixture.path] = {
      sha256: fixture.sha256,
      utf16Units: fixture.source.length,
      baselineMs: stats(row.baseline),
      candidateMs: stats(row.candidate),
      pairedSavingsMs: stats(row.paired),
      fasterPairs: row.paired.filter((x) => x > 0).length,
      rawMs: { baseline: row.baseline, candidate: row.candidate },
    };
    console.log(fixture.path, JSON.stringify({ ...report.fixtures[fixture.path], rawMs: undefined }));
  }
  console.log(report.browser, report.node, report.cpu, rounds + " measured pairs per fixture");
  if (process.env.PLANE_PERFORMANCE_RECEIPT)
    await writeFile(process.env.PLANE_PERFORMANCE_RECEIPT, JSON.stringify(report, null, 2) + "\n");
} finally {
  await browser?.close();
  await rm(tmp, { recursive: true, force: true });
}
