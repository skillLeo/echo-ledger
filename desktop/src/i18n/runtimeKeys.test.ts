// Words the screens pass to t() from a constant or from the server, which the source scan can't see as keys (D-261): the
// platform's settings button (lib/controls), the Bluetooth mic note, Live Translate's languages, and the headings the
// server writes on a call note's sections (web/app/Models/CallNote.php). Each has its Urdu, as the web's where it has one.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { describe, expect, it } from "vitest";
import ur from "./ur.json";
import { SETTINGS_LABEL } from "../lib/controls";
import { BLUETOOTH_NOTE } from "../lib/microphone";
import { TRANSLATE_TARGETS } from "../lib/translate";
import * as receipts from "../lib/receipts";

const here = dirname(fileURLToPath(import.meta.url));
const catalogue = ur as Record<string, string>;
const web = JSON.parse(readFileSync(join(here, "..", "..", "..", "web", "lang", "ur.json"), "utf8")) as Record<string, string>;

/** The note headings as the server's model lists them ('asked_for' => 'Asked for', …). */
function serverHeadings(): string[] {
  const php = readFileSync(join(here, "..", "..", "..", "web", "app", "Models", "CallNote.php"), "utf8");
  const block = php.match(/'asked_for'\s*=>[\s\S]*?\]/)?.[0] ?? "";
  return [...block.matchAll(/'[a-z_]+'\s*=>\s*'([^']+)'/g)].map((m) => m[1]);
}

describe("the words screens get at run time have their Urdu", () => {
  it("the settings button, the Bluetooth note and Live Translate's languages", () => {
    const words = [...Object.values(SETTINGS_LABEL).filter(Boolean), BLUETOOTH_NOTE, ...TRANSLATE_TARGETS.map(([, name]) => name)];
    expect(words.filter((w) => !catalogue[w])).toEqual([]);
  });

  it("the caption window's lines from the core: connecting, reconnecting and unavailable", () => {
    const rust = readFileSync(join(here, "..", "..", "src-tauri", "src", "stt", "one_stream.rs"), "utf8");
    const lines = ["CONNECTING", "RECONNECTING", "UNAVAILABLE", "NO_ROOM"].map((name) => new RegExp(`pub const ${name}: &str = "([^"]+)";`).exec(rust)?.[1] ?? name);
    expect(lines).toEqual(["Connecting…", "Captions paused · reconnecting", "Captions aren't available right now. Your recording is safe.", "Captions come back as soon as there is room. Your recording goes on and will have every word."]);
    expect(lines.filter((l) => !catalogue[l])).toEqual([]);
  });

  it("the dictation box's lines from the core: the microphone off, and a dictation that ended", () => {
    const src = join(here, "..", "..", "src-tauri", "src");
    const constant = (file: string, name: string) => new RegExp(`pub const ${name}: &str = "([^"]+)";`).exec(readFileSync(join(src, file), "utf8"))?.[1] ?? name;
    const lines = [constant("permissions.rs", "NO_DICTATION"), ...["DICTATION_BUSY", "DICTATION_UNAVAILABLE", "DICTATION_DROPPED", "DICTATION_WAITS", "DICTATION_COPIED"].map((name) => constant(join("stt", "one_stream.rs"), name))];
    expect(lines).toEqual([
      "The microphone is off for EchoLedger. Allow it in your computer's privacy settings.",
      "Dictation is busy right now. Try again in a minute.", "Dictation isn't available right now.", "Dictation lost its connection. Try again.",
      "Your words are kept and typed as soon as there is room.", "Your words are copied. Paste them where you want them.",
    ]);
    expect(lines.filter((l) => !catalogue[l])).toEqual([]);
  });

  it("the upgrade sheet's sentences about a receipt or a request: the core's own, word for word", () => {
    const rust = readFileSync(join(here, "..", "..", "src-tauri", "src", "receipts.rs"), "utf8");
    const core = Object.fromEntries([...rust.matchAll(/pub const ([A-Z_]+): &str = "([^"]+)";/g)].map((m) => [m[1], m[2]]));
    expect(Object.keys(core).length).toBeGreaterThan(14);
    expect(receipts).toMatchObject({
      TOO_LARGE: core.TOO_LARGE, WRONG_TYPE: core.FILE_TYPE, ROUND_FULL: core.TOO_MANY_ROUND, NO_PROOF: core.PROOF_REQUIRED, REFERENCE_SHAPE: core.REFERENCE_SHAPE,
    });
    const lines = [...Object.values(core), "Too many tries today. Please try again later.", "That file could not be opened. Choose it again."];
    expect(lines.filter((l) => !catalogue[l])).toEqual([]);
  });

  it("every heading the server writes on a call note, as the web says it", () => {
    const headings = serverHeadings();
    expect(headings).toEqual(expect.arrayContaining(["Asked for", "Changes", "Decisions", "My action items"]));
    expect(headings.filter((h) => !catalogue[h])).toEqual([]);
    expect(headings.filter((h) => web[h] && web[h] !== catalogue[h])).toEqual([]);
  });
});
