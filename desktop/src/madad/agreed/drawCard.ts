// The card as a picture, for a chat: both languages side by side, always light, drawn by the window itself. It has the same points, values and
// order in both halves. First where everything stands (it can be tested without a canvas), then the drawing.
import { bidiRuns, langProps } from "../bidi";
import { word, type WindowLang } from "../words";
import type { Card } from "./handover";

/** Units of the picture. It is drawn at twice this size, so it stays sharp on a phone. */
const SIZE = { half: 276, one: 376, edge: 8, padding: 28, gap: 32, corner: 20, line: 1, icon: 22, row: 12 };
const SCALE = 2;
const TEXT = { title: { size: 22, weight: 600 }, topic: { size: 15, weight: 400 }, value: { size: 18, weight: 600 }, small: { size: 13, weight: 400 } } as const;
type Look = keyof typeof TEXT;
type Face = "latin" | "ar" | "ur";
/** Nastaliq stands higher than its size says. */
const LINE: Record<Face, number> = { latin: 1.4, ar: 1.6, ur: 2.1 };

export interface PlacedText {
  text: string;
  look: Look;
  face: Face;
  rtl: boolean;
  /** Its near side: left for a language from the left, right for one from the right. `y` is the middle of the line. */
  x: number;
  y: number;
}
export interface Placed {
  width: number;
  height: number;
  texts: PlacedText[];
  /** Lines between the points. */
  rules: number[];
  icon: { x: number; y: number };
}
export type Measure = (text: string, look: Look, face: Face) => number;

/** Breaks between words; inside one only when it is longer than the whole line. */
function wrap(text: string, room: number, width: (text: string) => number): string[] {
  const lines: string[] = [];
  let line = "";
  for (const said of text.split(/\s+/).filter(Boolean)) {
    if (width(line ? `${line} ${said}` : said) <= room) { line = line ? `${line} ${said}` : said; continue; }
    if (line) lines.push(line);
    line = "";
    for (const sign of said) {
      if (line && width(line + sign) > room) { lines.push(line); line = ""; }
      line += sign;
    }
  }
  return line ? [...lines, line] : lines;
}

export function placeCard(card: Card, measure: Measure): Placed {
  const two = card.sides.length > 1;
  const half = two ? SIZE.half : SIZE.one;
  const inside = SIZE.edge + SIZE.padding;
  const width = inside * 2 + half * card.sides.length + (two ? SIZE.gap : 0);
  const texts: PlacedText[] = [];
  const rules: number[] = [];
  const sides = card.sides.map(({ lang }, n) => {
    const { dir, "data-face": face } = langProps(lang);
    const left = inside + n * (half + SIZE.gap);
    return { face, rtl: dir === "rtl", x: dir === "rtl" ? left + half : left };
  });
  /** One text on each side, from the same height down. Gives back where the longer one ends. */
  const put = (at: number, look: Look, said: readonly (string | undefined)[], indent = 0) =>
    Math.max(...sides.map(({ face, rtl, x }, n) => {
      const high = TEXT[look].size * LINE[face];
      const move = n === 0 ? indent : 0;
      const lines = wrap(said[n] ?? "", half - move, (text) => measure(text, look, face));
      lines.forEach((text, k) => texts.push({ text, look, face, rtl, x: rtl ? x - move : x + move, y: at + high * (k + 0.5) }));
      return at + high * lines.length;
    }));
  const title = card.sides.map(({ lang }) => word(card.state === "agreed" ? "after.cardAgreed" : "after.cardSaid", lang as WindowLang));
  const first = sides[0];
  let y = put(inside, "title", title, SIZE.icon + SIZE.row);
  const icon = { x: first.rtl ? first.x - SIZE.icon : first.x, y: inside + (TEXT.title.size * LINE[first.face] - SIZE.icon) / 2 };
  y += SIZE.row;
  for (let n = 0; n < Math.max(...card.sides.map(({ rows }) => rows.length)); n++) {
    rules.push(y);
    y = put(y + SIZE.row, "topic", card.sides.map(({ rows }) => rows[n]?.topic));
    y = put(y, "value", card.sides.map(({ rows }) => rows[n]?.value)) + SIZE.row;
  }
  if (card.sides.some(({ yes }) => yes)) {
    rules.push(y);
    y = put(y + SIZE.row, "small", card.sides.map(({ yes }) => yes)) + SIZE.row;
  }
  return { width, height: Math.ceil(y - SIZE.row + inside), texts, rules, icon };
}

/** The light look, whatever the window has on: whoever gets the picture sees it on their own phone. */
function lightTokens(names: readonly string[]): Record<string, string> | undefined {
  const found: Record<string, string> = {};
  for (const sheet of document.styleSheets) {
    let rules: CSSRuleList;
    try { rules = sheet.cssRules; } catch { continue; }
    for (const rule of rules) {
      if (!("selectorText" in rule) || rule.selectorText !== ":root") continue;
      for (const name of names) found[name] ||= (rule as CSSStyleRule).style.getPropertyValue(name).trim();
    }
  }
  return names.every((name) => found[name]) ? found : undefined;
}

/** The window's own faces, asked from the page. */
function faces(): Record<Face, string> {
  const box = document.createElement("div");
  box.className = "mdw";
  box.hidden = true;
  document.body.append(box);
  try {
    return Object.fromEntries((["latin", "ar", "ur"] as const).map((face) => {
      const letter = document.createElement("span");
      letter.dataset.face = face;
      box.append(letter);
      return [face, getComputedStyle(letter).fontFamily || "sans-serif"];
    })) as Record<Face, string>;
  } finally {
    box.remove();
  }
}

/** Numbers and Latin names in a line from the right keep their own order, as everywhere in the window. */
const isolated = (text: string, rtl: boolean) => (rtl ? bidiRuns(text, true).map((run) => (run.isolate ? `\u2068${run.text}\u2069` : run.text)).join("") : text);
const BOTH_YES = "M2.5 12.5 7 17l8.5-8.5M12.5 16l1 1L22 8.5";
const ONE_YES = "M4.5 12.5 9.5 17.5 19.5 7.5";
const CLOCK = "M12 21.5a9.5 9.5 0 1 0 0-19 9.5 9.5 0 0 0 0 19ZM12 7v5l3.2 2";

/** Both sides have just agreed, and somebody speaks: the captions never wait longer for the picture than for a piece of it. */
const PIECE_MS = 8;
/** A window that paints nothing, and does not say that it is hidden, is not waited for longer than this. */
const LATE_MS = 100;

/** When the page has painted once more. */
const painted = () => document.hidden ? Promise.resolve() : new Promise<void>((done) => {
  const late = setTimeout(done, LATE_MS);
  requestAnimationFrame(() => { clearTimeout(late); setTimeout(done); });
});

/** Null: this window cannot draw it. Then the text goes alone. */
export async function drawCard(card: Card): Promise<Blob | null> {
  try {
    const canvas = document.createElement("canvas");
    const pen = canvas.getContext("2d");
    const agreed = card.state === "agreed";
    const [tone, soft] = agreed ? ["--el-role-success-default", "--el-role-success-soft"] : ["--el-role-warning-default", "--el-role-warning-soft"];
    const colour = lightTokens([tone, soft, "--el-role-bg-surface", "--el-role-border-default", "--el-role-text-primary", "--el-role-text-secondary"]);
    if (!pen || !colour) return null;
    const family = faces();
    const font = (look: Look, face: Face) => `${TEXT[look].weight} ${TEXT[look].size}px ${family[face]}`;
    // A canvas does not wait for a face that is still on its way: it would draw another one.
    await Promise.all(card.sides.flatMap(({ lang, rows, yes }) => {
      const words = [...rows.flatMap(({ topic, value }) => [topic, value]), yes ?? ""].join(" ") || "a";
      return (Object.keys(TEXT) as Look[]).map((look) => document.fonts?.load(font(look, langProps(lang)["data-face"]), words));
    }));
    await painted();
    let from = performance.now();
    const placed = placeCard(card, (text, look, face) => { pen.font = font(look, face); return pen.measureText(text).width; });
    canvas.width = placed.width * SCALE;
    canvas.height = placed.height * SCALE;
    pen.scale(SCALE, SCALE);
    pen.fillStyle = colour["--el-role-bg-surface"];
    pen.fillRect(0, 0, placed.width, placed.height);
    pen.beginPath();
    pen.roundRect(SIZE.edge, SIZE.edge, placed.width - SIZE.edge * 2, placed.height - SIZE.edge * 2, SIZE.corner);
    pen.fillStyle = colour[soft];
    pen.fill();
    pen.strokeStyle = colour[tone];
    pen.lineWidth = SIZE.line;
    pen.stroke();
    pen.fillStyle = colour["--el-role-border-default"];
    const inside = SIZE.edge + SIZE.padding;
    for (const y of placed.rules) pen.fillRect(inside, y, placed.width - inside * 2, SIZE.line);
    pen.textBaseline = "middle";
    for (const { text, look, face, rtl, x, y } of placed.texts) {
      if (performance.now() - from >= PIECE_MS) {
        await painted();
        from = performance.now();
      }
      pen.font = font(look, face);
      pen.fillStyle = colour[look === "title" ? tone : look === "value" ? "--el-role-text-primary" : "--el-role-text-secondary"];
      pen.direction = rtl ? "rtl" : "ltr";
      pen.textAlign = rtl ? "right" : "left";
      pen.fillText(isolated(text, rtl), x, y);
    }
    pen.translate(placed.icon.x, placed.icon.y);
    pen.scale(SIZE.icon / 24, SIZE.icon / 24);
    pen.lineWidth = 2;
    pen.lineCap = pen.lineJoin = "round";
    pen.strokeStyle = colour[tone];
    pen.stroke(new Path2D(!agreed ? CLOCK : card.senderHeard ? ONE_YES : BOTH_YES));
    await painted();
    return await new Promise((done) => canvas.toBlob(done, "image/png"));
  } catch {
    return null;
  }
}
