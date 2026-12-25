// A request submission's message (docs/API.md "Request messages"): the server's cleaned HTML, shown as React elements
// built from an allow-list. Never innerHTML: the server already cleaned it, and this page reads it as if it had not.
// DOMParser's document is inert (no script runs, no picture loads); each node is kept only when its tag is on the list
// below, with only the attributes named there, so anything else keeps its words and loses its tag. A link has no href:
// it opens outside the app, through the core, only for http, https and mailto (the core checks the same); any other
// link is its words alone.
import { createElement, type ReactNode } from "react";
import type { DataColour } from "./dataColours";

/** Tags kept as themselves. */
const SAME = new Set(["p", "h2", "h3", "ul", "ol", "li", "blockquote", "strong", "em", "u", "s", "br", "table", "thead", "tbody", "tr", "th", "td", "span", "a"]);
// (An "a" is drawn as a span with the link role: see below.)
/** Tags the editors write for the same thing, kept as the one above. */
const ALIAS: Record<string, string> = { b: "strong", i: "em", del: "s", strike: "s", h1: "h2", h4: "h3", h5: "h3", h6: "h3" };
/** Tags dropped with everything in them (their words are not part of the message). */
const DROP = new Set(["script", "style", "template", "noscript", "iframe", "object", "embed", "svg", "math", "head", "title", "img", "video", "audio", "form", "input", "button", "select", "textarea"]);
/** Text sizes and colours a message may carry (`data-size`, `data-color`), each drawn by the page's own class. */
export const MESSAGE_SIZES = ["small", "large"] as const;
export const MESSAGE_COLOURS = ["gray", "red", "amber", "green", "blue", "purple"] as const;
/** The data colour each is drawn in (lib/dataColours): the label preset of that name gives the text its shade, the same
 * check for contrast in both themes. A sender's purple is purple here too, as on the request page they wrote it on. */
const COLOUR_OF: Record<(typeof MESSAGE_COLOURS)[number], DataColour> = { gray: "grey", red: "red", amber: "amber", green: "green", blue: "blue", purple: "purple" };
const DIRS = new Set(["auto", "ltr", "rtl"]);
const BLOCKS = new Set(["p", "h2", "h3", "ul", "ol", "li", "blockquote", "table", "th", "td"]);
/** Past this depth the rest is shown as words: no message needs it, and it keeps the walk short. */
const MAX_DEPTH = 24;
/** Past this length the message is shown as its plain text (the server caps it well under this). */
export const MAX_MESSAGE_HTML = 1_000_000;

/** A link the app may open outside: http, https or mailto, nothing else (also after the browser's own clean-up). */
export function openableLink(href: string | null | undefined): string | null {
  const value = (href ?? "").trim();
  if (!value || value.length > 2048) return null;
  let url: URL;
  try {
    url = new URL(value);
  } catch {
    return null;
  }
  // Never a link with a user name or password before its host ("https://bank.example@evil.example"): the core
  // refuses it too (sharing::message_link).
  if (url.username || url.password) return null;
  if (url.protocol === "http:" || url.protocol === "https:") return url.hostname ? url.href : null;
  return url.protocol === "mailto:" && url.pathname ? url.href : null;
}

/** A small whole number for a table cell's span, or nothing. */
const span = (value: string | null): number | undefined => {
  const n = value && /^\d{1,2}$/.test(value) ? Number(value) : 0;
  return n >= 2 && n <= 20 ? n : undefined;
};

type Walk = { key: number; onLink: (url: string) => void; linkTitle: (url: string) => string };

function children(node: Node, walk: Walk, depth: number): ReactNode[] {
  const out: ReactNode[] = [];
  node.childNodes.forEach((child) => {
    const made = element(child, walk, depth);
    if (made !== null && made !== "") out.push(made);
  });
  return out;
}

function element(node: Node, walk: Walk, depth: number): ReactNode {
  if (node.nodeType === Node.TEXT_NODE) return node.textContent ?? "";
  if (node.nodeType !== Node.ELEMENT_NODE) return null;
  const el = node as Element;
  const raw = el.tagName.toLowerCase();
  if (DROP.has(raw)) return null;
  if (depth >= MAX_DEPTH) return el.textContent ?? "";
  const tag = ALIAS[raw] ?? raw;
  const inner = children(el, walk, depth + 1);
  if (!SAME.has(tag)) return inner.length ? createElement("span", { key: walk.key++ }, ...inner) : null;
  const props: Record<string, unknown> = { key: walk.key++ };
  const dir = el.getAttribute("dir");
  if (BLOCKS.has(tag)) props.dir = dir && DIRS.has(dir) ? dir : "auto";
  else if (dir && DIRS.has(dir)) props.dir = dir;
  if (tag === "br") return createElement("br", props);
  if (tag === "span") {
    const classes: string[] = [];
    const size = el.getAttribute("data-size");
    const colour = el.getAttribute("data-color");
    if (size && (MESSAGE_SIZES as readonly string[]).includes(size)) classes.push(`msg-size-${size}`);
    if (colour && (MESSAGE_COLOURS as readonly string[]).includes(colour)) classes.push("msg-colour", `el-label--${COLOUR_OF[colour as (typeof MESSAGE_COLOURS)[number]]}`);
    if (classes.length) props.className = classes.join(" ");
  }
  if (tag === "th" || tag === "td") {
    const cols = span(el.getAttribute("colspan"));
    const rows = span(el.getAttribute("rowspan"));
    if (cols) props.colSpan = cols;
    if (rows) props.rowSpan = rows;
  }
  if (tag === "a") {
    const url = openableLink(el.getAttribute("href"));
    if (!url) return inner.length ? createElement("span", props, ...inner) : null;
    // A link with no href, so nothing in the webview can follow it (a click, a middle-click, a drag): opened only by
    // the core, in the browser or the mail app, on a click or Enter.
    props.role = "link";
    props.tabIndex = 0;
    props.className = "msg-link";
    props.title = walk.linkTitle(url);
    props.onClick = (e: { preventDefault: () => void }) => {
      e.preventDefault();
      walk.onLink(url);
    };
    props.onKeyDown = (e: { key: string; preventDefault: () => void }) => {
      if (e.key !== "Enter") return;
      e.preventDefault();
      walk.onLink(url);
    };
    return createElement("span", props, ...inner);
  }
  return createElement(tag, props, ...inner);
}

/**
 * The message's elements from the server's cleaned HTML. `plain` (the server's plain-text copy) stands in when the HTML
 * is missing, too long, or keeps no words; `onLink` opens an allowed link outside the app.
 */
export function messageNodes(html: string | null | undefined, plain: string | null | undefined, onLink: (url: string) => void, linkTitle: (url: string) => string = (url) => url): ReactNode[] {
  const text = (plain ?? "").trim();
  // Its paragraphs, each with its own line breaks: a list is a line for each item in the plain copy.
  const lines = (part: string) => part.split("\n").flatMap((line, i) => (i ? [createElement("br", { key: i }), line] : [line]));
  const asText = () => (text ? text.split(/\n{2,}/).map((part, i) => createElement("p", { key: i, dir: "auto" }, ...lines(part))) : []);
  if (!html || html.length > MAX_MESSAGE_HTML || typeof DOMParser === "undefined") return asText();
  const doc = new DOMParser().parseFromString(html, "text/html");
  const nodes = children(doc.body, { key: 0, onLink, linkTitle }, 0);
  return (doc.body.textContent ?? "").trim() ? nodes : asText();
}
