import assert from "node:assert/strict";
import test from "node:test";
import { codeTokens } from "../../resources/js/markdown/tokens.ts";
import { fitsHighlightLimits } from "../../resources/js/markdown/code-size.ts";

test("Shiki keeps the source intact and produces separate light and dark token colors", async () => {
  const source = 'const caption = "<button>日本語</button>";\nconsole.log(caption);\n';
  const lines = await codeTokens(source, "JS");
  assert.equal(lines.map((line) => line.map((token) => token.content).join("")).join("\n"), source);
  assert.ok(lines.flat().some((token) => token.variants.light.color !== token.variants.dark.color));
  for (const token of lines.flat())
    assert.equal(source.slice(token.offset, token.offset + token.content.length), token.content);
});
test("Unknown languages and oversized code stay plain", async () => {
  for (const language of ["constructor", "__proto__", "nonexistent-language"])
    assert.equal(await codeTokens("abc", language), null);
  assert.equal(await codeTokens("x".repeat(4000), "js"), null);
  assert.equal(await codeTokens("abc\n".repeat(20000), "js"), null);
});

test("highlight limits keep the previous Unicode line and document boundaries", () => {
  for (const glyph of ["a", "漢", "😀", "\ud800", "\udc00", "\r", "\u2028"]) {
    for (const length of [3998, 3999, 4000, 4001]) {
      const line = glyph.repeat(length);
      for (const source of [line, "最初\n" + line + "\n終", line + "\n" + line]) {
        assert.equal(fitsHighlightLimits(source), length < 4000);
      }
    }
  }
  const limit = "短い行\n".repeat(16384);
  assert.equal(limit.length, 65536);
  assert.equal(fitsHighlightLimits(limit), true);
  assert.equal(fitsHighlightLimits(limit + "x"), false);
  assert.equal(fitsHighlightLimits("😀".repeat(3999) + "\n".repeat(16)), true);
});
