// The top of the v2 Library list, as today's Library has it (views/main/LibraryQueue.tsx, the same hook and commands):
// recordings waiting for Keep / Discard behind one line "2 calls waiting · Review", files being imported with Cancel,
// uploads that need the person with Retry / Discard, recordings waiting for another account, and uploads the server is
// still checking. Built from the v2 card, list rows, buttons and menus only. Every line is in the window's language
// (desktop Urdu, D1b): its own words through t() and tc(), lib's (the waiting line, the titles, the import's progress,
// the call choice's buttons) from their helpers in the same language, and the hook's (useLibraryQueue: its questions,
// its notices, the language question) in the window's language, as the v2 Library asks it.
import { Fragment, useEffect, useMemo, useRef, useState, type ReactNode } from "react";
import type { LibraryItem, PendingItem, UploadItem } from "../../lib/ipc";
import type { NoticeTarget } from "../../lib/notice";
import { MAIN_LANGUAGES, MORE_LANGUAGES, menuLabel } from "../../lib/languages";
import { formatDuration, formatWhen, sourceAppLabel, whenParts } from "../../lib/format";
import { claimTitle, heldLine, importProgressText, pendingTitle, queueSource, someoneElsesLine, uploadTitle, waitingLine, waitingSummary } from "../../lib/pending";
import type { LibraryQueueState } from "../../views/main/LibraryQueue";
import { Banner, Button, Card, Dialog, Icons, List, ListRow, Progress, Status, TextField } from "../components";
import { Menu, type MenuItem } from "../components/Menu";
import { SourceAvatar } from "./SourceAvatar";
import { rowState } from "./model";
import { CALL_WORDS } from "../../lib/callChoice";
import { heldRowLine, openFreeUp, useKnownStorage } from "../../lib/storage";
import "../storage/storage.css";
import { isRtl, lineDir, t, tc, useLanguage } from "../../i18n";

const MAX_TITLE_CHARS = 200;

/**
 * A row's line: its app, when, how long, then what else it has (a project, its first words, why it failed), joined by
 * dots. In Urdu the pieces read right to left from the first, each in its own isolate (a Latin app name and a number
 * would otherwise run together left to right), and a waiting call's first words stand on a line of their own, cut at
 * their own end: at the end of a right-to-left line the dots ate the beginning of English words. English as always.
 */
function meta(item: PendingItem | UploadItem, startedAt: string, durationMs: number, ...extra: (string | null | undefined)[]): ReactNode {
  // Its Source as its title names it (one name per row, REC-02).
  const parts = [queueSource(item), formatWhen(startedAt), formatDuration(durationMs) || "0:00", ...extra].filter((p): p is string => !!p);
  if (!isRtl()) return parts.join(" · ");
  const words = "firstLine" in item && item.firstLine ? parts.lastIndexOf(item.firstLine) : -1;
  return <span dir="rtl">{parts.map((part, i) => (i === words
    ? <Fragment key={i}>{" "}<bdi className="el-queue-words">{part}</bdi></Fragment>
    : <Fragment key={i}>{i > 0 && " · "}<bdi>{part}</bdi></Fragment>))}</span>;
}
/**
 * How many lines a row's line may take: in Urdu two, so a long one (its first words, why it failed) wraps before it is
 * cut and its start (the app and when) is never the part lost; one in English, as always, but two where the upload
 * failed (UploadRow): why, and what to do, are the end of its line.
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
    storageFull: q.storageFull.filter(mine), uploads: q.uploads.filter(mine),
  };
}

/** The recordings with a failed upload that are in the server's list too, by their id there (useNotUploaded). */
export type NotUploaded = {
  /** Its sound isn't there yet: it stands in "Not uploaded", which opens its page, and its own row is left out. */
  queued: ReadonlySet<string>;
  /** The server has its sound after all: its own row says how far it is, and "Not uploaded" would not be true. */
  listed: ReadonlySet<string>;
};
const WITHOUT_SOUND: readonly (string | undefined)[] = ["waiting_to_upload", "waiting", "failed"];

/**
 * Where a recording whose upload failed here stands when the server's list (`items`) has it too: once, never in both.
 * The ids are one text, so an upload's percent never builds a list anew.
 */
export function useNotUploaded(q: LibraryQueueState, items: readonly LibraryItem[] | null): NotUploaded {
  const ids = q.failed.map((u) => u.sessionId).filter(Boolean).join(" ");
  return useMemo(() => {
    const failed = new Set(ids.split(" "));
    const queued = new Set<string>();
    const listed = new Set<string>();
    for (const i of items ?? []) if (failed.has(i.id) && !i.deleted) (WITHOUT_SOUND.includes(rowState(i)?.key) ? queued : listed).add(i.id);
    return { queued, listed };
  }, [ids, items]);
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
export function QueueV2({ queue: q, reviewRequest, openWaiting = false, parts = "all", known, onOpen }: {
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
  /** The failed uploads the server's list has too, so none stands twice, and what opens the page of one. */
  known?: NotUploaded;
  onOpen?: (sessionId: string) => void;
}) {
  const { pending, verifying, importing, clients, busy, bulkBusy, learn } = q;
  // Needs you has them all; beside the server's list one that stands there is left to it.
  const failed = parts === "progress" && known?.listed.size ? q.failed.filter((u) => !u.sessionId || !known.listed.has(u.sessionId)) : q.failed;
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
  // Recordings kept here for full storage show in every part: on their way, and waiting on the person to free up space.
  if ((!needs || (pending.length === 0 && failed.length === 0 && held.length === 0 && !claim)) && (!progress || (verifying.length === 0 && importing.length === 0 && failed.length === 0)) && storageFull.length === 0) return null;
  const shown = open && pending.length > 0;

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
    <div className="el-library-top" data-testid="library-queue">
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
      {progress && importing.length > 0 && (
        <Section title={t("Importing")} heading={tc("Importing · :count", importing.length)}>
          {importing.map((item) => {
            const title = uploadTitle(item);
            const percent = item.state === "uploading" ? item.progress ?? 0 : 0;
            return (
              <UploadRow key={item.id} item={item} meta={importProgressText(item)}
                control={<Button size="sm" variant="quiet" disabled={busy === item.id} onClick={() => void q.cancelImport(item)}>{t("Cancel")}</Button>}
                after={<Progress label={t("Upload of :title", { title })} value={percent} />} />
            );
          })}
        </Section>
      )}
      {needs && failed.length > 0 && (
        <Section title={t("Uploads that need you")} heading={tc("Uploads that need you · :count", failed.length)}>
          {failed.map((item) => (
            <UploadRow key={item.id} item={item} meta={meta(item, item.startedAt, item.durationMs, item.lastError)}
              control={<span className="el-page__actions">
                <Button size="sm" variant="primary" disabled={busy === item.id} onClick={() => void q.retry(item)}>{t("Try again")}</Button>
                <Button size="sm" disabled={busy === item.id} onClick={() => void q.discardUpload(item)}>{t("Discard")}</Button>
              </span>} />
          ))}
        </Section>
      )}
      {storageFull.length > 0 && (
        <Section title={t("On this computer only")} heading={tc("On this computer only · :count", storageFull.length)} testId="storage-full-uploads"
          note={t("Your storage is full. These upload by themselves once there's space.")}
          end={<Button size="sm" variant="primary" onClick={openFreeUp}>{t("Free up space")}</Button>}>
          {storageFull.map((item) => {
            // The days the server said when it refused it, else the plan's now.
            const line = heldRowLine(item.storageFullAt, item.storageFullDays ?? storageDays);
            return (
              <UploadRow key={item.id} item={item} meta={<>
                {meta(item, item.startedAt, item.durationMs)}
                <span className="el-held-note" data-testid="held-line" dir={lineDir(line)}>{line}</span>
              </>} control={<>
                <Status kind="setup">{t("Waiting for space")}</Status>
                <Button size="sm" variant="quiet" disabled={busy === item.id} onClick={() => void q.deleteHeld(item)}>{t("Delete")}</Button>
              </>} />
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
          end={items.length > 1 && <Button size="sm" disabled={bulkBusy} onClick={() => void q.discardHeld(items)}>{tc("Discard all :count", items.length)}</Button>}>
          {items.map((item) => (
            <UploadRow key={item.id} item={item} meta={meta(item, item.startedAt, item.durationMs)}
              control={<Button size="sm" variant="quiet" disabled={bulkBusy || busy === item.id} onClick={() => void q.discardUpload(item)}>{t("Discard")}</Button>} />
          ))}
        </Section>
      ))}
      {!needs && failed.length > 0 && (
        <List label={t("Not uploaded")}>
          {failed.map((item) => (
            <UploadRow key={item.id} item={item} meta={meta(item, item.startedAt, item.durationMs, item.lastError)}
              control={<>
                <Status kind="setup">{t("Not uploaded")}</Status>
                {onOpen && item.sessionId && known?.queued.has(item.sessionId) && <Button size="sm" variant="quiet" onClick={() => onOpen(item.sessionId!)}>{t("Open")}</Button>}
                <Button size="sm" disabled={busy === item.id} onClick={() => void q.retry(item)}>{t("Try again")}</Button>
              </>} />
          ))}
        </List>
      )}
      {progress && verifying.length > 0 && (
        <List label={t("Checking uploads")}>
          {verifying.map((item) => (
            <UploadRow key={item.id} item={item} meta={meta(item, item.startedAt, item.durationMs)}
              control={<Status kind="setup">{t("Checking upload…")}</Status>} />
          ))}
        </List>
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

/** A card of uploads: `title` names it and its list, `heading` is the line it shows with its count ("Importing · 2"). */
function Section({ title, heading, label, note, end, testId, children }: {
  title: string; heading: string; label?: string; note?: string; end?: ReactNode; testId?: string; children: ReactNode;
}) {
  return (
    <Card className="el-library-setup" label={label ?? title}>
      <div className="el-group__head" data-testid={testId}>
        <h2 className="el-title-s">{heading}</h2>
        {end}
      </div>
      {note && <p className="el-caption el-secondary">{note}</p>}
      <List label={title}>{children}</List>
    </Card>
  );
}

function UploadRow({ item, meta: line, control, after }: { item: UploadItem; meta: ReactNode; control: ReactNode; after?: ReactNode }) {
  const title = uploadTitle(item);
  return (
    <>
      <ListRow title={title} strong leading={avatar(item)} meta={line} metaLines={item.state === "failed" ? 2 : metaLines()}
        control={<span className="el-page__actions" role="group" aria-label={title} data-testid={`upload-${item.id}`}>{control}</span>} />
      {after && <li className="el-group__progress">{after}</li>}
    </>
  );
}
