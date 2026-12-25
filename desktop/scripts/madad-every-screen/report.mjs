// The list: every mistake once, with the looks it was seen in, sorted by whose folder it is.
import { writeFile } from "node:fs/promises";
import { join } from "node:path";
import { OWNERS, PAGE_OWNERS } from "./looks.mjs";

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
  await writeFile(join(out, "list.md"), lines.join("\n"));
  await writeFile(join(out, "list.json"), JSON.stringify(sorted.map((one) => ({ ...one, looks: Object.fromEntries(one.looks) })), null, 2));
  return sorted;
}
