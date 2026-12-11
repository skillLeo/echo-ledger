// UX-05: the panel's foot is one 32 px status line, in place of "Ready to record", "Synced 2 min ago" and the uploads'
// line. Normally "✓ Synced · Auto-record on"; while recording what and for how long; on a problem the problem and its
// one action on the line itself ("Calls won't record · Fix", "3 waiting to upload · Retry", "Couldn't sync · Retry").
// A press on the line opens its details: what it says, then Retry (on a problem with uploads), Sync now and
// Auto-record calls & meetings. Its words are the window's language.
import { useRef, useState } from "react";
import { ContextMenu, type MenuItem } from "../components/Menu";
import { Icon, Icons } from "../components";
import { useSyncClock } from "../library/syncClock";
import { t, tc } from "../../i18n";
import type { ShellStatus } from "./status";

export type PanelLineInput = {
  status: ShellStatus;
  /** Auto-record calls & meetings; null where nothing records (a viewer's computer). */
  auto: boolean | null;
  syncing: boolean;
  syncError: string | null;
  /** Recordings on their way up; `waiting`: the server holds them (maintenance, an update needed). */
  pending: number;
  waiting: boolean;
  /** Uploads that failed and wait for the person. */
  failed: number;
};

export type PanelLine = {
  tone: "ok" | "busy" | "problem" | "recording";
  text: string;
  time?: string;
  /** The problem's one action, on the line: Fix (the setup), Retry (the uploads), Retry (a sync). */
  action?: "fix" | "retry" | "sync";
};

/** What the line says (pure): recording first, then a problem, then uploads or a sync under way, else all is well. */
export function panelLine(s: PanelLineInput): PanelLine {
  if (s.status.kind === "recording") return { tone: "recording", text: s.status.text, ...(s.status.time ? { time: s.status.time } : {}) };
  if (s.status.kind === "setup") return { tone: "problem", text: t("Calls won't record"), action: "fix" };
  if (s.failed > 0) return { tone: "problem", text: tc(":count recording didn't upload|:count recordings didn't upload", s.failed), action: "retry" };
  if (s.pending > 0 && s.waiting) return { tone: "problem", text: tc(":count waiting to upload", s.pending), action: "retry" };
  if (s.syncError) return { tone: "problem", text: t("Couldn't sync"), action: "sync" };
  if (s.pending > 0) return { tone: "busy", text: tc("Uploading :count recording…|Uploading :count recordings…", s.pending) };
  if (s.syncing) return { tone: "busy", text: t("Syncing…") };
  return { tone: "ok", text: s.auto === null ? t("Synced") : s.auto ? t("Synced · Auto-record on") : t("Synced · Auto-record off") };
}

const ACTION_WORDS = { fix: "Fix", retry: "Retry", sync: "Retry" } as const;

export function PanelStatus({ status, auto, pending, waiting, failed, onSync, onFix, onRetry, onAutoRecord }: {
  status: ShellStatus;
  auto: boolean | null;
  pending: number;
  waiting: boolean;
  failed: number;
  onSync: () => void;
  onFix: () => void;
  onRetry: () => void;
  /** Turns Auto-record calls & meetings on or off; none where nothing records. */
  onAutoRecord?: () => void;
}) {
  const clock = useSyncClock();
  const line = panelLine({ status, auto, syncing: clock.syncing, syncError: clock.error ?? null, pending, waiting, failed });
  const button = useRef<HTMLButtonElement>(null);
  const [at, setAt] = useState<{ x: number; y: number } | null>(null);
  const act = { fix: onFix, retry: onRetry, sync: onSync };
  const details: MenuItem[] = [
    ...(line.action === "retry" ? [{ label: t("Retry"), icon: Icons.RefreshIcon, onPick: onRetry }] : []),
    ...(line.action === "fix" ? [{ label: t("Fix…"), icon: Icons.ReadyIcon, onPick: onFix }] : []),
    { label: t("Sync now"), icon: Icons.RefreshIcon, onPick: onSync, disabled: clock.syncing },
    ...(onAutoRecord && auto !== null ? [{ label: t("Auto-record calls & meetings"), checked: auto, onPick: onAutoRecord, separator: true }] : []),
  ];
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
        title={clock.error ? t("Couldn't sync: :error", { error: clock.error }) : clock.words} onClick={() => (at ? setAt(null) : open())}>
        <span className="el-panel-status__mark" aria-hidden="true">
          {line.tone === "ok" ? <Icon icon={Icons.CheckIcon} /> : line.tone === "problem" ? <Icon icon={Icons.WarningIcon} />
            : line.tone === "busy" ? <span className="el-spinner" /> : <span className="el-status el-status--recording"><span className="el-status__dot" /></span>}
        </span>
        <span className="el-panel-status__text" dir="auto" role="status">{line.text}</span>
        {line.time && <span className="el-panel-status__time el-num" dir="ltr">{` · ${line.time}`}</span>}
      </button>
      {line.action && (
        <>
          <span className="el-panel-status__sep" aria-hidden="true">{" · "}</span>
          <button type="button" className="el-panel-status__action" onClick={act[line.action]}>{t(ACTION_WORDS[line.action])}</button>
        </>
      )}
      {at && <ContextMenu label={t("Status and sync")} items={details} at={at} above onClose={() => setAt(null)} />}
    </div>
  );
}
