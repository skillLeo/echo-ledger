// Contract tests for the main-window stylesheet. jsdom cannot lay out a page, so the rules behind the layout and
// contrast fixes (A6.DU5, A6.DU7, A6.DU8) are read from the stylesheet as the browser parses it; the visual check of
// the real window is a manual QA step.
import { beforeAll, describe, expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { COLUMN_CONTENT, NARROW_CONTENT, SIDEBAR_DEFAULT } from "./lib/shell";

const here = dirname(fileURLToPath(import.meta.url));
// Vitest turns imported CSS into an empty module, so the file is read from disk.
const css = readFileSync(join(here, "styles.css"), "utf8");
const tauriConf = JSON.parse(readFileSync(join(here, "../src-tauri/tauri.conf.json"), "utf8")) as {
  app: { windows: { label: string; minWidth: number; minHeight: number }[] };
};

let rules: CSSRule[] = [];
beforeAll(() => {
  const style = document.createElement("style");
  style.textContent = css;
  document.head.appendChild(style);
  rules = Array.from((style.sheet as CSSStyleSheet).cssRules);
});

const styleRules = (list: CSSRule[]) => list.filter((r): r is CSSStyleRule => r instanceof CSSStyleRule);

/** The value the last rule naming exactly this selector gives a property (later rules win, as in the cascade). */
function prop(selector: string, name: string, list: CSSRule[] = rules): string {
  const values = styleRules(list)
    .filter((r) => r.selectorText.split(",").map((s) => s.trim()).includes(selector))
    .map((r) => r.style.getPropertyValue(name).trim())
    .filter(Boolean);
  return values[values.length - 1] ?? "";
}

/** The rules of every block with this media condition, in order (a condition can have more than one block). */
function media(condition: string): CSSRule[] {
  return rules.filter((r): r is CSSMediaRule => r instanceof CSSMediaRule && r.media.mediaText === condition).flatMap((r) => Array.from(r.cssRules));
}

type Theme = "dark" | "light";
type Rgb = [number, number, number];
type Colour = { rgb: Rgb; alpha: number };

/** Custom properties of a theme: dark is `:root`, light overrides it with `:root[data-theme="light"]`. */
function tokens(theme: Theme): Record<string, string> {
  const read = (selector: string) => {
    const rule = styleRules(rules).find((r) => r.selectorText === selector);
    const out: Record<string, string> = {};
    for (let i = 0; i < (rule?.style.length ?? 0); i++) {
      const name = rule!.style.item(i);
      if (name.startsWith("--")) out[name] = rule!.style.getPropertyValue(name).trim();
    }
    return out;
  };
  return theme === "dark" ? read(":root") : { ...read(":root"), ...read(':root[data-theme="light"]') };
}

/** A value with its custom properties put in, again while one names another (`--me: var(--text)`). */
const resolve = (value: string, theme: Theme): string => {
  const next = value.replace(/var\((--[\w-]+)\)/g, (_, name: string) => tokens(theme)[name] ?? name);
  return next !== value && next.includes("var(") ? resolve(next, theme) : next;
};

function parseColour(value: string): Colour {
  const hex = value.match(/^#([0-9a-f]{6})$/i);
  if (hex) return { rgb: [0, 2, 4].map((i) => parseInt(hex[1].slice(i, i + 2), 16)) as Rgb, alpha: 1 };
  const fn = value.match(/^rgba?\(([^)]+)\)$/);
  if (fn) {
    const [r, g, b, a] = fn[1].split(",").map((s) => Number.parseFloat(s));
    return { rgb: [r, g, b], alpha: a ?? 1 };
  }
  throw new Error(`unsupported colour "${value}"`);
}

/** A theme colour: a token name (`--muted`) or a selector's property, honouring the dark-only override rules. */
function colour(theme: Theme, selectorOrToken: string, property = "color"): Colour {
  if (selectorOrToken.startsWith("--")) return parseColour(tokens(theme)[selectorOrToken]);
  const darkOnly = theme === "dark" ? prop(`:root:not([data-theme="light"]) ${selectorOrToken}`, property) : "";
  const lightOnly = theme === "light" ? prop(`:root[data-theme="light"] ${selectorOrToken}`, property) : "";
  return parseColour(resolve(darkOnly || lightOnly || prop(selectorOrToken, property), theme));
}

const linear = (c: number) => {
  const s = c / 255;
  return s <= 0.04045 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
};
const luminance = ([r, g, b]: Rgb) => 0.2126 * linear(r) + 0.7152 * linear(g) + 0.0722 * linear(b);
/** WCAG 2.x contrast ratio. */
function contrast(a: Rgb, b: Rgb): number {
  const [hi, lo] = [luminance(a), luminance(b)].sort((x, y) => y - x);
  return (hi + 0.05) / (lo + 0.05);
}
/** A translucent colour composited onto an opaque backdrop. */
const over = (top: Colour, under: Rgb): Rgb => top.rgb.map((c, i) => c * top.alpha + under[i] * (1 - top.alpha)) as Rgb;
const AA = 4.5;
const THEMES: Theme[] = ["dark", "light"];

describe("library layout down to the minimum window (A6.DU5)", () => {
  // v1.6: the page's width (the window's less the 64–320 px sidebar) decides, as `.narrow` on the app (lib/shell.ts).
  it("stacks the list and the transcript on a narrow page", () => {
    expect(prop(".app.narrow .library", "grid-template-columns")).toBe("minmax(0, 1fr)");
    expect(prop(".app.narrow .library", "height")).toBe("auto");
    expect(prop(".app.narrow .list", "max-height")).not.toBe("");
  });

  it("pins the find bar and the player to the page edges when the page scrolls", () => {
    // Regression: below 1030 px .content scrolls with 24 px padding, so the sticky bars stopped 24 px in and transcript
    // lines showed above the find bar and below the player.
    expect(prop(".app.narrow .content", "padding")).toBe("var(--space-5) var(--space-5)");
    // Under the recording's item bar (D-165), which is 0 px on a page without it.
    expect(prop(".app.narrow .detail .find-bar", "top")).toBe("calc(var(--item-bar-h, 0px) - var(--space-5))");
    expect(prop(".app.narrow .detail .player-dock", "bottom")).toBe("calc(-1 * var(--space-5))");
    expect(prop(".find-bar", "top")).toBe("0px");
    expect(prop(".player-dock", "bottom")).toBe("0px");
  });

  it("covers the smallest window the app allows", () => {
    const main = tauriConf.app.windows.find((w) => w.label === "main")!;
    // Half of a 1440 pt screen (the owner works in half screens).
    expect(main.minWidth).toBe(720);
    expect(main.minWidth).toBeLessThanOrEqual(1029);
    // FIX-08 (decisions 4 and 11): 560 tall until the new rail fits at 520 (scripts/minSize.mjs measures both).
    expect(main.minHeight).toBe(560);
  });

  it("fits the two columns on a page that is not narrow, and the nested column beside them where it is shown", () => {
    const padding = resolve(prop(".content", "padding"), "dark").split(" ").map(Number.parseFloat);
    const horizontal = 2 * (padding[1] ?? padding[0]);
    const columns = [...prop(".library", "grid-template-columns").matchAll(/minmax\((\d+)px/g)].map((m) => Number(m[1]));
    const gap = Number.parseFloat(resolve(prop(".library", "gap"), "dark"));
    expect(columns).toHaveLength(2);
    const library = horizontal + columns[0] + gap + columns[1] + 17;
    expect(library).toBeLessThanOrEqual(NARROW_CONTENT);
    const column = Number.parseFloat(prop(".page-split", "grid-template-columns"));
    const split = Number.parseFloat(resolve(prop(".page-split", "gap"), "dark"));
    expect(library + column + split).toBeLessThanOrEqual(COLUMN_CONTENT);
    // The default sidebar is 240 px: the smallest window (720 px) has a narrow page, and so does a wide sidebar there.
    expect(SIDEBAR_DEFAULT).toBe(240);
    expect(tauriConf.app.windows.find((w) => w.label === "main")!.minWidth - SIDEBAR_DEFAULT).toBeLessThan(NARROW_CONTENT);
  });
});

describe("long text never breaks the layout (A6.DU8)", () => {
  it("keeps the status pill in the row: the title shrinks and ellipsises instead", () => {
    expect(prop(".item", "grid-template-columns")).toBe("minmax(0, 1fr)");
    expect(prop(".item > .row", "min-width")).toBe("0px");
    expect(prop(".item-main", "min-width")).toBe("0px");
    expect(prop(".item-title", "text-overflow")).toBe("ellipsis");
    expect(prop(".item-title", "white-space")).toBe("nowrap");
    expect(prop(".pill", "flex")).toMatch(/^(none|0 0 auto)$/);
  });

  it("wraps unbroken URLs in titles, previews, transcripts and notices; the dictation capsule keeps one line", () => {
    for (const selector of [".item-preview", ".detail-title", ".seg-text", ".notice", ".toast"]) {
      expect(prop(selector, "overflow-wrap"), selector).toBe("anywhere");
    }
    expect(prop(".dictation-words", "justify-content")).toBe("flex-end");
    expect(prop(".dictation-words", "white-space")).toBe("nowrap");
    // Speaker blocks: avatar, name and time on the first line; the words take the rest and may shrink to nothing.
    expect(prop(".segment", "grid-template-columns")).toBe("36px max-content minmax(0, 1fr)");
    expect(prop(".seg-text", "grid-area")).toMatch(/^text/);
    expect(prop(".list", "min-width")).toBe("0px");
    expect(prop(".detail", "min-width")).toBe("0px");
  });

  it("applies overflow-wrap to rendered elements", () => {
    const el = document.createElement("span");
    el.className = "seg-text";
    document.body.appendChild(el);
    expect(getComputedStyle(el).overflowWrap).toBe("anywhere");
    el.remove();
  });

  it("aligns the Record cards: no extra top margin on the second card, actions pushed to the bottom", () => {
    expect(prop(".grid-2 > .card + .card", "margin-top")).toBe("0px");
    expect(prop(".grid-2 > .card", "flex-direction")).toBe("column");
    expect(prop(".card-actions", "margin-top")).toBe("auto");
  });

  it("lays out a seekable transcript row button like the plain rows", () => {
    expect(prop("button.segment", "text-align")).toBe("left");
    expect(prop("button.segment", "width")).toBe("100%");
  });

  it("shows the whole language name in the Re-transcribe chip", () => {
    // Regression: "Urdu (with English words)" was cut to "Urdu (with English v" by the chips' 150 px.
    expect(prop(".head-chip select", "max-width")).toBe("150px");
    expect(prop(".head-chip.retranscribe-row select", "max-width")).toBe("240px");
  });

  it("starts an Urdu or Arabic line from the right inside the left-aligned row button", () => {
    // Regression: .seg-text (dir="auto") inherited the button's text-align: left, so a wrapped Urdu line hung on the left.
    expect(prop(".seg-text", "text-align")).toBe("start");
    expect(prop(".hit-snippet", "text-align")).toBe("start");
    const row = document.createElement("button");
    row.className = "segment";
    const line = document.createElement("span");
    line.className = "seg-text";
    line.dir = "auto";
    line.textContent = "سب کو خوش آمدید، کونٹوسو ویب سائٹ کے آغاز میں شامل ہونے کا شکریہ۔";
    row.appendChild(line);
    document.body.appendChild(row);
    expect(getComputedStyle(line).textAlign).toBe("start");
    row.remove();
  });

  it("keeps waiting recordings and failed uploads inside the list column", () => {
    expect(prop(".queue-item", "grid-template-columns")).toBe("minmax(0, 1fr)");
    expect(prop(".queue-item", "min-width")).toBe("0px");
    expect(prop(".queue-title", "text-overflow")).toBe("ellipsis");
    expect(prop(".queue-actions", "flex-wrap")).toBe("wrap");
    expect(prop(".queue-error", "overflow-wrap")).toBe("anywhere");
    expect(prop(".why-list li", "overflow-wrap")).toBe("anywhere");
    expect(prop(".site-pattern", "overflow-wrap")).toBe("anywhere");
  });

  it("gives the library what is left of the page, so a budget banner takes its own height, only in the two-column layout", () => {
    expect(prop(".app:not(.narrow) .content.page-library", "display")).toBe("flex");
    expect(prop(".app:not(.narrow) .content.page-library", "flex-direction")).toBe("column");
    expect(prop(".app:not(.narrow) .content.page-library > .page-split", "flex")).toMatch(/^1 1 0/);
    expect(prop(".app:not(.narrow) .content.page-library .library-main", "display")).toBe("flex");
    expect(prop(".app:not(.narrow) .content.page-library .library", "flex")).toMatch(/^1 1 0/);
    expect(prop(".app:not(.narrow) .content.page-library .library", "min-height")).toBe("0px");
    expect(prop(".banner", "flex")).toMatch(/^(none|0 0 auto)$/);
    expect(prop(".content.page-library", "display")).toBe("");
  });
});

describe("the sidebar's three styles are readable in both themes (v1.6, P4.1; MANUAL_QA 16-P3)", () => {
  /** Every custom property a sidebar style gives in a theme: the rules in cascade order, `var()` resolved. */
  function sidebarTokens(theme: Theme, style: "light" | "dark" | "grey"): Record<string, string> {
    const selectors = [":root", ...(theme === "light" ? [':root[data-theme="light"]'] : []),
      ...(style === "light" ? [] : [`:root[data-sidebar="${style}"]`, ...(theme === "light" ? [`:root[data-theme="light"][data-sidebar="${style}"]`] : [])])];
    const out: Record<string, string> = {};
    for (const selector of selectors) {
      for (const rule of styleRules(rules).filter((r) => r.selectorText === selector)) {
        for (let i = 0; i < rule.style.length; i++) {
          const name = rule.style.item(i);
          if (name.startsWith("--")) out[name] = rule.style.getPropertyValue(name).trim();
        }
      }
    }
    const value = (name: string, depth = 0): string => {
      const raw = out[name] ?? "";
      return depth > 5 ? raw : raw.replace(/var\((--[\w-]+)\)/g, (_, inner: string) => value(inner, depth + 1));
    };
    return Object.fromEntries(Object.keys(out).map((name) => [name, value(name)]));
  }
  const STYLES = ["light", "dark", "grey"] as const;

  it.each(THEMES.flatMap((theme) => STYLES.map((style) => [theme, style] as const)))("%s theme, %s sidebar: its words, counts and the open page", (theme, style) => {
    const t = sidebarTokens(theme, style);
    const bg = parseColour(t["--sb-bg"]).rgb;
    for (const fg of ["--sb-text", "--sb-muted", "--sb-faint"]) {
      const ratio = contrast(parseColour(t[fg]).rgb, bg);
      expect(ratio, `${theme}/${style}: ${fg} on the sidebar is ${ratio.toFixed(2)}:1`).toBeGreaterThanOrEqual(AA);
      // Under the pointer the row is tinted; the words stay readable.
      const hover = over(parseColour(t["--sb-hover"]), bg);
      expect(contrast(parseColour(t[fg]).rgb, hover), `${theme}/${style}: ${fg} on a hovered row`).toBeGreaterThanOrEqual(AA);
    }
    const active = over(parseColour(t["--sb-active"]), bg);
    const ratio = contrast(parseColour(t["--sb-active-text"]).rgb, active);
    expect(ratio, `${theme}/${style}: the open page is ${ratio.toFixed(2)}:1`).toBeGreaterThanOrEqual(AA);
    // The find field sits on its own fill.
    expect(contrast(parseColour(t["--sb-text"]).rgb, parseColour(t["--sb-field"]).rgb)).toBeGreaterThanOrEqual(AA);
  });

  it("keeps the window material only behind the Light style", () => {
    expect(prop('html[data-material]:not([data-sidebar="dark"]):not([data-sidebar="grey"]) .sidebar', "background")).toBe("transparent");
  });
});

describe("colour contrast meets WCAG AA in both themes (A6.DU7)", () => {
  const surfaces = ["--bg", "--surface", "--surface-2"];

  it.each(THEMES)("text colours on every %s surface", (theme) => {
    for (const fg of ["--text", "--text-muted", "--text-faint", "--danger", "--success", "--warning"]) {
      for (const bg of surfaces) {
        const ratio = contrast(colour(theme, fg).rgb, colour(theme, bg).rgb);
        expect(ratio, `${theme}: ${fg} on ${bg} is ${ratio.toFixed(2)}:1`).toBeGreaterThanOrEqual(AA);
      }
    }
  });

  it.each(THEMES)("status pills on their tint (%s)", (theme) => {
    const card = colour(theme, "--surface").rgb;
    for (const state of ["ready", "processing", "failed"]) {
      const selector = `.pill.${state}`;
      const background = over(colour(theme, selector, "background"), card);
      const ratio = contrast(colour(theme, selector).rgb, background);
      expect(ratio, `${theme}: ${selector} is ${ratio.toFixed(2)}:1`).toBeGreaterThanOrEqual(AA);
    }
  });

  it.each(THEMES)("speaker labels and timestamps, also on the playing row (%s)", (theme) => {
    const card = colour(theme, "--surface").rgb;
    const playing = over(colour(theme, ".segment.active", "background"), card);
    for (const fg of [colour(theme, ".spk-1"), colour(theme, ".spk-2"), colour(theme, ".seg-time")]) {
      expect(contrast(fg.rgb, card)).toBeGreaterThanOrEqual(AA);
      expect(contrast(fg.rgb, playing), `${theme}: on the playing row`).toBeGreaterThanOrEqual(AA);
    }
  });

  it.each(THEMES)("source badges (%s)", (theme) => {
    const badge = over(colour(theme, ".badge", "background"), colour(theme, "--surface").rgb);
    for (const selector of [".badge.phone", ".badge.desktop", ".badge.web"]) {
      const ratio = contrast(colour(theme, selector).rgb, badge);
      expect(ratio, `${theme}: ${selector} is ${ratio.toFixed(2)}:1`).toBeGreaterThanOrEqual(AA);
    }
  });

  it.each(THEMES)("text on primary buttons and on the record button, idle (teal) and recording (red) (%s)", (theme) => {
    for (const selector of [".btn.primary", ".record-btn.idle", ".record-btn", ".toast.error", ".btn.danger.solid"]) {
      const background = colour(theme, selector, "background").rgb;
      expect(contrast(colour(theme, selector).rgb, background), `${theme}: ${selector}`).toBeGreaterThanOrEqual(AA);
    }
  });

  it.each(THEMES)("the decision and upload counts on their tint (%s)", (theme) => {
    const background = over(colour(theme, ".queue-count", "background"), colour(theme, "--surface").rgb);
    const ratio = contrast(colour(theme, ".queue-count").rgb, background);
    expect(ratio, `${theme}: .queue-count is ${ratio.toFixed(2)}:1`).toBeGreaterThanOrEqual(AA);
  });

  it.each(THEMES)("switch tracks stand out from the card (non-text 3:1, %s)", (theme) => {
    const card = colour(theme, "--surface").rgb;
    // Off: an outlined track (Windows 11 / Fluent style); on: a filled track.
    expect(contrast(colour(theme, ".switch", "border-color").rgb, card)).toBeGreaterThanOrEqual(3);
    expect(contrast(colour(theme, ".switch.on", "background").rgb, card)).toBeGreaterThanOrEqual(3);
  });
});

describe("motion (C5)", () => {
  const controls = readFileSync(join(here, "views/controls.css"), "utf8");

  it("defines the motion tokens: 150, 200 and 300 ms, ease-out", () => {
    expect(tokens("dark")["--motion-fast"]).toBe("150ms");
    expect(tokens("dark")["--motion-base"]).toBe("200ms");
    expect(tokens("dark")["--motion-slow"]).toBe("300ms");
    expect(tokens("dark")["--ease-out"].replace(/\s/g, "")).toBe("cubic-bezier(0,0,0,1)");
  });

  it("every transition uses a motion token, except level meters that follow the signal", () => {
    for (const [file, source] of [["styles.css", css], ["controls.css", controls]] as const) {
      for (const [, value] of source.matchAll(/transition:\s*([^;]+);/g)) {
        const meter = /^transform [\d.]+(ms|s) linear$/.test(value.trim());
        expect(meter || value.trim() === "none" || value.includes("var(--motion-"), `${file}: transition: ${value}`).toBe(true);
      }
    }
  });

  it("animates only transform and opacity in every keyframes, so nothing lays out or repaints while it moves", () => {
    let seen = 0;
    for (const [file, source] of [["styles.css", css], ["controls.css", controls]] as const) {
      for (const [, name, body] of source.matchAll(/@keyframes\s+([\w-]+)\s*\{((?:[^{}]*\{[^{}]*\})*)\s*\}/g)) {
        seen++;
        const props = [...body.matchAll(/([a-z-]+)\s*:/g)].map((m) => m[1]);
        expect(props.every((p) => ["transform", "opacity", "translate", "scale"].includes(p)), `${file} @keyframes ${name}: ${props}`).toBe(true);
      }
    }
    // The pulses that run all through a recording are among them.
    expect(seen).toBeGreaterThanOrEqual(14);
    expect(css).toMatch(/@keyframes pulse\b/);
    expect(controls).toMatch(/@keyframes rec-pulse\b/);
  });

  it("moves no layout property in a transition, the level meters included", () => {
    for (const [file, source] of [["styles.css", css], ["controls.css", controls]] as const) {
      for (const [, value] of source.matchAll(/transition:\s*([^;]+);/g)) {
        expect(value, `${file}: transition: ${value}`).not.toMatch(/(^|,\s*)(width|height|grid-template-columns|top|left|margin|padding)\b/);
      }
    }
  });

  it("keeps the record ring, the check and the record glyph still with reduced motion", () => {
    const reduced = media("(prefers-reduced-motion: reduce)").filter((r): r is CSSStyleRule => r instanceof CSSStyleRule);
    const still = (selector: string) => reduced.some((r) => r.selectorText.split(",").map((x) => x.trim()).includes(selector) && r.style.getPropertyValue("animation") === "none");
    expect(still(".record-wrap.live::before")).toBe(true);
    expect(still(".status-dot.live::after")).toBe(true);
    expect(still(".success-check")).toBe(true);
    expect(still(".record-glyph")).toBe(true);
  });

  it("turns motion off with reduced motion", () => {
    const reduced = media("(prefers-reduced-motion: reduce)");
    const all = reduced.find((r) => r instanceof CSSStyleRule && r.selectorText.startsWith("*")) as CSSStyleRule | undefined;
    expect(all?.style.getPropertyValue("transition-duration")).toBe("0ms");
    expect(all?.style.getPropertyValue("animation-duration")).toBe("0ms");
  });
});

describe("overlay glass contrast (C7)", () => {
  // The overlays float over any window: check the text on the glass over a white and a black backdrop.
  it.each(THEMES)("caption, pill and review text stay readable on the %s glass over any background", (theme) => {
    const glass = colour(theme, "--glass");
    for (const backdrop of [[255, 255, 255], [0, 0, 0]] as Rgb[]) {
      const surface = over(glass, backdrop);
      for (const fg of ["--glass-text", "--glass-muted"]) {
        const ratio = contrast(colour(theme, fg).rgb, surface);
        expect(ratio, `${theme}: ${fg} on glass over ${backdrop.join(",")} is ${ratio.toFixed(2)}:1`).toBeGreaterThanOrEqual(AA);
      }
    }
  });
});

describe("Settings' list never scrolls sideways (the owner's 1000 pt window)", () => {
  it("keeps one column no field can widen, room for the search's focus ring, and no sideways scroll", () => {
    // A grid's implicit column grew to the search field's own width (about 20 characters), past the 280 px column:
    // the switch was cut in half and a scroll bar appeared under the search.
    expect(prop(".settings-list", "grid-template-columns")).toBe("minmax(0, 1fr)");
    expect(prop(".settings-root.wide .settings-list", "overflow-x")).toBe("hidden");
    expect(prop(".settings-root.wide .settings-list", "padding")).toMatch(/^4px /);
    expect(prop(".set-search input", "width")).toBe("100%");
    expect(prop(".set-search", "min-width")).toMatch(/^0(px)?$/);
    expect(prop(".settings-columns", "grid-template-columns")).toMatch(/^clamp\(248px, 34%, 320px\)/);
  });
});

describe("Settings' action rows read as actions (D-090)", () => {
  it("draws an action row's title in the link colour, greyed when it can't be used", () => {
    expect(prop(".set-row.set-action .set-title", "color")).toBe("var(--accent-text)");
    expect(prop(".set-row.set-action:disabled .set-title", "color")).toBe("var(--text-muted)");
  });
});

describe("a chip's word and its select are one control (D-121)", () => {
  it("lets clicks on the word through to the select, which covers the chip and leaves the word its room", () => {
    expect(prop(".chip-select > .chip-key", "pointer-events")).toBe("none");
    expect(prop(".chip-select > .chip-key", "position")).toBe("absolute");
    expect(prop(".head-chip .chip-select > select", "padding-inline-start")).toContain("var(--chip-key-w");
    // The word takes no press of its own, so the sign of the mouse over it is the select's: the hand (pointers.css).
  });
});

describe("the stacked Library at 200 % text (D-137)", () => {
  it("keeps the player in its place in a narrow, short page, so it never covers the list", () => {
    expect(prop(".player-dock", "position")).toBe("sticky");
    expect(prop(".app.narrow .detail .player-dock", "position", media("(max-height: 480px)"))).toBe("static");
  });
});

describe("Help fits the window (D-079)", () => {
  it("is never taller than the room under the backdrop's top gap, and only its lists scroll", () => {
    expect(prop(".help-sheet", "max-height")).toBe("calc(90vh - var(--space-4))");
    expect(prop(".sheet-backdrop", "padding")).toMatch(/^10vh /);
    expect(prop(".help-sheet .help-body", "overflow-y")).toBe("auto");
    expect(prop(".help-sheet", "overflow")).toBe("hidden");
  });

  it("keeps its buttons on screen at every text size: stuck to the bottom edge in a short window (D-133)", () => {
    // A short window (200 % text): the whole sheet scrolls, the title sticks to the top and the buttons to the bottom.
    const short = media("(max-height: 480px)");
    expect(prop(".help-sheet", "overflow-y", short)).toBe("auto");
    expect(prop(".help-sheet .sheet-head", "position", short)).toBe("sticky");
    expect(prop(".help-sheet .help-actions", "position", short)).toBe("sticky");
    expect(prop(".help-sheet .help-actions", "bottom", short)).toBe("calc(-1 * var(--space-5))");
    expect(prop(".help-sheet .help-actions", "background", short)).toBe("inherit");
    // Close stays at the end of its line when the buttons wrap.
    expect(prop(".help-sheet .help-actions > .btn:last-child", "margin-inline-start")).toBe("auto");
  });
});

describe("the Library and recording page never clip or scroll sideways", () => {
  it("lets no search field be wider than its place, with minimums only where they are needed (D-003)", () => {
    expect(prop(".searchbox", "min-width")).toMatch(/^0(px)?$/);
    expect(prop(".library-toolbar .library-search", "min-width")).toBe("160px");
    expect(prop(".project-tools .searchbox", "min-width")).toBe("200px");
  });

  it("packs the folder column's rows at the top (D-023)", () => {
    expect(prop(".subnav", "align-content")).toBe("start");
    expect(prop(".place-list", "align-content")).toBe("start");
    expect(prop(".place-row.is-empty .place-open", "color")).toBe("var(--text-faint)");
  });

  it("wraps the player's row and the Language chip rather than pushing the page sideways (D-046)", () => {
    expect(prop(".player-row", "flex-wrap")).toBe("wrap");
    expect(prop(".waveform", "flex")).toBe("1 1 288px");
    expect(prop(".head-chip.retranscribe-row", "flex-wrap")).toBe("wrap");
    expect(prop(".head-chip.retranscribe-row .chip-select > select", "max-width")).toContain("100%");
  });
});

describe("the classic sidebar's Activity count and the Settings profile card (D-002, D-229)", () => {
  it("gives the sidebar's Activity count the accent colour; Settings' match count stays grey (D-002)", () => {
    // A second, bare .nav-count rule (Settings' search count) came later and turned the sidebar's badge grey.
    expect(prop(".nav-count", "background")).toBe("var(--accent-strong)");
    expect(prop(".nav-count", "color")).toBe("var(--on-accent)");
    expect(prop(".settings-root .nav-count", "background")).toBe("var(--surface-2)");
  });

  it("lets Upgrade go under the profile card's words in a narrow Settings, never cutting the email (D-229)", () => {
    // jsdom's stylesheet drops container queries, so the block is read as text.
    const narrow = css.match(/@container settings \(max-width: 759px\) \{([\s\S]*?)\n\}/)?.[1] ?? "";
    expect(narrow).toMatch(/\.profile-card \{ flex-wrap: wrap; \}/);
    // flex: 1 sized the words from 0, so the card never wrapped and the email got its "…" beside Upgrade.
    expect(narrow).toMatch(/\.profile-body \{ flex: 1 1 auto; \}/);
  });
});

describe("the floating windows' pages", () => {
  it("paint nothing outside what they draw: the Live Assist card's window too, never an opaque box round the card", () => {
    // Every floating window is transparent; one whose page paints the app's background stands on the screen as a box
    // the size of its window, around a card that alone takes clicks.
    for (const label of ["overlay", "dictation", "pill", "review", "translate", "assist"]) {
      expect(prop(`html[data-window="${label}"]`, "background"), label).toBe("transparent");
      expect(prop(`html[data-window="${label}"] body`, "background"), label).toBe("transparent");
    }
  });
});
