// The message on a request link's page: the decisions with no browser in them, so Node checks them
// (tests/js/request-message-core.test.mjs); resources/js/request/editor.js is the editor itself.

/** The text colours a message may have, as docs/API.md "Request messages" lists them (data-color). */
export const COLORS = ['gray', 'red', 'amber', 'green', 'blue', 'purple'];

/**
 * The message as the server counts it (docs/API.md "Request messages", Length): its text, one break between blocks
 * (paragraphs, headings, list items, quoted paragraphs, table rows; an empty paragraph is one more), one for each line
 * break and one between two cells of a row. List markers and link addresses do not count, nested items count as flat
 * ones, and empty lines at the start and the end do not count. [node] is the editor's JSON. The server may count a
 * little less (a run of spaces as one), never more, so a message this allows is never refused for its length.
 */
export function countedText(node) {
    const lines = [];
    block(node, lines);
    while (lines.length && lines[0] === '') lines.shift();
    while (lines.length && lines[lines.length - 1] === '') lines.pop();
    return lines.join('\n');
}

function block(node, lines) {
    const kids = node?.content ?? [];
    if (node?.type === 'paragraph' || node?.type === 'heading') {
        lines.push(inline(kids));
    } else if (node?.type === 'tableRow') {
        lines.push(kids.map((cell) => cellText(cell)).join('\t'));
    } else {
        kids.forEach((kid) => block(kid, lines));
    }
}

function cellText(cell) {
    const lines = [];
    (cell.content ?? []).forEach((kid) => block(kid, lines));
    return lines.join('\n');
}

function inline(nodes) {
    return nodes.map((node) => (node.type === 'hardBreak' ? '\n' : node.type === 'text' ? node.text ?? '' : '')).join('');
}

/** How many characters [text] has, as the server counts: Unicode code points, a line break as one. */
export function length(text) {
    let n = 0;
    // eslint-disable-next-line no-unused-vars
    for (const _ of String(text)) n++;
    return n;
}

/** Where the counter stands: 'ok', 'near' (90 % or more: amber) or 'full' (at the limit). */
export function countState(count, limit) {
    if (count >= limit) return 'full';
    return count >= Math.ceil(limit * 0.9) ? 'near' : 'ok';
}

/** What the counter reads out when it turns amber or full ("1 character left." for one). */
export function countSaid(words, count, limit, number = String) {
    if (count >= limit) return words.atLimit.replace(':limit', number(limit));
    const left = limit - count;
    return left === 1 ? words.nearLimitOne : words.nearLimit.replace(':left', number(left));
}

/** A pasted font size ("16pt", "21.3333px", "x-small") as one of the message's sizes, or null for normal text. */
export function sizeOf(css) {
    const value = String(css || '').trim().toLowerCase();
    if (!value) return null;
    const named = { 'xx-small': 'small', 'x-small': 'small', small: 'small', smaller: 'small', large: 'large', 'x-large': 'large', 'xx-large': 'large', larger: 'large' };
    if (named[value] !== undefined) return named[value];
    const match = value.match(/^([\d.]+)(pt|px|em|rem)$/);
    if (!match) return null;
    const number = Number(match[1]);
    const px = match[2] === 'pt' ? (number * 4) / 3 : match[2] === 'px' ? number : number * 16;
    if (px < 13) return 'small';
    if (px >= 18.5) return 'large';
    return null;
}

/**
 * A pasted text colour as the nearest of COLORS, or null for the normal one: black, white and near greys stay normal
 * text (Word and Google Docs write "color: black" or "windowtext" on everything), a mid grey is gray, any other is
 * named by its hue.
 */
export function colorOf(css) {
    const rgb = rgbOf(String(css || '').trim().toLowerCase());
    if (!rgb) return null;
    const [r, g, b] = rgb;
    const max = Math.max(r, g, b);
    const min = Math.min(r, g, b);
    if (max - min < 48) return max >= 90 && max <= 200 ? 'gray' : null;
    const d = max - min;
    let hue = max === r ? ((g - b) / d) % 6 : max === g ? (b - r) / d + 2 : (r - g) / d + 4;
    hue = (hue * 60 + 360) % 360;
    if (hue < 18 || hue >= 330) return 'red';
    if (hue < 66) return 'amber';
    if (hue < 170) return 'green';
    if (hue < 255) return 'blue';
    return 'purple';
}

function rgbOf(value) {
    const names = { red: [255, 0, 0], green: [0, 128, 0], blue: [0, 0, 255], purple: [128, 0, 128], orange: [255, 165, 0], gray: [128, 128, 128], grey: [128, 128, 128] };
    if (names[value]) return names[value];
    let m = value.match(/^#([0-9a-f]{3})$/);
    if (m) return m[1].split('').map((c) => parseInt(c + c, 16));
    m = value.match(/^#([0-9a-f]{6})$/);
    if (m) return [0, 2, 4].map((i) => parseInt(m[1].slice(i, i + 2), 16));
    m = value.match(/^rgba?\(\s*(\d+)[\s,]+(\d+)[\s,]+(\d+)/);
    if (m) return [Number(m[1]), Number(m[2]), Number(m[3])];
    return null;
}

/** What a Word list paragraph's marker says: 'ordered' for "1.", "a)", "iv.", else 'bullet' ("·", "o", "§", "•"). */
export function markerKind(marker) {
    return /^\(?([0-9]+|[a-z]|[ivxlcdm]+)[.)]$/i.test(String(marker || '').replace(/\u00a0/g, ' ').trim()) ? 'ordered' : 'bullet';
}

/** A Word list paragraph's level (1 for the outer list) from its mso-list style ("l0 level2 lfo1"), else 0: not a list. */
export function msoLevel(style) {
    const match = String(style || '').match(/mso-list:\s*l\d+\s+level(\d+)/i);
    return match ? Number(match[1]) : 0;
}

/** Letters of Urdu, Arabic and other right-to-left scripts. */
const RTL = /[\u0590-\u08FF\uFB1D-\uFDFF\uFE70-\uFEFF]/;

/**
 * A file name to show: in an Urdu or Arabic name the ending (".pdf") is kept left to right on its own, so "کرایہ نامہ.pdf"
 * does not show as "pdf.کرایہ نامہ".
 */
export function shownName(name) {
    const text = String(name ?? '');
    return RTL.test(text) ? text.replace(/(\d*\.[A-Za-z0-9]{1,8})$/, '\u2066$1\u2069') : text;
}

/** [text] with its :placeholders filled; in a right-to-left page each value is isolated, as the server's words are. */
export function fill(text, values, rtl = false) {
    return Object.entries(values).reduce((out, [k, v]) => out.replaceAll(':' + k, rtl ? `\u2068${v}\u2069` : String(v)), String(text));
}

/** A message not sent yet is kept in the browser under this and its page's address, for this many days. */
export const DRAFT_KEY = 'el-request-draft:';
const DAY = 24 * 3600 * 1000;
const DRAFT_DAYS = 7;

/** The draft in what the browser kept, or null: nothing there, not readable, or older than 7 days. */
export function draftOf(saved, now) {
    try {
        const draft = JSON.parse(saved ?? 'null');
        // A day ahead at most (a clock set back since): a time further on would keep the draft for ever.
        const fresh = typeof draft?.at === 'number' && now - draft.at < DRAFT_DAYS * DAY && draft.at - now < DAY;
        return fresh && typeof draft.html === 'string' && draft.html !== '' ? draft : null;
    } catch {
        return null;
    }
}

/** Deletes every request link's draft that is no draft any more; what other pages keep in the browser stays. */
export function dropOldDrafts(storage, now) {
    try {
        Array.from({ length: storage.length }, (_, i) => storage.key(i))
            .filter((key) => key?.startsWith(DRAFT_KEY) && !draftOf(storage.getItem(key), now))
            .forEach((key) => storage.removeItem(key));
    } catch {
        // The browser keeps nothing for this page.
    }
}

/**
 * How long the page waits before asking `complete` again while the server finishes a large file ([round] 0, 1, …):
 * 2 seconds, growing to 15; null once it has waited about 15 minutes in all (the server finishes one within minutes).
 */
export function assemblyPause(round) {
    if (round >= 64) return null;
    return Math.min(15000, Math.round(2000 * 1.5 ** round));
}

/**
 * The page's own words for a send that stopped, never the server's: those are English, and an address the server does
 * not know answers with the framework's text. [error] is a SendError ({ status, code, json }); [words] the page's words
 * ({ steps, files }); [config] its settings. A known refusal has its words; else the status decides.
 */
export function stoppedWords(error, words, config, rtl = false) {
    const w = words.steps;
    const json = error.json ?? {};
    const known = {
        offline: w.offline,
        storage_full: w.storageFull,
        rate_limited: w.rateLimited,
        message_too_long: fill(w.tooLong, { limit: Number(json.limit ?? config.messageMaxChars ?? 20000).toLocaleString('en-US') }, rtl),
        voice_note_too_long: fill(w.voiceTooLong, { minutes: json.limit_minutes ?? Math.round((config.voiceMaxSeconds ?? 1800) / 60) }, rtl),
        turnstile_failed: w.humanCheck,
        voice_unreadable: w.voiceUnreadable,
        send_token_invalid: w.reopen,
        not_found: w.gone,
        empty_submission: w.nothing,
        too_many_files: fill(words.files.tooMany, { count: config.maxFiles }, rtl),
        unsupported_type: words.files.notTaken,
    };
    if (Object.prototype.hasOwnProperty.call(known, error.code ?? '')) return known[error.code];
    if (error.status === 0) return w.offline;
    if (error.status === 404 || error.status === 410) return w.gone;
    if (error.status === 409) return w.alreadySent;
    if (error.status === 429) return w.rateLimited;
    return error.status >= 500 ? w.serverTrouble : w.failed;
}
