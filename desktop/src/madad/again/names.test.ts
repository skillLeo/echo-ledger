// "Listen again" and the pages of the deal both call their parts "mdg-…", and the window has the styles of both. A name that stands in
// both draws the one like the other: the sentence that is read back fell apart into columns, one for each number in it.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { expect, it } from "vitest";

const here = dirname(fileURLToPath(import.meta.url));
const namesIn = (...files: string[]) => new Set(files.flatMap((file) => [...readFileSync(join(here, file), "utf8").replace(/\/\*[\s\S]*?\*\//g, "").matchAll(/\.(mdg-[\w-]+)/g)].map(([, name]) => name)));

it("no part of a line has the name of a part of the deal", () => {
  const [line, deal] = [namesIn("again.css"), namesIn("../agreed/agreed.css", "../agreed/live.css")];
  expect(line.size).toBeGreaterThan(10);
  expect(deal.size).toBeGreaterThan(10);
  expect([...line].filter((name) => deal.has(name))).toEqual([]);
});
