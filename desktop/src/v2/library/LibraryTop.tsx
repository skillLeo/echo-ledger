// The top of the Library when Library is where the app starts (PLAN_V2_PARITY 2: Home is removed as a tab): the
// get-started checklist as a card that can be hidden, until setup is done. The first day (PR-H06): it asks once what
// EchoLedger is for (calls, meetings or interviews), which adds that answer's step, with a sample recording to explore;
// while the account is on its free Pro trial, a line above it says the days left. What needs the person is the sidebar's
// Needs you now (PLAN_LIBRARY_FILTERS: it took the Library header's "6 need you" button's place).
import { useEffect, useId, useState } from "react";
import { api, errorMessage, type AppStatus, type LibraryItem } from "../../lib/ipc";
import { useReadyReport } from "../../views/main/ReadyCheck";
import { accessOf, usePermissions, WINDOWS_OFF } from "../../views/main/Permissions";
import { permissionKinds } from "../setup/SetupHealth";
import { checklist, type ChecklistItem } from "../home/HomeV2";
import { Button, Card, Icon, Icons } from "../components";
import type { IconType } from "../components/Button";
import { trialOffer, useEntitlements } from "../../lib/entitlements";
import { startTrialInBrowser, trialLine } from "../../lib/trial";
import { askAboutLogin, asksAboutLogin, decideFirstDay, markFirstDay, setUseCase, useFirstDay, type UseCase } from "../home/firstDay";
import { SampleRecording } from "./SampleRecording";
import { t, useLanguage } from "../../i18n";

const HIDDEN_KEY = "echoledger-library-setup-hidden";
const readHidden = () => {
  try {
    return window.localStorage.getItem(HIDDEN_KEY) === "1";
  } catch {
    return false;
  }
};

/**
 * Where the Library's needs-action banner, now gone, kept what its × dismissed: one key per account under this prefix.
 * Nothing reads it any more; it is cleared once so an old dismissal can never hide anything.
 */
export const DISMISSED_PREFIX = "echoledger-library-needs-action-dismissed";
export function forgetDismissed(): void {
  try {
    const store = window.localStorage;
    const stale: string[] = [];
    for (let i = 0; i < store.length; i++) {
      const key = store.key(i);
      if (key?.startsWith(DISMISSED_PREFIX)) stale.push(key);
    }
    stale.forEach((key) => store.removeItem(key));
  } catch {
    // Storage can be unavailable: then there is nothing stored to clear.
  }
}


export type LibraryTopProps = {
  status: AppStatus;
  items: readonly LibraryItem[] | null;
  onSetup: () => void;
  onReadyCheck: () => void;
  onRecord?: () => void;
  /** Calls & meetings settings, where calls are set to record by themselves (the first day's calls and meetings step). */
  onAutoRecord?: () => void;
  /** Coach, for a practice interview; left out where Coach isn't (no Live Assist, a viewer). */
  onCoach?: () => void;
  /** Plan & usage, from the trial's line. */
  onPlan?: () => void;
  /** The server's list has come at least once (LibraryV2): until then an empty list may only be this computer's. */
  synced?: boolean;
  /** The signed-in account (firstDayAccount: server and email), whose first day this is; null until known. */
  account?: string | null;
};

/** What the first day's question offers (PR-H06): each answer's icon, name and one line, in the window's language. */
const useCases = (): readonly { id: UseCase; icon: IconType; title: string; line: string }[] => [
  { id: "calls", icon: Icons.PhoneIcon, title: t("Calls"), line: t("WhatsApp, phone and Zoom calls") },
  { id: "meetings", icon: Icons.UsersIcon, title: t("Meetings"), line: t("Teams, Meet and Zoom meetings") },
  { id: "interviews", icon: Icons.BriefcaseIcon, title: t("Interviews"), line: t("Practice, and get ready for the real one") },
];

export function LibraryTop({ status, items, onSetup, onReadyCheck, onRecord, onAutoRecord, onCoach, onPlan, account = null, synced = false }: LibraryTopProps) {
  useLanguage();
  // An old needs-action dismissal is cleared once (the banner it hid is gone).
  useEffect(() => forgetDismissed(), []);
  const [report] = useReadyReport();
  const [permissions] = usePermissions();
  const [hidden, setHidden] = useState(readHidden);
  const [sampleOpen, setSampleOpen] = useState(false);
  const day = useFirstDay(account);
  const entitlements = useEntitlements();
  const questionId = useId();
  const live = (items ?? []).filter((i) => !i.deleted);
  const kinds = permissionKinds(status.platform);
  const permissionsOk = permissions ? kinds.every((k) => accessOf(permissions, k) === "allowed") : null;
  const known = permissions !== null && (report !== null || status.callsReady != null) && items !== null;
  const ready = report?.ready ?? status.callsReady ?? null;
  // A first day is one where nothing is set up and nothing recorded, the first time this is known for the account (after
  // the server's list has come: a new computer's own list is empty until then): an account already using the app keeps
  // Get started as it was, with no question and no sample.
  // Windows lets every app use the microphone from the start: there an allowed microphone says nothing about a setup.
  const setUp = status.platform === "macos" && permissionsOk === true;
  const fresh = !setUp && ready !== true && live.length === 0;
  useEffect(() => {
    if (known && synced) decideFirstDay(account, fresh);
  }, [known, synced, account, fresh]);
  // Nothing of the first day until it is decided: no question flashes before the server's list.
  const firstDayOn = day.eligible === true;
  const [login, setLogin] = useState<boolean | null>(null);
  const [loginFailed, setLoginFailed] = useState<string | null>(null);
  useEffect(() => {
    if (firstDayOn && asksAboutLogin()) void api.settings().then((s) => {
      setLogin(s.autostart);
      // On already, from the settings: that was the yes.
      if (s.autostart) askAboutLogin(false);
    }, () => undefined);
  }, [firstDayOn]);
  const steps = known && !hidden ? checklist({
    permissionsOk, ready, recordings: live.length,
    ...(firstDayOn ? { useCase: day.useCase, autoRecord: status.autoMode, sample: day.sample, practice: day.practice, coach: !!onCoach, login: login ?? undefined } : {}),
  }) : null;
  const ask = !!steps && firstDayOn && day.useCase === null;
  const trial = trialLine(entitlements?.plan?.trial);
  // A new account from the app may still start its free trial on the console's trial page (2.0.0-bt).
  const offer = trial ? null : trialOffer(entitlements);
  const run = (id: ChecklistItem["id"]) => {
    if (id === "permissions") onSetup();
    else if (id === "ready") onReadyCheck();
    else if (id === "first") onRecord?.();
    // Auto-record on already: what is missing is the permission, or what the Ready check found.
    else if (id === "auto") (!status.autoMode ? onAutoRecord : permissionsOk === true ? onReadyCheck : onSetup)?.();
    else if (id === "practice") onCoach?.();
    else if (id === "login") {
      setLoginFailed(null);
      void api.updateSettings({ autostart: true }).then((s) => {
        setLogin(s.autostart);
        // Still off after a yes: only Windows does that, when the person turned it off in its own settings. Only they can turn it on, there.
        if (s.autostart) askAboutLogin(false);
        else setLoginFailed(t(WINDOWS_OFF));
      }, (e) => setLoginFailed(errorMessage(e)));
    }
    else setSampleOpen(true);
  };
  const hide = () => {
    setHidden(true);
    try {
      window.localStorage.setItem(HIDDEN_KEY, "1");
    } catch {
      // Storage can be unavailable: hidden until the window closes.
    }
  };
  // Opened is enough: closing it ticks its step (ticking on open would close it with the checklist when it is the last).
  const closeSample = () => {
    setSampleOpen(false);
    markFirstDay("sample", account);
  };
  if (!steps && !trial && !offer && !sampleOpen) return null;
  return (
    <div className="el-library-top">
      {trial && (
        <Card className="el-trial-line">
          <span className="el-trial-line__text" data-testid="trial-line" dir="auto">
            <Icon icon={Icons.SparkleIcon} />
            <span>{trial}</span>
          </span>
          {onPlan && <Button size="sm" onClick={onPlan}>{t("See plans")}</Button>}
        </Card>
      )}
      {offer && (
        <Card className="el-trial-line">
          {/* The window's direction, not the first letter's: in Urdu the sentence starts with the plan's English name. */}
          <span className="el-trial-line__text" data-testid="trial-offer-line">
            <Icon icon={Icons.SparkleIcon} />
            <span>{t("Everything in :plan for :days days. No payment needed.", { plan: offer.plan, days: offer.days })}</span>
          </span>
          <Button size="sm" variant="primary" onClick={() => void startTrialInBrowser().catch(() => undefined)}>{t("Start your free trial")}</Button>
        </Card>
      )}
      {steps && (
        <Card className="el-library-setup" label={t("Get started")}>
          <div className="el-group__head">
            <h2 className="el-body-strong">{t("Get started")}</h2>
            <Button size="sm" variant="quiet" icon={Icons.CloseIcon} aria-label={t("Hide Get started")} onClick={hide} />
          </div>
          {ask && (
            <div className="el-first-day">
              <div role="group" aria-labelledby={questionId} className="el-first-day__question">
                <p className="el-body" id={questionId} dir="auto">{t("What will you use EchoLedger for?")}</p>
                <div className="el-first-day__choices">
                  {useCases().map((c) => (
                    <button key={c.id} type="button" className="el-first-day__choice" onClick={() => setUseCase(account, c.id)}>
                      <span className="el-first-day__choice-icon"><Icon icon={c.icon} size="md" /></span>
                      <span className="el-first-day__choice-title el-body-strong">{c.title}</span>
                      <span className="el-first-day__choice-line el-caption el-secondary">{c.line}</span>
                    </button>
                  ))}
                </div>
              </div>
              <Button size="sm" variant="quiet" className="el-first-day__skip" onClick={() => setUseCase(account, "skipped")}>{t("Not now")}</Button>
            </div>
          )}
          <ol className="el-steps" aria-label={t("Get started")}>
            {steps.map((item, i) => (
              <li key={item.id} className={`el-step${item.done ? " el-step--done" : ""}`}>
                <span className="el-step__number" aria-hidden="true">{item.done ? <Icon icon={Icons.CheckIcon} /> : i + 1}</span>
                <div className="el-step__main el-home-check">
                  {/* Home's checklist words (HomeV2.tsx's checklist()), already in the window's language. */}
                  <span className="el-step__title">{item.title}</span>
                  <span className="el-caption">{item.done ? t("Done") : t("To do")}</span>
                  {item.id === "login" && loginFailed && <span className="el-field__error" role="alert" dir="auto">{loginFailed}</span>}
                </div>
                {!item.done && item.id === "login" && <Button size="sm" variant="quiet" onClick={() => { askAboutLogin(false); setLogin(null); }}>{t("Not now")}</Button>}
                {!item.done ? <Button size="sm" onClick={() => run(item.id)}>{item.action}</Button>
                  // The sample can be opened again while the card shows.
                  : item.id === "sample" ? <Button size="sm" variant="quiet" onClick={() => setSampleOpen(true)}>{item.action}</Button> : null}
              </li>
            ))}
          </ol>
        </Card>
      )}
      <SampleRecording open={sampleOpen} onClose={closeSample} />
    </div>
  );
}
