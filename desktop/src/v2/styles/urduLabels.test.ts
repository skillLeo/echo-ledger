// A panel's group label ("During a call", "کال کے دوران") is the small grey label in Urdu too: Nastaliq's smallest
// size is the rows' own, so the label keeps the caption's weight (bold Nastaliq read as a heading over its rows) and
// the secondary colour.
import { expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const v2 = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "v2.css"), "utf8");

it("in Urdu a panel's group label is the caption's weight, in the secondary colour", () => {
  expect(v2).toMatch(/\n:lang\(ur\) \.el-nav-section__title \{ font-weight: var\(--el-text-caption-weight\); \}/);
  expect(v2).toMatch(/\.el-panel \.el-nav-section__title, \.el-panel \.el-nav-section__link \{[^}]*color: var\(--el-role-text-secondary\)/);
});
