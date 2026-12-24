// Customizing the sidebar (contract 2.0.0-cg, docs/API.md "Customizing the sidebar"): the person's layout as the server
// keeps it, and the pure steps the rail and Settings › Appearance › Sidebar make on it. The server normalizes every
// layout it sends, so this side only reads it safely, draws what this app has, and builds the next order or hidden list
// from what the person did. No components: the store (v2/shell/sidebarStore.ts) and the pages use it.

/** The person's flag (`ui_flags`). Off: no `sidebar` in the config, both routes `404 not_found`, the rail as before. */
export const SIDEBAR_FLAG = "sidebar_custom";

/** The items the server knows now, in the default order (docs/API.md "The items"). A later server may add more. */
export const SIDEBAR_IDS = ["record", "library", "projects", "live", "coach", "ask", "activity", "help", "settings", "account"] as const;
export type SidebarId = (typeof SIDEBAR_IDS)[number];

/** Never hidden and never moved: Record first, Settings and the account last. */
export const LOCKED_IDS: readonly string[] = ["record", "settings", "account"];
export const isLocked = (id: string) => LOCKED_IDS.includes(id);

/** What Reset sidebar to default goes back to (the answer's `default`). */
export type SidebarDefault = { order: string[]; hidden: string[]; names: boolean; phone_tabs: string[] };

/** `GET /api/settings/sidebar` and every `PUT`'s answer. */
export type SidebarLayout = {
  order: string[];
  hidden: string[];
  /** Show names under icons; false: icons only, a name on hover. */
  names: boolean;
  seen: string[];
  /** Items to mark with a "New" dot once (added since the person last saw the list). */
  new: string[];
  phone_tabs: string[];
  is_default: boolean;
  version: number;
  updated_at: string | null;
  default: SidebarDefault;
};

/** One `PUT`: any of these, or `{reset: true}`. */
export type SidebarChange = { order?: string[]; hidden?: string[]; names?: boolean; seen?: string[]; reset?: true };

const ids = (raw: unknown): string[] | null => (Array.isArray(raw) ? raw.filter((id): id is string => typeof id === "string" && id.length > 0) : null);
const unique = (list: readonly string[]) => [...new Set(list)];

/** The rail's default when the server's answer has none (an older answer kept on this computer). */
const DEFAULT_ORDER: string[] = [...SIDEBAR_IDS];

/**
 * An answer read safely: a field of the wrong type takes the default's value, ids that aren't strings are dropped, and
 * Record, Settings and the account are put back at their ends (the server already did; a kept copy may be older). No
 * order at all: not a layout (null), and the rail stays as it was.
 */
export function parseLayout(raw: unknown): SidebarLayout | null {
  if (!raw || typeof raw !== "object") return null;
  const r = raw as Record<string, unknown>;
  const order = ids(r.order);
  if (!order) return null;
  const d = (r.default && typeof r.default === "object" ? r.default : {}) as Record<string, unknown>;
  const fallback: SidebarDefault = {
    order: ids(d.order) ?? DEFAULT_ORDER, hidden: ids(d.hidden) ?? [], names: typeof d.names === "boolean" ? d.names : true,
    phone_tabs: ids(d.phone_tabs) ?? ["library", "projects", "live", "ask"],
  };
  const middle = unique(order).filter((id) => !isLocked(id));
  return {
    order: ["record", ...middle, "settings", "account"],
    hidden: unique(ids(r.hidden) ?? []).filter((id) => !isLocked(id)),
    names: typeof r.names === "boolean" ? r.names : fallback.names,
    seen: unique(ids(r.seen) ?? []),
    new: unique(ids(r.new) ?? []).filter((id) => !isLocked(id)),
    phone_tabs: ids(r.phone_tabs) ?? fallback.phone_tabs,
    is_default: r.is_default === true,
    version: typeof r.version === "number" && Number.isFinite(r.version) ? r.version : 0,
    updated_at: typeof r.updated_at === "string" ? r.updated_at : null,
    default: fallback,
  };
}

/**
 * The items between Record and Settings that this app draws, in the person's order: `available` are the ones it has
 * now (Coach only with Live Assist, Help not in a short window). An id the app doesn't know is skipped; an item the
 * app has that the answer doesn't list (a newer app than the server) comes after the item before it in `available`.
 */
export function middleItems<T extends string>(layout: Pick<SidebarLayout, "order">, available: readonly T[]): T[] {
  const listed = layout.order.filter((id): id is T => (available as readonly string[]).includes(id));
  const out = [...listed];
  available.forEach((id, i) => {
    if (out.includes(id)) return;
    const before = available.slice(0, i).reverse().find((b) => out.includes(b));
    out.splice(before === undefined ? 0 : out.indexOf(before) + 1, 0, id);
  });
  return out;
}

/** The middle items split into those shown in the rail and those hidden (in More), each in the person's order. */
export function railSplit<T extends string>(layout: Pick<SidebarLayout, "order" | "hidden">, available: readonly T[]): { shown: T[]; hidden: T[] } {
  const all = middleItems(layout, available);
  return { shown: all.filter((id) => !layout.hidden.includes(id)), hidden: all.filter((id) => layout.hidden.includes(id)) };
}

/**
 * The whole order once the items this app draws are in `drawn`'s order: each keeps a place one of them had, so the
 * items this app doesn't draw (Coach without Live Assist, one a newer server added) stay where they were.
 */
export function withDrawnOrder(order: readonly string[], drawn: readonly string[]): string[] {
  const slots = order.map((id, i) => (drawn.includes(id) ? i : -1)).filter((i) => i >= 0);
  const out = [...order];
  slots.forEach((slot, n) => { out[slot] = drawn[n]; });
  return out;
}

/** `drawn` with `id` moved `by` places (−1 up, +1 down), never past either end; unchanged when it can't move. */
export function movedBy(drawn: readonly string[], id: string, by: number): string[] {
  const at = drawn.indexOf(id);
  if (at < 0) return [...drawn];
  return movedTo(drawn, id, Math.max(0, Math.min(drawn.length - 1, at + by)));
}

/** `drawn` with `id` at `index` (counted in the list without it). */
export function movedTo(drawn: readonly string[], id: string, index: number): string[] {
  if (!drawn.includes(id)) return [...drawn];
  const rest = drawn.filter((d) => d !== id);
  rest.splice(Math.max(0, Math.min(rest.length, index)), 0, id);
  return rest;
}

/** The hidden list with `id` shown again, or hidden; a locked item is never hidden. */
export function toggledHidden(hidden: readonly string[], id: string): string[] {
  if (isLocked(id)) return [...hidden];
  return hidden.includes(id) ? hidden.filter((h) => h !== id) : [...hidden, id];
}

/** The layout with a change made here, before the server answers (or while it can't be reached). */
export function applyChange(layout: SidebarLayout, change: SidebarChange): SidebarLayout {
  if (change.reset) {
    return { ...layout, order: [...layout.default.order], hidden: [...layout.default.hidden], names: layout.default.names, is_default: true };
  }
  const next: SidebarLayout = {
    ...layout,
    ...(change.order ? { order: change.order } : {}),
    ...(change.hidden ? { hidden: change.hidden.filter((id) => !isLocked(id)) } : {}),
    ...(change.names !== undefined ? { names: change.names } : {}),
  };
  if (change.seen) {
    next.seen = unique([...layout.seen, ...change.seen]);
    next.new = layout.new.filter((id) => !change.seen!.includes(id));
  }
  next.is_default = sameList(next.order, layout.default.order) && sameList([...next.hidden].sort(), [...layout.default.hidden].sort()) && next.names === layout.default.names;
  return next;
}

const sameList = (a: readonly string[], b: readonly string[]) => a.length === b.length && a.every((id, i) => id === b[i]);
export const sameOrder = sameList;
