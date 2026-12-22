// Code, paths and key chips: the mono face names Menlo (every Mac) and Consolas (every Windows) before the generic
// monospace, which Chromium and Windows 10's WebView2 draw as Courier when ui-monospace, SF Mono and Cascadia Mono
// aren't there. tokens/ (the shared source) ends at monospace; the desktop's own styles name the two after the shared
// faces, in both the v2 token and the older screens' --font-mono.
import { expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const v2 = readFileSync(join(here, "v2.css"), "utf8");
const styles = readFileSync(join(here, "..", "..", "styles.css"), "utf8");
const tokens = readFileSync(join(here, "..", "..", "tokens.css"), "utf8");
const faces = (css: string, name: string) => {
  const m = new RegExp(`${name}:\\s*([^;]+);`).exec(css);
  expect(m, name).not.toBeNull();
  return m![1].split(",").map((f) => f.trim().replace(/^"|"$/g, ""));
};
const beforeGeneric = (list: string[]) => {
  const generic = list.indexOf("monospace");
  expect(generic, list.join(", ")).toBe(list.length - 1);
  for (const face of ["Menlo", "Consolas"]) {
    expect(list, face).toContain(face);
    expect(list.indexOf(face), face).toBeLessThan(generic);
  }
};

it("the v2 mono token names Menlo and Consolas before monospace, after the shared faces", () => {
  const shared = faces(tokens, "--el-font-family-mono");
  for (const name of ["--el-font-family-mono", "--el-text-mono-font"]) {
    const list = faces(v2.slice(v2.indexOf(":root {")), name);
    if (list.length === 1) continue; // var(--el-font-family-mono)
    beforeGeneric(list);
    expect(list.slice(0, shared.length - 1), "the shared faces first").toEqual(shared.slice(0, -1));
  }
  expect(faces(v2.slice(v2.indexOf(":root {")), "--el-text-mono-font")).toEqual(["var(--el-font-family-mono)"]);
});

it("the older screens' --font-mono too", () => {
  beforeGeneric(faces(styles, "--font-mono"));
});
