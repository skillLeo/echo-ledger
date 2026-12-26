// The list: every mistake once, with the looks it was seen in, sorted by whose folder it is.
import { existsSync } from "node:fs";
import { writeFile } from "node:fs/promises";
import { join } from "node:path";
import { OWNERS, PAGE_OWNERS, PAGES } from "./looks.mjs";

const NOBODY = ["", "nobody yet"];
export function ownerOf(page, who) {
  const own = OWNERS.find(([name]) => name.test(who));
  return own ? own.slice(1) : PAGE_OWNERS[page] ?? NOBODY;
}

/** The same mistake in another size has other numbers. */
const masked = (what) => what.replace(/\d+(\.\d+)?/g, "#");

export class Findings {
  #all = new Map();
  shortened = new Map();
  /** Gives back the entry when it is new, so its picture can be taken while the page still shows it. */
  add(page, look, { what, who = "", at }, seenIn) {
    const key = `${page}|${who}|${masked(what)}`;
    let one = this.#all.get(key);
    const fresh = !one;
    if (fresh) this.#all.set(key, (one = { page, what, who, at, first: seenIn, looks: new Map() }));
    if (!one.looks.has(look)) one.looks.set(look, []);
    one.looks.get(look).push(seenIn);
    return fresh ? one : null;
  }
  unmeasured = new Map();
  /** Words on a picture: the machine cannot say how well they stand out, a person has to look. */
  leftOut(page, text) { this.unmeasured.set(`${page}|${text}`, { page, text }); }
  short(page, text) { this.shortened.set(`${page}|${text}`, { page, text }); }
  get all() { return [...this.#all.values()]; }
}

const short = (seen) => [...new Set(seen)].slice(0, 4).join(", ") + (new Set(seen).size > 4 ? ` and ${new Set(seen).size - 4} more` : "");
const cell = (text) => text.replaceAll("|", "\\|").replace(/\s+/g, " ");

export async function write(out, findings, { looks, seconds, notes }) {
  const sorted = findings.all.map((one) => ({ ...one, owner: ownerOf(one.page, one.who) })).sort((a, b) => a.owner[1].localeCompare(b.owner[1]) || a.owner[0].localeCompare(b.owner[0]) || a.page.localeCompare(b.page) || b.looks.size - a.looks.size);
  const lines = ["# Every Madad screen: what the machine found", "", `${looks} looks measured in ${Math.round(seconds)} seconds. ${sorted.length} different mistakes.`, ...notes.map((note) => `- ${note}`), ""];
  for (const owner of new Set(sorted.map((one) => one.owner[1]))) {
    const own = sorted.filter((one) => one.owner[1] === owner);
    lines.push(`## ${owner} (${own.length})`, "", "| Folder | Page | What is wrong | Where it stands | Seen in | Picture |", "|---|---|---|---|---|---|");
    for (const { owner: [folder], page, what, who, looks: seen, picture } of own) lines.push(`| ${folder} | ${page}: ${cell([...seen.keys()].slice(0, 3).join("; "))}${seen.size > 3 ? ` and ${seen.size - 3} more` : ""} | ${cell(what)} | ${who} | ${cell(short([...seen.values()].flat()))} | ${picture ? `![](${picture})` : ""} |`);
    lines.push("");
  }
  if (findings.shortened.size) lines.push("## Shortened with “…” (no mistake by itself; is the rest to be read somewhere?)", "", ...[...findings.shortened.values()].map(({ page, text }) => `- ${page}: ${text}`), "");
  if (findings.unmeasured.size) lines.push("## On a picture, so its contrast was not measured (look at it)", "", ...[...findings.unmeasured.values()].map(({ page, text }) => `- ${page}: ${text}`), "");
  await writeFile(join(out, "list.md"), lines.join("\n"));
  await writeFile(join(out, "list.json"), JSON.stringify(sorted.map((one) => ({ ...one, looks: Object.fromEntries(one.looks) })), null, 2));
  return sorted;
}

const NAMES = { en: "English", ar: "العربية", ur: "اردو" };
const safe = (text) => text.replaceAll("&", "&amp;").replaceAll("<", "&lt;");

/** One page with every picture: a line for each look and window, the languages side by side. A press opens a picture in its full size. */
export async function book(out, drawn, langs, pages) {
  const place = ({ page, look, size, zoom = 1, theme, lang }) => [pages.indexOf(page), PAGES[page]?.looks.findIndex((one) => one.name === look) ?? 0, theme === "dark" ? 0 : 1, -Number(size), zoom, langs.indexOf(lang)];
  const sorted = drawn.map((one) => ({ ...one, place: place(one) })).sort((a, b) => a.place.map((n, i) => n - b.place[i]).find(Boolean) ?? 0);
  const lines = Map.groupBy(sorted, ({ page, look, size, zoom = 1, theme }) => `${page.replace("madad", "")}: ${look} · ${size} wide${zoom === 1 ? "" : `, letters ${zoom * 100}%`} · ${theme}`);
  const rows = [...lines].map(([name, all]) => `<h2>${safe(name)}</h2>\n<div>${all.map(({ lang, file }) => `<figure><figcaption lang="${lang}">${NAMES[lang] ?? lang}</figcaption><a href="${file}"><img loading="lazy" alt="${safe(name)}, ${lang}" src="${file}"></a></figure>`).join("")}</div>`);
  await writeFile(join(out, "index.html"), `<!doctype html>
<html lang="en"><meta charset="utf-8"><title>Every Madad screen in ${langs.length} languages</title>
<style>body{font:15px/1.5 system-ui;margin:24px;background:#1b1b1f;color:#ececf1}h2{font-size:15px;margin:32px 0 8px}div{display:grid;grid-template-columns:repeat(${langs.length},minmax(0,1fr));gap:16px}figure{margin:0}figcaption{font-size:13px;opacity:.75}img{max-width:100%;max-height:90vh;border:1px solid #44444c;border-radius:6px}</style>
<h1>Every Madad screen</h1><p>${drawn.length} pictures of ${lines.size} looks. Press a picture for its full size.${existsSync(join(out, "phone/index.html")) ? ' <a href="phone/index.html" style="color:inherit">The same screens on the phone</a>' : ""}</p>
${rows.join("\n")}
</html>
`);
}
