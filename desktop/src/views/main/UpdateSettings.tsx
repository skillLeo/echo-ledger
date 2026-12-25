// Updates (since v1.5): Settings → About's "Check for updates" and the prompt once an update is downloaded. The core
// checks the signed-in server soon after EchoLedger starts and every 6 hours (v1.6), verifies the package's signature,
// and installs it the next time EchoLedger starts, or at once on "Restart" (never while recording).
import { useEffect, useState } from "react";
import { api, errorMessage, listenTo, type AppStatus, type UpdateStatus } from "../../lib/ipc";
import { formatWhen } from "../../lib/format";
import { DownloadIcon } from "../../components/Icons";
import { NO_TARGET, type Notify } from "../../lib/notice";
import { StateBanner } from "../../components/StateBanner";
import { t } from "../../i18n";

/** Where updates stand, kept current by `update:status`; null until the core answered. */
export function useUpdateStatus(): [UpdateStatus | null, (s: UpdateStatus) => void] {
  const [status, setStatus] = useState<UpdateStatus | null>(null);
  useEffect(() => {
    let alive = true;
    api.updateStatus().then((s) => alive && setStatus(s), () => undefined);
    const un = listenTo("update:status", (s) => alive && setStatus(s));
    return () => {
      alive = false;
      un.then((f) => f()).catch(() => undefined);
    };
  }, []);
  return [status, setStatus];
}

/** What the About card says about updates. */
export function updateLine(status: UpdateStatus): string {
  switch (status.phase) {
    case "checking":
      return t("Checking for updates…");
    case "downloading":
      return status.progress !== null
        ? t("Downloading EchoLedger :version · :progress%", { version: status.version ?? "", progress: status.progress })
        : t("Downloading EchoLedger :version…", { version: status.version ?? "" });
    case "ready":
      return t("Update ready — EchoLedger :version. Restart to install it, or it installs the next time EchoLedger starts.", { version: String(status.version) });
    case "up_to_date":
    case "failed":
    case "unavailable":
      // The core's sentences (updates.rs) in the window's language; one with the updater's own words stays as it came.
      return status.message ? t(status.message) : "";
    default:
      return t("EchoLedger looks for updates when it starts and every 6 hours.");
  }
}

/** Why Restart waits: the recording would stop (in the window's language). */
export const recordingBlocks = (): string => t("Stop the recording first: EchoLedger restarts to install the update.");

/** Settings → About: the version, Check for updates, and Restart once an update is ready. */
export function UpdatesPanel({ appStatus }: { appStatus: AppStatus }) {
  const [status, setStatus] = useUpdateStatus();
  const [error, setError] = useState<string | null>(null);
  if (!status) return null;
  const working = status.phase === "checking" || status.phase === "downloading";
  const check = async () => {
    setError(null);
    try {
      setStatus(await api.checkForUpdates());
    } catch (e) {
      setError(errorMessage(e));
    }
  };
  const install = async () => {
    setError(null);
    try {
      await api.installUpdate();
    } catch (e) {
      setError(errorMessage(e));
    }
  };
  return (
    <div className="updates-panel" data-testid="updates">
      <div className="row organise-field">
        <div>
          <div className={`small ${status.phase === "failed" ? "error-text" : ""}`} role="status">{updateLine(status)}</div>
          {status.checkedAt && status.phase !== "checking" && <div className="small muted">Last checked {formatWhen(status.checkedAt)}</div>}
        </div>
        <span className="spacer" />
        {status.phase === "ready" ? (
          <button type="button" className="btn primary" disabled={!!appStatus.recording} title={appStatus.recording ? recordingBlocks() : undefined} onClick={() => void install()}>
            Restart
          </button>
        ) : (
          <button type="button" className="btn ghost" disabled={working} onClick={() => void check()}><DownloadIcon size={15} />Check for updates</button>
        )}
      </div>
      {status.phase === "ready" && status.notes && <p className="small muted update-notes">{status.notes}</p>}
      {status.phase === "ready" && appStatus.recording && <p className="small muted">{recordingBlocks()}</p>}
      {error && <div className="notice error small" role="alert">{error}</div>}
    </div>
  );
}

/**
 * UX-20: "Restart to update" at the end of the title row once an update is downloaded (like VS Code's Update button);
 * nothing otherwise. Not while recording: it says why instead.
 */
export function RestartToUpdate({ appStatus, notify }: { appStatus: AppStatus; notify: Notify }) {
  const [status] = useUpdateStatus();
  if (status?.phase !== "ready" || !status.version) return null;
  const install = async () => {
    try {
      await api.installUpdate();
    } catch (e) {
      notify(errorMessage(e), true);
    }
  };
  return (
    <button type="button" className="el-button el-button--secondary el-button--sm el-titlerow__update" disabled={!!appStatus.recording}
      title={appStatus.recording ? recordingBlocks() : `Restart to install EchoLedger ${status.version}`} onClick={() => void install()}>
      <span>Restart to update</span>
    </button>
  );
}

/** "Update ready — Restart" across the top of the window once an update is downloaded, or Later (the next start). */
export function UpdateBanner({ appStatus, notify, onOpen }: { appStatus: AppStatus; notify: Notify; onOpen?: () => void }) {
  const [status] = useUpdateStatus();
  const [later, setLater] = useState<string | null>(null);
  if (status?.phase !== "ready" || !status.version || later === status.version) return null;
  const install = async () => {
    try {
      await api.installUpdate();
    } catch (e) {
      notify(errorMessage(e), true);
    }
  };
  // A state (an update waits to install): no timer; × or a swipe closes it until another version (v1.6.1 Notices).
  return (
    <StateBanner id="update-ready" slot="update-ready" remember state={status.version} tone="accent" testId="update-banner" role="status" icon={<DownloadIcon size={16} />}
      onOpen={onOpen} openLabel={`Update ready: EchoLedger ${status.version}. Open the updates`}
      actions={<>
        <button type="button" className="btn compact primary" disabled={!!appStatus.recording} title={appStatus.recording ? recordingBlocks() : undefined} onClick={() => void install()}>Restart</button>
        <button type="button" className="btn compact ghost" onClick={() => { setLater(status.version); notify("The update installs the next time EchoLedger starts.", false, NO_TARGET); }}>Later</button>
      </>}>
      <span><b>Update ready</b> — EchoLedger {status.version}</span>
    </StateBanner>
  );
}
