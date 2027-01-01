// UX-05: the panel's foot is one 32 px status line, in place of "Ready to record", "Synced 2 min ago" and the uploads'
// line. Normally "✓ Synced · Auto-record on" (a viewer's: "Recording is off for viewers", a grey dot, nothing to fix);
// while something is on its way that ("Uploading 2 recordings…", "Transcribing 1 recording…"), never that all is synced;
// while recording what and for how long; on a problem the problem and its
// one action on the line itself ("Calls won't record · Fix", "3 not uploaded · Try again", "2 wait for space · Free up",
// "Couldn't sync · Try again", "3 waiting to upload · Update"), in the few words the panel has room for beside it; uploads
// the server holds for maintenance say why, with nothing to press. A call
// that goes on unrecorded after its question: "Record this call? · Record", one press, before anything about uploads.
// A press on the line opens its details: a problem's words in full (the line may be cut short), when it last synced
// (or why it couldn't) and why uploads wait, each once, then the problem's action, Sync now and Auto-record calls &
// meetings. A hidden live region beside the line says a change of
// problem or of recording, and how a Sync now went; the Library's own syncs say nothing. The window's language.
import { useEffect, useRef, useState } from "react";
import { ContextMenu, type MenuItem } from "../components/Menu";
import { Icon, Icons, Ring } from "../components";
import { useSyncClock, useSyncSpeaker } from "../library/syncClock";
import { pausedWhy } from "../../lib/progress";
import { useSending } from "../../lib/uploadsNow";
import { useAtWork } from "../library/readyIn";
import { t, tc } from "../../i18n";
import type { ServerNotices } from "../../lib/ipc";
import { openFreeUp } from "../../lib/storage";
import type { ShellStatus } from "./status";
import { RecordedTime } from "./RecordedTime";

/** Why the server holds the uploads (none: they go as usual). */
export type UploadsWait = ServerNotices["waiting"];

export type PanelLineInput = {
  status: ShellStatus;
  /** Auto-record calls & meetings; null where nothing records (a viewer's computer). */
  auto: boolean | null;
  /** A Sync now under way (the Library's own syncs are not shown). */
  syncing: boolean;
  syncError: string | null;
  /** When the Library last synced; null before its first sync. */
  syncedAt: number | null;
  /** Recordings on their way up. */
  pending: number;
  /** Why the server holds them, if it does. */
  waiting: UploadsWait;
  /** Uploads that failed and wait for the person. */
  failed: number;
  /** Recordings kept on this computer because the account's storage is full. */
  held?: number;
  /** The uploads wait and go on by themselves: why, in a word or two (lib/progress.ts pausedWhy). */
  paused?: string | null;
  /** Recordings being transcribed or improved. */
  atWork?: number;
  /** What the open page says of its own recording, on its way up or at work: it isn't said here again (0 or 1). */
  apart?: number;
};

export type PanelLine = {
  /** off: a viewer's, recording is off for them (a grey dot, nothing to fix); offered: a call nothing records. */
  tone: "ok" | "quiet" | "busy" | "problem" | "recording" | "off" | "offered";
  text: string;
  /** The same in the few words the line has room for beside its action; the details and a screen reader get `text`. */
  short?: string;
  time?: string;
  /** The problem's one action, on the line: Fix (the setup), Retry (failed uploads, or a sync), Free up (the storage),
   * Update (EchoLedger); or Record, for the call offered. */
  action?: "fix" | "retry" | "space" | "sync" | "update" | "record";
};

/** What the line says (pure): recording first, then a problem, then what is on its way, else all is well. */
export function panelLine(s: PanelLineInput): PanelLine {
  if (s.status.kind === "recording") return { tone: "recording", text: s.status.text, ...(s.status.time ? { time: s.status.time } : {}) };
  if (s.status.kind === "setup") return { tone: "problem", text: t("Calls won't record"), action: "fix" };
  if (s.status.kind === "offered") return { tone: "offered", text: s.status.text, action: "record" };
  if (s.failed > 0) {
    return { tone: "problem", text: tc(":count recording didn't upload|:count recordings didn't upload", s.failed), short: tc(":count not uploaded|:count not uploaded", s.failed), action: "retry" };
  }
  // Kept here until there's space: they are not in the account, so never "Synced".
  const held = s.held ?? 0;
  if (held > 0) {
    return { tone: "problem", text: tc(":count recording waits for space|:count recordings wait for space", held), short: tc(":count waits for space|:count wait for space", held), action: "space" };
  }
  // The server holds them (DT-NAV-010): why, and Update where an update lets them go; Retry would do nothing.
  if (s.pending > 0 && s.waiting === "maintenance") return { tone: "problem", text: tc("Server maintenance: :count waiting", s.pending) };
  if (s.pending > 0 && s.waiting === "update_required") return { tone: "problem", text: tc(":count waiting to upload", s.pending), action: "update" };
  // A Sync now under way (Retry after "Couldn't sync" too) shows before the last sync's problem.
  if (s.syncing) return { tone: "busy", text: t("Syncing…") };
  if (s.syncError) return { tone: "problem", text: t("Couldn't sync"), action: "sync" };
  if (s.pending > 0) return { tone: "busy", text: s.paused ?? tc("Uploading :count recording…|Uploading :count recordings…", s.pending) };
  // A viewer's (UX-10): recording is off for them; when it last synced is in the details.
  if (s.status.kind === "idle") return { tone: "off", text: s.status.text };
  if (s.syncedAt === null) {
    return { tone: "quiet", text: s.auto === null ? t("Not synced yet") : s.auto ? t("Not synced yet · Auto-record on") : t("Not synced yet · Auto-record off") };
  }
  const atWork = s.atWork || (s.auto === null ? s.apart : 0) || 0;
  if (atWork > 0) return { tone: "busy", text: tc("Transcribing :count recording…|Transcribing :count recordings…", atWork) };
  // Something is on its way, and its open page says so: not all is synced.
  if (s.apart) return { tone: "quiet", text: s.auto ? t("Auto-record on") : t("Auto-record off") };
  return { tone: "ok", text: s.auto === null ? t("Synced") : s.auto ? t("Synced · Auto-record on") : t("Synced · Auto-record off") };
}

const ACTION_WORDS = { fix: "Fix", retry: "Try again", space: "Free up", sync: "Try again", update: "Update", record: "chip_context.record" } as const;

/**
 * Whether the line can show how a sync went (pure): nothing above a sync on it, as a recording, a setup problem, a call
 * offered, failed uploads, recordings kept here for space or uploads the server holds are (panelLine's order).
 */
export function lineShowsSync(s: Pick<PanelLineInput, "status" | "failed" | "held" | "pending" | "waiting">): boolean {
  return s.status.kind !== "recording" && s.status.kind !== "setup" && s.status.kind !== "offered" && s.failed === 0 && !((s.held ?? 0) > 0) && !(s.pending > 0 && !!s.waiting);
}

/** What the live region says on a change: a problem, a call offered or a recording by its words (not its clock), else all is well. */
const sayKey = (line: PanelLine) => (line.tone === "problem" || line.tone === "offered" || line.tone === "recording" ? `${line.tone}:${line.text}` : "well");

export function PanelStatus({ status, auto, pending, waiting, failed, held = 0, syncedAt, onSync, onFix, onRetry, onUpdate, onRecordOffered, onAutoRecord }: {
  status: ShellStatus;
  auto: boolean | null;
  pending: number;
  waiting: UploadsWait;
  failed: number;
  held?: number;
  /** When the Library last synced (the sync clock's, unless given: a test or a fixture). */
  syncedAt?: number | null;
  onSync: () => void;
  onFix: () => void;
  /** Tries the failed uploads again; while what it returns runs, Retry is off. */
  onRetry: () => Promise<unknown> | void;
  /** Gets the update the server asks for. */
  onUpdate: () => void;
  /** Records the call offered ("Record this call?"); while what it returns runs, Record is off. */
  onRecordOffered?: () => unknown;
  /** Turns Auto-record calls & meetings on or off; none where nothing records. */
  onAutoRecord?: () => void;
}) {
  const clock = useSyncClock();
  // The file that goes up now, as its row has it (lib/uploadsNow.ts); read only while something does.
  const sending = useSending(pending > 0);
  const work = useAtWork();
  // "Syncing…" only for a Sync now the person asked for (the panel's, the File menu's, ⌘R or F5, the search's).
  const syncing = clock.asked && clock.syncing;
  const line = panelLine({
    status, auto, syncing, syncError: clock.error ?? null, syncedAt: syncedAt === undefined ? clock.at : syncedAt, pending: pending - sending.apart, waiting, failed, held, paused: sending.paused ? pausedWhy(sending.why) : null, atWork: work.count, apart: sending.apart || work.apart,
  });
  // How an asked sync went is this line's to show and say while nothing above a sync is on it (syncSaid): no notice
  // says it again. Otherwise the one who asked says an error.
  const showsSync = lineShowsSync({ status, failed, held, pending: pending - sending.apart, waiting });
  useSyncSpeaker(showsSync);
  const button = useRef<HTMLButtonElement>(null);
  const [at, setAt] = useState<{ x: number; y: number } | null>(null);
  // One Retry (or Record) at a time: a second press while the first runs does nothing.
  const [running, setRunning] = useState(false);
  const busy = useRef(false);
  const once = (job: () => unknown) => () => {
    if (busy.current) return;
    busy.current = true;
    setRunning(true);
    void Promise.resolve(job()).catch(() => undefined).finally(() => {
      busy.current = false;
      setRunning(false);
    });
  };
  const retry = once(onRetry);
  const record = once(() => onRecordOffered?.());
  // The live region: empty at first; a change of problem or recording is said, and how a Sync now went. Emptied, then
  // given its words on the next frame, so the same words twice (two Sync nows that went alike) are said twice.
  const [said, setSaid] = useState("");
  const frame = useRef(0);
  const say = (text: string) => {
    setSaid("");
    cancelAnimationFrame(frame.current);
    frame.current = requestAnimationFrame(() => setSaid(text));
  };
  useEffect(() => () => cancelAnimationFrame(frame.current), []);
  const key = sayKey(line);
  const lastKey = useRef(key);
  const lastAnswer = useRef(clock.answered);
  useEffect(() => {
    // An asked sync ended: how it went, in its own words. On a line that shows it, the line ("Couldn't sync", "Synced ·
    // Auto-record on"); on one that shows other news, a success by the clock ("Synced just now") and an error not at all
    // (a notice says it).
    if (lastAnswer.current !== clock.answered) {
      lastAnswer.current = clock.answered;
      lastKey.current = key;
      if (line.tone === "ok" || line.action === "sync") say(line.text);
      else if (!clock.error) say(clock.words);
      return;
    }
    if (lastKey.current === key) return;
    lastKey.current = key;
    say(line.text);
  }, [key, line.text, clock.answered]);
  const act = { fix: onFix, retry, space: openFreeUp, sync: onSync, update: onUpdate, record };
  const details: MenuItem[] = [
    ...(line.action === "retry" ? [{ label: t("Try again"), icon: Icons.RefreshIcon, onPick: retry, disabled: running }] : []),
    ...(line.action === "space" ? [{ label: t("Free up space"), icon: Icons.StorageIcon, onPick: openFreeUp }] : []),
    ...(line.action === "record" ? [{ label: t("chip_context.record"), icon: Icons.RecordIcon, onPick: record, disabled: running }] : []),
    ...(line.action === "update" ? [{ label: t("Update"), icon: Icons.RefreshIcon, onPick: onUpdate }] : []),
    ...(line.action === "fix" ? [{ label: t("Fix"), icon: Icons.ReadyIcon, onPick: onFix }] : []),
    { label: t("Sync now"), icon: Icons.RefreshIcon, onPick: onSync, disabled: clock.asked && clock.syncing },
    ...(onAutoRecord && auto !== null ? [{ label: t("Auto-record calls & meetings"), checked: auto, onPick: onAutoRecord, separator: true }] : []),
  ];
  // The details' title, each thing once: a problem's words in full first (the line may be cut short, in Urdu above all;
  // not "Couldn't sync", which the error's words start with), where the recordings kept for space are, then when it last
  // synced, or why it couldn't, and why uploads wait (unless the line says it: maintenance).
  const lineSaysWhy = waiting === "maintenance" && line.text === tc("Server maintenance: :count waiting", pending);
  const why = pending > 0 && waiting && !lineSaysWhy ? tc(":count recording waits: :why|:count recordings wait: :why", pending, {
    why: t(waiting === "maintenance" ? "the server is in maintenance" : "update EchoLedger"),
  }) : null;
  const title = [(line.tone === "problem" && line.action !== "sync") || line.tone === "offered" ? line.text : null,
    line.action === "space" ? t("On this computer only · storage full") : null,
    clock.error ? t("Couldn't sync: :error", { error: clock.error }) : clock.words, why].filter(Boolean).join(" · ");
  // Its details open above the line, from its start (the right edge in right to left), never over it.
  const open = () => {
    const el = button.current;
    if (!el) return;
    const box = el.getBoundingClientRect();
    setAt({ x: getComputedStyle(el).direction === "rtl" ? box.right : box.left, y: box.top - 4 });
  };
  return (
    <div className={`el-panel-status el-panel-status--${line.tone} el-caption`} data-testid="panel-status">
      <button type="button" ref={button} className="el-panel-status__line" aria-haspopup="menu" aria-expanded={!!at}
        onClick={() => (at ? setAt(null) : open())}>
        <span className="el-panel-status__mark" aria-hidden="true">
          {line.tone === "ok" ? <Icon icon={Icons.CheckIcon} /> : line.tone === "problem" ? <Icon icon={Icons.WarningIcon} />
            : line.tone === "busy" && !syncing ? <Ring size="line" value={pending > sending.apart ? sending.percent : null} still={sending.paused} />
            : line.tone === "busy" ? <span className="el-spinner" />
              : line.tone === "recording" ? <span className="el-status el-status--recording"><span className="el-status__dot" /></span>
                : line.tone === "offered" ? <span className="el-status el-status--offered"><span className="el-status__dot" /></span>
                  : line.tone === "off" ? <span className="el-status el-status--idle"><span className="el-status__dot" /></span> : null}
        </span>
        <span className="el-panel-status__words">
          <span className="el-panel-status__text" dir="auto">{line.short ?? line.text}</span>
          {line.time && (
            <>
              <span className="el-panel-status__sep" aria-hidden="true">{" · "}</span>
              <span className="el-panel-status__time el-num" dir="ltr"><RecordedTime given={line.time} /></span>
            </>
          )}
        </span>
      </button>
      {line.action && (
        <>
          <span className="el-panel-status__sep" aria-hidden="true">{" · "}</span>
          {/* Off while Retry or Record runs, focus kept on it (aria-disabled and the guard, not disabled, which would drop it). */}
          <button type="button" className="el-panel-status__action" aria-disabled={(line.action === "retry" || line.action === "record") && running ? true : undefined} onClick={act[line.action]}>
            {t(ACTION_WORDS[line.action])}
          </button>
        </>
      )}
      <span className="el-visually-hidden" role="status" data-testid="panel-status-said">{said}</span>
      {at && <ContextMenu label={t("Status and sync")} title={title} items={details} at={at} above opener={button} onClose={() => setAt(null)} />}
    </div>
  );
}
