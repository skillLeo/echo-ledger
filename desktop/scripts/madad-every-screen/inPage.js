// The measures of madadEveryScreen.mjs. They run in the page and know no class names of a screen, so a new screen is measured without a
// change here; only what is said, not merely shown, stands in a list (SAID). Each finding: `what` (words for the owner), `at` (its place in the window) and `who` (the class it stands in, which gives the owner).
window.madadMeasures = (() => {
  const ARABIC = /[\u0620-\u064A\u066E-\u06D3\u06D5\u06EE\u06EF\u06FA-\u06FF\u0750-\u077F\u08A0-\u08C7\uFB50-\uFDFB\uFE70-\uFEFC]/;
  const LATIN = /[A-Za-z\u00C0-\u024F]/;
  /** Marks that only steer the direction, and marks that stand on another letter. */
  const NO_PLACE = /[\u200B-\u200F\u061C\u202A-\u202E\u2066-\u2069\uFEFF]|\p{M}/u;
  /** Stands in the text where one isolated piece ends and the next begins. */
  const EDGE = "\uE000";
  const near = 0.6;

  const box = (el) => el.getBoundingClientRect();
  const up = function* (el) { for (let at = el; at; at = at.parentElement) yield at; };
  const styles = new Map();
  const styleOf = (el) => styles.get(el) ?? (styles.set(el, getComputedStyle(el)), styles.get(el));
  const className = (el) => (typeof el.className === "string" ? el.className : el.getAttribute("class")) ?? "";
  /** The nearest name of ours; the pages in the app's own window (People) have the app's names. */
  const who = (el) => { for (const names of [/\bmd[a-z]+[\w-]*/, /\bel-[\w-]+/]) for (const at of up(el)) { const own = names.exec(className(at)); if (own) return own[0]; } return ""; };
  const say = (text) => { const said = text.replace(/\s+/g, " ").trim(); return said.length > 60 ? `${said.slice(0, 57)}…` : said; };
  const rect = (r) => [r.left, r.top, r.width ?? r.right - r.left, r.height ?? r.bottom - r.top].map(Math.round);
  const finding = (el, what, r = box(el)) => ({ what, at: rect(r), who: who(el) });

  /** For the eye: on, not see-through, and not a text for the screen reader alone (one that is a pixel big or clipped away). */
  function isSeen(el) {
    if (!el.checkVisibility({ visibilityProperty: true, opacityProperty: true })) return false;
    for (const at of up(el)) {
      const style = styleOf(at);
      if (parseFloat(style.opacity) < 0.02) return false;
      if (style.position !== "absolute" && style.position !== "fixed" && style.overflowX === "visible") continue;
      const b = box(at);
      if (style.overflowX !== "visible" && (b.width <= 1 || b.height <= 1)) return false;
      if (/^inset\((50|100)%/.test(style.clipPath) || /^rect\((0|1)px,? (0|1)px,? (0|1)px,? (0|1)px\)$/.test(style.clip)) return false;
    }
    return true;
  }

  /** The place that cuts what leaves it, for each axis, and whether one can scroll there. */
  function clipOf(el) {
    const clip = { left: -Infinity, right: Infinity, top: -Infinity, bottom: Infinity, scrollsX: false, scrollsY: false, by: null };
    for (let at = el; at && at !== document.documentElement; at = at.parentElement) {
      const style = styleOf(at);
      const b = box(at);
      if (style.overflowX !== "visible") {
        if (/auto|scroll/.test(style.overflowX) && at.scrollWidth > at.clientWidth + 1) clip.scrollsX = true;
        clip.left = Math.max(clip.left, b.left); clip.right = Math.min(clip.right, b.right);
      }
      if (style.overflowY !== "visible") {
        if (/auto|scroll/.test(style.overflowY) && at.scrollHeight > at.clientHeight + 1) clip.scrollsY = true;
        else if (!clip.by) clip.by = at;
        clip.top = Math.max(clip.top, b.top); clip.bottom = Math.min(clip.bottom, b.bottom);
      }
      if (style.position === "fixed") break;
    }
    return clip;
  }

  /** The nearest language said on an element, as "ur". */
  const langOf = (el) => (el.closest("[lang]")?.getAttribute("lang") ?? "").toLowerCase().split("-")[0];

  /** Every row of text: one box that holds words, with the place of each letter. */
  function readRows() {
    const rows = new Map();
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
      const parent = node.parentElement;
      if (!node.data || parent.closest("script, style, noscript, svg, select, textarea") || !isSeen(parent)) continue;
      let holder = parent;
      while (holder.parentElement && styleOf(holder).display === "inline") holder = holder.parentElement;
      // Only a space, between two pieces of one row: it parts their words.
      if (!node.data.trim()) { const row = rows.get(holder); if (row) { row.text += " "; row.chars.push(null); } continue; }
      if (!rows.has(holder)) rows.set(holder, { holder, chars: [], text: "", nodes: [] });
      const row = rows.get(holder);
      const isolate = parent.closest("bdi, [dir]");
      if (row.isolate !== undefined && row.isolate !== isolate) { row.text += EDGE; row.chars.push(null); }
      row.isolate = isolate;
      row.nodes.push(node);
      const range = document.createRange();
      let at = 0;
      for (const sign of node.data) {
        const from = at;
        at += sign.length;
        if (/[\u2066-\u2069]/.test(sign)) { row.text += EDGE; row.chars.push(null); continue; }
        if (NO_PLACE.test(sign)) continue;
        if (/\s/.test(sign)) { row.text += sign === "\u00A0" || sign === "\u202F" ? "\u00A0" : " "; row.chars.push(null); continue; }
        range.setStart(node, from);
        range.setEnd(node, at);
        const r = range.getClientRects()[0];
        if (!r || r.width === 0) continue;
        // One place in `chars` for each unit of the text, so that places found in the text fit.
        for (const unit of sign.split("")) { row.text += unit; row.chars.push({ left: r.left, right: r.right, top: r.top, bottom: r.bottom, mid: (r.left + r.right) / 2, parent, sign, node }); }
      }
    }
    for (const row of rows.values()) {
      let line = 0;
      let last = null;
      for (const char of row.chars) {
        if (!char) continue;
        const middle = (char.top + char.bottom) / 2;
        // A new line stands lower and begins again at the other side. A smaller letter in the same line stands only a little lower.
        if (last && middle - last.middle > near * Math.min(char.bottom - char.top, last.high)) line++;
        last = { middle, high: char.bottom - char.top };
        char.line = line;
      }
      row.lines = line + 1;
      row.lang = langOf(row.holder.childElementCount === 1 && row.holder.firstElementChild.matches("[lang]") ? row.holder.firstElementChild : row.holder);
    }
    return [...rows.values()].filter((row) => row.chars.some(Boolean));
  }

  /** Which way a row is read: as its language says when it has letters of it, else as its first letter says. */
  function readsFromRight(row) {
    const first = [...row.text].find((sign) => ARABIC.test(sign) || LATIN.test(sign));
    if (!first) return null;
    // A sentence can begin with a word of the other language, as in “بعد المغرب” is 5:10 PM. Its side is sure only when most of it agrees.
    const letters = [...row.text].filter((sign) => ARABIC.test(sign) || LATIN.test(sign));
    const most = letters.filter((sign) => ARABIC.test(sign)).length * 2 >= letters.length;
    const begins = ["ar", "ur", "fa", "ps", "sd"].includes(row.lang) || ARABIC.test(first);
    return begins === most ? most : null;
  }

  const around = (chars) => ({ left: Math.min(...chars.map((c) => c.left)), right: Math.max(...chars.map((c) => c.right)), top: Math.min(...chars.map((c) => c.top)), bottom: Math.max(...chars.map((c) => c.bottom)) });
  const linesOf = (chars) => Object.values(Object.groupBy(chars, (c) => c.line));

  /** Letters of the same line that stand between the first and the last of these. */
  function between(row, chars) {
    const mine = new Set(chars);
    const { left, right } = around(chars);
    return row.chars.filter((c) => c && c.line === chars[0].line && !mine.has(c) && c.mid > left + near && c.mid < right - near);
  }

  const DIGIT = "0-9\\u0660-\\u0669\\u06F0-\\u06F9";
  const NUMBER = new RegExp(`[+\\-−]?[$€£₨]?[${DIGIT}](?:[${DIGIT}.,:/٫٬]*[${DIGIT}])?[%٪]?`, "gu");
  const UNITS = "SAR|USD|EUR|GBP|PKR|AED|AM|PM|am|pm|ريال|روپے|درهم|دولار|جنيه|یورو|ص|م";
  const WITH_UNIT = new RegExp(`([+\\-−]?[${DIGIT}](?:[${DIGIT}.,:]*[${DIGIT}])?)[ \\u00A0${EDGE}]+(${UNITS})(?![A-Za-z\\u0620-\\u06D3])`, "gu");
  const NAMES = /[A-Za-z\u00C0-\u024F][\w\u00C0-\u024F'’&.@/:+-]*(?:[ \u00A0][\w\u00C0-\u024F&][\w\u00C0-\u024F'’&.@/:+-]*)*/gu;

  /** A number, a price, a time or an English name stays in one piece and in its order. */
  function order(rows) {
    const found = [];
    for (const row of rows) {
      const take = (from, length) => row.chars.slice(from, from + length).filter(Boolean);
      const add = (chars, what) => found.push(finding(row.holder, what, around(chars)));
      /** Left to right, line by line, with nothing else between. */
      const inOrder = (chars, name, kind) => {
        for (const line of linesOf(chars)) {
          if (line.some((c, n) => n > 0 && c.mid < line[n - 1].mid - near)) return add(line, `${kind} "${name}" is out of order in "${say(row.text.replaceAll(EDGE, ""))}"`);
          const other = between(row, line);
          if (other.length) return add(line, `"${other.map((c) => c.sign).join("")}" stands inside the ${kind} "${name}" in "${say(row.text.replaceAll(EDGE, ""))}"`);
        }
      };
      for (const { 0: name, index } of row.text.matchAll(NUMBER)) {
        const chars = take(index, name.length);
        if (chars.length < 2) continue;
        inOrder(chars, name, "number");
        if (chars[0].line !== chars[chars.length - 1].line && chars[0].node === chars[chars.length - 1].node) add(chars, `the number "${name}" is in two lines`);
      }
      for (const { 0: whole, 1: number, 2: unit, index } of row.text.matchAll(WITH_UNIT)) {
        const [first, second] = [take(index, number.length), take(index + whole.length - unit.length, unit.length)];
        if (!first.length || !second.length) continue;
        const name = whole.replaceAll(EDGE, "").replace(/\s+/g, " ");
        const all = [...first, ...second];
        if (first[0].line !== second[0].line) { add(all, `"${name}" is in two pieces, one in the next line`); continue; }
        const other = between(row, all);
        if (other.length) { add(all, `"${other.map((c) => c.sign).join("")}" stands inside "${name}"`); continue; }
        if (LATIN.test(unit) && around(second).left < around(first).left) add(all, `"${name}" is turned round: the unit stands before the number`);
      }
      for (const { 0: said, index } of row.text.matchAll(NAMES)) {
        // The full stop is the sentence's, not the name's.
        const name = said.replace(/[.:/&+-]+$/, "");
        const chars = take(index, name.length);
        if (chars.length > 1) inOrder(chars, name, "name");
      }
      const right = readsFromRight(row);
      if (right === null) continue;
      const lines = linesOf(row.chars.filter(Boolean));
      const last = lines[lines.length - 1];
      const end = last[last.length - 1];
      if (last.length > 2 && /[.!?؟۔…:]/.test(end.sign) && last.some((c) => (right ? c.mid < end.mid - near : c.mid > end.mid + near)))
        add(last, `the "${end.sign}" at the end stands at the wrong side of "${say(row.text.replaceAll(EDGE, ""))}": the row reads from the ${right ? "left" : "right"}`);
      else if (row.lines === 1 && ARABIC.test(row.text) && LATIN.test(row.text)) {
        const [a, z] = [last[0], end];
        if (right ? a.mid < z.mid : a.mid > z.mid) add(last, `"${say(row.text.replaceAll(EDGE, ""))}" begins at the wrong side: the row reads from the ${right ? "left" : "right"}`);
      }
    }
    return found;
  }

  /** The page's own direction and its language. */
  function direction(lang) {
    const found = [];
    const want = lang === "en" ? "ltr" : "rtl";
    const root = document.querySelector("#root > *") ?? document.body;
    // A window that says both itself is right wherever it stands: around it is only the page that draws it.
    if (root.matches("[lang][dir]")) return styleOf(root).direction === want && langOf(root) === lang ? [] : [finding(root, `the window reads ${styleOf(root).direction} in "${langOf(root)}", not ${want} in "${lang}"`)];
    if (styleOf(document.documentElement).direction !== want) found.push(finding(document.documentElement, `the page reads ${styleOf(document.documentElement).direction}, not ${want}`));
    else if (styleOf(root).direction !== want) found.push(finding(root, `the screen reads ${styleOf(root).direction}, not ${want}`));
    if (langOf(document.documentElement) !== lang) found.push(finding(document.documentElement, `the page says its language is "${langOf(document.documentElement)}", not "${lang}"`));
    return found;
  }

  /** The corners of each piece of a path that has only straight lines; null for a piece with a curve. */
  function corners(d) {
    const all = [];
    let [x, y, own] = [0, 0, null];
    for (const [, letter, rest] of d.matchAll(/([a-zA-Z])([^a-zA-Z]*)/g)) {
      const n = (rest.match(/-?(?:\d*\.\d+|\d+)/g) ?? []).map(Number);
      const from = letter === letter.toLowerCase();
      const kind = letter.toUpperCase();
      if (kind === "Z") { if (own) { own.closed = true; [{ x, y }] = own.points; } continue; }
      const size = { M: 2, L: 2, H: 1, V: 1 }[kind];
      if (!size) { if (own) own.curved = true; const [dx, dy] = n.slice(-2); [x, y] = from ? [x + dx, y + dy] : [dx, dy]; continue; }
      for (let i = 0; i + size <= n.length; i += size) {
        if (kind === "H") x = from ? x + n[i] : n[i];
        else if (kind === "V") y = from ? y + n[i] : n[i];
        else [x, y] = from ? [x + n[i], y + n[i + 1]] : [n[i], n[i + 1]];
        if (kind === "M" && i === 0) all.push((own = { points: [] }));
        own.points.push({ x, y });
      }
    }
    return all;
  }

  /** How a sign points: "play" is a closed three-corner sign, "side" an arrow or an open corner to one side, null anything else. */
  function shapeOf(svg) {
    const pieces = [...svg.querySelectorAll("path")].flatMap((path) => corners(path.getAttribute("d") ?? ""));
    /** Two corners straight above each other and the third in the middle beside them. */
    const sideways = ([a, b, c]) => [[a, b, c], [b, c, a], [c, a, b]].some(([p, tip, q]) => Math.abs(p.x - q.x) < 0.6 && Math.abs(p.y - q.y) > 3 && Math.abs(tip.x - p.x) > 2 && Math.abs(tip.y - (p.y + q.y) / 2) < 0.6);
    const three = pieces.filter(({ points, curved }) => !curved && points.length === 3 && sideways(points));
    if (pieces.length === 1 && three[0]?.closed) return "play";
    return pieces.length <= 2 && three.some(({ closed }) => !closed) ? "side" : null;
  }
  const TURNS = /arrow|back$|^back|next|forward|chevron|send/i;
  const STAYS = /play|pause|stop|check|readBack|clock|logo|brand|whatsapp/i;

  /** Does its right side stand on the left, by a mirror or half a turn of itself or of something it stands in? */
  const mirrored = (el) => [...up(el)].reduce((turned, at) => {
    const { transform, scale, rotate } = styleOf(at);
    const own = [transform === "none" ? 1 : new DOMMatrixReadOnly(transform).a, scale === "none" ? 1 : parseFloat(scale), rotate === "none" ? 1 : Math.cos((parseFloat(rotate) * Math.PI) / 180)];
    return own.filter((x) => x < -0.3).length % 2 ? !turned : turned;
  }, false);

  /** Arrows turn with the reading; play buttons, ticks, clocks and logos never do. */
  function signs(lang) {
    const found = [];
    for (const el of document.querySelectorAll("svg, img")) {
      if (!isSeen(el) || box(el).width < 4) continue;
      const name = el.dataset?.icon ?? el.getAttribute("data-icon") ?? "";
      const shape = el.tagName === "IMG" ? null : shapeOf(el);
      const turned = mirrored(el);
      const label = name || shape || el.getAttribute("alt") || className(el) || who(el);
      const button = el.closest("button, a")?.getAttribute("aria-label") ?? el.closest("button, a")?.textContent ?? "";
      const where = button ? ` in "${say(button)}"` : "";
      if (turned && (el.tagName === "IMG" || shape === "play" || STAYS.test(name) || /mark|logo/.test(className(el.parentElement)))) found.push(finding(el, `the sign "${label}"${where} is turned round`));
      if (lang !== "en" && !turned && (shape === "side" || TURNS.test(name)) && !STAYS.test(name) && styleOf(el).direction === "rtl") found.push(finding(el, `the arrow "${label}"${where} does not turn with the reading`));
      if (lang === "en" && turned) found.push(finding(el, `the sign "${label}"${where} is turned round in English`));
    }
    return found;
  }

  const pen = document.createElement("canvas").getContext("2d", { willReadFrequently: true });
  const inks = new Map();
  /** How far the ink of these words really goes, above and below the line they stand on. */
  function ink(text, style) {
    const font = `${style.fontStyle} ${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;
    const key = `${font} ${text}`;
    if (!inks.has(key)) {
      pen.font = font;
      const m = pen.measureText(text);
      inks.set(key, { rise: m.fontBoundingBoxAscent, up: m.actualBoundingBoxAscent, down: m.actualBoundingBoxDescent });
    }
    return inks.get(key);
  }

  /** Each piece of a line in one look, with the height of its ink: [{ row, text, parent, left, right, top, bottom }]. */
  function pieces(rows) {
    const all = [];
    for (const row of rows) for (const line of linesOf(row.chars.filter(Boolean))) for (const chars of Object.values(Object.groupBy(line, (c) => row.nodes.indexOf(c.node)))) {
      const words = [];
      const from = row.chars.indexOf(chars[0]);
      const to = row.chars.lastIndexOf(chars[chars.length - 1]);
      for (let i = from; i <= to; i++) words.push(row.text[i] === EDGE ? "" : row.text[i]);
      const text = words.join("");
      const edge = around(chars);
      const style = styleOf(chars[0].parent);
      const { rise, up: high, down } = ink(text, style);
      // The place of a letter in the page is as high as its font says; the line it stands on is `rise` under its top.
      const base = edge.top + rise;
      all.push({ row, text, parent: chars[0].parent, line: chars[0].line, left: edge.left, right: edge.right, top: base - high, bottom: base + down });
    }
    return all;
  }

  /** Nothing cut, nothing out of the window, no sideways scrolling, nothing on top of something else. */
  function size(rows, { whole }) {
    const found = [];
    const root = document.scrollingElement;
    if (root.scrollWidth > root.clientWidth + 1) found.push(finding(root, `the page scrolls sideways by ${root.scrollWidth - root.clientWidth}`));
    if (whole && root.scrollHeight > root.clientHeight + 1) found.push(finding(root, `the page is higher than the window by ${root.scrollHeight - root.clientHeight}`));
    const shortened = [];
    const all = pieces(rows);
    for (const piece of all) {
      const clip = clipOf(piece.parent);
      const by = clip.by && who(clip.by);
      // Cut by a box that has none of our names: that is the frame of the page that draws the parts.
      if (clip.by && !by) continue;
      const shown = (cut) => `"${say(piece.text)}" is cut ${cut}`;
      const inside = piece.bottom > clip.top + 1 && piece.top < clip.bottom - 1;
      // A list that scrolls shows half a line at its edge. A line that is wholly away is not cut.
      if (inside && !clip.scrollsY && !piece.parent.closest(".mdb")) {
        const above = clip.top - piece.top;
        const below = piece.bottom - clip.bottom;
        if (above > 1 || below > 1) found.push(finding(piece.parent, shown(above > below ? `at the top by ${Math.round(above)} (${by})` : `at the bottom by ${Math.round(below)} (${by})`), piece));
      }
      const side = Math.max(clip.left - piece.left, piece.right - clip.right);
      if (inside && side > 1.5 && !clip.scrollsX) {
        const dots = [...up(piece.parent)].find((at) => styleOf(at).textOverflow === "ellipsis" && at.scrollWidth > at.clientWidth);
        if (dots) shortened.push(say(piece.text));
        else found.push(finding(piece.parent, shown(`at the side by ${Math.round(side)}, without "…"`), piece));
      }
      const outX = Math.max(-piece.left, piece.right - innerWidth);
      if (outX > 1 && !clip.scrollsX && clip.right > innerWidth && inside) found.push(finding(piece.parent, `"${say(piece.text)}" leaves the window by ${Math.round(outX)}`, piece));
      if (whole && !clip.scrollsY && inside && piece.bottom > innerHeight + 1) found.push(finding(piece.parent, `"${say(piece.text)}" stands below the window`, piece));
    }
    found.push(...onTop(all));
    // The newest line of the captions is always whole.
    for (const column of document.querySelectorAll(".mdb-column, .mdwl")) {
      const lines = [...column.querySelectorAll(".mdw-line:not([data-gone])")].filter(isSeen);
      const last = lines[lines.length - 1];
      if (!last) continue;
      const clip = clipOf(last);
      const own = all.filter((piece) => last.contains(piece.parent));
      const cut = Math.max(0, ...own.map((piece) => Math.max(clip.top - piece.top, piece.bottom - Math.min(clip.bottom, innerHeight))));
      if (cut > 1) found.push(finding(last, `the newest line is not whole: ${Math.round(cut)} of it is cut`));
    }
    return { found, shortened: [...new Set(shortened)] };
  }

  const canPress = (el) => el.matches("button, a[href], input, select, textarea, summary, [role=button], [tabindex]");

  /** Two texts, or two things to press, in one place that both can be seen. */
  function onTop(all) {
    const found = [];
    const seen = new Set();
    const things = [
      ...all.map((p) => ({ el: p.parent, holder: p.row.holder, name: p.text, left: p.left, right: p.right, top: p.top, bottom: p.bottom })),
      ...[...document.querySelectorAll("button, a[href], input, select, textarea")].filter((el) => isSeen(el) && !el.closest("label, a a")).map((el) => { const b = box(el); return { el, holder: el, name: el.getAttribute("aria-label") ?? el.textContent, left: b.left, right: b.right, top: b.top, bottom: b.bottom, press: true }; }),
    ].map((t) => { const c = clipOf(t.el); return { ...t, left: Math.max(t.left, c.left), right: Math.min(t.right, c.right), top: Math.max(t.top, c.top), bottom: Math.min(t.bottom, c.bottom) }; }).filter((t) => t.right - t.left > 2 && t.bottom - t.top > 2).sort((a, b) => a.top - b.top);
    for (let i = 0; i < things.length; i++) for (let j = i + 1; j < things.length && things[j].top < things[i].bottom - 2; j++) {
      const [a, b] = [things[i], things[j]];
      if (a.holder === b.holder || a.el.contains(b.el) || b.el.contains(a.el)) continue;
      const [left, right, top, bottom] = [Math.max(a.left, b.left), Math.min(a.right, b.right), Math.max(a.top, b.top), Math.min(a.bottom, b.bottom)];
      // Deep tails of one line reach a little into the next: that is how Nastaliq is written.
      const room = a.press && b.press ? 1 : Math.max(3, 0.2 * Math.min(a.bottom - a.top, b.bottom - b.top));
      if (right - left <= 2 || bottom - top <= room) continue;
      const stack = document.elementsFromPoint((left + right) / 2, (top + bottom) / 2);
      const [first, second] = [stack.findIndex((el) => a.el.contains(el) || el === a.holder), stack.findIndex((el) => b.el.contains(el) || el === b.holder)];
      // One of them lies under something that hides it, or neither can be hit there.
      const upper = Math.min(first < 0 ? Infinity : first, second < 0 ? Infinity : second);
      const lower = Math.max(first, second);
      if (upper === Infinity || (lower >= 0 && stack.slice(upper, lower).some(hides)) || (first < 0) !== (second < 0) && stack.slice(upper).some(hides) && !sameLayer(a.el, b.el)) continue;
      const key = [say(a.name), say(b.name)].join("|");
      if (!seen.has(key)) { seen.add(key); found.push(finding(b.el, `"${say(b.name)}" lies on "${say(a.name)}"`, { left, right, top, bottom })); }
    }
    return found;
  }
  const hides = (el) => colour(styleOf(el).backgroundColor)[3] > 0.9;
  /** The nearest thing each of them floats in. */
  const layer = (el) => [...up(el)].find((at) => /absolute|fixed|sticky/.test(styleOf(at).position));
  const sameLayer = (a, b) => layer(a) === layer(b);

  const colours = new Map();
  /** Any colour the browser can write, as [r, g, b, a]. */
  function colour(text) {
    if (!colours.has(text)) {
      pen.clearRect(0, 0, 1, 1);
      pen.fillStyle = "#000";
      pen.fillStyle = text;
      pen.fillRect(0, 0, 1, 1);
      const [r, g, b, a] = pen.getImageData(0, 0, 1, 1).data;
      colours.set(text, [r, g, b, a / 255]);
    }
    return colours.get(text);
  }
  const over = ([r, g, b, a], [x, y, z]) => [r * a + x * (1 - a), g * a + y * (1 - a), b * a + z * (1 - a), 1];
  /** The colour behind it; null when a picture or a gradient is there. */
  function behind(el) {
    const layers = [];
    for (const at of up(el)) {
      const style = styleOf(at);
      if (style.backgroundImage !== "none") return null;
      const own = colour(style.backgroundColor);
      if (own[3] > 0) layers.push(own);
      if (own[3] > 0.99) break;
    }
    return layers.reverse().reduce((under, own) => over(own, under), document.documentElement.style.colorScheme === "light" ? [255, 255, 255, 1] : [0, 0, 0, 1]);
  }
  const light = ([r, g, b]) => { const [x, y, z] = [r, g, b].map((v) => (v / 255 <= 0.04045 ? v / 255 / 12.92 : ((v / 255 + 0.055) / 1.055) ** 2.4)); return 0.2126 * x + 0.7152 * y + 0.0722 * z; };
  const ratio = (a, b) => { const [x, y] = [light(a), light(b)].sort((m, n) => n - m); return (x + 0.05) / (y + 0.05); };
  const faded = (el) => [...up(el)].reduce((all, at) => all * parseFloat(styleOf(at).opacity), 1);
  const switchedOff = (el) => Boolean(el.closest(":disabled, [aria-disabled=true], [aria-busy=true], [inert], [data-gone]"));

  /** Text at least 4.5 to 1 (3 to 1 when it is big), signs at least 3 to 1. What is switched off is left out, as the rule says. */
  function contrast(rows) {
    const found = [];
    for (const { row: _row, parent, text, ...at } of pieces(rows)) {
      if (switchedOff(parent) || !/[\p{L}\p{N}]/u.test(text)) continue;
      const style = styleOf(parent);
      const back = behind(parent);
      if (!back) continue;
      const own = colour(style.webkitTextFillColor || style.color);
      const has = ratio(over([own[0], own[1], own[2], own[3] * faded(parent)], back), back);
      const px = parseFloat(style.fontSize);
      const need = px >= 24 || (px >= 18.66 && Number(style.fontWeight) >= 700) ? 3 : 4.5;
      if (has < need - 0.005) found.push(finding(parent, `the text "${say(text)}" has ${has.toFixed(2)} to 1, it needs ${need}`, at));
    }
    for (const svg of document.querySelectorAll("svg")) {
      if (!isSeen(svg) || switchedOff(svg) || box(svg).width < 4) continue;
      const back = behind(svg);
      const drawn = svg.querySelector("path, circle, rect, line, polyline, polygon");
      if (!back || !drawn) continue;
      const style = styleOf(drawn);
      const inkOf = style.stroke !== "none" ? style.stroke : style.fill;
      if (inkOf === "none" || inkOf.startsWith("url")) continue;
      const own = colour(inkOf);
      const has = ratio(over([own[0], own[1], own[2], own[3] * faded(svg)], back), back);
      if (has < 2.995) found.push(finding(svg, `the sign "${svg.getAttribute("data-icon") ?? (className(svg) || who(svg))}" has ${has.toFixed(2)} to 1, it needs 3`));
    }
    return found;
  }

  /** The system asks for less movement: nothing may slide, grow or turn. A change of colour or of strength is no movement. */
  function movement() {
    const MOVES = ["transform", "translate", "rotate", "scale", "left", "right", "top", "bottom", "width", "height", "insetInlineStart", "insetInlineEnd", "insetBlockStart", "insetBlockEnd", "marginLeft", "marginTop", "offsetDistance"];
    return document.getAnimations().filter((a) => a.playState === "running" && a.effect?.target && isSeen(a.effect.target)).flatMap((a) => {
      const moves = [...new Set(a.effect.getKeyframes().flatMap((frame) => Object.keys(frame)))].filter((key) => MOVES.includes(key));
      return moves.length ? [finding(a.effect.target, `"${a.animationName ?? a.transitionProperty ?? "an animation"}" moves (${moves.join(", ")}) though the system asks for less movement`)] : [];
    });
  }

  /** A screen reader is told only what is settled: no caption line stands in a place that is read out by itself, and what is read out holds no open word. */
  function told() {
    const found = [];
    const open = [...document.querySelectorAll("[data-look=moving], [data-look=held]")].map((el) => el.textContent.trim()).filter((text) => text.length > 2);
    for (const place of document.querySelectorAll("[aria-live]:not([aria-live=off]), [role=log], [role=status], [role=alert]")) {
      if (place.querySelector(".mdw-line")) found.push(finding(place, "caption lines stand in a place that is read out while they still change"));
      else if (place.matches("[role=log]")) for (const text of open) if (place.lastElementChild?.textContent.includes(text)) found.push(finding(place, `"${say(text)}" is read out though it is not settled`));
    }
    return found;
  }

  /** What is said or read out: Urdu stands in Nastaliq there. All other words are the window's own, in the plain face (menuText.ts). */
  const SAID = ".mdw-big, .mdw-small, .mdc-quote, .mdc-say, .mdc-meaning, .mdc-point-says, .mdp-say, .mdp-meaning, .mdp-message > :last-child, .mdp-card-side, .mdg-sentence, .mdg-meaning, .mdg-proof, .mdg-their-words, .mdw-ask-q, .el-people-said";
  /** A value is a word that was said ("after Maghrib") or one of ours ("Not said yet"). */
  const EITHER = ".mdc-tile-value, .mdg-value, .mdc-line, .mdx-line, .mdx-quiet, .mdb-face, .mdb-who";
  /** "said", "own", or "" where it can be both. A proof without quote marks is a date or a title, not words of the call. */
  const voiceOf = (el) => (el.closest(EITHER) || (el.closest(".mdc-quote") && !/[“”"«»]/.test(el.closest(".mdc-quote").textContent)) ? "" : el.closest(SAID) ? "said" : "own");

  /** What a screen reader says: the names of all that can be pressed, the texts only it reads, and every text of the window's own. */
  function spoken() {
    const PRESS = "button, a[href], input:not([type=hidden]), select, textarea, summary, [role=button], [role=tab], [role=switch], [role=checkbox], [role=radio], [role=slider], [role=menuitem], [role=option]";
    const byIds = (el, key) => (el.getAttribute(key) ?? "").split(/\s+/).filter(Boolean).map((id) => document.getElementById(id)?.textContent ?? "").join(" ");
    const drawn = (el) => { const copy = el.cloneNode(true); copy.querySelectorAll("[aria-hidden=true], svg:not([aria-label])").forEach((one) => one.remove()); return copy.textContent; };
    const all = [];
    const add = (el, text, more = {}) => all.push({ text: say(text), voice: langOf(el), own: voiceOf(el) === "own", at: rect(box(el)), who: who(el), ...more });
    for (const el of document.querySelectorAll("#root *, body > [class*=md], body > [class*=md] *")) {
      if (el.closest("[aria-hidden=true], [inert], svg") || !el.checkVisibility({ visibilityProperty: true })) continue;
      if (el.matches(PRESS)) add(el, byIds(el, "aria-labelledby") || el.getAttribute("aria-label") || [...(el.labels ?? [])].map(drawn).join(" ") || el.getAttribute("alt") || drawn(el) || el.getAttribute("title") || el.getAttribute("placeholder") || el.value || "", { press: true });
      else if (el.hasAttribute("aria-label")) add(el, el.getAttribute("aria-label"));
      for (const key of ["title", "aria-description", "aria-valuetext", "aria-roledescription", "placeholder"]) if (el.getAttribute(key)) add(el, el.getAttribute(key));
      if (!el.matches(PRESS) && [...el.childNodes].some((node) => node.nodeType === 3 && node.data.trim())) add(el, el.textContent);
    }
    return all;
  }

  /** Marks each element that has words of its own, for the question which font draws them (madadEveryScreen.mjs asks the browser). */
  function markWords(rows) {
    const marked = [];
    for (const { nodes } of rows) for (const node of nodes) {
      const el = node.parentElement;
      if (el.dataset.words !== undefined || !/[\p{L}\p{N}]/u.test(node.data)) continue;
      el.dataset.words = marked.length;
      marked.push({ text: say(el.textContent), arabic: ARABIC.test([...el.childNodes].filter((n) => n.nodeType === 3).map((n) => n.data).join("")), lang: langOf(el), voice: voiceOf(el), at: rect(box(el)), who: who(el) });
    }
    return marked;
  }

  return {
    /** Everything that depends on the size of the window and of the letters. */
    places(given) { styles.clear(); const rows = readRows(); const { found, shortened } = size(rows, given); return { found: [...order(rows), ...found], shortened }; },
    /** What is the same in every size. */
    looks({ lang, parts }) { styles.clear(); const rows = readRows(); return { found: [...(parts ? [] : direction(lang)), ...signs(lang), ...movement(), ...told()], words: markWords(rows) }; },
    /** What depends on dark and light. */
    colours() { styles.clear(); return { found: contrast(readRows()) }; },
    spoken() { styles.clear(); return spoken(); },
    canPress,
  };
})();
