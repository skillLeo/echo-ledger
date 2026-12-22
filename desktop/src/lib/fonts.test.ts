import { describe, expect, it, vi } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { ARABIC_SCRIPT_FACES, preloadArabicScriptFonts } from "./fonts";

describe("the Urdu and Arabic faces, fetched as the card's window opens", () => {
  it("asks for Nastaliq and Naskh with an Arabic-script letter (their range), and never fails when one can't load", async () => {
    const load = vi.fn((font: string) => (font.includes("Naskh") ? Promise.reject(new Error("offline")) : Promise.resolve([])));
    await expect(preloadArabicScriptFonts({ load })).resolves.toBeUndefined();
    expect(load.mock.calls.map(([font, text]) => [font, text])).toEqual([
      ['400 16px "Noto Nastaliq Urdu"', "ا"],
      ['400 16px "Noto Naskh Arabic"', "ا"],
    ]);
    expect(ARABIC_SCRIPT_FACES).toEqual(["Noto Nastaliq Urdu", "Noto Naskh Arabic"]);
  });

  it("does nothing where there is no font set (an old webview)", async () => {
    await expect(preloadArabicScriptFonts(undefined)).resolves.toBeUndefined();
  });

  it("the card's window and the pictures' screens start it before they draw", () => {
    const here = dirname(fileURLToPath(import.meta.url));
    expect(readFileSync(join(here, "..", "main.tsx"), "utf8")).toMatch(/if \(label === "assist"\) void preloadArabicScriptFonts\(\);/);
    expect(readFileSync(join(here, "..", "..", "scripts", "screens", "main.tsx"), "utf8")).toMatch(/void preloadArabicScriptFonts\(\);/);
  });
});
