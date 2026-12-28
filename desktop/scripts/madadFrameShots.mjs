// Pictures and measures of the call window's frame and its Adjust panel, sizes and drag line: scripts/screens/madadFrame.html in the Mac engine (WebKit) and
// the Windows engine (Chromium, as WebView2). For every picture: page errors, sideways or page scrolling, buttons that
// leave their bar or lie on each other, words cut off, and the height the captions keep. "moves" compares the places of
// everything with the strip and the panel empty and full: it must be 0. With --axe, axe-core runs on each window too.
// With --keys the Tab key walks through each window (Chromium): it must reach everything that can be pressed, once, and show where it is.
//   node scripts/madadFrameShots.mjs <outdir> [--only=name,name*] [--engines=chromium,webkit] [--langs=en,ar,ur] [--themes=dark,light] [--axe] [--keys] [--jobs=4]
//     [--built=<folder>]  the built page is kept there and used again, so several runs of one state build it once.
//     [--story=<saved pretend call> --at=<ms>,<ms>]  only that call at these moments, with its lines and its strip. The strip must be as high
//     at each of them. [--with=<name>=<value>] is added to the page's address.
//     [--side]  the side panel in that call instead: File, Ask, every kind of proof, and what a window may not show that others can see.
import { build, preview } from "vite";
import { chromium, webkit } from "playwright";
import { existsSync } from "node:fs";
import { mkdir, mkdtemp, readFile, rm, writeFile } from "node:fs/promises";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.argv[2];
if (!out || out.startsWith("--")) throw new Error("give an output folder");
const arg = (name, dflt) => (process.argv.find((a) => a.startsWith(`--${name}=`))?.split("=")[1] ?? dflt).split(",").filter(Boolean);
const only = arg("only", "");
const wanted = (name) => only.length === 0 || only.some((o) => (o.endsWith("*") ? name.startsWith(o.slice(0, -1)) : o === name));
const engines = arg("engines", "chromium,webkit");
const langs = arg("langs", "en,ar,ur");
const themes = arg("themes", "dark,light");
const axe = process.argv.includes("--axe");
const keys = process.argv.includes("--keys");
const jobs = Number(arg("jobs", "4")[0]);
const [storyFile] = arg("story", "");
const [kept] = arg("built", "");
/** More for the page's address, as "missed=1". */
const more = process.argv.find((a) => a.startsWith("--with="))?.slice("--with=".length);
await mkdir(out, { recursive: true });

/** Every message of a saved call; its first line is about the file. */
const story = storyFile ? (await readFile(storyFile, "utf8")).split("\n").filter(Boolean).map((text) => JSON.parse(text)).filter(({ type }) => type !== undefined) : null;
const minutes = (ms) => `${Math.floor(ms / 60_000)}-${String(Math.floor(ms / 1000) % 60).padStart(2, "0")}`;

/** name, query, the window's size, how many times bigger its text is (a 1024 x 700 window at 200% has 512 x 350 to use),
 *  what to press before the picture. */
const [first] = arg("at", "0");
const inPanel = ".mdf-top .mdf-icon-button[aria-expanded]";
/** The side panel at one moment of a call, in the wide window, over the page, at 200% and in the side view. */
const SIDE = [
  ["file", "", 1440, 900], ["file-others-see", "privacy=visible", 1440, 900], ["file-1024", "", 1024, 700, 1, inPanel], ["file-1024-at-200", "", 1024, 700, 2, inPanel],
  ["ask", "", 1440, 900, 1, ".mdf-tab >> nth=2"], ["ask-empty", "asked=0", 1440, 900, 1, ".mdf-tab >> nth=2"], ["ask-others-see", "asked=rule&privacy=visible", 1440, 900, 1, ".mdf-tab >> nth=2"], ["ask-rule", "asked=rule&privacy=private", 1440, 900, 1, ".mdf-tab >> nth=2"], ["ask-1024-at-200", "", 1024, 700, 2, [inPanel, ".mdf-tab >> nth=2"]],
  ...["this_call", "call", "voice_note", "document", "calendar", "web", "user", "rule"].map((kind) => [`proof-${kind}`, `open=${kind}`, 1440, 900]),
  ["proof-rule-others-see", "open=rule&privacy=visible", 1440, 900],
  ["proof-pressed", "", 1440, 900, 1, ".mdc-proof .mdp-act"],
  ["proof-playing", "open=call", 1440, 900, 1, ".mdx-play-button"],
  ["proof-no-headphones", "open=call&cannot=headphones", 1440, 900], ["proof-this-computer", "open=call&cannot=computer", 1024, 700],
  ["proof-asks-headset", "open=call&cannot=ask", 1440, 900], ["proof-asks-headset-small", "open=call&cannot=ask", 1024, 700], ["proof-asks-headset-1024-at-200", "open=call&cannot=ask", 1024, 700, 2],
  ["proof-1024", "open=call", 1024, 700], ["proof-1024-at-200", "open=call", 1024, 700, 2], ["proof-side", "open=call", 418, 860], ["proof-web-side", "open=web", 418, 860],
].map(([name, query, ...rest]) => [name, `moment=live&story=${first}${query && `&${query}`}`, ...rest]);
const SHOTS = process.argv.includes("--side") ? SIDE : storyFile ? arg("at", "0").flatMap((ms) => [["", 1440, 900], ["-1024", 1024, 700], ["-side", 418, 860], ["-1024-at-200", 1024, 700, 2], ["-low", 1280, 640], ["-least-at-200", 860, 620, 2]].map(([size, ...rest]) => [`${minutes(ms)}${size}`, `moment=live&story=${ms}${more ? `&${more}` : ""}`, ...rest])) : [
  ["live", "moment=live", 1440, 900],
  ["before", "moment=before", 1440, 900],
  ["paused", "moment=paused", 1440, 900],
  ["after", "moment=after", 1440, 900],
  ["others-see", "moment=live&privacy=visible", 1440, 900, 1, ".mdf-sign"],
  ["1024", "moment=live", 1024, 700],
  ["1024-black-box", "moment=live&privacy=black_box", 1024, 700],
  ["1024-panel", "moment=live&full=1", 1024, 700, 1, ".mdf-top .mdf-icon-button[aria-expanded]"],
  ["1024-at-200", "moment=live", 1024, 700, 2],
  ["least-at-200", "moment=live", 860, 620, 2],
  ["1024-at-200-more", "moment=live", 1024, 700, 2, ".mdf-more-place button"],
  ["1440-at-200", "moment=live", 1440, 900, 2],
  ["smallest", "moment=live&privacy=black_box", 860, 620],
  ["smallest-before", "moment=before", 860, 620],
  ["small-bar", "board=small", 520, 252],
  // Adjust in every size, the hard case first; then the sizes and the side view.
  ["adjust-1024-at-200", "moment=live", 1024, 700, 2, [".mdf-more-place button", ".mdf-more button >> nth=-1"]],
  ["adjust-1024-at-150", "moment=live", 1024, 700, 1.5, [".mdf-more-place button", ".mdf-more button >> nth=-1"]],
  ["adjust-1024", "moment=live&core=1", 1024, 700, 1, ".mdf-adjust"],
  ["adjust", "moment=live&core=1", 1440, 900, 1, ".mdf-adjust"],
  ["adjust-not-yet", "moment=live", 1440, 900, 1, ".mdf-adjust"],
  ["column", "moment=live&layout=column", 1440, 900],
  ["focus", "moment=live&layout=focus", 1440, 900],
  ["big-letters", "moment=live&letters=44", 1024, 700],
  ["big-letters-at-200", "moment=live&letters=44", 1024, 700, 2],
  ["panel-away", "moment=live&panel=0", 1440, 900],
  ["side", "moment=live&privacy=private", 418, 860],
  ["side-paused", "moment=paused&privacy=may_show", 418, 860],
  ["side-before", "moment=before&file=none", 418, 860],
  ["side-adjust", "moment=live&core=1", 418, 860, 1, ".mdf-bottom button[aria-expanded]"],
  ["side-at-200", "moment=live", 512, 1000, 2],
  // What a press in the bottom bar says, and what the person switched off.
  ...[["", 1440, 900], ["-1024", 1024, 700], ["-side", 418, 860], ["-1024-at-200", 1024, 700, 2]].flatMap(([size, ...rest]) => [
    [`off-me${size}`, "moment=live&off=me", ...rest], [`off-both${size}`, "moment=live&off=me,them", ...rest], [`off-captions${size}`, "moment=live&off=captions,me", ...rest],
    [`said-marked${size}`, "moment=live&said=marked", ...rest], [`said-refused${size}`, "moment=before&said=refused", ...rest],
  ]),
  ["off-paused", "moment=paused&off=me", 1440, 900],
  // The computer has not opened its sound: only our user's microphone is recorded.
  ...[["", 1440, 900], ["-1024", 1024, 700], ["-side", 418, 860], ["-1024-at-200", 1024, 700, 2]].map(([size, ...rest]) => [`only-you${size}`, "moment=live&only=yet", ...rest]),
  ["only-you-small-bar", "board=small&only=yet", 520, 336],
  ["off-more-1024-at-200", "moment=live&off=me", 1024, 700, 2, ".mdf-more-place button"],
  ["off-side-adjust", "moment=live&core=1&off=them", 418, 860, 1, ".mdf-bottom button[aria-expanded]"],
  // Every size on a 1024 x 700 display with letters at 100%, 150% and 200%: the side view takes half of it at most.
  ...[1, 1.5, 2].flatMap((zoom) => [
    ...["split", "column", "focus"].map((layout) => [`size-${layout}-at-${zoom * 100}`, `moment=live&layout=${layout}`, 1024, 700, zoom]),
    [`size-side-at-${zoom * 100}`, "moment=live", zoom === 1 ? 418 : 512, 700, zoom],
  ]),
  // The side view on a low display at 200% text, as it opens and as narrow as it can be made.
  ...[["low", 720, 860], ["narrow", 418, 860], ["narrowest", 360, 420]].flatMap(([name, width, height]) => [
    [`side-${name}-at-200`, "moment=live", width, height, 2], [`side-${name}-paused-at-200`, "moment=paused", width, height, 2],
    [`side-${name}-before-at-200`, "moment=before&page=ready", width, height, 2], [`side-${name}-after-at-200`, "moment=after&page=agreed", width, height, 2],
    [`side-${name}-more-at-200`, "moment=live", width, height, 2, ".mdf-more-place button"],
  ]),
  // The pages before and after a call, and the choice of the person.
  ["page-before", "moment=before&page=ready", 1440, 900],
  ["page-before-no-voice", "moment=before&page=ready&voice=0", 1440, 900],
  ["page-before-no-voice-side", "moment=before&page=ready&voice=0", 418, 860],
  ["page-before-reading", "moment=before&page=reading", 1440, 900],
  ["page-before-nobody", "moment=before&page=nobody&file=none", 1440, 900],
  ["page-before-no-sound", "moment=before&page=no-sound", 1440, 900],
  ["page-before-where", "moment=before&page=where", 1440, 900],
  ["page-before-where-none", "moment=before&page=where-none", 1440, 900],
  ["page-before-where-1024", "moment=before&page=where", 1024, 700],
  ["page-before-where-side", "moment=before&page=where", 418, 860],
  ["page-before-which", "moment=before&page=which", 1440, 900],
  ["page-before-which-1024", "moment=before&page=which", 1024, 700],
  ["page-before-which-side", "moment=before&page=which", 418, 860],
  ["page-before-confirm", "moment=before&page=confirm", 1440, 900],
  ["page-before-writing", "moment=before&page=writing", 1440, 900],
  ["page-before-no-sentences", "moment=before&page=no-sentences", 1440, 900],
  ["page-before-confirm-fix", "moment=before&page=confirm", 1440, 900, 1, ".mdp-learned .mdp-act--outlined"],
  ["page-before-confirm-1024", "moment=before&page=confirm", 1024, 700],
  ["page-before-1024", "moment=before&page=ready", 1024, 700],
  ["page-before-1024-at-200", "moment=before&page=ready", 1024, 700, 2],
  ["page-before-side", "moment=before&page=ready", 418, 860],
  ...[["", 1440, 900], ["-side", 418, 860], ["-1024-at-200", 1024, 700, 2]].map(([size, ...rest]) => [`page-before-asks${size}`, "moment=before&page=ready&asks=1", ...rest]),
  ["page-after", "moment=after&page=agreed", 1440, 900],
  ["page-after-said", "moment=after&page=said", 1440, 900],
  ["page-after-reading", "moment=after&page=reading", 1440, 900],
  ["page-after-nothing", "moment=after&page=nothing", 1440, 900],
  ["page-after-kept-nothing", "moment=after&page=kept-nothing", 1440, 900],
  ["page-after-language", "moment=after&page=language", 1440, 900],
  ["page-after-fix", "moment=after&page=agreed", 1440, 900, 1, ".mdp-learned .mdp-act--outlined"],
  ["page-after-1024", "moment=after&page=agreed", 1024, 700],
  ["page-after-1024-at-200", "moment=after&page=agreed", 1024, 700, 2],
  ["page-after-side", "moment=after&page=agreed", 418, 860],
  ["picker", "moment=live", 1440, 900, 1, ".mdf-file"],
  ["picker-1024-at-200", "moment=live", 1024, 700, 2, ".mdf-file"],
  ["signs", "board=signs", 1000, 480],
  ["signs-looks", "board=looks", 640, 500],
];

/** Runs in the page. */
function measure() {
  const root = document.scrollingElement;
  const problems = [];
  if (root.scrollWidth > root.clientWidth) problems.push(`page wider than the window by ${root.scrollWidth - root.clientWidth}`);
  if (root.scrollHeight > root.clientHeight) problems.push(`page higher than the window by ${root.scrollHeight - root.clientHeight}`);
  const seen = (el) => { const s = getComputedStyle(el); const b = el.getBoundingClientRect(); return s.visibility !== "hidden" && b.width > 1 && b.height > 1; };
  for (const bar of document.querySelectorAll(".mdf-top, .mdf-bottom, .mdf-strip-head, .mdf-popup, .mdf-small-bar")) {
    const b = bar.getBoundingClientRect();
    if (b.left < -0.5 || b.right > innerWidth + 0.5 || b.top < -0.5 || b.bottom > innerHeight + 0.5) problems.push(`${bar.className} leaves the window`);
    // What a pop-up scrolls out of sight is not lost: only its width counts there.
    const scrolls = [bar, ...bar.querySelectorAll(".mdf-panel-body")].some((one) => one.scrollHeight > one.clientHeight + 1);
    const buttons = [...bar.querySelectorAll("button, .mdf-state, .mda-row > span[aria-hidden], .mda-slider > input")].filter((el) => seen(el) && el.closest(".mdf-top, .mdf-bottom, .mdf-strip-head, .mdf-popup, .mdf-small-bar") === bar);
    const boxes = buttons.map((el) => [el.textContent.trim() || el.getAttribute("aria-label"), el.getBoundingClientRect()]);
    for (const [name, r] of boxes) if (r.left < b.left - 0.5 || r.right > b.right + 0.5 || (!scrolls && (r.top < b.top - 0.5 || r.bottom > b.bottom + 0.5))) problems.push(`"${name}" leaves its bar`);
    for (let i = 0; i < boxes.length; i++) for (let j = i + 1; j < boxes.length; j++) {
      const [a, c] = [boxes[i][1], boxes[j][1]];
      if (Math.min(a.right, c.right) - Math.max(a.left, c.left) > 0.5 && Math.min(a.bottom, c.bottom) - Math.max(a.top, c.top) > 0.5) problems.push(`"${boxes[i][0]}" lies on "${boxes[j][0]}"`);
    }
  }
  for (const own of document.querySelectorAll(".bar-window")) {
    const [w, b] = [own.getBoundingClientRect(), own.querySelector(".mdf-small-bar").getBoundingClientRect()];
    if (b.left - w.left < 4 || w.right - b.right < 4 || b.top - w.top < 4 || w.bottom - b.bottom < 8) problems.push(`the small bar (${Math.round(b.width)} x ${Math.round(b.height)}) has no room for its shadow in 520 x 84`);
  }
  // Words that leave their own card, or a card its column.
  for (const card of document.querySelectorAll(".mdp-check, .mdp-brief, .mdp-sentence, .mdp-step, .mdp-open, .mdp-card, .mdp-message, .mdp-learned, .mdp-person, .mdp-practice")) {
    if (card.scrollWidth > card.clientWidth + 1) problems.push(`${card.className}: words wider than it by ${card.scrollWidth - card.clientWidth}`);
    if (card.matches(".mdp-learned") && card.scrollHeight > card.clientHeight + 1) problems.push(`${card.className}: higher than its place by ${card.scrollHeight - card.clientHeight}`);
  }
  for (const part of document.querySelectorAll(".mdx, .mdx-line, .mdx-play, .mdx-facts > li, .mdx-question, .mdx-rows > div")) if (part.scrollWidth > part.clientWidth + 1) problems.push(`${part.className || part.tagName} in the side panel: words wider than it by ${part.scrollWidth - part.clientWidth}`);
  // The strip in a call: nothing of a card is lost at its lower end, except in the side view, where it scrolls.
  for (const place of document.querySelectorAll(".mdf:not([data-side]) .mds-place")) {
    const { bottom } = place.getBoundingClientRect();
    const under = [...place.querySelectorAll("*")].filter((el) => seen(el) && !el.closest(".mdf-tip") && el.getBoundingClientRect().bottom > bottom + 0.5);
    // Neither at its side: there nobody can scroll.
    for (const card of place.querySelectorAll(".mdc, .mds-good, .mds-ask")) if (card.scrollWidth > card.clientWidth + 1) problems.push(`a card of the strip is wider than its place by ${card.scrollWidth - card.clientWidth}`);
    if (under.length > 0) problems.push(`the strip cuts "${under[0].textContent.trim().slice(0, 40)}" by ${Math.round(Math.max(...under.map((el) => el.getBoundingClientRect().bottom)) - bottom)}`);
  }
  // A button of the strip that stands out of it, where the strip cannot scroll.
  for (const strip of document.querySelectorAll(".mdf-strip")) {
    const own = strip.getBoundingClientRect();
    if ([...strip.querySelectorAll("*")].some((el) => el.scrollHeight > el.clientHeight + 1 && /auto|scroll/.test(getComputedStyle(el).overflowY))) continue;
    for (const el of strip.querySelectorAll("button")) if (seen(el)) { const r = el.getBoundingClientRect(); if (r.top < own.top - 0.5 || r.bottom > own.bottom + 0.5) problems.push(`"${el.textContent.trim().slice(0, 40)}" stands out of the strip`); }
  }
  // Nor is anything in the side view wider than its place: it scrolls only up and down.
  for (const place of document.querySelectorAll(".mdf[data-side] .mds-place")) for (const part of place.children) {
    const over = part.getBoundingClientRect().width - place.getBoundingClientRect().width;
    if (over > 1) problems.push(`"${part.textContent.trim().slice(0, 40)}" is wider than the side view by ${Math.round(over)}`);
  }
  // The one line of a low window: nothing higher than it.
  for (const row of document.querySelectorAll(".mds-row")) {
    const [r, own] = [row.getBoundingClientRect(), row.closest(".mdf-strip").getBoundingClientRect()];
    if (r.top < own.top - 0.5 || r.bottom > own.bottom + 0.5) problems.push(`"${row.textContent.trim().slice(0, 40)}" is higher than the strip`);
  }
  // Urdu letters in one line are higher than the line: what is drawn of them has to lie inside the box that would cut it.
  const pen = document.createElement("canvas").getContext("2d");
  for (const el of document.querySelectorAll(".mdf *, .mdf-small *")) {
    const own = getComputedStyle(el);
    if (el.childElementCount > 0 || own.whiteSpace !== "nowrap" || el.closest("[data-face]")?.dataset.face !== "ur" || !/[\u0600-\u06FF]/.test(el.textContent) || !seen(el) || el.closest(".mdf-only-heard, .mds-told")) continue;
    let box = el;
    while (box && !["hidden", "clip"].includes(getComputedStyle(box).overflowY)) box = box.parentElement;
    if (!box) continue;
    const mark = document.createElement("span");
    mark.style.cssText = "display: inline-block; width: 0; height: 0";
    el.prepend(mark);
    const line = mark.getBoundingClientRect().bottom;
    mark.remove();
    pen.font = `${own.fontWeight} ${own.fontSize} ${own.fontFamily}`;
    const ink = pen.measureText(el.textContent);
    const [r, by] = [box.getBoundingClientRect(), 0.75];
    const lost = Math.max(r.top - (line - ink.actualBoundingBoxAscent), line + ink.actualBoundingBoxDescent - r.bottom);
    if (lost > by) problems.push(`the letters of "${el.textContent.trim().slice(0, 30)}" are cut by ${lost.toFixed(1)}`);
  }
  const scrolls = [...document.querySelectorAll(".mdf-strip-cards, .mds-in[data-fit=scroll] .mdc")].map((el) => el.scrollHeight - el.clientHeight).filter((by) => by > 1);
  const strip = document.querySelector(".mdf-strip")?.getBoundingClientRect().height ?? null;
  // The minute or page of a source is what a person looks for: all of it has to stand in its row.
  for (const el of [...document.querySelectorAll(".mdc-source-place")].filter(seen)) {
    const own = el.getBoundingClientRect(), row = el.closest(".mdc-proof-text").getBoundingClientRect();
    const out = Math.max(row.left - own.left, own.right - row.right);
    if (out > 1) problems.push(`"${el.textContent.replace(/^[ ·]+/, "")}" leaves its row by ${Math.round(out)}`);
  }
  // The two buttons of a low window: the words of each stand inside of it.
  for (const button of document.querySelectorAll(".mds-row > button")) if (seen(button) && button.scrollWidth > button.clientWidth + 1) problems.push(`"${button.textContent.trim().slice(0, 40)}" runs out of its button by ${button.scrollWidth - button.clientWidth}`);
  // "5…" is another price than 5,000: a shortened line shows a number whole or not at all.
  for (const el of document.querySelectorAll(".mdf *")) {
    const own = getComputedStyle(el);
    if (own.textOverflow !== "ellipsis" || !seen(el) || el.scrollWidth <= el.clientWidth + 1) continue;
    const box = el.getBoundingClientRect(), dots = parseFloat(own.fontSize);
    for (const texts = document.createTreeWalker(el, NodeFilter.SHOW_TEXT); texts.nextNode();) for (const number of texts.currentNode.data.matchAll(/\p{N}+(?:[.,:٫٬]\p{N}+)*/gu)) {
      const inBox = texts.currentNode.parentElement;
      if (inBox !== el && getComputedStyle(inBox).display === "inline-block") continue;
      const range = document.createRange();
      range.setStart(texts.currentNode, number.index);
      range.setEnd(texts.currentNode, number.index + number[0].length);
      const at = range.getBoundingClientRect();
      if (own.direction === "rtl" ? at.left < box.left + dots && at.right > box.left + 1 : at.right > box.right - dots && at.left < box.right - 1) problems.push(`the number ${number[0]} can be cut in half in "${el.textContent.trim().slice(0, 60)}"`);
    }
  }
  const cut = [...document.querySelectorAll(".mdf *, .mdf-small *")].filter((el) => el.childElementCount === 0 && seen(el) && !el.closest(".mdf-only-heard, .plain-middle, .mdb") && el.scrollWidth > el.clientWidth + 1 && getComputedStyle(el).overflowX !== "visible").map((el) => el.textContent.trim());
  const adjust = document.querySelector(".mdf-adjust-panel")?.getBoundingClientRect();
  if (adjust) for (const b of document.querySelectorAll(".mdf-bottom .mdf-bar-button--record")) if (b.getBoundingClientRect().top < adjust.bottom && b.getBoundingClientRect().right > adjust.left && b.getBoundingClientRect().left < adjust.right) problems.push("Adjust covers Stop");
  const middle = document.querySelector("[data-testid=middle]")?.getBoundingClientRect();
  return { problems, cut, scrolls, captions: middle ? Math.round(middle.height) : null, strip };
}

const places = () => [...document.querySelectorAll(".mdf-top, .mdf-top button, .mdf-middle, .mdf-strip, .mdf-strip-head, .mdf-strip-cards, .mdf-panel, .mdf-bottom, .mdf-bottom button, .mdw-line")].map((el) => { const b = el.getBoundingClientRect(); return [el.className, b.x, b.y, b.width, b.height]; });

const lines = () => [...document.querySelectorAll(".mdf-middle, .mdf-strip, .mdf-bottom, .mdw-line")].map((el) => { const b = el.getBoundingClientRect(); return [b.x, b.y, b.width, b.height].map((n) => Math.round(n * 10) / 10); });

/** Everything the Tab key has to stop at: of a group of choices only the chosen one. Each gets a number. */
const stops = () => {
  const group = (el) => (el.type === "radio" ? [...document.querySelectorAll(`input[type="radio"][name="${CSS.escape(el.name)}"]`)] : [el]);
  return [...document.querySelectorAll("button, input, select, textarea, a[href], [tabindex]")]
    .filter((el) => el.tabIndex >= 0 && !el.disabled && !el.closest("[inert]") && el.checkVisibility({ visibilityProperty: true }))
    .filter((el) => { const all = group(el); return el === (all.find((one) => one.checked) ?? all[0]); })
    .map((el, n) => { el.dataset.stop = n; return el.getAttribute("aria-label") || el.textContent.trim().slice(0, 40) || el.className; });
};

/** Where the keyboard is now, and what is wrong there. A choice shows it on its label. */
const stopped = () => {
  const el = document.activeElement;
  if (!el || el === document.body) return null;
  const shown = [el, el.closest("label"), el.nextElementSibling].filter(Boolean);
  const marked = shown.some((one) => { const own = getComputedStyle(one); return (own.outlineStyle !== "none" && parseFloat(own.outlineWidth) > 0) || own.boxShadow !== "none"; });
  const b = (el.closest("label") ?? el).getBoundingClientRect();
  const [x, y] = [b.x + b.width / 2, b.y + b.height / 2];
  const top = document.elementFromPoint(x, y);
  const seen = top && shown.some((one) => one.contains(top) || top.contains(one));
  // The browser itself stops at a part that scrolls, so that the arrow keys can move it.
  const scrolls = el.scrollHeight > el.clientHeight + 1 && getComputedStyle(el).overflowY !== "visible";
  return { n: Number(el.dataset.stop ?? -1), scrolls, name: el.getAttribute("aria-label") || el.textContent.trim().slice(0, 40) || el.className, marked, seen };
};

async function walk(page) {
  const names = await page.evaluate(stops);
  // An open pop-up closes when the key leaves it, so the walk begins at its start.
  await page.evaluate(() => { const [open] = [...document.querySelectorAll(".mdf-popup")].slice(-1); if (open) open.focus(); else document.activeElement?.blur(); });
  const reached = new Set();
  const wrong = [];
  // An open pop-up starts the walk at itself: behind the last button it leaves the page once and goes on from the top.
  let left = 0;
  for (let i = 0; i < names.length * 2 + 8 && left < 2; i++) {
    await page.keyboard.press("Tab");
    const at = await page.evaluate(stopped);
    if (!at) { left++; continue; }
    if (at.n >= 0 && reached.has(at.n)) break;
    if (at.n >= 0) reached.add(at.n);
    if (at.n < 0 && !at.scrolls) wrong.push(`the keyboard stops at "${at.name}", which nobody can press`);
    if (!at.marked) wrong.push(`nothing shows that the keyboard is on "${at.name}"`);
    if (!at.seen) wrong.push(`the keyboard is on "${at.name}", but it lies under something or outside the window`);
  }
  names.forEach((name, n) => { if (!reached.has(n)) wrong.push(`the keyboard does not reach "${name}"`); });
  return wrong;
}

// Built once, so a page loads a few files and not hundreds; and a file changed meanwhile does not change the pictures half way. Built for
// development, because only then a word without its place and React's own warnings are errors.
process.env.NODE_ENV = "development";
const built = kept ?? (await mkdtemp(join(tmpdir(), "madad-frame-")));
if (!existsSync(join(built, "scripts/screens/madadFrame.html"))) await build({ root: desktop, base: "./", mode: "development", logLevel: "error", build: { outDir: built, emptyOutDir: true, minify: false, reportCompressedSize: false, rollupOptions: { input: join(desktop, "scripts/screens/madadFrame.html") } } });
const server = await preview({ root: desktop, base: "/", logLevel: "error", build: { outDir: built }, preview: { port: 5236, strictPort: false } });
const base = server.resolvedUrls.local[0];
const report = [];

async function open(browser, engine, theme, query, width, height, zoom = 1) {
  const page = await browser.newPage({ viewport: { width: Math.round(width / zoom), height: Math.round(height / zoom) }, deviceScaleFactor: 1.5 * zoom, colorScheme: theme, reducedMotion: "reduce" });
  if (story) await page.addInitScript((given) => { window.__story = given; }, story);
  const errors = [];
  page.on("pageerror", (e) => errors.push(e.message));
  page.on("console", (m) => m.type() === "error" && errors.push(m.text()));
  await page.goto(`${base}scripts/screens/madadFrame.html?${query}&theme=${theme}&platform=${engine === "webkit" ? "macos" : "windows"}`);
  await page.waitForSelector(".mdf, .mdf-small", { timeout: 60000 }).catch((e) => { throw new Error([`${engine} never drew ${query}`, ...errors, e.message].join("\n")); });
  await page.evaluate(() => document.fonts.ready);
  // It says that the captions are off only when they stay off.
  if (query.includes("off=captions")) await page.waitForSelector(".mdf-off", { timeout: 5000 });
  await page.waitForTimeout(120);
  return { page, errors };
}

async function shoot(browser, engine, theme, lang, [name, query, width, height, zoom, press]) {
  const { page, errors } = await open(browser, engine, theme, `${query}&lang=${lang}`, width, height, zoom);
  try {
    const before = JSON.stringify(await page.evaluate(lines));
    for (const what of [press ?? []].flat()) await page.locator(what).first().click();
    if (press) await page.mouse.move(2, height / (zoom ?? 1) / 2);
    // Whatever opens, nobody loses the line that is being read.
    const after = press ? JSON.stringify(await page.evaluate(lines)) : before;
    const picture = `${name}-${lang}-${theme}-${engine}.png`;
    await page.screenshot({ path: join(out, picture) });
    const row = { picture, errors, ...(await page.evaluate(measure)) };
    if (after !== before) row.moves = "the captions moved";
    // Before a call a low or narrow window has no strip, and nothing fills one there: the page has its room.
    const noStrip = query.includes("moment=before") && (await page.locator(".mdf-strip").count()) === 0;
    if (query.includes("moment=") && !/full=1|page=|story=/.test(query) && !press && !noStrip) {
      const empty = JSON.stringify(await page.evaluate(places));
      const full = await open(browser, engine, theme, `${query}&full=1&lang=${lang}`, width, height, zoom);
      row.moves = empty === JSON.stringify(await full.page.evaluate(places)) ? 0 : "something moved";
      await full.page.close();
    }
    if (axe && engine === "chromium") {
      await page.addScriptTag({ path: join(desktop, "node_modules/axe-core/axe.min.js") });
      // The boards are no pages of the app: only the rules about what stands on them.
      const rules = ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa", ...(query.startsWith("board=") ? [] : ["best-practice"])];
      row.axe = await page.evaluate(async (runOnly) => (await window.axe.run(document, { runOnly })).violations.map((v) => `${v.impact} ${v.id}: ${v.nodes.slice(0, 3).map((n) => n.target.join(" ")).join(" | ")}`), rules);
    }
    // Last, because it moves the page.
    if (keys && engine === "chromium") row.keys = await walk(page);
    report.push(row);
  } finally {
    await page.close();
  }
}

/** Every picture of one engine, a few pages at a time. */
async function run(engine) {
  const browser = await (engine === "webkit" ? webkit : chromium).launch();
  const waiting = themes.flatMap((theme) => langs.flatMap((lang) => SHOTS.filter(([name]) => wanted(name)).map((shot) => [theme, lang, shot])));
  const worker = async () => { for (let next = waiting.shift(); next; next = waiting.shift()) await shoot(browser, engine, ...next); };
  try {
    await Promise.all(Array.from({ length: jobs }, worker));
  } finally {
    await browser.close();
  }
}

try {
  await Promise.all(engines.map(run));
} finally {
  await server.close();
  if (!kept) await rm(built, { recursive: true, force: true });
}
report.sort((a, b) => a.picture.localeCompare(b.picture));
if (story && !process.argv.includes("--side")) for (const r of report) {
  const same = r.picture.replace(/^\d+-\d+/, "");
  if (r.strip !== report.find((other) => other.picture.endsWith(same) && other.picture.replace(/^\d+-\d+/, "") === same).strip) r.problems.push(`the strip is ${r.strip} high here`);
}
await writeFile(join(out, "measures.json"), JSON.stringify(report, null, 2));
let bad = 0;
for (const r of report) {
  const wrong = [...r.errors, ...r.problems, ...(r.axe ?? []), ...(r.keys ?? []), ...(r.moves ? [r.moves] : [])];
  if (wrong.length > 0) bad++;
  console.log(`${wrong.length ? "WRONG" : "ok   "} ${r.picture}: captions ${r.captions ?? "-"} px${r.moves === undefined ? "" : `, moves ${r.moves}`}${r.scrolls?.length ? `, the strip scrolls by ${r.scrolls.join(" and ")}` : ""}${r.cut.length ? `, shortened with …: ${r.cut.join(" · ")}` : ""}${wrong.length ? `\n      ${wrong.join("\n      ")}` : ""}`);
}
console.log(`${report.length} pictures, ${bad} with something wrong`);
process.exitCode = bad > 0 ? 1 : 0;
