// The first-run wizard in the new design (classic's OnboardingView, the same steps, rules, words and commands):
// permissions (on a Mac a welcome, then each permission as its own step), sign in, a 10-second test, done with the
// recording-consent notice and the screen-share privacy check. Skip setup on every step, and a way back: Back, or a press
// on a step already seen; the same controls stay in Settings. Finishing (or skipping) saves onboardingDone, with the consent tick when it was ticked. Its words are in the
// window's language (after signing in, the account's).
import { useEffect, useRef, useState, type ReactNode } from "react";
import { api, errorMessage, type AppStatus, type PermissionKind, type PermissionsStatus, type ShareCheckView, type TestResult } from "../../lib/ipc";
import { CONSENT_NOTICE, CONSENT_TICK, LEGAL_HINT, RECORDING_SHOWN } from "../../lib/consent";
import { summary, usePrivacyStatus } from "../../lib/privacy";
import { t } from "../../i18n";
import { usePrivacyV2 } from "../../components/ShareVisibility";
import type { Notify } from "../../lib/notice";
import { accessOf, PERMISSION_STEP, stepPlan, type StepAction } from "../../views/main/Permissions";
import { OPEN_SYSTEM_SETTINGS, PATTERN_FLASH, sharePrivacyTop } from "../../views/main/PrivacySettings";
import { testVerdict } from "../../views/main/CaptureSettings";
import { SignInView } from "../../views/main/SignInView";
import { askAboutLogin } from "../home/firstDay";
import { stepsFor, type Step } from "../../views/main/OnboardingView";
import { Wordmark } from "../../components/BrandMark";
import { Button, Card, Checkbox, Icon, Icons } from "../components";
import { edgeAttributes, useScrollEdges } from "../components/scrollEdges";

const PERMISSION_OF: Partial<Record<Step, PermissionKind>> = { Microphone: "microphone", "System audio": "system_audio", "Screen recording": "screen" };

/** The consent notice: the sentence for everyone, and the server's Terms and Privacy once it is known. */
function Consent({ legal }: { legal: boolean }) {
  return (
    <div className="el-wizard__consent" data-testid="consent-notice">
      <p>{t(CONSENT_NOTICE)} {t(RECORDING_SHOWN)}</p>
      {legal && (
        <p className="el-caption el-secondary el-wizard__legal">
          <span>{t(LEGAL_HINT)}</span>
          <span className="el-wizard__links">
            <Button size="sm" variant="quiet" onClick={() => void api.openServerPage("terms").catch(() => undefined)}>{t("Terms")}</Button>
            <Button size="sm" variant="quiet" onClick={() => void api.openServerPage("privacy").catch(() => undefined)}>{t("Privacy")}</Button>
          </span>
        </p>
      )}
    </div>
  );
}

/** Screen-share privacy, checked once before the first call (classic's OnboardingShareCheck). */
function ShareCheck({ platform }: { platform: string }) {
  const status = usePrivacyStatus();
  const privacyV2 = usePrivacyV2();
  const [view, setView] = useState<ShareCheckView | null>(null);
  const [running, setRunning] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const run = async () => {
    setRunning(true);
    setProblem(null);
    try {
      setView(await api.shareCheckRun("onboarding"));
    } catch (e) {
      setProblem(errorMessage(e));
    } finally {
      setRunning(false);
    }
  };
  const line = view ? summary(view, platform, new Date(), status?.apps ?? [], "onboarding") : null;
  const busy = running || !!status?.checkRunning;
  return (
    <section className="el-wizard__group" aria-label={t("Screen-share privacy")} data-testid="onboarding-share-check">
      <h2 className="el-body-strong">{t("Screen-share privacy")}</h2>
      {sharePrivacyTop(status?.hiding, status?.badge, null, privacyV2).map((l) => <p key={l} className="el-caption el-secondary">{t(l)}</p>)}
      <p className="el-caption el-secondary">{t(PATTERN_FLASH)}</p>
      <Button loading={busy} loadingLabel={t("Checking…")} onClick={() => void run()}>{view ? t("Check again") : t("Check screen-share privacy")}</Button>
      {line && (
        <p className={`el-caption${line.tone === "warning" ? " el-row__error" : ""}`} role="status">
          {line.text}
          {line.fix === "open_settings" && <> <Button size="sm" onClick={() => void api.openPrivacySettings("screen").catch(() => undefined)}>{t(OPEN_SYSTEM_SETTINGS)}</Button></>}
          {line.fix === "try_again" && <> <Button size="sm" disabled={busy} onClick={() => void run()}>{t("Try again")}</Button></>}
        </p>
      )}
      {problem && <p className="el-field__error" role="alert">{problem}</p>}
    </section>
  );
}

/** What a step says scrolls when the window is low (with the keyboard too); its buttons stay in sight below it. */
function Page({ name, foot, children }: { name: string; foot?: ReactNode; children: ReactNode }) {
  const body = useRef<HTMLElement>(null);
  const edges = useScrollEdges(body);
  return (
    <>
      <section ref={body} className="el-wizard__body" aria-label={name} tabIndex={edges.above || edges.below ? 0 : undefined} {...edgeAttributes(edges)}>
        {children}
      </section>
      {foot}
    </>
  );
}

export function OnboardingV2({ status, onStatus, onFinished, notify }: {
  status: AppStatus;
  onStatus: (s: AppStatus) => void;
  onFinished: () => void;
  notify: Notify;
}) {
  const steps = stepsFor(status.platform);
  const [step, setStep] = useState<Step>(steps[0]);
  const [permissions, setPermissions] = useState<PermissionsStatus | null>(null);
  const [testing, setTesting] = useState(false);
  const [result, setResult] = useState<TestResult | null>(null);
  const [consent, setConsent] = useState(false);
  // FIX-11: asked here, recommended (ticked): EchoLedger at login (auto-record needs it running) and, on a Mac, its icon
  // in the menu bar. Apple's rule: the person decides; both stay in Settings › Shortcuts & start-up.
  const [atLogin, setAtLogin] = useState(true);
  const [inMenuBar, setInMenuBar] = useState(true);
  const mac = status.platform === "macos";
  const [busy, setBusy] = useState<string | null>(null);
  // A permission request the system refused to show: said on the step, never silent.
  const [askFailed, setAskFailed] = useState<{ kind: PermissionKind; words: string } | null>(null);
  const heading = useRef<HTMLHeadingElement>(null);

  // Read again whenever the window comes back, which is what returning from System Settings looks like.
  useEffect(() => {
    const read = () => api.permissionsStatus().then(setPermissions).catch(() => undefined);
    read();
    window.addEventListener("focus", read);
    return () => window.removeEventListener("focus", read);
  }, []);
  // Each step starts with its title for the keyboard and screen readers; the sign-in form with its email field, so the
  // person can type at once.
  const first = useRef(true);
  const form = step === "Sign in" && !status.paired;
  useEffect(() => {
    if (first.current) {
      first.current = false;
      return;
    }
    if (!form) heading.current?.focus();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [step]);

  /** `answered`: the last step was seen, with its start-up choices as they stand (else only that setup is done is saved). */
  const finish = async (answered = false) => {
    try {
      await api.updateSettings({
        onboardingDone: true, ...(consent ? { consentAcknowledged: true } : {}),
        ...(answered ? { autostart: atLogin, ...(mac ? { menuBarIcon: inMenuBar } : {}) } : {}),
      });
      // Skipped before the last page: the first day's list asks about start-up, once.
      askAboutLogin(!answered);
      onFinished();
    } catch (e) {
      notify(errorMessage(e), true);
    }
  };
  const test = async () => {
    setTesting(true);
    try {
      setResult(await api.testCapture(10));
    } catch (e) {
      notify(errorMessage(e), true);
    } finally {
      setTesting(false);
    }
  };
  const index = steps.indexOf(step);
  // The furthest step seen: every step up to it opens again, from the list above or with Back.
  const [reached, setReached] = useState(0);
  const go = (to: number) => {
    const at = Math.max(0, Math.min(to, steps.length - 1));
    setReached((far) => Math.max(far, at));
    setStep(steps[at]);
  };
  const next = () => go(index + 1);
  const back = index > 0 ? <Button variant="quiet" onClick={() => go(index - 1)}>{t("Back")}</Button> : null;
  const kind = PERMISSION_OF[step];
  /** Whether what a step is for is there: allowed, signed in, both sides heard. Pressing Continue is not enough. */
  const settled = (s: Step): boolean => {
    const asks = PERMISSION_OF[s];
    if (asks) return accessOf(permissions, asks) === "allowed";
    // A PC asks for the microphone at the first recording: only a blocked one is left to be done.
    if (s === "Permissions") return accessOf(permissions, "microphone") !== "denied";
    if (s === "Sign in") return status.paired;
    if (s === "Test") return !!result && result.micHeard && result.systemHeard;
    return true;
  };
  const open = steps.slice(0, -1).filter((s) => !settled(s));
  /** A PC's first step is the welcome too: all it asks about is the microphone, in one line. */
  const nameOf = (s: Step) => t(s === "Permissions" ? "Welcome" : s);
  const actions = (primary: ReactNode) => (
    <div className="el-wizard__actions">
      <Button variant="quiet" onClick={() => void finish(reached === steps.length - 1)}>{t("Skip setup")}</Button>
      <div className="el-wizard__on">{back}{primary}</div>
    </div>
  );
  const title = (text: string) => <h1 className="el-title-l" ref={heading} tabIndex={-1}>{text}</h1>;

  // A permission step's buttons: the same rule every permission step follows (Permissions.tsx stepPlan).
  const permissionButtons = (k: PermissionKind) => {
    const plan = stepPlan(permissions, k);
    const button = (action: StepAction) => {
      const variant = plan.main === action ? "primary" : action === "settings" ? "quiet" : "secondary";
      switch (action) {
        case "reopen":
          return <Button key={action} variant={variant} onClick={() => void api.quitAndReopen().catch((e) => notify(errorMessage(e), true))}>{t("Quit & reopen")}</Button>;
        case "allow":
          return (
            <Button key={action} variant={variant} loading={busy === k} loadingLabel={t("Asking…")} onClick={() => {
              setBusy(k);
              setAskFailed(null);
              void api.permissionRequest(k).then(setPermissions, (e) => setAskFailed({ kind: k, words: errorMessage(e) })).finally(() => setBusy(null));
            }}>{t("Allow")}</Button>
          );
        case "settings":
          return <Button key={action} variant={variant} onClick={() => void api.openPrivacySettings(k).catch(() => undefined)}>{t(plan.settingsLabel)}</Button>;
      }
    };
    return { plan, buttons: <div className="el-wizard__row">{plan.actions.map(button)}</div> };
  };

  return (
    <main className="el-wizard" data-v2="onboarding">
      <Card className="el-wizard__card">
        <Wordmark />
        <ol className="el-wizard__steps" aria-label={t("Setup steps")}>
          {steps.map((s, i) => {
            const seen = i <= reached && i !== index;
            // The last step has nothing of its own to be done: it keeps its dot when someone goes back from it.
            const passed = seen && i < steps.length - 1;
            const done = passed && settled(s);
            const words = (
              <>
                {passed ? <Icon icon={done ? Icons.CheckIcon : Icons.MinusIcon} /> : <span className="el-wizard__dot" aria-hidden="true" />}
                <span>{nameOf(s)}</span>
                {passed && <span className="el-visually-hidden"> {done ? t("(done)") : t("(not done)")}</span>}
              </>
            );
            return (
              <li key={s} className={`el-wizard__step${i === index ? " el-wizard__step--current" : ""}`} aria-current={i === index ? "step" : undefined}>
                {seen ? <button type="button" className="el-wizard__step-go" onClick={() => go(i)}>{words}</button> : words}
              </li>
            );
          })}
        </ol>

        {(step === "Welcome" || step === "Permissions") && (
          <Page name={nameOf(step)} foot={actions(<Button variant="primary" onClick={next}>{t("Continue")}</Button>)}>
            {title(t("Welcome to EchoLedger"))}
            <p className="el-secondary">
              {t("EchoLedger records your calls, voice notes and dictation on this computer and keeps them in your own library.")}
              {step === "Welcome" ? ` ${t("Next, macOS needs to allow three things.")}` : ""}
            </p>
            {/* The consent notice is on the first page too, so skipping the setup does not skip it. */}
            <Consent legal={false} />
            {step === "Permissions" && (
              <div className="el-wizard__row" data-testid="microphone-line">
                <span className="el-wizard__mic"><Icon icon={Icons.MicIcon} /><span className="el-body-strong">{t("Microphone")}</span></span>
                {permissions?.microphone === "allowed"
                  ? <span className="el-wizard__mic el-wizard__mic--ok"><Icon icon={Icons.CheckIcon} />{t("Allowed")}</span>
                  : <span>{permissions?.microphone === "denied" ? t("Blocked") : t("Asked the first time you record")}</span>}
                {permissions?.microphone === "denied" && <Button size="sm" onClick={() => void api.openPrivacySettings("microphone")}>{t("Open settings")}</Button>}
              </div>
            )}
          </Page>
        )}

        {kind && (() => {
          const { plan, buttons } = permissionButtons(kind);
          return (
            // One coloured button on a page: the permission's own while it is still to be given, then the way on.
            <Page key={step} name={t(PERMISSION_STEP[kind].title)} foot={actions(<Button variant={plan.main ? "secondary" : "primary"} onClick={next}>{t("Continue")}</Button>)}>
              {title(t(PERMISSION_STEP[kind].title))}
              <p className="el-secondary">{t(PERMISSION_STEP[kind].forWhat)}</p>
              <p className="el-caption" role="status">{t(plan.words)}</p>
              {buttons}
              {askFailed?.kind === kind && (
                <p className="el-field__error" role="alert" data-testid="allow-failed">
                  {t("macOS didn't ask: :reason Use :button instead.", { reason: askFailed.words, button: t(plan.settingsLabel) })}
                </p>
              )}
              {plan.showWhere && <p className="el-caption el-secondary">{t(PERMISSION_STEP[kind].where)}</p>}
            </Page>
          );
        })()}

        {step === "Sign in" && (
          // Not signed in there is nothing to skip here: the app asks for the same sign-in next. Only the way back.
          <Page name={t("Sign in")} foot={form ? <div className="el-wizard__actions">{back}</div> : actions(<Button variant="primary" onClick={next}>{t("Continue")}</Button>)}>
            {title(form ? t("Sign in or create your account") : t("You are signed in"))}
            {status.paired
              ? <p className="el-secondary">{t("You're signed in on :device.", { device: status.deviceName })}</p>
              : <SignInView onSignedIn={(s) => { onStatus(s); if (s.paired) next(); }} notify={notify} serverUrl={status.serverUrl} inSetup />}
          </Page>
        )}

        {step === "Test" && (
          <Page name={t("Test")} foot={actions(<Button variant={result ? "primary" : "secondary"} onClick={next}>{result ? t("Continue") : t("Skip the test")}</Button>)}>
            {title(t("Try a 10-second test"))}
            <p className="el-secondary">{t("Say a few words and play something on this computer, so both sides of a call are checked.")}</p>
            <Button variant={result ? "secondary" : "primary"} icon={Icons.MicIcon} loading={testing} loadingLabel={t("Recording 10 seconds…")} onClick={() => void test()}>{result ? t("Test again") : t("Start the test")}</Button>
            {result && <ul className="el-wizard__verdict" aria-label={t("Test result")}>{testVerdict(result).map((line) => <li key={line}>{line}</li>)}</ul>}
          </Page>
        )}

        {step === "Done" && (
          <Page name={t("Done")} foot={(
            <div className="el-wizard__actions el-wizard__actions--end">
              <div className="el-wizard__on">{back}<Button variant="primary" disabled={!consent} title={consent ? undefined : t(CONSENT_TICK)} onClick={() => void finish(true)}>{t("Start using EchoLedger")}</Button></div>
            </div>
          )}>
            {title(open.length ? t("Almost done") : t("You are set"))}
            {open.length > 0 && (
              <div className="el-wizard__row" data-testid="setup-open">
                <span>{t("Not done yet: :steps", { steps: open.map((s) => t(s === "Permissions" ? "Microphone" : s)).join(t(", ")) })}</span>
                <Button size="sm" onClick={() => go(steps.indexOf(open[0]))}>{t("Set up")}</Button>
              </div>
            )}
            <h2 className="el-body-strong">{t("Recording and consent")}</h2>
            <Consent legal={status.plan.known && status.paired} />
            <Checkbox label={t(CONSENT_TICK)} checked={consent} onChange={(e) => setConsent(e.target.checked)} />
            <ShareCheck platform={status.platform} />
            <h2 className="el-body-strong">{t("Start-up")}</h2>
            <Checkbox label={t("Open EchoLedger at login (recommended, so calls are recorded automatically)")} checked={atLogin} onChange={(e) => setAtLogin(e.target.checked)} />
            {mac && <Checkbox label={t("Show EchoLedger in the menu bar (recommended; shown while recording)")} checked={inMenuBar} onChange={(e) => setInMenuBar(e.target.checked)} />}
          </Page>
        )}
      </Card>
    </main>
  );
}
