// The classic windows that open over the new design (Share, a question, the plan window), with the real style sheets in
// jsdom: the plan and payment window keeps its own room, and a button that can't be pressed looks like it.
import { afterAll, beforeAll, describe, expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const read = (...path: string[]) => readFileSync(join(here, ...path), "utf8");
/** Stand-ins for the tokens these tests read (jsdom leaves a border, a padding or a gap out when it holds a variable). */
const TOKENS: Record<string, string> = {
  "--el-space-16": "16px", "--el-space-24": "24px", "--el-role-border-control": "rgb(1, 1, 1)", "--el-role-border-default": "rgb(2, 2, 2)",
  "--el-role-text-primary": "rgb(3, 3, 3)", "--el-role-danger-default": "rgb(4, 4, 4)",
};
const withTokens = (css: string) => css.replace(/var\((--[a-z0-9-]+)\)/g, (all, name: string) => TOKENS[name] ?? all);
let sheet: HTMLStyleElement;

beforeAll(() => {
  sheet = document.createElement("style");
  sheet.textContent = withTokens(`${read("..", "..", "styles.css")}\n${read("classicForms.css")}`);
  document.head.appendChild(sheet);
}, 60_000);
afterAll(() => {
  sheet.remove();
  document.documentElement.removeAttribute("data-design");
});

/** The window's parts as [design] draws them ("": classic). */
function draw(design: "v2" | "", html: string) {
  if (design) document.documentElement.setAttribute("data-design", design);
  else document.documentElement.removeAttribute("data-design");
  document.body.innerHTML = `<div class="sheet-backdrop">${html}</div>`;
  return (selector: string) => getComputedStyle(document.querySelector(selector)!);
}

describe("the classic windows over the new design", () => {
  it("the plan and payment window keeps its own width and no second margin round its head, body and foot", () => {
    const flow = '<div class="sheet card upgrade-sheet flow-sheet"></div>';
    const room = (of: CSSStyleDeclaration) => ({ padding: of.padding, gap: of.gap, width: of.width, own: of.getPropertyValue("inline-size") });
    const classic = room(draw("", flow)(".flow-sheet"));
    expect(classic.padding).toBe("0px");
    expect(room(draw("v2", flow)(".flow-sheet"))).toEqual(classic);
    // Every other window has the new design's room.
    const share = room(draw("v2", '<div class="sheet card"></div>')(".sheet"));
    expect([share.padding, share.gap]).toEqual(["24px", "16px"]);
    expect(share.own).toMatch(/7\.5/);
  });

  it("while a question works, its red button and its way out are grey, the way out still in its frame", () => {
    const buttons = (off: string) => `<div class="sheet card"><div class="sheet-actions"><button class="btn ghost" ${off}>Cancel</button><button class="btn danger solid" ${off}>Delete</button></div></div>`;
    const free = draw("v2", buttons(""));
    expect([free(".btn.danger").color, free(".btn.danger").borderTopColor]).toEqual(["rgb(4, 4, 4)", "rgb(1, 1, 1)"]);
    expect([free(".btn.ghost").color, free(".btn.ghost").borderTopColor]).toEqual(["rgb(3, 3, 3)", "rgb(1, 1, 1)"]);
    const busy = draw("v2", buttons("disabled"));
    const grey = busy(".btn.danger").color;
    expect(grey).toMatch(/^color-mix/);
    expect(busy(".btn.ghost").color).toBe(grey);
    expect(busy(".btn.ghost").borderTopColor).toBe("rgb(2, 2, 2)");
  });
});

describe("a password in Urdu", () => {
  afterAll(() => document.documentElement.removeAttribute("lang"));

  it("is drawn as dots of the system's own font, not with the Urdu font first (Safari's engine then draws striped boxes)", () => {
    const fields = '<input class="input" id="typed" type="password" value="wrong"><input class="input" id="hint" type="password" placeholder="لنک کا پاس ورڈ"><input class="input" id="name" type="text" value="آمنہ">';
    document.documentElement.lang = "ur";
    const urdu = draw("v2", fields);
    expect(urdu("#typed").fontFamily).toBe("var(--el-font-family-sans)");
    // A hint is words, not dots: it stays in the Urdu font, as every other field does.
    expect(urdu("#hint").fontFamily).not.toBe("var(--el-font-family-sans)");
    expect(urdu("#name").fontFamily).not.toBe("var(--el-font-family-sans)");
    // English, and classic, as they were.
    expect(draw("", fields)("#typed").fontFamily).not.toBe("var(--el-font-family-sans)");
    document.documentElement.lang = "en";
    expect(draw("v2", fields)("#typed").fontFamily).not.toBe("var(--el-font-family-sans)");
  });
});
