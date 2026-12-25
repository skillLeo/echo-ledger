// A label's icon by its name in the shared icon list (contract 2.0.0-ce, "Icons and colours"). iconList.json is this
// app's copy of the list: its groups, and each icon's English and Urdu search words; the drawings come with it from one
// pinned Tabler release. Until a name is drawn here, the app draws the label's dot instead, as the contract says an app
// that does not know an icon does, and the label editor leaves its icon picker out.
import type { IconType } from "../components/Button";
import { t } from "../../i18n";
import list from "./iconList.json";

/** One icon of the shared list: its name, and the words the pickers find it by. */
export type LabelIconEntry = { name: string; en: readonly string[]; ur: readonly string[] };
export type LabelIconGroup = { name: string; icons: readonly LabelIconEntry[] };

/** The shared list's groups in the pickers' order (Status, Work, People…). */
export const ICON_GROUPS: readonly LabelIconGroup[] = list.groups;

/** The icons this app can draw, by the shared list's names. */
const KNOWN: ReadonlyMap<string, IconType> = new Map();

/** The drawing for a label's icon name, or null for its dot (no icon, or one this app doesn't know). */
export function labelIcon(name: string | null | undefined): IconType | null {
  return (name && KNOWN.get(name)) || null;
}

/** A group's name in the window's language. */
export function iconGroupName(name: string): string {
  const words: Record<string, () => string> = {
    Status: () => t("Status"), Work: () => t("Work"), People: () => t("People"), "Calls & chat": () => t("Calls & chat"),
    Money: () => t("Money"), Time: () => t("Time"), Places: () => t("Places"), Files: () => t("Files"), Tech: () => t("Tech"),
    Health: () => t("Health"), Symbols: () => t("Symbols"),
  };
  return words[name]?.() ?? name;
}

const fold = (text: string) => text.toLocaleLowerCase().replace(/-/g, " ").trim();

/** Whether an icon is what a search asks for: its name, or one of its English or Urdu words, holds every word typed. */
export function iconMatches(icon: LabelIconEntry, query: string): boolean {
  const asked = fold(query).split(/\s+/).filter(Boolean);
  if (!asked.length) return true;
  const said = [icon.name, ...icon.en, ...icon.ur].map(fold).join(" | ");
  return asked.every((word) => said.includes(word));
}

/** The icons drawn here, in the list's order (the picker offers these). */
export function drawnIcons(): LabelIconEntry[] {
  return ICON_GROUPS.flatMap((g) => g.icons).filter((icon) => labelIcon(icon.name));
}

const RECENT_KEY = "echoledger-label-icons-recent";
/** How many icons "Recent" keeps. */
export const RECENT_MAX = 8;

/** The icons last given to a label on this computer, newest first (only names still drawn). */
export function recentIcons(): string[] {
  try {
    const kept = JSON.parse(window.localStorage.getItem(RECENT_KEY) ?? "[]") as unknown;
    return Array.isArray(kept) ? kept.filter((n): n is string => typeof n === "string" && !!labelIcon(n)).slice(0, RECENT_MAX) : [];
  } catch {
    return [];
  }
}

/** Puts an icon first in Recent. */
export function rememberIcon(name: string): void {
  try {
    const next = [name, ...recentIcons().filter((n) => n !== name)].slice(0, RECENT_MAX);
    window.localStorage.setItem(RECENT_KEY, JSON.stringify(next));
  } catch {
    // Recent is a help only.
  }
}
