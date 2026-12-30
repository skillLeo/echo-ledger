// The person's storage in the app (contract 2.0.0-al, STO-C): sizes in words, which banner a level gets, the warning
// closed for a day, Get more storage or Upgrade, and how long a recording has waited on this computer. Plain rules:
// the server's answer decides the level, the sizes and the days; nothing here knows a plan's size or a level's percent.
// The phone keeps the same rules (mobile StorageRules.kt) and the core the same sizes (src-tauri/src/storage.rs).
import { useEffect, useState, useSyncExternalStore } from "react";
import { api, listenTo, type AppStatus, type FreeUp, type FreeUpItem, type StorageHeld, type StorageInfo, type StorageLevel, type StorageSpace } from "./ipc";
import { fileSize } from "./format";
import { wordsIn, type Lang } from "../i18n";

export const MB = 1024 * 1024;
export const GB = 1024 * MB;
export const DAY_MS = 24 * 60 * 60 * 1000;

/** Old audio's choices in the Free up space sheet, in days; 30 is chosen first (as on the phone). */
export const OLD_AUDIO_DAYS = [30, 60, 90, 180, 365] as const;
export const OLD_AUDIO_DEFAULT = 30;

/** A size as every app writes it ("1.8 GB", "2 GB", "512 MB", "31.5 MB"): lib/format's fileSize itself. */
export const sizeText = fileSize;

const LEVELS: readonly StorageLevel[] = ["ok", "notice", "warning", "urgent", "full"];

/** A level the app knows; anything else ("refused" is an Activity item's, not the storage's) reads as ok. */
export function levelOf(space: Pick<StorageSpace, "level"> | null | undefined): StorageLevel {
  const level = space?.level as StorageLevel | undefined;
  return level && LEVELS.includes(level) ? level : "ok";
}
const rank = (level: StorageLevel) => LEVELS.indexOf(level);

/** Unlimited storage: no total, so no banner, no bar and no level. */
export const unlimited = (space: Pick<StorageSpace, "total_bytes"> | null | undefined): boolean => !!space && space.total_bytes === null;

export type StorageBanner = "warning" | "urgent" | "full";
/** The warning the person closed: at which level, and when (ms). */
export interface ClosedBanner {
  level: StorageLevel;
  at: number;
}

/**
 * The banner for the storage now: none below warning, with Unlimited storage, or on a server without storage; warning
 * (closable: gone for 24 hours once closed, back at once when the level rises above the one closed, or when the clock
 * went back); urgent and full can't be closed.
 */
export function storageBanner(space: StorageSpace | null | undefined, closed: ClosedBanner | null, now: number = Date.now()): StorageBanner | null {
  if (!space || unlimited(space)) return null;
  const level = levelOf(space);
  if (level === "full") return "full";
  if (level === "urgent") return "urgent";
  if (level !== "warning") return null;
  const hidden = !!closed && rank(closed.level) >= rank(level) && now - closed.at >= 0 && now - closed.at < DAY_MS;
  return hidden ? null : "warning";
}

export const closable = (banner: StorageBanner | null): boolean => banner === "warning";

const CLOSED_KEY = "echoledger-storage-banner-closed";

/** The warning closed last (kept on this computer, so a restart doesn't bring it back within the day). */
export function closedBanner(): ClosedBanner | null {
  try {
    const saved = JSON.parse(window.localStorage.getItem(CLOSED_KEY) ?? "null") as Partial<ClosedBanner> | null;
    if (!saved || typeof saved.at !== "number" || !LEVELS.includes(saved.level as StorageLevel)) return null;
    return { level: saved.level as StorageLevel, at: saved.at };
  } catch {
    return null;
  }
}

export function closeBanner(level: StorageLevel, now: number = Date.now()): ClosedBanner {
  const closed = { level, at: now };
  try {
    window.localStorage.setItem(CLOSED_KEY, JSON.stringify(closed));
  } catch {
    // Not kept: it stays closed until the window is drawn again.
  }
  return closed;
}

/** The banner's sentence: the sizes in it are the server's, in GB or MB. */
export function bannerText(banner: StorageBanner, space: StorageSpace, lang?: Lang): string {
  const { t } = wordsIn(lang);
  if (banner === "full") {
    // The safety net off (0 days): calls aren't recorded while the storage is full, so none stays here.
    return safetyNetOff(space) ? t("Storage full: new calls aren't recorded until there's space.")
      : t("Storage full: new recordings can't be saved to your account. They stay on this computer.");
  }
  return t("Storage almost full: :used of :total. New recordings won't be saved to your account when it's full.", {
    used: sizeText(space.used_bytes), total: sizeText(space.total_bytes ?? 0),
  });
}

/** Get more storage when the plan takes storage add-ons, else Upgrade (both open the plans). */
export function getMoreLabel(space: Pick<StorageSpace, "addons_allowed"> | null | undefined, lang?: Lang): string {
  const { t } = wordsIn(lang);
  return space?.addons_allowed ? t("Get more storage") : t("Upgrade");
}

/** "1.8 GB of 2 GB used", or "1.8 GB used" with Unlimited storage. */
export function usedLine(space: StorageSpace, lang?: Lang): string {
  const { t } = wordsIn(lang);
  return space.total_bytes === null
    ? t(":used used", { used: sizeText(space.used_bytes) })
    : t(":used of :total used", { used: sizeText(space.used_bytes), total: sizeText(space.total_bytes) });
}

/** "about 14 hours of calls left", "less than an hour of calls left"; null with Unlimited storage or no answer. */
export function hoursLeftLine(space: StorageSpace, lang?: Lang): string | null {
  const { t, tc } = wordsIn(lang);
  if (space.total_bytes === null || space.hours_left === null || !Number.isFinite(space.hours_left)) return null;
  const hours = Math.max(0, Math.floor(space.hours_left));
  if (hours === 0) return levelOf(space) === "full" ? null : t("less than an hour of calls left");
  return tc("about :count hour of calls left|about :count hours of calls left", hours, { count: hours.toLocaleString("en-US") });
}

/** "You've used 80% of your storage" from notice up (the server's own percent, rounded down); null below. */
export function usedPercentLine(space: StorageSpace, lang?: Lang): string | null {
  if (space.total_bytes === null || space.percent === null || rank(levelOf(space)) < rank("notice")) return null;
  // As the phone says it: the server's percent to one decimal, then down to a whole number (89.96 is 90).
  const percent = Math.min(100, Math.floor(Math.round(space.percent * 10) / 10));
  return wordsIn(lang).t("You've used :percent% of your storage", { percent });
}

/** How full the bar is, 0–1 (none with Unlimited storage). */
export function fillOf(space: StorageSpace): number | null {
  if (!space.total_bytes) return space.total_bytes === null ? null : 1;
  return Math.min(1, Math.max(0, space.used_bytes / space.total_bytes));
}

/** The bar's tone: the level's colour from warning up. */
export function toneOf(space: StorageSpace): "" | "warn" | "full" {
  const level = levelOf(space);
  return level === "urgent" || level === "full" ? "full" : level === "warning" ? "warn" : "";
}

/** How long the plan keeps a recording: "1 year", "2 years", "30 days". */
export function keptTime(days: number, lang?: Lang): string {
  const { tc } = wordsIn(lang);
  if (days >= 365 && days % 365 === 0) return tc(":count year|:count years", days / 365);
  return tc(":count day|:count days", days);
}

/** "kept 30 days"; nothing deleted (null, or 0 from GET /api/storage): "kept forever". */
export function keptLine(days: number | null, lang?: Lang): string {
  const { t } = wordsIn(lang);
  return days !== null && days > 0 ? t("kept :time", { time: keptTime(days, lang) }) : t("kept forever");
}

export type StorageSummary = { text: string; tone: "" | "warn" | "full" };

/**
 * Settings' Storage row, under its name: "1.2 GB of 10 GB used · kept 30 days" (Unlimited: "1.2 GB used · kept 30 days"),
 * the person's own Keep recordings for ("kept forever" when nothing is deleted), amber at warning and urgent, red when full. From a server without storage, today's size of the recordings; null until
 * something is known.
 */
export function storageSummary(space: StorageSpace | null | undefined, info: Pick<StorageInfo, "recordings_bytes" | "retention_days"> | null | undefined, lang?: Lang): StorageSummary | null {
  if (space === undefined) return null;
  if (space === null) return info ? { text: fileSize(info.recordings_bytes), tone: "" } : null;
  const used = usedLine(space, lang);
  const level = unlimited(space) ? "ok" : levelOf(space);
  // The person's own days (2.0.0-ao); from an older server, GET /api/storage's.
  const days = space.retention_days !== undefined ? space.retention_days : info ? info.retention_days : undefined;
  return {
    text: days !== undefined ? `${used} · ${keptLine(days, lang)}` : used,
    tone: level === "full" ? "full" : level === "warning" || level === "urgent" ? "warn" : "",
  };
}

/** The plan keeps no recording here while the storage is full (`full_device_days` 0): calls aren't recorded then. */
export const safetyNetOff = (space: Pick<StorageSpace, "full_device_days">): boolean => Math.floor(space.full_device_days) <= 0;

/** The safety net in words: how long a recording waits on this computer while the storage is full (0 days: it's off). */
export function safetyNetLine(space: Pick<StorageSpace, "full_device_days">, lang?: Lang): string {
  const { t, tc } = wordsIn(lang);
  const days = Math.max(0, Math.floor(space.full_device_days));
  return days > 0
    ? tc("When storage is full, new recordings stay on this computer for up to :count day and upload once there's space.|When storage is full, new recordings stay on this computer for up to :count days and upload once there's space.", days)
    : t("When storage is full, new calls aren't recorded until there's space.");
}

/** "2 recordings · 140 MB" waiting on this computer. */
export function heldLine(held: StorageHeld, lang?: Lang): string {
  return wordsIn(lang).tc(":count recording · :size|:count recordings · :size", held.count, { size: sizeText(held.bytes) });
}

/**
 * Held longer than the plan's `full_device_days`: the row asks the person to free up space (it is never deleted by
 * itself). 0 days: it waits until there's space and is never asked about.
 */
export function heldTooLong(storageFullAt: string | null | undefined, fullDeviceDays: number | null | undefined, now: number = Date.now()): boolean {
  if (!storageFullAt || !fullDeviceDays || fullDeviceDays <= 0) return false;
  const at = Date.parse(storageFullAt);
  return Number.isFinite(at) && now - at > fullDeviceDays * DAY_MS;
}

/** A held recording's line in the Library. */
export function heldRowLine(storageFullAt: string | null | undefined, fullDeviceDays: number | null | undefined, lang?: Lang, now: number = Date.now()): string {
  const { t } = wordsIn(lang);
  return heldTooLong(storageFullAt, fullDeviceDays, now) ? t("Storage still full. Free up space to upload it.") : t("On this computer only · storage full");
}

/** An Activity item about the storage (`storage_alert`, contract 2.0.0-al): it opens Settings › Storage. */
export const opensStorage = (item: { kind?: string | null }): boolean => item.kind === "storage_alert";

export type FreeUpChoice = "old_audio" | "large_imports" | "empty_trash";
export const FREE_UP_CHOICES: readonly FreeUpChoice[] = ["old_audio", "large_imports", "empty_trash"];

/** The chosen items that have something, in two sums: `now` is free at once (the Trash emptied), `later` moves to the
 *  Trash and is free only once that is emptied (audio). */
export function chosenSpace(preview: Pick<FreeUp, "items"> | null | undefined, chosen: ReadonlySet<FreeUpChoice>): { now: number; later: number } {
  const space = { now: 0, later: 0 };
  for (const c of FREE_UP_CHOICES) {
    const item = preview?.items[c];
    if (item && chosen.has(c) && item.count > 0) space[item.frees_now ? "now" : "later"] += item.bytes;
  }
  return space;
}

/** All that is chosen, whenever its space comes back. */
export function chosenBytes(preview: Pick<FreeUp, "items"> | null | undefined, chosen: ReadonlySet<FreeUpChoice>): number {
  const { now, later } = chosenSpace(preview, chosen);
  return now + later;
}

/** What the button does: "Free 30 MB" only for space that is free after the press, "Move 1.4 GB to Trash" for audio. */
export function freeUpLabel({ now, later }: { now: number; later: number }, lang?: Lang): string {
  const { t } = wordsIn(lang);
  if (now > 0) return t("Free :size", { size: sizeText(now) });
  return later > 0 ? t("Move :size to Trash", { size: sizeText(later) }) : t("Free up");
}

/** Nothing any choice could free. */
export const nothingToFree = (preview: Pick<FreeUp, "items"> | null | undefined): boolean =>
  !!preview && FREE_UP_CHOICES.every((c) => preview.items[c].count === 0);

/** One choice's line: "12 recordings · 1.1 GB" ("items" for the Trash, which holds more than recordings). */
export function choiceLine(choice: FreeUpChoice, item: FreeUpItem, lang?: Lang): string {
  const { t, tc } = wordsIn(lang);
  if (item.count === 0) return t("Nothing to free");
  return choice === "empty_trash"
    ? tc(":count item · :size|:count items · :size", item.count, { size: sizeText(item.bytes) })
    : tc(":count recording · :size|:count recordings · :size", item.count, { size: sizeText(item.bytes) });
}

/** The request for the chosen items (only the chosen ones are sent; the large files' size is the server's default). */
export function freeUpRequest(chosen: ReadonlySet<FreeUpChoice>, days: number, preview: boolean) {
  return {
    preview,
    old_audio_days: chosen.has("old_audio") ? days : null,
    large_imports: chosen.has("large_imports"),
    empty_trash: chosen.has("empty_trash"),
  };
}

/** The request that previews every choice at once (the sheet shows each one's count and size). */
export const previewAll = (days: number) => freeUpRequest(new Set(FREE_UP_CHOICES), days, true);

/** What the toast says once space is freed: "1.4 GB freed", or that it comes back when the Trash is emptied. */
export function freedText(done: FreeUp, chosen: ReadonlySet<FreeUpChoice>, lang?: Lang): string {
  const { t } = wordsIn(lang);
  const { now, later } = chosenSpace(done, chosen);
  if (now > 0 && later === 0) return t(":size freed", { size: sizeText(now) });
  if (now === 0 && later > 0) return t("Audio moved to the Trash. :size comes back when the Trash is emptied.", { size: sizeText(later) });
  if (now > 0) return t(":size freed. :more comes back when the Trash is emptied.", { size: sizeText(now), more: sizeText(later) });
  return t("Nothing was freed");
}

const FULL_SHEET_KEY = "echoledger-storage-full-sheet";
/** The day as this computer says it ("2026-12-14"): the full sheet shows once on each. */
const dayOf = (now: Date) => `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, "0")}-${String(now.getDate()).padStart(2, "0")}`;

/** The "Storage full" sheet shows (once a day, as on the phone): the storage full, not Unlimited, not shown yet today. */
export function fullSheetDue(space: StorageSpace | null | undefined, now: Date = new Date()): boolean {
  if (!space || unlimited(space) || levelOf(space) !== "full") return false;
  try {
    return window.localStorage.getItem(FULL_SHEET_KEY) !== dayOf(now);
  } catch {
    return true;
  }
}

/** The full sheet was shown today: not again until tomorrow (kept on this computer across restarts). */
export function noteFullSheet(now: Date = new Date()): void {
  try {
    window.localStorage.setItem(FULL_SHEET_KEY, dayOf(now));
  } catch {
    // Not kept: it may show once more after a restart.
  }
}

/** Signed out, or another account: the warning closed and the full sheet's day were the other account's. */
export function forgetStorageMemory(): void {
  try {
    window.localStorage.removeItem(CLOSED_KEY);
    window.localStorage.removeItem(FULL_SHEET_KEY);
  } catch {
    // Nothing kept.
  }
}

/** The pill's words (the pill speaks English, as its other lines do): the storage while recording, and a call refused. */
export const PILL_STORAGE: Readonly<Record<"urgent" | "full", string>> = { urgent: "Storage almost full", full: "Storage full" };
export const PILL_NOT_RECORDED = "Not recorded · storage full";

// What the main window's status said last (MainApp notes it): read by the rows that only need the plan's days, without a
// command or a listener of their own.
let known: StorageSpace | null = null;
const knownListeners = new Set<() => void>();

/** The main window's status said this storage (MainApp, on each status). */
export function noteStorage(space: StorageSpace | null | undefined): void {
  const next = space ?? null;
  if (next === known) return;
  known = next;
  knownListeners.forEach((l) => l());
}

/** The storage the main window's status said last (null before, or from a server without it). */
export function useKnownStorage(): StorageSpace | null {
  return useSyncExternalStore((l) => {
    knownListeners.add(l);
    return () => knownListeners.delete(l);
  }, () => known);
}

const changedListeners = new Set<() => void>();
/** The storage changed here (Keep recordings for saved): every view of it reads it again. */
export function storageChanged(): void {
  changedListeners.forEach((l) => l());
}
function useStorageChanges(): number {
  const [seq, setSeq] = useState(0);
  useEffect(() => {
    const bump = () => setSeq((n) => n + 1);
    changedListeners.add(bump);
    return () => void changedListeners.delete(bump);
  }, []);
  return seq;
}

/**
 * Settings › Storage: the storage read from the server now, then kept up to date with the core's status (`app:status`);
 * `undefined` until the first answer, null from a server without storage.
 */
export function useStorageSpace(): { space: StorageSpace | null | undefined; held: StorageHeld } {
  const [space, setSpace] = useState<StorageSpace | null | undefined>(undefined);
  const [held, setHeld] = useState<StorageHeld>({ count: 0, bytes: 0 });
  const changes = useStorageChanges();
  useEffect(() => {
    let live = true;
    // A status from before the storage was read says none: what was read stays.
    const take = (s: AppStatus | null | undefined) => {
      if (!live || !s) return;
      if (s.storage) setSpace(s.storage);
      if (s.storageHeld) setHeld(s.storageHeld);
    };
    api.storageSpace().then((s) => live && setSpace(s ?? null), () => live && setSpace((was) => was ?? null));
    api.status().then(take, () => undefined);
    const stop = listenTo("app:status", take);
    return () => {
      live = false;
      void stop.then((un) => un());
    };
  }, [changes]);
  return { space, held };
}

/** Settings' Storage row's line (storageSummary), kept up to date as useStorageSpace is; the retention from the core. */
export function useStorageSummary(lang?: Lang): StorageSummary | null {
  const { space } = useStorageSpace();
  const [info, setInfo] = useState<StorageInfo | null>(null);
  const changes = useStorageChanges();
  useEffect(() => {
    let live = true;
    api.storage().then((i) => live && setInfo(i ?? null), () => undefined);
    return () => {
      live = false;
    };
  }, [changes]);
  return storageSummary(space, info, lang);
}

// Free up space opens from the banner, Settings › Storage and a held recording's row: one sheet for the window
// (FreeUpHost in MainApp), asked for from anywhere, as the upgrade sheet is.
let freeUpSeq = 0;
let freeUpOpen = 0;
const freeUpListeners = new Set<() => void>();

/** Opens the Free up space sheet. */
export function openFreeUp(): void {
  freeUpOpen = ++freeUpSeq;
  freeUpListeners.forEach((l) => l());
}

export function closeFreeUp(): void {
  freeUpOpen = 0;
  freeUpListeners.forEach((l) => l());
}

/** The sheet's request now: 0 when closed, else a new number each time it is asked for. */
export function useFreeUpRequest(): number {
  return useSyncExternalStore((l) => {
    freeUpListeners.add(l);
    return () => freeUpListeners.delete(l);
  }, () => freeUpOpen);
}
