import assert from "node:assert/strict";
import test from "node:test";
import { reactionCode, reactionEmoji, reactionIdentity } from "../../resources/js/space/reaction-code.ts";

test("renders legacy decimal emoji sequences, literal glyphs and skin tones", () => {
  for (const emoji of ["👍", "👩🏿‍💻", "🇯🇵", "❤️"]) assert.equal(reactionEmoji(reactionCode(emoji)), emoji);
  assert.equal(reactionCode("👍"), "128077");
  assert.equal(reactionIdentity("128077"), reactionIdentity("👍️"));
  assert.equal(reactionEmoji("9999999"), "9999999");
});
