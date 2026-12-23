// Setup & health in the new look (ui_v2.setup_health): the permissions wizard, the Ready check and, on a Mac, the Mac
// check, from the data today's app already reads (permissions_status, ready_last / ready_check, mac_check_last).
import { useEffect, useState } from "react";
import { api, errorMessage, type CheckItem, type CheckReport, type PermissionKind, type PermissionsStatus } from "../../lib/ipc";
import { coreLine } from "../../lib/coreWords";
import { formatWhen } from "../../lib/format";
import { PERMISSION_STEP, accessOf, stepPlan, usePermissions, type StepAction } from "../../views/main/Permissions";
import { READY, useReadyReport } from "../../views/main/ReadyCheck";
import {
  Button, Card, EmptyState, HealthCheckRow, Icons, Loading, SetupStep, Skeleton, Status, Steps, type HealthState,
} from "../components";
import { useT } from "../../i18n";

/** The permissions this computer asks for: all three on a Mac; the microphone on Windows. */
export function permissionKinds(platform: PermissionsStatus["platform"]): PermissionKind[] {
  return platform === "macos" ? ["microphone", "system_audio", "screen"] : ["microphone"];
}

/** The first step still to do (the wizard's current one); none when everything is allowed. */
export function currentStep(permissions: PermissionsStatus | null, kinds: PermissionKind[]): PermissionKind | null {
  return kinds.find((k) => accessOf(permissions, k) !== "allowed") ?? null;
}

const CHECK_STATE: Record<CheckItem["state"], HealthState> = { ok: "ok", limited: "limited", off: "problem", failed: "problem" };
/** A Mac check line's state in the window's language. */
const checkWords = (state: CheckItem["state"], t: (key: string) => string): string =>
  state === "ok" ? t("OK") : state === "limited" ? t("Limited") : state === "off" ? t("Off") : t("Failed");

/**
 * In the window's language (FIX-09, D-295): the page's own words, each permission step's and the Ready check's and Mac
 * check's lines, which come from shared English text (Permissions.tsx, the core) and are said through t() here; a core
 * line with values (a version, an error, a list of apps) comes as its English line and values (coreLine).
 */
export function SetupHealth({ platform, onBack }: { platform: PermissionsStatus["platform"]; onBack?: () => void }) {
  const { t, tc } = useT();
  const [permissions, setPermissions] = usePermissions();
  const [report, setReport] = useReadyReport();
  const [opened, setOpened] = useState<PermissionKind | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  // The device check: the Mac check on a Mac, the Windows check on Windows (the same commands).
  const windows = platform === "windows";
  const hasCheck = platform === "macos" || windows;
  const [mac, setMac] = useState<CheckReport | null | undefined>(hasCheck ? undefined : null);
  const [copied, setCopied] = useState(false);

  useEffect(() => {
    if (!hasCheck) return;
    api.macCheckLast().then((r) => setMac(r ?? null), () => setMac(null));
  }, [hasCheck]);

  const kinds = permissionKinds(platform);
  const current = currentStep(permissions, kinds);
  const doing = async (key: string, fn: () => Promise<void>) => {
    setBusy(key);
    setProblem(null);
    try {
      await fn();
    } catch (e) {
      setProblem(t(errorMessage(e)));
    } finally {
      setBusy(null);
    }
  };

  // The words and buttons come from the one rule every permission step follows (Permissions.tsx stepPlan).
  const stepActions = (kind: PermissionKind) => {
    const step = stepPlan(permissions, kind);
    const button = (action: StepAction) => {
      const variant = step.main === action ? "primary" : action === "settings" ? "quiet" : "secondary";
      switch (action) {
        case "reopen":
          return <Button key={action} variant={variant} loading={busy === "reopen"} loadingLabel={t("Reopening…")} onClick={() => void doing("reopen", () => api.quitAndReopen())}>{t("Quit & reopen")}</Button>;
        case "allow":
          return (
            <Button key={action} variant={variant} loading={busy === kind} loadingLabel={t("Asking…")}
              onClick={() => void doing(kind, async () => setPermissions(await api.permissionRequest(kind)))}>{t("Allow")}</Button>
          );
        case "settings":
          return <Button key={action} variant={variant} onClick={() => void api.openPrivacySettings(kind).catch(() => undefined)}>{t(step.settingsLabel)}</Button>;
      }
    };
    return <div className="el-step__actions">{step.actions.map(button)}</div>;
  };

  return (
    <div className="el-page el-page--narrow" data-v2="setup-health">
      {onBack && <Button variant="quiet" size="sm" icon={Icons.ChevronStartIcon} directional className="el-page__back" onClick={onBack}>{t("Settings")}</Button>}
      <header className="el-page__head">
        <div className="el-page__titles">
          <h1 className="el-title-l">{t("Setup & health")}</h1>
          {/* The dot carries the state: the words go without the classic headline's check mark. */}
          {report && <Status kind={report.ready ? "ready" : "setup"} live>{report.ready ? t(READY)
            : tc("1 thing to fix before calls are recorded|:count things to fix before calls are recorded", report.checks.filter((c) => !c.ok && !c.advisory).length)}</Status>}
        </div>
      </header>
      {problem && <p className="el-field__error" role="alert">{problem}</p>}

      <section className="el-group" aria-label={t("Permissions")}>
        <h2 className="el-caption el-body-strong el-group__title">{t("Permissions")}</h2>
        <Card>
          {!permissions ? (
            <Loading label={t("Reading permissions")}><div className="el-group__rows"><Skeleton width="medium" /><Skeleton width="long" /></div></Loading>
          ) : (
            <Steps label={t("Permissions")}>
              {kinds.map((kind, i) => {
                const step = stepPlan(permissions, kind);
                const text = PERMISSION_STEP[kind];
                return (
                  <SetupStep key={kind} number={i + 1} title={t(text.title)} state={t(step.words)}
                    done={step.access === "allowed"} current={kind === current} open={opened === kind}
                    onToggle={() => setOpened(opened === kind ? null : kind)}>
                    <p>{t(text.forWhat)}</p>
                    {text.note && <p className="el-caption">{t(text.note)}</p>}
                    {step.showWhere && <p className="el-caption" dir="ltr">{text.where}</p>}
                    {step.actions.length > 0 && stepActions(kind)}
                  </SetupStep>
                );
              })}
            </Steps>
          )}
        </Card>
      </section>

      <section className="el-group" aria-label={t("Ready check")}>
        <div className="el-group__head">
          <h2 className="el-caption el-body-strong el-group__title">{t("Ready check")}</h2>
          <Button size="sm" variant="quiet" loading={busy === "ready"} loadingLabel={t("Checking…")}
            onClick={() => void doing("ready", async () => setReport(await api.readyCheck()))}>{t("Check again")}</Button>
        </div>
        <Card>
          {!report ? (
            <Loading label={t("Checking")}><div className="el-group__rows"><Skeleton width="medium" /><Skeleton width="long" /></div></Loading>
          ) : (
            <ul className="el-health-list" aria-label={t("Ready check")}>
              {report.checks.map((c) => (
                <HealthCheckRow key={c.id} state={c.ok ? "ok" : c.advisory ? "limited" : "problem"} stateLabel={c.ok ? t("OK") : c.advisory ? t("Worth a look") : t("Needs a fix")} title={t(c.label)} detail={c.detail ? coreLine(c.detail, c.sentence) : undefined}
                  action={c.fix ? (
                    <Button size="sm" variant={c.ok || c.advisory ? "secondary" : "primary"} loading={busy === c.id} loadingLabel={t("Fixing…")}
                      onClick={() => void doing(c.id, async () => setReport(await api.readyFix(c.fix!.action)))}>{t(c.fix.label)}</Button>
                  ) : undefined} />
              ))}
            </ul>
          )}
        </Card>
      </section>

      {hasCheck && (
        <section className="el-group" aria-label={windows ? t("Windows check") : t("Mac check")}>
          <div className="el-group__head">
            <h2 className="el-caption el-body-strong el-group__title">{windows ? t("Windows check") : t("Mac check")}</h2>
            {mac && <span className="el-caption">{t("Last run :time", { time: formatWhen(mac.finishedAt) })}</span>}
          </div>
          <Card>
            {mac === undefined ? (
              <Loading label={windows ? t("Reading the last Windows check") : t("Reading the last Mac check")}><div className="el-group__rows"><Skeleton width="long" /></div></Loading>
            ) : busy === "mac" ? (
              <Loading label={windows ? t("Running the Windows check") : t("Running the Mac check")}><div className="el-group__rows"><Skeleton width="long" /><Skeleton width="medium" /><Skeleton width="long" /></div></Loading>
            ) : mac === null ? (
              <EmptyState icon={Icons.ReadyIcon} title={windows ? t("Run the Windows check") : t("Run the Mac check")}
                body={windows
                  ? t("It checks the microphone, this computer's sound, the captions, screen moments and call detection on this computer in about a minute.")
                  : t("It checks the microphone, system audio, screen recording and call detection on this Mac in about a minute.")}
                action={<Button variant="primary" onClick={() => void doing("mac", async () => setMac(await api.macCheckRun()))}>{windows ? t("Run Windows check") : t("Run Mac check")}</Button>} />
            ) : (
              <>
                <ul className="el-health-list" aria-label={windows ? t("Windows check") : t("Mac check")}>
                  {mac.items.map((item) => (
                    <HealthCheckRow key={item.key} state={CHECK_STATE[item.state]} stateLabel={checkWords(item.state, t)} title={t(item.title)} detail={item.detail ? coreLine(item.detail, item.sentence) : item.detail}
                      action={item.fix ? <Button size="sm" onClick={() => void api.openPrivacySettings(item.fix!.settings).catch(() => undefined)}>{t(item.fix.label)}</Button> : undefined} />
                  ))}
                </ul>
                {mac.stopped && <p className="el-caption el-group__note">{t(mac.stopped)}</p>}
                <div className="el-step__actions el-group__note">
                  <Button onClick={() => void doing("mac", async () => setMac(await api.macCheckRun()))}>{t("Run again")}</Button>
                  <Button variant="quiet" onClick={() => void doing("copy", () => api.macCheckCopy())}>{windows ? t("Copy the Windows check") : t("Copy the Mac check")}</Button>
                </div>
              </>
            )}
          </Card>
        </section>
      )}

      {/* Both platforms: the whole report for support, copied only on the press (no recordings, transcripts or keys). */}
      <section className="el-group" aria-label={t("Report for support")}>
        <h2 className="el-caption el-body-strong el-group__title">{t("Report for support")}</h2>
        <Card>
          <div className="el-report">
            <p className="el-secondary">{t("This computer's setup, the Ready check and the last checks, as text to paste in a message to support. It has no recordings, transcripts or keys.")}</p>
            <div className="el-step__actions">
              <Button loading={busy === "report"} loadingLabel={t("Copying…")} onClick={() => void doing("report", async () => { setCopied(false); await api.diagnosticReportCopy(); setCopied(true); })}>{t("Copy the report")}</Button>
              {copied && <span className="el-caption" role="status">{t("Copied")}</span>}
            </div>
          </div>
        </Card>
      </section>
    </div>
  );
}
