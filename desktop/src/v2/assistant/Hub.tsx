// The Assistant page (V23-22, CA-B1), in place of Coach while `ca_prep_v2` is on: "Call Assistant" and its line;
// during a call with no assistant on it, "On a call · WhatsApp · 2:15 [Get help on this call]"; on the first visit
// (never during a call), how it works; three equal choices (Client or boss meeting, Job interview, Practice), none marked the first time and
// the last one marked after, "Free" on Practice only on the Free plan; More types; Coming up (the scheduled, the armed
// and the drafts with something in them), Past sessions, and the "On every call" switch. A choice opens its Get ready
// (PrepForm) with one click.
import { useEffect, useId, useRef, useState } from "react";
import { newNames } from "../../i18n/names";
import { isolate, isRtl, lineDir, t, useLanguage } from "../../i18n";
import { api, type AssistPrepV2, type Settings } from "../../lib/ipc";
import { dayMonth, formatWhen } from "../../lib/format";
import { elapsedAt, sourceLabel, type TimerAnchor } from "../../lib/controls";
import { useEntitlements } from "../../lib/entitlements";
import { unlessStarting } from "../../lib/assistButton";
import { useAccount } from "../../views/main/AccountSettings";
import { Badge, Button, Card, Dialog, EmptyState, Icon, Icons, List, ListRow, Loading, SkeletonRow, Toggle } from "../components";
import { assist, type Prep } from "../assist/adapter";
import { PanelToggle } from "../shell/NavRail";
import { useAssistHelp } from "../live/offered";
import { useRecordedMs } from "../../lib/recordedClock";
import { RENAME_NOTICE } from "../../i18n/names";
import { useRenameNotice } from "../live/CoachV2";
import { HowItWorks } from "./HowItWorks";
import { SetupCheck } from "./SetupCheck";
import { PrepForm } from "./PrepForm";
import { clock, comingUp, comingUpMeta, getReady, HOW_IT_WORKS_KEY, KIND_KEY, KIND_WORDS, kindOf, lastKind, MAIN_KINDS, MORE_KINDS, remember, remembered, type CallKind } from "./prep";
import "./assistant.css";

export const HUB_TITLE = "Call Assistant";
/** The page's Check my setup row (V23-27). */
export const CHECK_LINE = "About 20 seconds. Makes sure you and the other side are heard. Uses no minutes.";
/** Check my setup waits for the call: it needs the microphone and the call's sound to itself. */
export const CHECK_AFTER_CALL = "You can check your setup once this call ends.";
export const HUB_LINE = "Get ready for an interview or a client call. Get help while you talk, on a private card hidden from screen share.";

const KIND_ICONS: Record<CallKind, typeof Icons.MicIcon> = {
  interview: Icons.BriefcaseIcon,
  client: Icons.MeetingIcon,
  practice: Icons.PracticeIcon,
  new_client: Icons.MeetingIcon,
  general: Icons.ChatAppIcon,
};

export type HubProps = {
  projects: { id: string; name: string }[];
  /** The call being recorded now, for "Get help on this call" and Start, with its recorded time (the core's, which stands
   * still while paused); null when none is. */
  call: { clientRef: string; sourceApp: string; startedAt: string; elapsedMs?: number; paused?: boolean } | null;
  run: <T>(fn: () => Promise<T>, ok?: string) => Promise<T | undefined>;
  /** Counts the menus' Practice picks: each opens Practice. */
  practiceRequest?: number;
  /** ca_tiers: Light, Standard and Best under the boxes. */
  tiersOn: boolean;
};

/**
 * The call's recorded time (m:ss), on the window's one recording clock (lib/recordedClock), the side bar's too: the two
 * never differ by a second. Without that clock (the gallery, a page's own tests): the core's elapsed time as given; a
 * core that sent none, from when the call started, ticking each second here and standing still while paused.
 */
export function useCallTime(core: number | null | undefined, paused: boolean, startedAt: string | null): string | null {
  const elapsedMs = useRecordedMs(core);
  const given = typeof elapsedMs === "number";
  const [anchor, setAnchor] = useState<TimerAnchor | null>(null);
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    if (given) return;
    const at = Date.now();
    const started = startedAt ? Date.parse(startedAt) : NaN;
    const elapsed = Number.isFinite(started) ? Math.max(0, at - started) : null;
    setAnchor(elapsed === null ? null : { elapsedMs: elapsed, at, running: !paused });
    setNow(at);
    if (elapsed === null || paused) return;
    const id = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(id);
  }, [given, paused, startedAt]);
  if (given) return clock(elapsedMs / 1000);
  return anchor ? clock(elapsedAt(anchor, now) / 1000) : null;
}

/** The call's row: "On a call · Zoom · 2:15", its time on the window's one clock (only this line draws again as it ticks). */
function OnCallLine({ call }: { call: NonNullable<HubProps["call"]> }) {
  const time = useCallTime(call.elapsedMs, !!call.paused, call.startedAt);
  const line = [t("On a call"), sourceLabel(call.sourceApp) === "Recording" ? null : t(sourceLabel(call.sourceApp)), time].filter(Boolean).join(" · ");
  return <span className="el-hub-now__line" dir={lineDir(line)}><Icon icon={Icons.PhoneIcon} /><span className="el-tabular">{line}</span></span>;
}

/** The three equal choices: plain buttons, each opening its Get ready; the last one chosen is marked (aria-current). */
function Choices({ chosen, free, onChoose }: { chosen: CallKind | null; free: boolean; onChoose: (kind: CallKind) => void }) {
  const id = useId();
  return (
    <div className="el-hub-choices" role="group" aria-labelledby={id}>
      <h2 className="el-visually-hidden" id={id}>{t("What kind of call?")}</h2>
      {MAIN_KINDS.map((kind) => (
        <button key={kind} type="button" aria-current={chosen === kind ? "true" : undefined}
          className={`el-hub-choice${chosen === kind ? " el-hub-choice--chosen" : ""}`} data-kind={kind} onClick={() => onChoose(kind)}>
          <span className="el-hub-choice__top">
            <span className="el-hub-choice__icon" aria-hidden="true"><Icon icon={KIND_ICONS[kind]} size="lg" /></span>
            {kind === "practice" && free && <Badge tone="accent">{t("Free")}</Badge>}
            {chosen === kind && <span className="el-hub-choice__check" aria-hidden="true"><Icon icon={Icons.CheckIcon} /></span>}
          </span>
          <span className="el-title-s el-hub-choice__name" dir="auto">{t(KIND_WORDS[kind].name)}</span>
          <span className="el-secondary el-hub-choice__line" dir="auto">{t(KIND_WORDS[kind].line)}</span>
        </button>
      ))}
    </div>
  );
}

/**
 * Coming up or Past sessions: a row opens its prep. Coming up reads every prep (the server's list with no status) and
 * keeps the armed, the scheduled and the drafts with something in them, in that order; an armed row has Start, the
 * others Continue, which opens the prep and never schedules it; each has Delete.
 */
function Sessions({ title, status, onOpen, onStart, onDelete, attempt, onRetry }: {
  title: string;
  status: "coming" | "done";
  onOpen: (p: Prep) => void;
  /** Start for an armed prep (Coming up only). */
  onStart?: (p: Prep) => void;
  /** Delete, after the person says so (Coming up only). */
  onDelete?: (p: Prep) => void;
  attempt: number;
  onRetry: () => void;
}) {
  const [rows, setRows] = useState<Prep[] | null>(null);
  const [failed, setFailed] = useState(false);
  useEffect(() => {
    let live = true;
    setFailed(false);
    const read = status === "done" ? assist.preps("done") : assist.preps(null).then((all) => (Array.isArray(all) ? comingUp(all) : []));
    read.then((p) => live && setRows(Array.isArray(p) ? p.slice(0, status === "done" ? 5 : 20) : []), () => live && setFailed(true));
    return () => {
      live = false;
    };
  }, [status, attempt]);
  // Empty: the section is not shown.
  if (rows?.length === 0 && !failed) return null;
  const named = (name: string) => (isRtl() ? isolate(name) : name);
  return (
    <section className="el-group" aria-label={title}>
      <h2 className="el-caption el-body-strong el-group__title">{title}</h2>
      <Card>
        {failed && !rows ? (
          <EmptyState tone="error" icon={Icons.ErrorIcon} title={t("Sessions didn't load")} body={t("EchoLedger couldn't reach the server. You can still start a new session.")}
            action={<Button onClick={onRetry}>{t("Try again")}</Button>} />
        ) : !rows ? (
          <Loading label={t("Loading sessions")}><div className="el-group__rows"><SkeletonRow end={false} /><SkeletonRow end={false} /></div></Loading>
        ) : (
          <List label={title} className="el-group__rows">
            {rows.map((p) => {
              const kind = t(KIND_WORDS[kindOf(p.meeting_type)].name);
              const title = p.title?.trim() || kind;
              // An untitled one is named by its kind already: its second line never says it again.
              const meta = comingUpMeta({ ...p, counterpart: p.counterpart ? named(p.counterpart) : "" }, kind, (iso) => formatWhen(iso), (iso) => dayMonth(new Date(iso)));
              return (
                <ListRow key={p.id} compact icon={status === "done" ? Icons.HeadsetIcon : Icons.ClockIcon} iconStyle="plain" title={title}
                  meta={meta.join(" · ")}
                  badge={p.status === "armed" ? <Badge tone="success">{t("Ready")}</Badge> : undefined} chevron={!onStart} onClick={() => onOpen(p)}
                  actions={onStart ? (
                    <>
                      {p.status === "armed"
                        ? <Button size="sm" variant="secondary" onClick={() => onStart(p)}>{t("Start")}</Button>
                        : <Button size="sm" variant="secondary" onClick={() => onOpen(p)}>{t("Continue")}</Button>}
                      {onDelete && <Button size="sm" variant="quiet" icon={Icons.TrashIcon} aria-label={t("Delete :name", { name: title })} onClick={() => onDelete(p)} />}
                    </>
                  ) : undefined}
                  actionsShown="always" />
              );
            })}
          </List>
        )}
      </Card>
    </section>
  );
}

export function Hub({ projects, call, run, practiceRequest = 0, tiersOn }: HubProps) {
  useLanguage();
  const entitlements = useEntitlements();
  const [account] = useAccount();
  const [open, setOpen] = useState<{ kind: CallKind; prep: AssistPrepV2 | null; seq: number } | null>(null);
  const [chosen, setChosen] = useState<CallKind | null>(() => lastKind());
  const [howSeen, setHowSeen] = useState(() => remembered(HOW_IT_WORKS_KEY) === "1");
  const [settings, setSettings] = useState<Settings | null>(null);
  const [helping, setHelping] = useState(false);
  const [attempt, setAttempt] = useState(0);
  const [problem, setProblem] = useState<string | null>(null);
  const [checking, setChecking] = useState(false);
  const checkLineId = useId();
  const [deleting, setDeleting] = useState<Prep | null>(null);
  const seq = useRef(0);
  const helpOffered = useAssistHelp(call?.clientRef ?? null);
  const named = newNames();
  const renamed = useRenameNotice(named, !!settings && (settings.assistHintLevel != null || settings.assistThinking != null || settings.assistEveryCall));
  useEffect(() => {
    api.settings().then(setSettings, () => undefined);
  }, []);

  const choose = (kind: CallKind, prep: AssistPrepV2 | null = null) => {
    if (MAIN_KINDS.includes(kind) || MORE_KINDS.includes(kind)) remember(KIND_KEY, kind);
    setChosen(kind);
    setOpen({ kind, prep, seq: ++seq.current });
  };
  useEffect(() => {
    if (practiceRequest > 0) choose("practice");
  }, [practiceRequest]); // eslint-disable-line react-hooks/exhaustive-deps
  const seeHow = () => {
    remember(HOW_IT_WORKS_KEY, "1");
    setHowSeen(true);
  };
  const openPrep = async (p: Prep) => {
    setProblem(null);
    try {
      choose(kindOf(p.meeting_type), await getReady.get(p.id));
    } catch {
      setProblem(t("This session didn't open. Try again."));
    }
  };
  // A session the person prepared goes after they say so: its notes, files and voice notes now; their project files and
  // saved CVs stay, and the calls started from it keep their reports.
  const deletePrep = (p: Prep) => {
    setDeleting(null);
    void run(async () => {
      await api.assistPrepDelete(p.id);
      setAttempt((n) => n + 1);
      return true;
    }, t("Session deleted"));
  };
  const startPrep = (p: Prep) => {
    void run(async () => {
      if (call) await unlessStarting(() => assist.start(p.id, p.mode, call.clientRef));
      else await assist.schedule(p.id, new Date().toISOString());
      setAttempt((n) => n + 1);
    });
  };

  if (open) {
    const first = (account?.name ?? "").trim().split(/\s+/)[0] ?? "";
    return (
      <PrepForm key={open.seq} kind={open.kind} prep={open.prep} projects={projects} callRef={call?.clientRef ?? null} entitlements={entitlements}
        tiersOn={tiersOn} profileName={first} onBack={() => { setOpen(null); setAttempt((n) => n + 1); }} onStarted={() => { setOpen(null); setAttempt((n) => n + 1); }} />
    );
  }

  const helpNow = async () => {
    if (!call || helping) return;
    setHelping(true);
    try {
      await run(() => unlessStarting(() => api.assistStart(null, null, false, call.clientRef)));
    } finally {
      setHelping(false);
    }
  };
  const everyCall = (on: boolean) => {
    setSettings((s) => (s ? { ...s, assistEveryCall: on } : s));
    void run(async () => {
      setSettings(await api.updateSettings({ assistEveryCall: on }));
      return true;
    }).then((kept) => {
      if (!kept) setSettings((s) => (s ? { ...s, assistEveryCall: !on } : s));
    });
  };
  const free = entitlements?.plan?.key === "free";

  return (
    <div className="el-page el-page--narrow el-hub" data-v2="assistant">
      <header className="el-page__head"><PanelToggle /><h1 className="el-title-l">{t(HUB_TITLE)}</h1></header>
      <p className="el-secondary el-page__line" dir="auto">{t(HUB_LINE)}</p>
      {renamed && <p className="el-secondary el-coach-renamed" role="note" dir="auto" data-testid="assist-renamed">{t(RENAME_NOTICE)}</p>}

      {call && helpOffered && (
        <Card className="el-hub-now">
          <OnCallLine call={call} />
          <Button size="sm" variant="primary" icon={Icons.HeadsetIcon} loading={helping} loadingLabel={t("Starting…")} onClick={() => void helpNow()}>{t("Get help on this call")}</Button>
        </Card>
      )}

      {/* The first time only, and never during a call: then the call's row is what matters. */}
      {!howSeen && !call && <HowItWorks onOk={seeHow} onPractice={() => { seeHow(); choose("practice"); }} onCheck={() => setChecking(true)} />}

      <Choices chosen={chosen} free={free} onChoose={(kind) => choose(kind)} />
      <p className="el-hub-more" dir="auto">
        <span className="el-secondary">{t("More types:")}</span>
        {MORE_KINDS.map((kind) => (
          <Button key={kind} size="sm" variant="quiet" onClick={() => choose(kind)}>{t(KIND_WORDS[kind].name)}</Button>
        ))}
      </p>
      {problem && <p className="el-field__error" role="alert" dir={lineDir(problem)}>{problem}</p>}

      <Sessions title={t("Coming up")} status="coming" onOpen={(p) => void openPrep(p)} onStart={startPrep} onDelete={setDeleting} attempt={attempt} onRetry={() => setAttempt((n) => n + 1)} />
      <Dialog open={!!deleting} alert title={t("Delete this session?")}
        description={t("Its notes, files and voice notes are deleted. Your project files and saved CVs stay. Sessions started from it keep their reports.")}
        onClose={() => setDeleting(null)}
        actions={<><Button onClick={() => setDeleting(null)}>{t("Cancel")}</Button><Button variant="danger" onClick={() => deleting && deletePrep(deleting)}>{t("Delete")}</Button></>} />
      <Sessions title={t("Past sessions")} status="done" onOpen={(p) => void openPrep(p)} attempt={attempt} onRetry={() => setAttempt((n) => n + 1)} />

      <section className="el-group" aria-label={t("Your setup")}>
        <h2 className="el-caption el-body-strong el-group__title">{t("Your setup")}</h2>
        <Card className="el-hub-now el-hub-check">
          <span className="el-hub-check__text">
            <span className="el-body-strong" dir="auto">{t("Check my setup")}</span>
            <span className="el-secondary" id={checkLineId} dir="auto">{call ? t(CHECK_AFTER_CALL) : t(CHECK_LINE)}</span>
          </span>
          <Button size="sm" variant="secondary" disabled={!!call} aria-describedby={checkLineId} onClick={() => setChecking(true)}>{t("Check")}</Button>
        </Card>
      </section>
      <SetupCheck open={checking} onClose={() => setChecking(false)} />

      <section className="el-group" aria-label={t("On every call")}>
        <h2 className="el-caption el-body-strong el-group__title">{t("On every call")}</h2>
        <Card className="el-live-tool">
          <Toggle label={t("Help on every call automatically")} checked={!!settings?.assistEveryCall} disabled={!settings}
            hint={t("Starts Live Assist on every call that records by itself, with no prep. Each call uses your plan's Live Assist minutes.")}
            onChange={everyCall} />
        </Card>
      </section>
    </div>
  );
}
