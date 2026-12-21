// "Check my setup" (V23-27): about 20 seconds before a call that say whether this computer hears you and the other side.
// Two meters, You and Them, from the core's local levels; nothing is recorded or sent, and no minutes are used. It starts
// as it opens and ends early once both sides were heard; then plain fixes with the one button each needs: the
// microphone's permission, a Mac's System Audio Recording, Windows's sound output, and headphones when the microphone
// hears the speakers. Opened from the Assistant page and from its first-run card (`onCheck`).
import { useEffect, useRef, useState } from "react";
import { api, listenTo, type SettingsPane, type SetupResult } from "../../lib/ipc";
import { meterLevel } from "../../lib/controls";
import { fillWidth } from "../../lib/motion";
import { lineDir, t } from "../../i18n";
import { Button, HealthCheckRow, Progress, Sheet, type HealthState } from "../components";

/** The check's longest run (the core's `setup_check::LONGEST`), for its progress. */
export const SETUP_SECONDS = 20;

export const SETUP_LINE = "About 20 seconds. Say a few words, then play any video to test the other side. Nothing is recorded and no minutes are used.";

/** Why the check can't start now (the core's `SETUP_BUSY`). */
export const SETUP_BUSY = "Finish the call, recording, dictation or voice note first, then check your setup.";

/** One line of the result: how it stands, what it found, and the one fix it needs; a tip needs none. */
export type SetupLine = { key: "me" | "them" | "echo"; state: HealthState; tip?: boolean; title: string; detail: string | null; fix: { label: string; pane: SettingsPane } | null };

/** What the check found, as lines (pure): You, Them, and the speakers heard in the microphone. */
export function setupLines(r: SetupResult): SetupLine[] {
  const lines: SetupLine[] = [];
  switch (r.me) {
    case "heard":
      lines.push({ key: "me", state: "ok", title: t("You: heard"), detail: null, fix: null });
      break;
    case "nothing":
      lines.push({ key: "me", state: "problem", title: t("You: not heard"), detail: t("No sound comes in from your microphone. Allow EchoLedger to use it, then check again."),
        fix: r.platform === "other" ? null : { label: t("Open microphone settings"), pane: "microphone" } });
      break;
    default:
      lines.push({ key: "me", state: "limited", title: t("You: too quiet"), detail: t("Say a few words close to the microphone, or choose another one in Settings › Microphone & audio."), fix: null });
  }
  const allow = { label: t("Open System Audio Recording"), pane: "call_audio" as const };
  if (r.them === "heard") {
    lines.push({ key: "them", state: "ok", title: t("The other side: heard"), detail: null, fix: null });
  } else if (r.them === "not_allowed") {
    lines.push({ key: "them", state: "problem", title: t("The other side: not heard"), detail: t("EchoLedger isn't allowed to hear this Mac's sound. Turn it on in System Audio Recording, then check again."), fix: allow });
  } else if (r.platform === "macos") {
    lines.push({ key: "them", state: "limited", title: t("The other side: not heard"), detail: t("Play any video with sound while the check runs. If you did, turn on EchoLedger in System Audio Recording."), fix: allow });
  } else if (r.platform === "windows") {
    lines.push({ key: "them", state: "limited", title: t("The other side: not heard"), detail: t("Play any video with sound while the check runs. If you did, choose the speakers or headphones you use for calls as the output."),
      fix: { label: t("Open sound output"), pane: "call_audio" } });
  } else {
    lines.push({ key: "them", state: "limited", title: t("The other side: not heard"), detail: t("Play any video with sound while the check runs."), fix: null });
  }
  if (r.echo && !r.headphones) {
    // A tip, not a fix: the call works; the other person may hear themselves.
    lines.push({ key: "echo", state: "limited", tip: true, title: t("Tip: wear headphones"), detail: t("Your microphone hears your speakers, so the other person may hear themselves."), fix: null });
  }
  return lines;
}

/** Both sides were heard. */
export function setupPassed(r: SetupResult): boolean {
  return r.me === "heard" && r.them === "heard";
}

function Meter({ label, level }: { label: string; level: number }) {
  return (
    <span className="el-meter el-meter--wide" role="meter" aria-label={label} aria-valuemin={0} aria-valuemax={100} aria-valuenow={Math.round(level * 100)}>
      <span className="el-meter__fill" style={fillWidth(level)} />
    </span>
  );
}

type Phase = { kind: "running"; since: number } | { kind: "done"; result: SetupResult } | { kind: "failed"; busy: boolean };

/** Each check's name for the core: a number this window never used before, so a Stop only ever stops its own check. */
let lastRun = 0;
export function nextRun(): number {
  lastRun = Math.max(lastRun + 1, Date.now());
  return lastRun;
}

/** The check in a sheet: it runs as it opens; closing it stops a check that still runs. */
export function SetupCheck({ open, onClose }: { open: boolean; onClose: () => void }) {
  if (!open) return null;
  return <SetupCheckPanel onClose={onClose} />;
}

function SetupCheckPanel({ onClose }: { onClose: () => void }) {
  const [phase, setPhase] = useState<Phase>({ kind: "running", since: Date.now() });
  const [levels, setLevels] = useState<[number, number]>([0, 0]);
  const [now, setNow] = useState(Date.now());
  const [again, setAgain] = useState(0);
  const current = useRef(0);
  // One check a run (Check again starts the next): its levels, its answer; closed or run again while it runs, the core
  // stops it at once (and answers with what it heard, which nothing reads any more).
  useEffect(() => {
    let live = true;
    const run = nextRun();
    current.current = run;
    setPhase({ kind: "running", since: Date.now() });
    setLevels([0, 0]);
    const un = listenTo("assist:setup_level", (l) => live && setLevels(l));
    api.assistSetupCheck(run).then(
      (result) => live && setPhase({ kind: "done", result }),
      (e) => live && setPhase({ kind: "failed", busy: (e as { code?: string } | null)?.code === "setup_check_busy" }),
    );
    return () => {
      live = false;
      un.then((f) => f()).catch(() => undefined);
      void api.assistSetupCheckStop(run).catch(() => undefined);
    };
  }, [again]);
  const running = phase.kind === "running";
  useEffect(() => {
    if (!running) return;
    const timer = window.setInterval(() => setNow(Date.now()), 250);
    return () => window.clearInterval(timer);
  }, [running]);

  const elapsed = running ? Math.min(SETUP_SECONDS, Math.max(0, Math.floor((now - phase.since) / 1000))) : SETUP_SECONDS;
  const lines = phase.kind === "done" ? setupLines(phase.result) : [];
  const verdict = phase.kind !== "done" ? null
    : setupPassed(phase.result) ? t("You're ready. You and the other side are heard.")
      : phase.result.stopped ? t("Stopped before the end. Here is what was heard.")
        : t("Something needs a fix before your call.");
  const failure = phase.kind === "failed" ? (phase.busy ? t(SETUP_BUSY) : t("The check didn't start. Try again.")) : null;
  // Stop and Check again are one button (focus stays on it as the check ends), and Done keeps its own place: no button
  // moves under the pointer.
  const actions = (
    <>
      <Button variant="secondary" onClick={() => (running ? void api.assistSetupCheckStop(current.current).catch(() => undefined) : setAgain((n) => n + 1))}>
        {running ? t("Stop") : t("Check again")}
      </Button>
      <Button variant="primary" onClick={onClose}>{t("Done")}</Button>
    </>
  );
  return (
    // A sheet the window's height: its buttons stay at its foot whatever the check shows, so none moves as it ends.
    <Sheet open title={t("Check my setup")} description={t(SETUP_LINE)} onClose={onClose} actions={actions}>
      <div className="el-setup-check" data-testid="setup-check">
        {running && (
          <>
            <div className="el-setup-check__meters">
              <span className="el-setup-check__side"><span className="el-body-strong">{t("You")}</span><Meter label={t("Your microphone's level")} level={meterLevel(levels[0])} /></span>
              <span className="el-setup-check__side"><span className="el-body-strong">{t("Them")}</span><Meter label={t("The other side's level")} level={meterLevel(levels[1])} /></span>
            </div>
            <p className="el-secondary" dir="auto">{t("Play any video to test the other side.")}</p>
            <Progress label={t("Checking…")} value={elapsed} max={SETUP_SECONDS} valueText={t("Checking…")} />
          </>
        )}
        {/* Mounted from the start, so the verdict is announced as it comes. */}
        <p className="el-body-strong el-setup-check__verdict" role="status" dir={verdict ? lineDir(verdict) : undefined}>{verdict}</p>
        {lines.length > 0 && (
          <ul className="el-setup-check__lines">
            {lines.map((line) => (
              <HealthCheckRow key={line.key} state={line.state} title={line.title} detail={line.detail ?? undefined}
                stateLabel={line.state === "ok" ? t("OK") : line.tip ? t("Tip") : t("Needs a fix")}
                action={line.fix ? <Button size="sm" onClick={() => void api.openPrivacySettings(line.fix!.pane).catch(() => undefined)}>{line.fix.label}</Button> : undefined} />
            ))}
          </ul>
        )}
        {failure && <p className="el-field__error" role="alert" dir={lineDir(failure)}>{failure}</p>}
      </div>
    </Sheet>
  );
}
