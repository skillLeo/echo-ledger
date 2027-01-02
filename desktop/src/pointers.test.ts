// The sign of the mouse: one place says it (pointers.css), everything that hears a press says what it is, and nothing that is held can hang.
// The picture itself is looked at on every sample screen by scripts/pointers.mjs, and with a real mouse on the systems' own machines.
import { readdirSync, readFileSync, statSync } from "node:fs";
import { join, relative } from "node:path";
import ts from "typescript";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { BUSY_AFTER_MS, whileBusy } from "./lib/busy";
import { holdSign, lineSign, type PullSign } from "./lib/pull";

const src = __dirname;
const walk = (dir: string): string[] => readdirSync(dir).flatMap((n) => { const p = join(dir, n); return statSync(p).isDirectory() ? walk(p) : [p]; });
const files = walk(src);
const name = (p: string) => relative(src, p).split("\\").join("/");
const read = (p: string) => readFileSync(p, "utf8");
const central = read(join(src, "pointers.css"));
const bare = (css: string) => css.replace(/\/\*[\s\S]*?\*\//g, "");

describe("one place says the sign", () => {
  /** Styles that somebody else has open today. Their old rules say nothing any more (the layers in pointers.css); each goes as its file is free. */
  const LATER = new Set(["v2/styles/v2.css", "views/controls.css", "v2/assist/screenHelp/screenHelp.css"]);
  it("no other style names a cursor, and no element has one of its own", () => {
    const named = files.filter((f) => f.endsWith(".css") && name(f) !== "pointers.css" && /(?<![-\w.])cursor\s*:/.test(bare(read(f)))).map(name);
    expect(named.filter((f) => !LATER.has(f))).toEqual([]);
    const inline = files.filter((f) => /\.tsx?$/.test(f) && !/\.test\.tsx?$/.test(f) && /style=\{\{[^}]*\bcursor\b|\.style\.cursor|setCursorIcon/.test(read(f))).map(name);
    expect(inline).toEqual([]);
  });

  it("every window loads it, and no other rule can speak over it", () => {
    expect(read(join(src, "styles.css")).trimStart()).toMatch(/^(\/\*[\s\S]*?\*\/\s*)?@import "\.\/pointers\.css";/);
    expect(read(join(src, "main.tsx"))).toContain('import "./styles.css";');
    // An important rule in the first layer wins over the second, and both over every rule that is in none.
    expect(bare(central)).toMatch(/^\s*@layer pointer-pull, pointer-kind;/);
    const rules = bare(central).match(/cursor\s*:[^;}]*/g) ?? [];
    expect(rules.length).toBeGreaterThan(25);
    expect(rules.filter((r) => !r.includes("!important"))).toEqual([]);
  });

  it("the waiting sign, the four-way arrow and pictures of our own are never used", () => {
    expect(bare(central)).not.toMatch(/cursor\s*:\s*(wait|move|all-scroll|url|none)/);
  });
});

describe("everything that hears a press says what it is", () => {
  const HEARS = /^on(Click|DoubleClick|MouseDown|PointerDown|MouseUp|PointerUp)$/;
  const CONTROLS = new Set(["button", "a", "input", "select", "textarea", "summary", "label", "option"]);
  const ROLES = new Set("button link menuitem menuitemcheckbox menuitemradio option tab switch checkbox radio treeitem slider".split(" "));
  /** Hears a press and has the arrow, each with its reason. */
  const ARROW: [file: string, what: RegExp, why: string][] = [
    ["v2/components/Dialog.tsx", /el-scrim/, "the grey ground behind a dialog"],
    ["v2/library/FilterPanel.tsx", /el-filter-scrim/, "the grey ground"],
    ["v2/library/LibraryV2.tsx", /el-drawer-scrim/, "the grey ground"],
    ["v2/library/LibraryV2.tsx", /el-lib-preview/, "only counts that the preview is used"],
    ["views/main/CommandPalette.tsx", /palette-backdrop/, "the grey ground"],
    ["views/main/ImportSheet.tsx", /sheet-backdrop/, "the grey ground"],
    ["views/main/LibraryView.tsx", /drawer-scrim/, "the grey ground"],
    ["views/main/ProjectDialogs.tsx", /sheet-backdrop/, "the grey ground"],
    ["views/main/ScreenMoments.tsx", /sheet-backdrop/, "the grey ground"],
    ["views/main/SettingsControls.tsx", /el-scrim|sheet-backdrop/, "the grey ground"],
    ["views/main/UpgradeFlow.tsx", /sheet-backdrop/, "the grey ground"],
    ["components/Menu.tsx", /menu-(head|foot)/, "hears the buttons inside it"],
    ["madad/again/AddName.tsx", /mdg-over/, "keeps a press for the card in it"],
    ["madad/again/AskCard.tsx", /mdg-over/, "keeps a press for the card in it"],
    ["v2/ask/AskV2.tsx", /el-ask/, "gives the focus back to the question"],
    ["v2/components/Select.tsx", /el-field__label/, "a normal label: a press on it goes to its control"],
    ["v2/library/LibraryNav.tsx", /el-nav-row/, "the row's own button is pressed; a pull of it moves the view"],
    ["v2/library/lists.tsx", /el-nav-row/, "the row's own button is pressed; a pull of it moves the label"],
    ["v2/library/RecordingPage.tsx", /el-selection-bar/, "keeps the words selected"],
    ["v2/library/TranscriptToolsV2.tsx", /el-line-editing/, "keeps a press for the field in it"],
    ["v2/floating/FloatingTab.tsx", /el-fbody/, "the words of the captions: no hand on the text during the whole call"],
    ["v2/floating/CompactFrame.tsx", /el-fwin__body/, "the words of the captions: no hand on the text during the whole call"],
    ["views/pill/PillApp.tsx", /pill-root|rec-pill/, "the new small window gives its free places the open hand"],
    ["v2/assist/AssistCard.tsx", /el-assist__(note|lead|bar)/, "the card of the next version gives its bar the open hand"],
    ["v2/assist/AssistCardV2.tsx", /el-assist__(note|lead|bar)/, "the same"],
    ["v2/assist/PracticeCard.tsx", /el-assist__bar/, "the same"],
  ];
  const open: { file: string; text: string }[] = [];
  const signs = new Set<string>();
  for (const f of files.filter((p) => p.endsWith(".tsx") && !p.endsWith(".test.tsx"))) {
    const tree = ts.createSourceFile(f, read(f), ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
    const visit = (n: ts.Node) => {
      if (ts.isJsxOpeningElement(n) || ts.isJsxSelfClosingElement(n)) {
        const at = new Map(n.attributes.properties.flatMap((a) => (ts.isJsxAttribute(a) ? [[a.name.getText(tree), a.initializer?.getText(tree) ?? "true"] as const] : [])));
        const ptr = at.get("data-ptr");
        for (const m of ptr?.matchAll(/"([a-z]+)"/g) ?? []) signs.add(m[1]);
        const tag = n.tagName.getText(tree);
        if (/^[a-z][a-z0-9]*$/.test(tag) && [...at.keys()].some((k) => HEARS.test(k))) {
          const role = (at.get("role") ?? "").match(/[a-z]+/g) ?? [];
          if (!CONTROLS.has(tag) && !ptr && !role.some((r) => ROLES.has(r))) open.push({ file: name(f), text: n.getText(tree).slice(0, 220) });
        }
      }
      ts.forEachChild(n, visit);
    };
    visit(tree);
  }

  it("a clickable thing is a button, a link, a control, has its role or says data-ptr", () => {
    expect(open.filter((o) => !ARROW.some(([file, what]) => file === o.file && what.test(o.text))).map((o) => `${o.file}: ${o.text.slice(0, 120)}`)).toEqual([]);
  });

  it("each reason for the arrow still has its place", () => {
    expect(ARROW.filter(([file, what]) => !open.some((o) => o.file === file && what.test(o.text))).map(([file, what]) => `${file} ${what}`)).toEqual([]);
  });

  it("pointers.css knows every sign that an element asks for", () => {
    expect(signs.size).toBeGreaterThan(5);
    expect([...signs].filter((s) => !central.includes(`[data-ptr="${s}"]`))).toEqual([]);
  });
});

describe("a pull holds one sign and lets it go", () => {
  const root = document.documentElement;
  const press = (type: string, init: PointerEventInit = {}) => Object.assign(new MouseEvent(type, { bubbles: true, ...init }), { pointerId: 1 });
  afterEach(() => {
    window.dispatchEvent(press("pointerup"));
    expect(root.dataset.pull, "nothing hangs").toBeUndefined();
  });

  it("every way a press can end takes the sign away", () => {
    for (const end of ["pointerup", "pointercancel", "lostpointercapture", "pointerdown"]) {
      const down = press("pointerdown");
      const told = vi.fn();
      holdSign("grabbing", { press: down, onEnd: told });
      document.body.dispatchEvent(down);
      expect(root.dataset.pull, "its own press is no end").toBe("grabbing");
      document.body.dispatchEvent(press("pointermove", { buttons: 1 }));
      expect(root.dataset.pull).toBe("grabbing");
      document.body.dispatchEvent(press(end));
      expect(root.dataset.pull, end).toBeUndefined();
      expect(told, end).toHaveBeenCalledTimes(1);
    }
  });

  it("the window left in the middle of it, or let go where nobody heard it", () => {
    holdSign("ew");
    const field = document.body.appendChild(document.createElement("input"));
    field.dispatchEvent(new FocusEvent("blur"));
    expect(root.dataset.pull, "a field that loses the focus is not the window").toBe("ew");
    window.dispatchEvent(new FocusEvent("blur"));
    expect(root.dataset.pull).toBeUndefined();
    holdSign("col");
    document.body.dispatchEvent(press("pointermove", { buttons: 0 }));
    expect(root.dataset.pull, "a move with no button down").toBeUndefined();
    field.remove();
  });

  it("another sign on the way; the next pull ends the one before; what ended can show nothing", () => {
    const first = holdSign("grabbing");
    first.show("no");
    expect(root.dataset.pull).toBe("no");
    const second = holdSign("row");
    expect(root.dataset.pull).toBe("row");
    first.show("grabbing");
    first.end();
    expect(root.dataset.pull, "the old one is over").toBe("row");
    second.end();
    second.end();
    expect(root.dataset.pull).toBeUndefined();
  });

  it("takes the pointer, so the release outside of the window is heard", () => {
    const line = document.createElement("div");
    const take = vi.fn();
    line.setPointerCapture = take;
    holdSign("col", { press: press("pointerdown"), take: line });
    expect(take).toHaveBeenCalledWith(1);
  });

  it("pointers.css has a rule for every sign that can be held", () => {
    const all: Record<PullSign, true> = { grabbing: true, col: true, row: true, ew: true, ns: true, nwse: true, nesw: true, e: true, w: true, no: true };
    for (const sign of Object.keys(all)) expect(central, sign).toContain(`html[data-pull="${sign}"] *`);
  });

  it("the line between two areas shows only the way that still works", () => {
    expect([lineSign(240, 200, 320, 1), lineSign(200, 200, 320, 1), lineSign(320, 200, 320, 1)]).toEqual(["col", "e", "w"]);
    expect([lineSign(200, 200, 320, -1), lineSign(320, 200, 320, -1)], "an area that grows to the left").toEqual(["w", "e"]);
    expect(lineSign(200, 200, 320, 1, true), "pulled further in it closes: both ways work").toBe("col");
  });
});

describe("the whole window works", () => {
  const root = document.documentElement;
  beforeEach(() => vi.useFakeTimers());
  afterEach(() => vi.useRealTimers());
  const later = <T,>(ms: number, end: () => T) => new Promise<T>((ok, no) => setTimeout(() => { try { ok(end()); } catch (e) { no(e as Error); } }, ms));

  it("says so only after a second, and never longer than the work", async () => {
    const short = whileBusy(() => later(BUSY_AFTER_MS - 100, () => 1));
    await vi.advanceTimersByTimeAsync(BUSY_AFTER_MS + 500);
    await short;
    expect(root.dataset.busy, "short work shows nothing").toBeUndefined();
    const long = whileBusy(() => later(5000, () => 2));
    await vi.advanceTimersByTimeAsync(BUSY_AFTER_MS + 1);
    expect(root.dataset.busy).toBe("");
    await vi.advanceTimersByTimeAsync(5000);
    expect(await long).toBe(2);
    expect(root.dataset.busy).toBeUndefined();
  });

  it("goes after an error too, and two works at the same time end with the last one", async () => {
    const fails = whileBusy(() => later(3000, () => { throw new Error("no network"); })).catch((e: Error) => e.message);
    const other = whileBusy(() => later(6000, () => null));
    await vi.advanceTimersByTimeAsync(3001);
    expect(await fails).toBe("no network");
    expect(root.dataset.busy, "the other one still works").toBe("");
    await vi.advanceTimersByTimeAsync(3001);
    await other;
    expect(root.dataset.busy).toBeUndefined();
  });
});
