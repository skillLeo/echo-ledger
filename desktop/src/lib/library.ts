// Library search, sorting and date grouping (pure; unit-tested).
import type { LibraryItem } from "./ipc";

export type SortKey = "newest" | "oldest" | "longest" | "shortest" | "title" | "opened";

/** Sort by (Phase 1C), in the toolbar menu's order. */
export const SORT_LABELS: Record<SortKey, string> = {
  newest: "Newest",
  oldest: "Oldest",
  longest: "Longest",
  shortest: "Shortest",
  title: "Name A–Z",
  opened: "Recently opened",
};

/** A recording's name wherever it shows (D-031): its title, or "Recording" when it has none. The Library's list and
 * table, the recording page's heading and its rename button, menus, search results and Home all read it from here.
 * Name A–Z still puts untitled recordings first (sortItems). */
export function recordingName(title: string | null | undefined): string {
  return title?.trim() || "Recording";
}

/** Case-insensitive match against the title, transcript preview, client, device, source labels and bookmark tags. */
export function searchItems(items: LibraryItem[], query: string): LibraryItem[] {
  const q = query.trim().toLowerCase();
  if (!q) return items;
  return items.filter((i) =>
    [i.title, i.transcript?.preview, i.client?.name, i.device?.name, i.source_app_label, i.source_device_label, ...(i.tags ?? [])].some((s) => s?.toLowerCase().includes(q)),
  );
}

/** `opened`: when each recording was last opened on this computer (ms), for Recently opened; the rest follow, newest first. */
export function sortItems(items: LibraryItem[], key: SortKey, opened: Record<string, number> = {}): LibraryItem[] {
  const time = (i: LibraryItem) => (i.started_at ? Date.parse(i.started_at) || 0 : 0);
  const copy = [...items];
  switch (key) {
    case "oldest":
      return copy.sort((a, b) => time(a) - time(b));
    case "longest":
      return copy.sort((a, b) => (b.duration_ms ?? 0) - (a.duration_ms ?? 0));
    case "shortest":
      return copy.sort((a, b) => (a.duration_ms ?? Number.MAX_SAFE_INTEGER) - (b.duration_ms ?? Number.MAX_SAFE_INTEGER));
    case "opened":
      return copy.sort((a, b) => (opened[b.id] ?? 0) - (opened[a.id] ?? 0) || time(b) - time(a));
    case "title":
      return copy.sort((a, b) => (a.title ?? "").localeCompare(b.title ?? "", undefined, { sensitivity: "base" }));
    default:
      return copy.sort((a, b) => time(b) - time(a));
  }
}

export type DayGroup = "Today" | "Yesterday" | "This week" | "Earlier";

export function dayGroup(iso: string | undefined, now: Date = new Date()): DayGroup {
  const t = iso ? Date.parse(iso) : NaN;
  if (Number.isNaN(t)) return "Earlier";
  const startOfDay = (d: Date) => new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();
  const days = Math.round((startOfDay(now) - startOfDay(new Date(t))) / 86_400_000);
  if (days <= 0) return "Today";
  if (days === 1) return "Yesterday";
  if (days < 7) return "This week";
  return "Earlier";
}

/** Groups newest/oldest-sorted items under day headings; other sort orders stay one flat, unlabelled group. */
export function groupItems(items: LibraryItem[], key: SortKey, now: Date = new Date()): { label: string | null; items: LibraryItem[] }[] {
  if (key !== "newest" && key !== "oldest") return items.length ? [{ label: null, items }] : [];
  const groups: { label: string | null; items: LibraryItem[] }[] = [];
  for (const item of items) {
    const label = dayGroup(item.started_at, now);
    const last = groups[groups.length - 1];
    if (last && last.label === label) last.items.push(item);
    else groups.push({ label, items: [item] });
  }
  return groups;
}

export type ItemState = "ready" | "processing" | "failed" | "no_audio" | "audio_only";

/**
 * Kept as audio only: the server has its sound and nobody asked for its text (the × on the card after a call, Save audio
 * only), so none is being made until somebody presses Transcribe. The server says it, `facets.state` (contract 2.0.0-r), as
 * the newer Library's rowState reads it; before that its Status (2.0.0-p), and an older list only has the session's own.
 */
function isAudioOnly({ status, facets }: Pick<LibraryItem, "status" | "facets">): boolean {
  if (facets?.state) return facets.state === "audio_only";
  return facets?.status ? facets.status === "not_transcribed" : status === "audio_only";
}

export function itemState(item: Pick<LibraryItem, "status" | "transcript" | "facets">): ItemState {
  // Nothing was heard: a capture problem, not a failure to retry (since v1.1.2).
  if (item.transcript?.final_error_code === "no_audio") return "no_audio";
  if (item.status === "failed" || item.transcript?.final_status === "failed") return "failed";
  if (isAudioOnly(item)) return "audio_only";
  if (item.status === "completed" || item.transcript?.final_status === "completed") return "ready";
  return "processing";
}

/** Every bookmark tag used in the library, sorted (the tag filter's chips). */
export function libraryTags(items: LibraryItem[]): string[] {
  const tags = new Set<string>();
  for (const item of items) if (!item.deleted) for (const tag of item.tags ?? []) tags.add(tag);
  return [...tags].sort((a, b) => a.localeCompare(b, undefined, { sensitivity: "base" }));
}

/** The tag filter: `null` = everything, `"*"` = recordings with any bookmark, else recordings with that tag. */
export function filterByTag(items: LibraryItem[], tag: string | null): LibraryItem[] {
  if (tag === null) return items;
  if (tag === "*") return items.filter((i) => (i.marker_count ?? 0) > 0);
  return items.filter((i) => i.tags?.includes(tag));
}

export interface Bookmark {
  id: string;
  at_ms: number;
  tag: string | null;
  note: string | null;
}

/** The speakers' names of a recording's own answer (`speaker_names`: label → name; an empty list when nobody has one). */
export function namesOf(detail: Record<string, unknown>): Record<string, string> {
  const names = detail.speaker_names;
  return names && typeof names === "object" && !Array.isArray(names) ? (names as Record<string, string>) : {};
}

/** The version of its text that the names in a recording's own answer are for: the one the same answer calls its final transcript. */
export function namedVersion(detail: Record<string, unknown>): string | null {
  const id = (detail.transcript as { final_transcript_id?: unknown } | null | undefined)?.final_transcript_id;
  return typeof id === "string" ? id : null;
}

/**
 * The names at the voices of `shown`, out of a recording's `names` for its version `of`. Which voice is "Speaker 1" each version
 * counts for itself: in any other one only the recording's own two tracks have theirs.
 */
export function namesIn(shown: { id: string; kind: string } | null, names: Record<string, string>, of: string | null): Record<string, string> {
  const isTheirs = !shown || shown.kind === "live" || (shown.kind === "final" && (of === null || of === shown.id));
  return isTheirs ? names : Object.fromEntries(Object.entries(names).filter(([label]) => label === "Me" || label === "Client"));
}

/** The bookmarks of a session detail answer (`markers`), in time order; anything malformed is skipped. */
export function bookmarksOf(detail: Record<string, unknown>): Bookmark[] {
  const raw = Array.isArray(detail.markers) ? detail.markers : [];
  return raw
    .filter((m): m is Record<string, unknown> => typeof m === "object" && m !== null && typeof (m as Record<string, unknown>).at_ms === "number")
    .map((m) => ({
      id: typeof m.id === "string" ? m.id : String(m.at_ms),
      at_ms: m.at_ms as number,
      tag: typeof m.tag === "string" ? m.tag : null,
      note: typeof m.note === "string" ? m.note : null,
    }))
    .sort((a, b) => a.at_ms - b.at_ms);
}

/** How often the Library re-reads its recordings while one of them is uploading or being transcribed. */
export const LIVE_STATUS_MS = 5_000;

/** A session that has not changed for this long is not waited for any more (a phone that never finished its upload). */
const LIVE_STATUS_STALE_MS = 12 * 3_600_000;

const TRANSCRIBING = new Set(["pending", "submitted", "processing"]);

/**
 * True while a recording's status is still moving: it is uploading, or its transcript (or a Re-transcribe as run) is
 * being made. The Library refreshes on its own until this is false again.
 */
export function needsLiveStatus(items: readonly LibraryItem[], now: number = Date.now()): boolean {
  return items.some((i) => {
    if (i.deleted) return false;
    const changed = Date.parse(i.updated_at);
    if (Number.isFinite(changed) && now - changed > LIVE_STATUS_STALE_MS) return false;
    return i.status === "uploading" || i.status === "processing"
      || TRANSCRIBING.has(i.transcript?.final_status ?? "") || TRANSCRIBING.has(i.transcript?.alternate_status ?? "");
  });
}
