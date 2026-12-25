// A label's icon by its name in the shared icon list (contract 2.0.0-ce, "Icons and colours"). iconList.json is this
// app's copy of tokens/icons/labels.json (npm run build in tokens/ writes it): the groups, each icon's English and Urdu
// search words, and its drawing from one pinned Tabler release, drawn here on the app's own icon base
// (components/Icons SharedListIcon). A name the list doesn't have draws the label's dot, as the contract says an app
// that does not know an icon does. Projects take 30 of them (2.0.0-cd), the list's "projects".
import { createElement } from "react";
import type { IconType } from "../components/Button";
import { SharedListIcon } from "../../components/Icons";
import { t } from "../../i18n";
import list from "./iconList.json";

/** One icon of the shared list: its name, and the words the pickers find it by. */
export type LabelIconEntry = { name: string; en: readonly string[]; ur: readonly string[] };
export type LabelIconGroup = { name: string; icons: readonly LabelIconEntry[] };
/** A drawn icon as the app's Icon takes it; a `directional` one mirrors in right to left (components/Button Icon). */
export type ListGlyph = IconType & { directional?: boolean };

type Drawing = LabelIconEntry & { paths: readonly string[]; fills?: readonly string[]; directional?: boolean };

/** The shared list's groups in the pickers' order (Status, Work, People…). */
export const ICON_GROUPS: readonly LabelIconGroup[] = list.groups.map((g) => ({ name: g.name, icons: g.icons.map(({ name, en, ur }) => ({ name, en, ur })) }));

/** The 30 icons a project may take (contract 2.0.0-cd), in the Projects picker's order. */
export const PROJECT_ICONS: readonly string[] = list.projects;

/** Each icon's glyph, made once from its drawing in the list. */
const KNOWN: ReadonlyMap<string, ListGlyph> = new Map(
  (list.groups.flatMap((g) => g.icons) as Drawing[]).map((icon) => {
    const glyph = Object.assign((props: { className?: string }) => createElement(SharedListIcon, { ...props, paths: icon.paths, fills: icon.fills }), {
      displayName: `ListIcon(${icon.name})`,
      directional: icon.directional === true,
    });
    return [icon.name, glyph] as const;
  }),
);

/** The drawing for a label's icon name, or null for its dot (no icon, or one this app doesn't know). */
export function labelIcon(name: string | null | undefined): ListGlyph | null {
  return (name && KNOWN.get(name)) || null;
}

/** A project's icon: one of its 30, or null for its initials (no icon, or a name projects don't take). */
export function projectIcon(name: string | null | undefined): ListGlyph | null {
  return name && PROJECT_ICONS.includes(name) ? labelIcon(name) : null;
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
