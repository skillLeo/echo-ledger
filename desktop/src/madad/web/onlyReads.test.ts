// The page of a call only reads. So nothing it loads may lead to the computer app's commands: in a browser they do nothing, and a
// way that is not there can not be used by mistake.
import { readFileSync, statSync } from "node:fs";
import { dirname, join, relative } from "node:path";
import { fileURLToPath } from "node:url";
import { describe, expect, it } from "vitest";

const web = dirname(fileURLToPath(import.meta.url));
const src = join(web, "..", "..");
const isFile = (path: string) => statSync(path, { throwIfNoEntry: false })?.isFile() === true;
const fileOf = (from: string, name: string) => ["", ".ts", ".tsx", "/index.ts", "/index.tsx"].map((end) => join(dirname(from), name) + end).find(isFile);

/** Every file and package that is loaded with this one, and by whom. Types are gone when the page runs, so they do not count. */
function loadedBy(start: string) {
  const by = new Map<string, string>([[start, ""]]);
  for (const file of by.keys()) {
    if (!/\.tsx?$/.test(file)) continue;
    for (const [, name] of readFileSync(file, "utf8").matchAll(/^(?:import|export)\b(?!\s+type\b)[^;]*?"([^"]+)";|\bimport\("([^"]+)"\)/gm)) {
      const one = name?.startsWith(".") ? fileOf(file, name) : name;
      if (one && !by.has(one)) by.set(one, file);
    }
  }
  return by;
}

describe("what the page loads", () => {
  const loaded = loadedBy(join(web, "start.tsx"));
  const names = [...loaded.keys()].map((one) => (one.startsWith(src) ? relative(src, one).split("\\").join("/") : one));

  it("is found at all", () => {
    const some = ["madad/web/CallPage.tsx", "madad/captions/CaptionBox.tsx", "madad/frame/SideHead.tsx", "madad/frame/frame.css", "react"];
    expect(some.filter((one) => !names.includes(one))).toEqual([]);
  });

  it("holds no command of the computer app", () => {
    const wrong = names.filter((name) => name.startsWith("@tauri-apps/") || /^lib\/ipc|^lib\/zoom|useCallCore|connected/.test(name));
    expect(wrong.map((name) => `${name}, loaded by ${relative(src, loaded.get(name) ?? loaded.get(join(src, name)) ?? "")}`)).toEqual([]);
  });
});
