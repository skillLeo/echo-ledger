// V23-34: once `ca_names` is on, nobody reads "Live Assist" anywhere in the app. Every line in desktop/src that says it
// is an old-name key given to t() or tc() as it is written: t() says its new line while the flag is on (RENAMED), or the
// same file says the new line beside it for the flag. A few are kept as data and given to t() where they are shown
// (SAID_WHERE_SHOWN, each place checked). Every line the core says with the assistant's name is written with the new
// name and goes through words::named, which gives the old name while the flag is off. The 30-day rename line keeps the
// old name, and the search alias (names.ts) is the old name itself; logs and the diagnostics' window names keep their
// words. The old keys stay in the catalogues until ca_names is on for everyone.
import { readFileSync, readdirSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { describe, expect, it } from "vitest";
import ur from "./i18n/ur.json";
import coreWords from "./i18n/coreWords.json";
import { RENAMED, RENAME_NOTICE } from "./i18n/names";
import { CAPTURE_HELP } from "./views/main/HelpDialog";
import { SHARE_PRIVACY_INTRO } from "./views/main/PrivacySettings";
import { assistantName } from "./lib/assistantName";

const src = dirname(fileURLToPath(import.meta.url));
const core = join(src, "..", "src-tauri", "src");
const web = JSON.parse(readFileSync(join(src, "..", "..", "web", "lang", "ur.json"), "utf8")) as Record<string, string>;
const catalogue = ur as Record<string, string>;
const coreLines = coreWords as string[];
const OLD = "Live Assist";
const URDU = /[\u0600-\u06FF]/;

/** The line that keeps the old name on purpose, said by t(): the rename line. (The search alias, OLD_NAME_ALIAS, is the
 * old name itself and is only in names.ts.) */
const KEPT = new Set([RENAME_NOTICE]);

/**
 * Old-name lines kept as data, a table's or a picker's, and given to t() where they are shown: each with those places
 * (the file and its words, checked below). A RENAMED key, so t() there says the new line with the flag.
 */
const SAID_WHERE_SHOWN: Readonly<Record<string, ReadonlyArray<readonly [string, string]>>> = {
  // The Live Assist button's failure (the pill's FAILED.assist is the same constant): the card's own line and the pill's.
  "lib/assistButton.ts: Live Assist didn't start": [
    ["views/overlay/OverlayApp.tsx", "failed.retry ? t(failed.line) : failed.line"],
    ["v2/controls/RecordingPill.tsx", "t(model.problem.text)"],
  ],
  // A setting's title: the registry says each through t() (shownTitle), in English too while the flag is on.
  "lib/settingsRegistry.ts: Live Assist card": [
    ["lib/settingsRegistry.ts", "t(TITLE_KEYS[own.id] ?? own.title)"],
    ["lib/settingsRegistry.ts", "if (language() === \"en\" && !newNames()) return entry;"],
  ],
  // Onboarding's and the privacy page's first line (sharePrivacyTop), without privacy v2.
  [`views/main/PrivacySettings.tsx: ${SHARE_PRIVACY_INTRO}`]: [
    ["v2/setup/OnboardingV2.tsx", "privacyV2).map((l) => <p key={l} className=\"el-caption el-secondary\">{t(l)}</p>)"],
    ["views/main/PrivacySettings.tsx", "privacyV2).map((l) => <p key={l} className=\"small muted\">{t(l)}</p>)"],
  ],
  // Help's line on screenshots (captureHelp), without privacy v2.
  [`views/main/HelpDialog.tsx: ${CAPTURE_HELP}`]: [
    ["v2/help/HelpV2.tsx", "{t(captureHelp(privacyMode))}"],
    ["views/main/HelpDialog.tsx", "{t(captureHelp(privacyMode))}"],
  ],
};

/** The Jump List's task by its old name, said beside its new one ("Call Assistant") by taskbar::jump_title. */
const JUMP_TASK_OLD = "Start Live Assist";

/** The files that hold both names: the helpers (the search alias is names.ts'), and the catalogue's notes (never shown). */
const HELPERS = new Set(["i18n/names.ts", "lib/assistantName.ts", "i18n/overrides.ts"]);

/** The core's lines with the old name that are no one's to read in the app: the privacy log's and Copy diagnostics'
 * names (privacy::window_name, diagnostics::inputs), which keep their words. */
const CORE_LOG_WORDS: ReadonlyArray<readonly [string, string]> = [
  ["privacy/mod.rs", "Live Assist card"],
  ["diagnostics.rs", "off for Live Translate (the Live Assist card and the captions stay hidden unless shown)"],
];

/** The core's constants in the new name that are not put through named() where they are used, and why each is right. */
const NOT_THROUGH_NAMED: Readonly<Record<string, string>> = {
  // Every screen help notice goes through screen_help's note(), which says it through words::named.
  "assist/screen_help.rs NOT_RUNNING": "note()",
  "assist/screen_help.rs RECONNECTING": "note()",
  // Also the relay connection's own reason, never shown: assist::client turns it into ConnectError::Insecure.
  "net/pinning.rs RELAY_INSECURE": "the connection's reason",
  // The Jump List's task: taskbar::jump_title gives "Start Live Assist" without the flag.
  "taskbar.rs ASSISTANT_TASK": "jump_title",
  // Names the card by what it is ("assistant card", CA-A1), never by the old name: the same with ca_names on and off.
  "privacy/share.rs PRIVATE_CALLS_NOTICE": "no name to change",
};

/** The menus' words (the tray, the Dock, the menu bar's Call menu), written in the new name and said through
 * assist::stop::named(…, names) when the menu is built. */
const MENU_WORDS = new Set(["assist/stop.rs", "tray.rs"]);

function walk(dir: string): string[] {
  return (readdirSync(dir, { recursive: true }) as string[]).map((file) => file.split("\\").join("/"));
}

/** A TypeScript file's code, comments left out and its imports blanked (a name imported is not a use of it). */
function tsCode(code: string): string {
  return code
    .replace(/\/\*[\s\S]*?\*\//g, "")
    .replace(/^\s*\/\/.*$/gm, "")
    .replace(/\{\/\*[\s\S]*?\*\/\}/g, "")
    .replace(/^(?:import|export)\b[^;]*?\bfrom\s+["'][^"']+["'];?/gm, (m) => m.replace(/[^\n]/g, " "));
}

/** The strings a TypeScript file shows, each with where it is: its quoted strings and JSX text. */
function shownStrings(bare: string): { text: string; at: number; jsx: boolean }[] {
  const quoted = [...bare.matchAll(/"((?:[^"\\\n]|\\.)*)"|'((?:[^'\\\n]|\\.)*)'|`((?:[^`\\]|\\.)*)`/g)].map((m) => ({ text: (m[1] ?? m[2] ?? m[3]).trim(), at: m.index, jsx: false }));
  const jsx = [...bare.matchAll(/>([^<>{}\n]*Live Assist[^<>{}\n]*)</g)].map((m) => ({ text: m[1].trim(), at: m.index, jsx: true }));
  return [...quoted, ...jsx];
}

/** Whether the string at `at` is the first argument of t( or tc(. */
const saidByT = (bare: string, at: number) => /\bt[c]?\(\s*$/.test(bare.slice(Math.max(0, at - 12), at));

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

/** A Rust file's string literals, each with where it starts and the line it is on. */
function rustStrings(code: string): { text: string; at: number; line: string }[] {
  return [...code.matchAll(/"((?:[^"\\]|\\.)*)"/g)].map((m) => {
    const start = code.lastIndexOf("\n", m.index) + 1;
    const end = code.indexOf("\n", m.index);
    return { text: m[1].replace(/\\\n\s*/g, "").replace(/\\"/g, '"'), at: m.index, line: code.slice(start, end < 0 ? undefined : end).trim() };
  });
}

/** Where a Rust file's code is inside a named(…) call (words::named, assist::stop::named), its strings skipped. */
function namedSpans(code: string): [number, number][] {
  return [...code.matchAll(/\bnamed\(/g)].map((m) => {
    let depth = 1;
    let i = m.index + m[0].length;
    for (; i < code.length && depth > 0; i++) {
      if (code[i] === '"') {
        for (i++; i < code.length && code[i] !== '"'; i++) if (code[i] === "\\") i++;
      } else if (code[i] === "(") depth++;
      else if (code[i] === ")") depth--;
    }
    return [m.index, i] as [number, number];
  });
}

/** The core's non-test files with their code (tests.rs and tests/ hold tests only). */
const rustFiles = walk(core)
  .filter((file) => file.endsWith(".rs") && !file.endsWith("tests.rs") && !file.split("/").includes("tests"))
  .map((file) => {
    const code = rustCode(readFileSync(join(core, file), "utf8"));
    return { file, code, spans: namedSpans(code) };
  });

/** A line in the new name and the old one it stands for: the one words::named and assistantName give without the flag. */
const newName = (line: string) => !line.includes(OLD) && assistantName(line, false) !== line;

/** The helpers' own words (the names they turn into each other). */
const replacing = (file: string, line: string) => (file === "words.rs" || file === "assist/stop.rs") && /\.replace\("[^"]*", "[^"]*"\)/.test(line);

/** The module a file is (`assist/live.rs` live, `detect/mod.rs` detect), as other files name its items. */
const moduleOf = (file: string) => (file.endsWith("/mod.rs") ? file.split("/").slice(-2)[0] : file.split("/").pop()!.replace(/\.rs$/, ""));

/** The lines the core writes with the assistant's new name, each with where it is. */
const namedLines = rustFiles.flatMap(({ file, code, spans }) =>
  rustStrings(code)
    .filter(({ text, line }) => newName(text) && !replacing(file, line))
    .map(({ text, at, line }) => ({ file, line: text, at, source: line, inNamed: spans.some(([a, b]) => at > a && at < b) })),
);

/** How a line that is not put through named() where it is written gets there: a constant whose every use is (its name),
 * or why not (none). */
function constantUses(file: string, source: string): { name: string; unwrapped: string[] } | null {
  const name = /\bconst\s+(\w+)\s*:\s*&(?:'static\s+)?str\s*=/.exec(source)?.[1];
  if (!name) return null;
  const unwrapped = rustFiles.flatMap((other) =>
    [...other.code.matchAll(new RegExp(`(?:(\\w+)::)?\\b${name}\\b`, "g"))]
      .filter((m) => (other.file === file ? !/\bconst\s+$/.test(other.code.slice(Math.max(0, m.index - 20), m.index)) : m[1] === moduleOf(file)))
      .filter((m) => !/^\s*use\b/.test(other.code.slice(other.code.lastIndexOf("\n", m.index) + 1, m.index)))
      .filter((m) => !other.spans.some(([a, b]) => m.index > a && m.index < b))
      .map((m) => `${other.file}: ${other.code.slice(other.code.lastIndexOf("\n", m.index) + 1, other.code.indexOf("\n", m.index)).trim()}`),
  );
  return { name, unwrapped };
}

/** The old-name keys: RENAMED's, and each line whose new line the catalogue, the core's lines or the core has too. */
const newLines = [...Object.keys(catalogue), ...coreLines, ...namedLines.map((n) => n.line)].filter(newName);
const oldKeys = new Set([...Object.keys(RENAMED), ...newLines.map((line) => assistantName(line, false))]);

describe("the old name, behind ca_names (V23-34)", () => {
  it("every shown line in desktop/src that says Live Assist is said by t() or tc(), renamed or beside its new line", () => {
    const files = walk(src).filter((file) => /\.tsx?$/.test(file) && !/\.test\.tsx?$/.test(file) && !file.startsWith("test/") && !HELPERS.has(file));
    const codes = new Map(files.map((file) => [file, tsCode(readFileSync(join(src, file), "utf8"))]));
    /** A line t() renames, the rename line, or one said beside its new line in the same file (the menus' word on the
     * card: names ? t("Stop Call Assistant") : t("Stop Live Assist")). */
    const oldKey = (file: string, line: string) =>
      line in RENAMED || KEPT.has(line) || (oldKeys.has(line) && shownStrings(codes.get(file)!).some((s) => newName(s.text) && assistantName(s.text, false) === line && saidByT(codes.get(file)!, s.at)));
    /** A constant whose every use (but in tests and imports) is t(NAME) or tc(NAME). */
    const saidAsConstant = (bare: string, at: number) => {
      const name = /\bconst\s+(\w+)\s*(?::\s*string\s*)?=\s*$/.exec(bare.slice(Math.max(0, at - 60), at))?.[1];
      if (!name) return false;
      const uses = [...codes.values()].flatMap((code) =>
        [...code.matchAll(new RegExp(`\\b${name}\\b`, "g"))].filter((m) => !/\bconst\s+$/.test(code.slice(Math.max(0, m.index - 14), m.index))).map((m) => ({ code, at: m.index })));
      return uses.length > 0 && uses.every((u) => saidByT(u.code, u.at));
    };
    const said: string[] = [];
    const kept = new Set<string>();
    const wrong = [...codes].flatMap(([file, bare]) =>
      shownStrings(bare)
        .filter((s) => s.text.includes(OLD))
        .filter((s) => {
          said.push(`${file}: ${s.text}`);
          if (s.jsx || !oldKey(file, s.text)) return true;
          if (saidByT(bare, s.at) || saidAsConstant(bare, s.at)) return false;
          if (!(`${file}: ${s.text}` in SAID_WHERE_SHOWN)) return true;
          kept.add(`${file}: ${s.text}`);
          return false;
        })
        .map((s) => `${file}: ${s.text}`),
    );
    expect(said.length).toBeGreaterThan(20);
    expect(wrong).toEqual([]);
    // Each line kept as data is still one, a RENAMED key, and each place it is shown gives it to t().
    expect([...kept].sort(), "every line on the list is still one").toEqual(Object.keys(SAID_WHERE_SHOWN).sort());
    for (const [line, places] of Object.entries(SAID_WHERE_SHOWN)) {
      expect(line.slice(line.indexOf(": ") + 2) in RENAMED, line).toBe(true);
      for (const [file, words] of places) expect(readFileSync(join(src, file), "utf8"), `${line} in ${file}`).toContain(words);
    }
  });

  it("the menus' commands (actions.json) say Live Assist only in a label t() renames, and keep it as a word to title-case", () => {
    // titleCase.keep is no one's to read: the words registry.test.ts lets keep their capitals ("Start with Live Assist").
    const actions = JSON.parse(readFileSync(join(src, "v2", "actions", "actions.json"), "utf8")) as { titleCase: { keep: string[] } };
    const strings: { path: string; text: string }[] = [];
    const visit = (value: unknown, path: string) => {
      if (typeof value === "string") strings.push({ path, text: value });
      else if (Array.isArray(value)) value.forEach((v, i) => visit(v, `${path}[${i}]`));
      else if (value && typeof value === "object") Object.entries(value).forEach(([k, v]) => visit(v, `${path}.${k}`));
    };
    visit(actions, "");
    const old = strings.filter((s) => s.text.includes(OLD));
    expect(old.length).toBeGreaterThan(0);
    const labels = old.filter((s) => !s.path.startsWith(".titleCase."));
    expect(old.filter((s) => !(s.path.startsWith(".titleCase.keep") ? s.text === OLD && labels.length > 0 : s.text in RENAMED)).map((s) => `${s.path}: ${s.text}`)).toEqual([]);
    expect(actions.titleCase.keep).toContain("Call Assistant");
  });

  it("no line the core says names Live Assist: each is written with the new name and goes through words::named", () => {
    const wrong = rustFiles.flatMap(({ file, code }) =>
      rustStrings(code)
        .filter(({ text }) => text.includes(OLD))
        .filter(({ text, line }) => {
          // The helpers that turn the new name into the old one.
          if (replacing(file, line)) return false;
          // Logs and diagnostics, never a line of the app's.
          if (/\b(?:eprintln|println|log::\w+|tracing::\w+)!\(/.test(line)) return false;
          if (CORE_LOG_WORDS.some(([f, words]) => f === file && words === text)) return false;
          // The Jump List's task: "Call Assistant" with the flag, "Start Live Assist" without (taskbar::jump_title).
          return !(file === "taskbar.rs" && line.includes(`if title == ASSISTANT_TASK && !names { "${JUMP_TASK_OLD}" } else { title }`));
        })
        .map(({ text }) => `${file}: ${text}`),
    );
    expect(wrong).toEqual([]);
  });

  it("each core line in the new name is put through named(), or is a constant whose every use is", () => {
    expect(namedLines.filter((n) => n.inNamed).length).toBeGreaterThan(30);
    const kept = new Set<string>();
    const wrong = namedLines
      .filter((n) => !n.inNamed && !MENU_WORDS.has(n.file))
      .flatMap(({ file, line, source }) => {
        const constant = constantUses(file, source);
        if (!constant) return [`${file}: ${line} is not put through named()`];
        if (`${file} ${constant.name}` in NOT_THROUGH_NAMED) {
          kept.add(`${file} ${constant.name}`);
          return [];
        }
        return constant.unwrapped.length ? [`${file}: ${constant.name} is used outside named(): ${constant.unwrapped.join(" | ")}`] : [];
      });
    expect(wrong).toEqual([]);
    expect([...kept].sort(), "every constant on the list is still one").toEqual(Object.keys(NOT_THROUGH_NAMED).sort());
    // The menus' words: each through assist::stop::named where the menu is built.
    for (const file of ["tray.rs", "dock.rs"]) expect(readFileSync(join(core, file), "utf8"), file).toContain("crate::assist::stop::named(line.words, ");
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
