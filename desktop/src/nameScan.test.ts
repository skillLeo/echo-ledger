// V23-34: once `ca_names` is on, nobody reads "Live Assist" anywhere in the app. Every line in desktop/src that says it
// is an old-name key: t() says its new line while the flag is on (RENAMED), or the same file says the new line beside
// it for the flag. Every line the core says with the assistant's name is written with the new name and goes through
// words::named, which gives the old name while the flag is off. The search alias and the 30-day rename line keep the
// old name. The old keys stay in the catalogues until ca_names is on for everyone.
import { readFileSync, readdirSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { describe, expect, it } from "vitest";
import ur from "./i18n/ur.json";
import coreWords from "./i18n/coreWords.json";
import { OLD_NAME_ALIAS, RENAMED, RENAME_NOTICE } from "./i18n/names";
import { assistantName } from "./lib/assistantName";

const src = dirname(fileURLToPath(import.meta.url));
const core = join(src, "..", "src-tauri", "src");
const web = JSON.parse(readFileSync(join(src, "..", "..", "web", "lang", "ur.json"), "utf8")) as Record<string, string>;
const catalogue = ur as Record<string, string>;
const coreLines = coreWords as string[];
const OLD = "Live Assist";
const URDU = /[\u0600-\u06FF]/;

/** The lines that keep the old name on purpose: what search still finds the assistant by, and the rename line. */
const KEPT = new Set([OLD_NAME_ALIAS, RENAME_NOTICE]);

/** The Jump List's task by its old name, said beside its new one ("Call Assistant") by taskbar::jump_title. */
const JUMP_TASK_OLD = "Start Live Assist";

/** The files that hold both names: the helpers, and the catalogue's notes (never shown). */
const HELPERS = new Set(["i18n/names.ts", "lib/assistantName.ts", "i18n/overrides.ts"]);

function walk(dir: string): string[] {
  return (readdirSync(dir, { recursive: true }) as string[]).map((file) => file.split("\\").join("/"));
}

/** The strings a TypeScript file shows: its quoted strings and JSX text, comments left out. */
function shownStrings(code: string): string[] {
  const bare = code.replace(/\/\*[\s\S]*?\*\//g, "").replace(/^\s*\/\/.*$/gm, "").replace(/\{\/\*[\s\S]*?\*\/\}/g, "");
  const quoted = [...bare.matchAll(/"((?:[^"\\\n]|\\.)*)"|'((?:[^'\\\n]|\\.)*)'|`((?:[^`\\]|\\.)*)`/g)].map((m) => m[1] ?? m[2] ?? m[3]);
  const jsx = [...bare.matchAll(/>([^<>{}\n]*Live Assist[^<>{}\n]*)</g)].map((m) => m[1]);
  return [...quoted, ...jsx].map((s) => s.trim());
}

/** The non-test Rust code of a file (its `#[cfg(test)] mod` and everything after it left out), comments left out. */
function rustCode(source: string): string {
  const tests = source.search(/#\[cfg\(test\)\]\s*(?:#\[[^\]]*\]\s*)*(?:pub(?:\([^)]*\))?\s+)?mod\s+\w+\s*\{/);
  const code = tests < 0 ? source : source.slice(0, tests);
  return code
    .split("\n")
    .filter((line) => !line.trim().startsWith("//"))
    .map((line) => {
      // A comment after the code (never a "//" inside a string: an even number of quotes before it).
      const at = line.search(/\s\/\/\s/);
      return at >= 0 && (line.slice(0, at).match(/(?<!\\)"/g) ?? []).length % 2 === 0 ? line.slice(0, at) : line;
    })
    .join("\n")
    .replace(/'(?:\\.|[^'\\\n])'/g, "' '");
}

/** A Rust file's string literals, each with the line it starts on. */
function rustStrings(code: string): { text: string; line: string }[] {
  return [...code.matchAll(/"((?:[^"\\]|\\.)*)"/g)].map((m) => {
    const start = code.lastIndexOf("\n", m.index) + 1;
    const end = code.indexOf("\n", m.index);
    return { text: m[1].replace(/\\\n\s*/g, "").replace(/\\"/g, '"'), line: code.slice(start, end < 0 ? undefined : end).trim() };
  });
}

/** The core's non-test files with their code (tests.rs and tests/ hold tests only). */
const rustFiles = walk(core)
  .filter((file) => file.endsWith(".rs") && !file.endsWith("tests.rs") && !file.split("/").includes("tests"))
  .map((file) => ({ file, code: rustCode(readFileSync(join(core, file), "utf8")) }));

/** A line in the new name and the old one it stands for: the one words::named and assistantName give without the flag. */
const newName = (line: string) => !line.includes(OLD) && assistantName(line, false) !== line;

/** The helpers' own words (the names they turn into each other). */
const replacing = (file: string, line: string) => (file === "words.rs" || file === "assist/stop.rs") && /\.replace\("[^"]*", "[^"]*"\)/.test(line);

/** The lines the core writes with the assistant's new name: said through words::named (the menus' through
 * assist::stop::named), each "Live Assist" while ca_names is off. */
const namedLines = rustFiles.flatMap(({ file, code }) => rustStrings(code).filter(({ text, line }) => newName(text) && !replacing(file, line)).map(({ text }) => ({ file, line: text })));

/** The lines given to words::named as they are written. */
const givenToNamed = rustFiles.flatMap(({ file, code }) => [...code.matchAll(/\bnamed\(\s*&?(?:format!\()?"((?:[^"\\]|\\.)*)"/g)].map((m) => ({ file, line: m[1].replace(/\\"/g, '"') })));

/** The old-name keys: RENAMED's, and each line whose new line the catalogue, the core's lines or the core has too. */
const newLines = [...Object.keys(catalogue), ...coreLines, ...namedLines.map((n) => n.line)].filter(newName);
const oldKeys = new Set([...Object.keys(RENAMED), ...newLines.map((line) => assistantName(line, false))]);

describe("the old name, behind ca_names (V23-34)", () => {
  it("every shown line in desktop/src that says Live Assist is renamed by t() or said beside its new line", () => {
    const files = walk(src).filter((file) => /\.(tsx?|json)$/.test(file) && !/\.test\.tsx?$/.test(file) && !file.startsWith("test/") && !HELPERS.has(file));
    const catalogues = new Set(["i18n/ur.json", "i18n/coreWords.json"]);
    const said: { file: string; line: string }[] = [];
    const wrong = files.flatMap((file) => {
      if (catalogues.has(file)) return [];
      const code = readFileSync(join(src, file), "utf8");
      const lines = file.endsWith(".json") ? [...code.matchAll(/"((?:[^"\\]|\\.)*)"/g)].map((m) => m[1]) : shownStrings(code);
      return lines
        .filter((line) => line.includes(OLD))
        .filter((line) => {
          said.push({ file, line });
          if (KEPT.has(line) || line in RENAMED) return false;
          // Said beside its new line, for the flag: names ? t("Stop Call Assistant") : t("Stop Live Assist").
          return !(oldKeys.has(line) && lines.some((other) => newName(other) && assistantName(other, false) === line));
        })
        .map((line) => `${file}: ${line}`);
    });
    expect(said.length).toBeGreaterThan(20);
    expect(wrong).toEqual([]);
  });

  it("no line the core says names Live Assist: each is written with the new name and goes through words::named", () => {
    const wrong = rustFiles.flatMap(({ file, code }) =>
      rustStrings(code)
        .filter(({ text }) => text.includes(OLD))
        .filter(({ line }) => {
          // The helpers that turn the new name into the old one.
          if (replacing(file, line)) return false;
          // Logs, never shown.
          if (/\b(?:eprintln|println|log::\w+|tracing::\w+)!\(/.test(line)) return false;
          // The Jump List's task: "Call Assistant" with the flag, "Start Live Assist" without (taskbar::jump_title).
          return !(file === "taskbar.rs" && line.includes(`if title == ASSISTANT_TASK && !names { "${JUMP_TASK_OLD}" } else { title }`));
        })
        .map(({ text }) => `${file}: ${text}`),
    );
    expect(wrong).toEqual([]);
    expect(namedLines.length).toBeGreaterThan(40);
    expect(givenToNamed.length).toBeGreaterThan(10);
    const oldName = givenToNamed.filter(({ line }) => !newName(line)).map(({ file, line }) => `${file}: ${line}`);
    expect(oldName, "a line for words::named is written with the new name").toEqual([]);
  });

  it("each of the core's new lines has its Urdu and its place in the core's lines where its old one has", () => {
    const missing = namedLines.flatMap(({ file, line }) => {
      if (line.includes("{")) return [];
      const old = assistantName(line, false);
      return [
        ...(URDU.test(catalogue[old] ?? "") && !URDU.test(catalogue[line] ?? "") ? [`${file}: no Urdu for ${line}`] : []),
        ...(coreLines.includes(old) && !coreLines.includes(line) ? [`${file}: ${line} is not in coreWords.json`] : []),
      ];
    });
    expect(missing).toEqual([]);
  });

  it("the catalogues' old keys: each one the app says has its new line, in Urdu the old one's with the new name", () => {
    const appSays = (line: string) => oldKeys.has(line) || KEPT.has(line) || line === JUMP_TASK_OLD;
    for (const [file, lines] of [["ur.json", Object.keys(catalogue)], ["coreWords.json", coreLines]] as const) {
      // A line the desktop never says is the web's own, kept as the web has it (the web renames its lines).
      const unsaid = lines.filter((line) => line.includes(OLD) && !appSays(line) && !(file === "ur.json" && web[line] === catalogue[line]));
      expect(unsaid, file).toEqual([]);
    }
    const wrong = [...oldKeys].filter((old) => URDU.test(catalogue[old] ?? "")).flatMap((old) => {
      const line = RENAMED[old] ?? newLines.find((n) => assistantName(n, false) === old) ?? "";
      const urdu = catalogue[line] ?? "";
      if (!URDU.test(urdu)) return [`no Urdu for ${line} (${old})`];
      return /Live Assist|AI\b|لائیو اسسٹ/.test(urdu) ? [`${line}: ${urdu}`] : [];
    });
    expect(wrong).toEqual([]);
  });

  it("the old name's Urdu becomes the new name's in each new line written from its old one", () => {
    // The menus' "assistant card" lines (CA-A1) have words of their own (اسسٹنٹ کارڈ).
    const moved = [...oldKeys].filter((old) => !(old in RENAMED) && URDU.test(catalogue[old] ?? "")).flatMap((old) => {
      const line = newLines.find((n) => assistantName(n, false) === old)!;
      if (!line.includes("Call Assistant")) return [];
      const expected = catalogue[old].replaceAll("لائیو اسسٹ", "کال اسسٹنٹ");
      return catalogue[line] === expected ? [] : [`${line}: ${catalogue[line]} (expected ${expected})`];
    });
    expect(moved).toEqual([]);
  });
});
