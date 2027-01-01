// The top of the v2 Library list, as today's Library has it (views/main/LibraryQueue.tsx, the same hook and commands):
// recordings waiting for Keep / Discard behind one line "2 calls waiting · Review", files being imported with Cancel,
// uploads that need the person with Retry / Discard, recordings waiting for another account, and uploads the server is
// still checking. What is on its way or stopped there stands in the list's own headings and rows (WayRow.tsx): no box, so
// a file is a row of the Library from its first second. Every line is in the window's language
// (desktop Urdu, D1b): its own words through t() and tc(), lib's (the waiting line, the titles, the import's progress,
// the call choice's buttons) from their helpers in the same language, and the hook's (useLibraryQueue: its questions,
// its notices, the language question) in the window's language, as the v2 Library asks it.
import { Fragment, useEffect, useId, useMemo, useRef, useState, type ReactNode } from "react";
import type { LibraryItem, PendingItem, UploadItem, ViewsSummary } from "../../lib/ipc";
import type { NoticeTarget } from "../../lib/notice";
import { MAIN_LANGUAGES, MORE_LANGUAGES, menuLabel } from "../../lib/languages";
import { formatDuration, formatWhen, sourceAppLabel, whenParts } from "../../lib/format";
import { claimTitle, heldLine, pendingTitle, queueSource, someoneElsesLine, waitingLine, waitingSummary } from "../../lib/pending";
import { stoppedLine } from "../../lib/progress";
import { importingDone, importReady, useImporting, useImportsSent } from "../../lib/importing";
import { landed, useTakenOut } from "../../lib/uploadsNow";
import type { LibraryQueueState } from "../../views/main/LibraryQueue";
import { Banner, Button, Card, Dialog, Icons, List, ListRow, TextField } from "../components";
import { Menu, type MenuItem } from "../components/Menu";
import { SourceAvatar } from "./SourceAvatar";
import { FileRow, TryAgain, WayAct, WayRow } from "./WayRow";
import { rowDuration, rowState, wayOf } from "./model";
import { CALL_WORDS } from "../../lib/callChoice";
import { heldRowLine, heldTooLong, openFreeUp, useKnownStorage } from "../../lib/storage";
import "../storage/storage.css";
import { isRtl, lineDir, t, tc, useLanguage } from "../../i18n";

const MAX_TITLE_CHARS = 200;

/**
 * A waiting call's line: its app, when, how long, then what else it has (a project, its first words), joined by dots. In
 * Urdu the pieces read right to left from the first, each in its own isolate (a Latin app name and a number would
 * otherwise run together left to right), and its first words stand on a line of their own, cut at their own end: at the
 * end of a right-to-left line the dots ate the beginning of English words. English as always.
 */
function meta(item: PendingItem, startedAt: string, durationMs: number, ...extra: (string | null | undefined)[]): ReactNode {
  // Its Source as its title names it (one name per row, REC-02).
  const parts = [queueSource(item), formatWhen(startedAt), formatDuration(durationMs) || "0:00", ...extra].filter((p): p is string => !!p);
  return pieces(parts, item.firstLine ? parts.lastIndexOf(item.firstLine) : -1);
}
/** Pieces joined by dots, as above; the one at `words` on a line of its own in Urdu. */
function pieces(parts: readonly string[], words = -1): ReactNode {
  if (!isRtl()) return parts.join(" · ");
  return <span dir="rtl">{parts.map((part, i) => (i === words
    ? <Fragment key={i}>{" "}<bdi className="el-queue-words">{part}</bdi></Fragment>
    : <Fragment key={i}>{i > 0 && " · "}<bdi>{part}</bdi></Fragment>))}</span>;
}
/** An upload that stands still, before why: a recording made here says its app and its length, so the person knows which one it is. */
const upload = (item: UploadItem, why: string): ReactNode => pieces([...(item.imported ? [] : [queueSource(item), rowDuration(item.durationMs)]), why].filter(Boolean));
/**
 * How many lines a row's line may take: in Urdu two, so a long one (its first words) wraps before it is cut and its
 * start (the app and when) is never the part lost; one in English, as always.
 */
const metaLines = (): 1 | 2 => (isRtl() ? 2 : 1);

const avatar = (item: { sourceApp: string }) => <SourceAvatar size="sm" item={{ source_app: item.sourceApp, source_app_label: sourceAppLabel(item.sourceApp), source_device: undefined }} />;

/**
 * The claim row's line: the days its recordings were made, oldest first ("21 Dec · Yesterday · Today"); more than four
 * days, the first and the last ("2 Dec – Today"). In Urdu each day in its own isolate, read right to left.
 */
function claimDays(items: readonly UploadItem[]): ReactNode {
  const days: string[] = [];
  for (const item of [...items].sort((a, b) => Date.parse(a.startedAt) - Date.parse(b.startedAt))) {
    const day = whenParts(item.startedAt)?.day;
    if (day && !days.includes(day)) days.push(day);
  }
  const [parts, between] = days.length > 4 ? [[days[0], days[days.length - 1]], " – "] : [days, " · "];
  if (!isRtl()) return parts.join(between);
  return <span dir="rtl">{parts.map((part, i) => <Fragment key={i}>{i > 0 && between}<bdi>{part}</bdi></Fragment>)}</span>;
}

/**
 * The groups of recordings waiting for another account the list shows: the claim row's (shown, or hidden by Keep
 * waiting for this sign-in) are its own, not a group's.
 */
export function heldGroups(q: LibraryQueueState): [string, UploadItem[]][] {
  if (!q.claim) return q.held;
  const claimed = new Set(q.claim.items.map((i) => i.id));
  return q.held.map(([account, items]): [string, UploadItem[]] => [account, items.filter((i) => !claimed.has(i.id))]).filter(([, items]) => items.length > 0);
}

/** The claim row while it shows: none, or hidden by Keep waiting until the next sign-in. */
export const claimShown = (q: LibraryQueueState) => (q.claim && !q.claim.hidden ? q.claim : null);

/** How many recordings Needs you lists from the queue: the calls waiting, the uploads that need you, those waiting for
 * another account, and the claim row's. */
export function queueNeedsCount(q: LibraryQueueState): number {
  return q.pending.length + q.failed.length + heldGroups(q).reduce((n, [, list]) => n + list.length, 0) + (claimShown(q)?.items.length ?? 0);
}

/** Review requests already answered: a list that mounts again (after Trash, a selection, another page) keeps the
 * request it was given, and must not open again for it. */
const answered = new WeakSet<object>();

/**
 * What the queue shows with its own Review (the waiting calls, the uploads that need you), or null until both lists have
 * answered once: the Library's needs button leaves these to it, so there is one Review for each thing, and waits.
 */
export function queueCovers(q: LibraryQueueState): { waiting: boolean; failed: boolean } | null {
  return q.loaded ? { waiting: q.pending.length > 0, failed: q.failed.length > 0 } : null;
}

/**
 * The queue as a project's page shows it: only what is on its way into this project (imports with their percent,
 * uploads being checked, recordings kept here for full storage), never the Library's waiting calls or claim row.
 */
export function queueFor(q: LibraryQueueState, projectId: string): LibraryQueueState {
  const mine = (u: UploadItem) => u.clientId === projectId;
  return {
    ...q, pending: [], own: [], held: [], claim: null, failed: q.failed.filter(mine), verifying: q.verifying.filter(mine), importing: q.importing.filter(mine),
    storageFull: q.storageFull.filter(mine), uploads: q.uploads.filter(mine), landing: q.landing.filter(mine),
  };
}

/**
 * The imported files the queue shows, in its order: on their way, or stopped there. Those that are through stand first,
 * until the list of recordings has them (`listed`: it says more than the queue by now).
 */
export function filesOf(q: Pick<LibraryQueueState, "uploads" | "importing" | "verifying" | "failed" | "landing">, listed?: ReadonlySet<string>): { item: UploadItem; land: boolean }[] {
  const here = new Set([...q.importing, ...q.verifying, ...q.failed].filter((u) => u.imported).map((u) => u.id));
  return [
    ...(q.landing ?? []).filter((u) => !here.has(u.id)).map((item) => ({ item, land: true })),
    ...q.uploads.filter((u) => here.has(u.id)).map((item) => ({ item, land: false })),
  ].filter(({ item }) => !item.sessionId || !listed?.has(item.sessionId));
}

/** A file of the group Importing that the server has already: its recording, drawn by the page as a row of its list. */
export type Coming = { id: string; row: ReactNode };

/** How long a file that became ready shows it where it stood, before it goes to its day: the eye reads its new name first. */
export const READY_MS = 1_200;

/**
 * The files this computer brought in that the server has and that aren't ready yet, in the order they went up: they stand
 * in the group Importing until they are. One that becomes ready there says so in its place (its circle fills, its name
 * comes) and goes to its day a moment later; one that stopped, or was ready all along, is its day's at once. None comes
 * back, whatever is done with it later.
 */
export function useComing(items: readonly LibraryItem[] | null, summaryFor: (item: LibraryItem) => ViewsSummary | null | undefined): readonly LibraryItem[] {
  const ids = useImporting();
  const sent = useImportsSent();
  /** Those this page showed on their way, by the last drawing. */
  const seen = useRef<ReadonlySet<string>>(new Set());
  const found = useMemo(() => {
    const coming: LibraryItem[] = [];
    const ready: string[] = [];
    const done: string[] = [];
    const byId = new Map(ids.length ? (items ?? []).map((i) => [i.id, i]) : []);
    for (const id of ids) {
      const item = byId.get(id);
      if (!item || item.deleted) continue;
      const state = rowState(item);
      const way = wayOf(item, state, summaryFor(item));
      // Its own row stands in the queue until all of it is at the server; then it waits here for the list's next word.
      if (way?.step === "upload" && !sent.includes(id)) continue;
      if (way || (!state && seen.current.has(id))) coming.push(item);
      if (!way) (!state && seen.current.has(id) ? ready : done).push(id);
    }
    return { coming, ready, done };
  }, [ids, sent, items, summaryFor]);
  /** Each ready one's own moment: files that are ready one after the other never keep one another there. */
  const leaving = useRef(new Map<string, number>());
  useEffect(() => {
    seen.current = new Set(found.coming.map((i) => i.id));
    importingDone(found.done);
    for (const id of found.ready) {
      if (leaving.current.has(id)) continue;
      importReady(id);
      leaving.current.set(id, window.setTimeout(() => {
        leaving.current.delete(id);
        importingDone([id]);
      }, READY_MS));
    }
  }, [found]);
  useEffect(() => {
    const timers = leaving.current;
    return () => {
      for (const timer of timers.values()) window.clearTimeout(timer);
      timers.clear();
    };
  }, []);
  return found.coming;
}

/** More files than this stand behind one line: how many, and the one that goes up now. Show all lists them. */
export const FEW_FILES = 3;
/**
 * What that line leaves in sight (in the group's order): the file that goes up now, else the first that is on its way,
 * and the first that need the person.
 */
export function foldedFiles<T extends { state: UploadItem["state"] | "coming" }>(files: readonly T[]): T[] {
  const now = files.find((f) => f.state === "uploading") ?? files.find((f) => f.state !== "failed");
  const stopped = files.filter((f) => f.state === "failed").slice(0, FEW_FILES);
  return files.filter((f) => f === now || stopped.includes(f));
}
/** Files in the order they went up (`order`, by their ids on the server); those without an id yet come after, as the queue has them. */
export function inTheirOrder<T extends { session: string | null }>(files: readonly T[], order: readonly string[]): T[] {
  const place = (f: T) => {
    const at = f.session ? order.indexOf(f.session) : -1;
    return at < 0 ? order.length : at;
  };
  return [...files].sort((a, b) => place(a) - place(b));
}

/** One file of the group Importing: still in this computer's queue, or a recording of the server's that isn't ready yet. */
type FileOnWay = { key: string; session: string | null } & ({ state: "coming"; row: ReactNode } | { state: UploadItem["state"]; item: UploadItem; land: boolean });

/** The recordings in the queue that are in the server's list too, by their id there (useNotUploaded). */
export type NotUploaded = {
  /** Its sound isn't there yet: it stands in the queue, which opens its page, and its own row is left out; so is one the person took out, which the server is about to forget. */
  queued: ReadonlySet<string>;
  /** The server has its sound after all: its own row says how far it is, and the queue leaves it out. */
  listed: ReadonlySet<string>;
};
const WITHOUT_SOUND: readonly (string | undefined)[] = ["waiting_to_upload", "waiting", "failed"];
const idsOf = (list: readonly UploadItem[]) => list.map((u) => u.sessionId).filter(Boolean).join(" ");

/**
 * Where a recording stands when the queue and the server's list (`items`) both have it: once, never in both. A file on its
 * way, or an upload that failed, stands in the queue until the server has its sound; a call the server is still checking
 * has its own row already, and that says so. `onThrough` runs when a file is through: the list asks for it at once. The ids
 * are one text each, so an upload's percent never builds a list anew.
 */
export function useNotUploaded(q: LibraryQueueState, items: readonly LibraryItem[] | null, onThrough?: () => void): NotUploaded {
  const landing = q.landing ?? [];
  const waits = idsOf([...q.failed, ...q.importing, ...q.verifying.filter((u) => u.imported)]);
  const checked = idsOf(q.verifying.filter((u) => !u.imported));
  const through = idsOf(landing);
  const takenOut = useTakenOut();
  const where = useMemo(() => {
    const [waiting, known, done] = [waits, checked, through].map((ids) => new Set(ids.split(" ")));
    const queued = new Set<string>();
    const listed = new Set<string>();
    for (const i of items ?? []) {
      const out = takenOut.has(i.id);
      if (i.deleted || !(out || waiting.has(i.id) || known.has(i.id) || done.has(i.id))) continue;
      const state = rowState(i)?.key;
      // One that is through has a row of its own, whatever the list knows of it by now.
      const there = known.has(i.id) || done.has(i.id) || !WITHOUT_SOUND.includes(state);
      (there ? listed : queued).add(i.id);
    }
    return { queued, listed };
  }, [waits, checked, through, takenOut, items]);
  const ask = useRef(onThrough);
  ask.current = onThrough;
  useEffect(() => {
    if (through) ask.current?.();
  }, [through]);
  useEffect(() => {
    landed(new Set(landing.filter((u) => u.sessionId && where.listed.has(u.sessionId)).map((u) => u.id)));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [where]);
  return where;
}

/**
 * A notice of the queue's (classic's Notify) in a page's toast (the Library's, a project's). A fix done in place
 * ("Deleted · Undo", its target an action) becomes the toast's own button: "Deleted" with Undo, which runs it; the
 * queue's other targets are places the page already is.
 */
export function queueNotice(say: (text: string, action?: { label: string; run: () => void }, error?: boolean) => void, text: string, error?: boolean, target?: NoticeTarget): void {
  if (target?.kind !== "action") return say(text, undefined, error);
  const tail = / · ([^·]+)$/.exec(text);
  say(tail ? text.slice(0, tail.index) : text, { label: tail ? tail[1] : t("Undo"), run: target.run }, error);
}

/**
 * The queue drawn from the Library's own copy of it (`queue`, useLibraryQueue in LibraryV2): it stays loaded and
 * follows the core's events while this list is away (Trash, a selection, a recording open), so what the header says
 * about it is right the moment the list is back. `openWaiting`: the Waiting place is open, so its calls are listed.
 */
export function QueueV2({ queue: q, reviewRequest, openWaiting = false, parts = "all", known, coming = [], onOpen, compact = false }: {
  queue: LibraryQueueState;
  reviewRequest?: { seq: number } | null;
  openWaiting?: boolean;
  /**
   * Which parts it shows (PLAN_LIBRARY_FILTERS): "needs", what needs the person (calls waiting for a decision, uploads
   * that failed, recordings waiting for another account: Needs you's own list); "progress", what is on its way
   * (imports with Cancel, uploads being checked: every other view) and the recordings that failed to upload, so one keeps
   * its place when its upload stops; "all", both.
   */
  parts?: "all" | "needs" | "progress";
  /** The uploads the server's list has too, so none stands twice, and what opens the page of one. */
  known?: NotUploaded;
  /** The imported files that are transcribed or improved (useComing): they stand with those that still go up. */
  coming?: readonly Coming[];
  onOpen?: (sessionId: string) => void;
  /** The list's density: its rows here are as high. */
  compact?: boolean;
}) {
  const { pending, clients, busy, bulkBusy, learn } = q;
  // Needs you has every upload that failed. In the other views a file stands with the files, whatever became of it, and
  // one the server's list says more of is left to that list.
  const elsewhere = (u: UploadItem) => !!u.sessionId && !!known?.listed.has(u.sessionId);
  const failed = parts === "needs" ? q.failed : q.failed.filter((u) => !elsewhere(u) && (parts === "all" || !u.imported));
  const order = useImporting();
  const files: FileOnWay[] = parts === "needs" ? [] : inTheirOrder([
    ...coming.map(({ id, row }) => ({ key: id, session: id, state: "coming" as const, row })),
    ...filesOf(q, known?.listed).filter((f) => parts === "progress" || f.item.state !== "failed")
      .map(({ item, land }) => ({ key: item.id, session: item.sessionId ?? null, state: land ? "verifying" as const : item.state, item, land })),
  ], order);
  const verifying = q.verifying.filter((u) => !u.imported && !elsewhere(u));
  const held = heldGroups(q);
  const claim = claimShown(q);
  // Recordings kept here while the account's storage is full (STO-C), and how long the plan keeps them here.
  const storageFull = q.storageFull ?? [];
  const storageDays = useKnownStorage()?.full_device_days ?? null;
  // Drawn again in the new language when it changes.
  useLanguage();
  const [open, setOpen] = useState(false);
  const [renaming, setRenaming] = useState<{ item: PendingItem; text: string } | null>(null);
  const field = useRef<HTMLInputElement>(null);
  // Activity's Review: the list opens, the first waiting recording in view; once per request.
  useEffect(() => {
    if (!reviewRequest || answered.has(reviewRequest)) return;
    answered.add(reviewRequest);
    setOpen(true);
    q.loadClients();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [reviewRequest?.seq]);
  useEffect(() => {
    if (open && reviewRequest) document.getElementById("queue-pending-list")?.scrollIntoView?.({ block: "nearest" });
  }, [open, reviewRequest]);
  // The Waiting place counts these calls: opening it lists them (Hide still folds them).
  useEffect(() => {
    if (!openWaiting) return;
    setOpen(true);
    q.loadClients();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [openWaiting]);
  // Once nothing waits the list closes; the next recording to arrive starts with the summary again (classic's rule).
  // (Only once something has waited: the list reads its recordings after a Review request has opened it.)
  const hadWaiting = useRef(false);
  useEffect(() => {
    if (pending.length > 0) hadWaiting.current = true;
    else if (hadWaiting.current) {
      hadWaiting.current = false;
      setOpen(false);
    }
  }, [pending.length]);
  const needs = parts !== "progress";
  const progress = parts !== "needs";
  // Many files fold behind their heading, and stay so until the last is through: one that ends never unfolds the rest.
  const most = useRef(0);
  most.current = files.length === 0 ? 0 : Math.max(most.current, files.length);
  const many = most.current > FEW_FILES;
  // Nothing of them goes on: they are not being imported, they are not uploaded.
  const stopped = files.length > 0 && files.every((f) => f.state === "failed");
  const [unfolded, setUnfolded] = useState(false);
  useEffect(() => {
    if (files.length === 0) setUnfolded(false);
  }, [files.length]);
  const filesId = useId();
  const root = useRef<HTMLDivElement>(null);
  /**
   * Cancel, Discard, Delete or Try again with the keyboard can take the row it stands on: the keyboard goes on to the next
   * row's action, or the one before it, else to the list's first recording, and never falls out of the page. A pointer
   * leaves it alone.
   */
  const leaves = useRef<{ row: Element; near: (Element | null)[] } | null>(null);
  useEffect(() => {
    const left = leaves.current;
    if (!left || left.row.isConnected) return;
    leaves.current = null;
    if (document.activeElement && document.activeElement !== document.body) return;
    const next = left.near.find((el) => el?.isConnected)?.querySelector<HTMLElement>(".el-way__act, [data-row-id]");
    (next ?? document.querySelector<HTMLElement>(".el-lib-list [data-row-id]"))?.focus();
  });
  // Recordings kept here for full storage show in every part: on their way, and waiting on the person to free up space.
  if ((!needs || (pending.length === 0 && failed.length === 0 && held.length === 0 && !claim)) && (!progress || (verifying.length === 0 && files.length === 0 && failed.length === 0)) && storageFull.length === 0) return null;
  const shown = open && pending.length > 0;
  /** Opens a recording's own page, once the server's list has one. */
  const opens = (item: UploadItem) => (onOpen && item.sessionId && known?.queued.has(item.sessionId) ? () => onOpen(item.sessionId!) : undefined);
  /** What is done with one of these rows, and where the keyboard goes when that takes it. */
  const act = (item: UploadItem, run: (item: UploadItem) => Promise<void>) => (keys: boolean) => {
    const row = root.current?.querySelector(`[data-way-id="${CSS.escape(item.sessionId ?? item.id)}"]`);
    if (row && keys) leaves.current = { row, near: [row.nextElementSibling, row.previousElementSibling] };
    void run(item);
  };
  const inSight = many && !unfolded ? foldedFiles(files) : files;
  const fileRows = inSight.map((f) => (f.state === "coming" ? <Fragment key={f.key}>{f.row}</Fragment> : (
    <FileRow key={f.key} item={f.item} land={f.land} many={many && unfolded} compact={compact} busy={busy === f.item.id} onOpen={opens(f.item)}
      onCancel={act(f.item, q.cancelImport)} onRetry={act(f.item, q.retry)} />
  )));
  /** Try again, where it can help. */
  const again = (item: UploadItem) => stoppedLine(item).again && <TryAgain busy={busy === item.id} onClick={act(item, q.retry)} />;
  const unfold = many && (unfolded || inSight.length < files.length) && (
    <WayAct expanded={unfolded} controls={filesId} onClick={() => setUnfolded((v) => !v)}>{unfolded ? t("Show less") : t("Show all")}</WayAct>
  );

  const review = () => {
    setOpen((v) => !v);
    q.loadClients();
  };
  const saveRename = async () => {
    const current = renaming;
    setRenaming(null);
    if (current) await q.rename(current.item.id, current.text);
  };

  /** Rename…, Choose project ▸ and Language ▸ of one waiting recording; Keep and Discard stay on the row. */
  const more = (item: PendingItem): MenuItem[] => {
    const language = item.language ?? null;
    const known = !item.clientId || (clients ?? []).some((c) => c.id === item.clientId);
    return [
      { label: t("Rename…"), icon: Icons.RenameIcon, onPick: () => setRenaming({ item, text: item.title ?? "" }) },
      {
        label: t("Choose project"), icon: Icons.MoveIcon,
        items: [
          { label: t("No project"), radio: true, checked: !item.clientId, onPick: () => void q.assign(item, "") },
          ...(!known ? [{ label: item.clientName ?? item.clientId ?? "", radio: true, checked: true }] : []),
          ...(clients ?? []).map((c) => ({ label: c.name, radio: true, checked: c.id === item.clientId, onPick: () => void q.assign(item, c.id) })),
        ],
      },
      {
        label: t("Language"), icon: Icons.LanguagesIcon,
        items: [
          ...MAIN_LANGUAGES.map((o) => ({ label: menuLabel(o), radio: true, checked: (o.value ?? null) === language, onPick: () => void q.setLanguage(item, o.value ?? "") })),
          ...MORE_LANGUAGES.map((o) => ({ label: o.label, group: t("More languages"), radio: true, checked: (o.value ?? null) === language, onPick: () => void q.setLanguage(item, o.value ?? "") })),
        ],
      },
    ];
  };

  return (
    <div className="el-library-top el-queue" data-testid="library-queue" ref={root}>
      {needs && pending.length > 0 && (
        <Card className="el-library-setup" label={t("Waiting recordings")}>
          <div className="el-group__head" data-testid="waiting-line" title={waitingSummary(pending)}>
            <h2 className="el-title-s">{waitingLine(pending)}</h2>
            <Button size="sm" variant="quiet" aria-expanded={shown} aria-controls={shown ? "queue-pending-list" : undefined} onClick={review}>
              {shown ? t("Hide") : t("Review")}
            </Button>
          </div>
          {shown && (
            <div id="queue-pending-list" className="el-library-top">
              {q.own.length > 0 && (
                <div className="el-page__actions">
                  <Button size="sm" variant="primary" disabled={bulkBusy} onClick={() => void q.keepAll()}>{t("Transcribe all")}</Button>
                  <Button size="sm" disabled={bulkBusy} onClick={() => void q.keepAudioAll()}>{CALL_WORDS.save_audio_all}</Button>
                  <Button size="sm" disabled={bulkBusy} onClick={() => void q.discardAll()}>{t("Delete all")}</Button>
                </div>
              )}
              {learn && (
                <div role="group" aria-label={t("Remember the language")}>
                  <Banner icon={Icons.LanguagesIcon}
                    action={<span className="el-page__actions">
                      <Button size="sm" variant="primary" onClick={() => void q.answerLearn(true)}>{t("Yes")}</Button>
                      <Button size="sm" variant="quiet" onClick={() => void q.answerLearn(false)}>{t("No")}</Button>
                    </span>}>
                    {learn.question}
                  </Banner>
                </div>
              )}
              <List label={t("Waiting recordings")}>
                {pending.map((item) => {
                  const title = pendingTitle(item);
                  const line = item.firstLine ?? (item.recovered && !item.someoneElses ? t("Recovered after a problem") : null);
                  const other = item.someoneElses ? someoneElsesLine() : null;
                  const isBusy = bulkBusy || busy === item.id;
                  return (
                    <ListRow key={item.id} title={title} strong leading={avatar(item)} metaLines={metaLines()}
                      meta={other || item.restoredDelete ? <>
                        {meta(item, item.startedAt, item.durationMs, item.clientName, line)}
                        {other && <span className="el-queue-other" data-testid="someone-elses" dir={lineDir(other)}>{other}</span>}
                        {item.restoredDelete && <span className="el-queue-restored" data-testid="restored-delete" dir={lineDir(CALL_WORDS.restored_delete)}>{CALL_WORDS.restored_delete}</span>}
                      </> : meta(item, item.startedAt, item.durationMs, item.clientName, line)}
                      control={<span className="el-page__actions" role="group" aria-label={title} data-testid={`pending-${item.id}`}>
                        {!other && <Menu label={t("More for :title", { title })} items={() => more(item)} button={{ size: "sm", variant: "quiet", icon: Icons.MoreIcon, disabled: isBusy }} />}
                        <Button size="sm" disabled={isBusy} onClick={() => void q.discard(item)}>{t("Delete")}</Button>
                        <Button size="sm" disabled={isBusy} onClick={() => void q.keepAudio(item)}>{CALL_WORDS.save_audio_only}</Button>
                        <Button size="sm" disabled={isBusy} onClick={() => void q.keep(item)}>{t("Transcribe")}</Button>
                      </span>} />
                  );
                })}
              </List>
            </div>
          )}
        </Card>
      )}
      {files.length > 0 && !stopped && (
        <Section title={t("Importing")} heading={tc("Importing · :count", files.length)} id={filesId} end={unfold}>{fileRows}</Section>
      )}
      {needs && failed.length > 0 && (
        <Section title={t("Uploads that need you")} heading={tc("Uploads that need you · :count", failed.length)}>
          {failed.map((item) => (
            <WayRow key={item.id} item={item} compact={compact} stopped line={stoppedLine(item).text} acts={<>
              <WayAct disabled={busy === item.id} onClick={act(item, q.discardUpload)}>{t("Discard")}</WayAct>
              {again(item)}
            </>} />
          ))}
        </Section>
      )}
      {storageFull.length > 0 && (
        <Section title={t("On this computer only")} heading={tc("On this computer only · :count", storageFull.length)} testId="storage-full-uploads"
          note={t("Your storage is full. These upload by themselves once there's space.")}
          end={<WayAct main onClick={openFreeUp}>{t("Free up space")}</WayAct>}>
          {storageFull.map((item) => {
            // The heading says where they are; longer than the days the server said (else the plan's now), the row asks for space.
            const days = item.storageFullDays ?? storageDays;
            return (
              <WayRow key={item.id} item={item} compact={compact} reason quiet={<WayAct quiet disabled={busy === item.id} onClick={act(item, q.deleteHeld)}>{t("Delete")}</WayAct>}
                line={<span data-testid="held-line">{upload(item, heldTooLong(item.storageFullAt, days) ? heldRowLine(item.storageFullAt, days) : t("Waiting for space"))}</span>} />
            );
          })}
        </Section>
      )}
      {needs && claim && (
        <Section title={t("Waiting for another account")} heading={tc("Waiting for another account · :count", claim.items.length)} testId="claim-uploads">
          <ListRow title={claimTitle(claim.items.length)} strong icon={Icons.LaptopIcon} meta={claimDays(claim.items)} metaLines={metaLines()} titleLines={2}
            control={<span className="el-page__actions" role="group" aria-label={claimTitle(claim.items.length)} data-testid="claim-row">
              <Button size="sm" variant="quiet" disabled={bulkBusy} onClick={() => void q.claimDelete()}>{t("Delete")}</Button>
              <Button size="sm" disabled={bulkBusy} onClick={() => void q.claimKeepWaiting()}>{t("Keep waiting")}</Button>
              <Button size="sm" variant="primary" disabled={bulkBusy} onClick={() => void q.claimAdd()}>{t("Add to :account", { account: claim.addTo })}</Button>
            </span>} />
        </Section>
      )}
      {needs && held.map(([account, items]) => (
        <Section key={account} title={t("Waiting for another account")} heading={tc("Waiting for another account · :count", items.length)}
          label={t("Waiting for :account", { account })} testId="held-uploads" note={heldLine(account, items.length)}
          end={items.length > 1 && <WayAct disabled={bulkBusy} onClick={() => void q.discardHeld(items)}>{tc("Discard all :count", items.length)}</WayAct>}>
          {items.map((item) => (
            <WayRow key={item.id} item={item} compact={compact} line={pieces([queueSource(item), rowDuration(item.durationMs)].filter(Boolean))}
              acts={<WayAct disabled={bulkBusy || busy === item.id} onClick={act(item, q.discardUpload)}>{t("Discard")}</WayAct>} />
          ))}
        </Section>
      ))}
      {!needs && (stopped || failed.length > 0) && (
        <Section title={t("Not uploaded")} count={failed.length + (stopped ? files.length : 0)} id={stopped ? filesId : undefined} end={stopped && unfold}>
          {stopped && fileRows}
          {failed.map((item) => (
            <WayRow key={item.id} item={item} compact={compact} stopped line={stoppedLine(item).text} acts={<>
              {opens(item) && <WayAct onClick={opens(item)!}>{t("Open")}</WayAct>}
              {again(item)}
            </>} />
          ))}
        </Section>
      )}
      {progress && verifying.length > 0 && (
        <Section title={t("Checking uploads")} count={verifying.length}>
          {verifying.map((item) => <WayRow key={item.id} item={item} compact={compact} line={t("Checking upload…")} ring={{ value: 100 }} />)}
        </Section>
      )}
      {renaming && (
        <Dialog open title={t("Rename")} onClose={() => setRenaming(null)} closeLabel={t("Close")} initialFocus={field}
          actions={<><Button onClick={() => setRenaming(null)}>{t("Cancel")}</Button><Button variant="primary" onClick={() => void saveRename()}>{t("Save")}</Button></>}>
          <form onSubmit={(e) => { e.preventDefault(); void saveRename(); }}>
            <TextField ref={field} label={t("Title")} maxLength={MAX_TITLE_CHARS} value={renaming.text} placeholder={pendingTitle({ ...renaming.item, title: null })}
              onChange={(e) => setRenaming({ ...renaming, text: e.target.value })} />
          </form>
        </Dialog>
      )}
    </div>
  );
}

/**
 * A part of the queue, as the list's own sections are: a small heading over its rows, no box. `title` names it and its
 * list; its heading is `heading`, with the count in it ("Importing · 2"), or the title and the `count`.
 */
function Section({ title, heading, count, label, note, end, testId, id, children }: {
  title: string; heading?: string; count?: number; label?: string; note?: string; end?: ReactNode; testId?: string; id?: string; children: ReactNode;
}) {
  const line = heading ?? `${title} · ${count}`;
  const at = line.lastIndexOf(" · ");
  return (
    <section className="el-way-part" aria-label={label ?? title}>
      <div className="el-way-part__head" data-testid={testId}>
        <h2 className="el-way-part__title">{line.slice(0, at)}{" "}<span className="el-list-section__count">{line.slice(at + 1)}</span></h2>
        {end}
      </div>
      {note && <p className="el-way-part__note el-caption el-secondary">{note}</p>}
      <List label={title} id={id}>{children}</List>
    </section>
  );
}
