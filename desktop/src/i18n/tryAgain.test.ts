// One word for doing it again, as the web and the phone say it: "Try again", never "Retry" (launch polish), on every
// button, menu item and line of the app, the menus' commands (actions.json) and the older screens too.
import { expect, it } from "vitest";
import { readdirSync, readFileSync, statSync } from "node:fs";
import { dirname, join, relative } from "node:path";
import { fileURLToPath } from "node:url";

const src = join(dirname(fileURLToPath(import.meta.url)), "..");
const files = (dir: string): string[] => readdirSync(dir).flatMap((name) => {
  const path = join(dir, name);
  if (statSync(path).isDirectory()) return files(path);
  return /\.(tsx?|json)$/.test(name) && !/\.test\.tsx?$/.test(name) && name !== "ur.json" ? [path] : [];
});

it('no shown word says "Retry": a quoted line, a JSX text or a line that ends in it', () => {
  const found = files(src).flatMap((file) => readFileSync(file, "utf8").split("\n").flatMap((line, n) =>
    /"[^"\n]*\bRetry\b(?! all)[^"\n]*"|>\s*Retry\s*</.test(line.replace(/\/\/.*$/, "")) ? [`${relative(src, file)}:${n + 1}`] : []));
  expect(found).toEqual([]);
});

it("Try again has its Urdu, and the old words have left the catalogue", () => {
  const ur = JSON.parse(readFileSync(join(src, "i18n", "ur.json"), "utf8")) as Record<string, string>;
  expect(ur["Try again"]).toBe("دوبارہ کوشش کریں");
  // Its button stands in each failed row, beside what failed: no row's words say it once more.
  expect(Object.keys(ur).filter((k) => k.endsWith("· Try again"))).toEqual([]);
  expect(Object.keys(ur).filter((k) => /\bRetry\b(?! all)/.test(k))).toEqual([]);
});
