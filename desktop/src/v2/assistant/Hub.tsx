// The Assistant page (V23-22, CA-B1), in place of Coach while `ca_prep_v2` is on: "Call Assistant" and its line;
// during a call with no assistant on it, "On a call · WhatsApp · 2:15 [Get help on this call]"; on the first visit,
// how it works; three equal choices (Job interview, Client or boss meeting, Practice), none chosen the first time and
// the last one remembered, "Free" on Practice only on the Free plan; More types; Coming up, Past sessions, and the
// "On every call" switch. A choice opens its Get ready (PrepForm) with one click.
import { useEffect, useId, useRef, useState, type KeyboardEvent } from "react";
import { newNames } from "../../i18n/names";
import { isolate, isRtl, lineDir, t, useLanguage } from "../../i18n";
import { api, type AssistPrepV2, type Settings } from "../../lib/ipc";
import { formatWhen } from "../../lib/format";
import { sourceLabel } from "../../lib/controls";
import { useEntitlements } from "../../lib/entitlements";
import { unlessStarting } from "../../lib/assistButton";
import { useAccount } from "../../views/main/AccountSettings";
import { Badge, Button, Card, EmptyState, Icon, Icons, List, ListRow, Loading, SkeletonRow, Toggle } from "../components";
import { assist, type Prep } from "../assist/adapter";
import { PanelToggle } from "../shell/NavRail";
import { useAssistHelp } from "../live/offered";
import { RENAME_NOTICE } from "../../i18n/names";
import { useRenameNotice } from "../live/CoachV2";
import { HowItWorks } from "./HowItWorks";
import { PrepForm } from "./PrepForm";
import { clock, getReady, HOW_IT_WORKS_KEY, KIND_KEY, KIND_WORDS, kindOf, lastKind, MAIN_KINDS, MORE_KINDS, remember, remembered, type CallKind } from "./prep";
import "./assistant.css";

export const HUB_TITLE = "Call Assistant";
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
  /** The call being recorded now, for "Get help on this call" and Start; null when none is. */
  call: { clientRef: string; sourceApp: string; startedAt: string } | null;
  run: <T>(fn: () => Promise<T>, ok?: string) => Promise<T | undefined>;
  /** Counts the menus' Practice picks: each opens Practice. */
  practiceRequest?: number;
  /** ca_tiers: Light, Standard and Best under the boxes. */
  tiersOn: boolean;
};

/** The call's time so far (m:ss), from when it started; ticks each second. */
function useCallTime(startedAt: string | null): string | null {
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    if (!startedAt) return;
    const id = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(id);
  }, [startedAt]);
  const started = startedAt ? Date.parse(startedAt) : NaN;
  return Number.isFinite(started) ? clock((now - started) / 1000) : null;
}

/** The three equal choices: a radio group (arrow keys move), each opening its Get ready. */
function Choices({ chosen, free, onChoose }: { chosen: CallKind | null; free: boolean; onChoose: (kind: CallKind) => void }) {
  const id = useId();
  const refs = useRef<(HTMLButtonElement | null)[]>([]);
  const focusAt = chosen ? Math.max(0, MAIN_KINDS.indexOf(chosen)) : 0;
  const keyDown = (e: KeyboardEvent<HTMLDivElement>) => {
    const forward = isRtl() ? "ArrowLeft" : "ArrowRight";
    const back = isRtl() ? "ArrowRight" : "ArrowLeft";
    const at = refs.current.findIndex((b) => b === document.activeElement);
    if (at < 0) return;
    const next = e.key === forward || e.key === "ArrowDown" ? (at + 1) % MAIN_KINDS.length : e.key === back || e.key === "ArrowUp" ? (at + MAIN_KINDS.length - 1) % MAIN_KINDS.length : null;
    if (next === null) return;
    e.preventDefault();
    refs.current[next]?.focus();
  };
  return (
    <div className="el-hub-choices" role="radiogroup" aria-labelledby={id} onKeyDown={keyDown}>
      <h2 className="el-visually-hidden" id={id}>{t("What kind of call?")}</h2>
      {MAIN_KINDS.map((kind, i) => (
        <button key={kind} ref={(el) => { refs.current[i] = el; }} type="button" role="radio" aria-checked={chosen === kind} tabIndex={i === focusAt ? 0 : -1}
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

/** Coming up (scheduled and waiting) or Past sessions: a row opens its prep; Coming up's rows have Start. */
function Sessions({ title, status, onOpen, onStart, attempt, onRetry }: {
  title: string;
  status: "scheduled" | "done";
  onOpen: (p: Prep) => void;
  onStart?: (p: Prep) => void;
  attempt: number;
  onRetry: () => void;
}) {
  const [rows, setRows] = useState<Prep[] | null>(null);
  const [failed, setFailed] = useState(false);
  useEffect(() => {
    let live = true;
    setFailed(false);
    assist.preps(status).then((p) => live && setRows(Array.isArray(p) ? p.slice(0, status === "done" ? 5 : 20) : []), () => live && setFailed(true));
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
              return (
                <ListRow key={p.id} compact icon={status === "done" ? Icons.HeadsetIcon : Icons.ClockIcon} iconStyle="plain" title={p.title || kind}
                  meta={[kind, p.counterpart ? named(p.counterpart) : null, p.scheduled_at ? formatWhen(p.scheduled_at) : null].filter(Boolean).join(" · ")}
                  badge={p.status === "armed" ? <Badge tone="success">{t("Ready")}</Badge> : undefined} chevron={!onStart} onClick={() => onOpen(p)}
                  actions={onStart ? <Button size="sm" variant="secondary" onClick={() => onStart(p)}>{p.status === "armed" ? t("Start") : t("Continue")}</Button> : undefined}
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
  const seq = useRef(0);
  const helpOffered = useAssistHelp(call?.clientRef ?? null);
  const callTime = useCallTime(call?.startedAt ?? null);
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
  const onCall = call && helpOffered ? [t("On a call"), sourceLabel(call.sourceApp) === "Recording" ? null : t(sourceLabel(call.sourceApp)), callTime].filter(Boolean).join(" · ") : null;

  return (
    <div className="el-page el-page--narrow el-hub" data-v2="assistant">
      <header className="el-page__head"><PanelToggle /><h1 className="el-title-l">{t(HUB_TITLE)}</h1></header>
      <p className="el-secondary el-page__line" dir="auto">{t(HUB_LINE)}</p>
      {renamed && <p className="el-secondary el-coach-renamed" role="note" dir="auto" data-testid="assist-renamed">{t(RENAME_NOTICE)}</p>}

      {onCall && (
        <Card className="el-hub-now">
          <span className="el-hub-now__line" dir={lineDir(onCall)}><Icon icon={Icons.PhoneIcon} /><span className="el-tabular">{onCall}</span></span>
          <Button size="sm" variant="primary" icon={Icons.HeadsetIcon} loading={helping} loadingLabel={t("Starting…")} onClick={() => void helpNow()}>{t("Get help on this call")}</Button>
        </Card>
      )}

      {!howSeen && <HowItWorks onOk={seeHow} onPractice={() => { seeHow(); choose("practice"); }} />}

      <Choices chosen={chosen} free={free} onChoose={(kind) => choose(kind)} />
      <p className="el-hub-more" dir="auto">
        <span className="el-secondary">{t("More types:")}</span>
        {MORE_KINDS.map((kind) => (
          <Button key={kind} size="sm" variant="quiet" onClick={() => choose(kind)}>{t(KIND_WORDS[kind].name)}</Button>
        ))}
      </p>
      {problem && <p className="el-field__error" role="alert" dir={lineDir(problem)}>{problem}</p>}

      <Sessions title={t("Coming up")} status="scheduled" onOpen={(p) => void openPrep(p)} onStart={startPrep} attempt={attempt} onRetry={() => setAttempt((n) => n + 1)} />
      <Sessions title={t("Past sessions")} status="done" onOpen={(p) => void openPrep(p)} attempt={attempt} onRetry={() => setAttempt((n) => n + 1)} />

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
