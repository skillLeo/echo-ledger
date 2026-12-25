import { useId, useState } from "react";
import { api, errorMessage, type AppStatus } from "../../lib/ipc";
import { ShieldIcon } from "../../components/Icons";
import { Wordmark } from "../../components/BrandMark";
import { serverHost } from "../../lib/server";
import { NO_TARGET, type Notify } from "../../lib/notice";
import { fieldDir, t, withParts } from "../../i18n";

/**
 * Sign in with a one-time code (or pasted QR text): servers older than accounts, and "Sign in a device" in the console
 * (since v1.5). `serverUrl` is the sign-in screen's server; with a built-in server (v1.6) its field sits under
 * "Use a different server". `notice` says why the sign-in screen sent the person here; `onUseAccount` goes back to it.
 * Its words are in the window's language, as the sign-in screen's are.
 */
export function PairingView({ onPaired, notify, notice, onUseAccount, serverUrl = "", defaultServer = "" }: {
  onPaired: (s: AppStatus) => void;
  notify: Notify;
  notice?: string | null;
  onUseAccount?: () => void;
  serverUrl?: string;
  defaultServer?: string;
}) {
  const [server, setServer] = useState(serverUrl.trim() || defaultServer || "https://");
  const [showServer, setShowServer] = useState(!defaultServer);
  const [code, setCode] = useState("");
  const [name, setName] = useState("");
  const [busy, setBusy] = useState(false);
  const serverId = useId();

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      onPaired(await api.pair(server.trim(), code.trim(), name.trim()));
      notify(t("Signed in. Your library will sync now."), false, NO_TARGET);
    } catch (err) {
      notify(errorMessage(err), true);
    } finally {
      setBusy(false);
    }
  };

  const isQr = code.trim().startsWith("{");
  return (
    <div style={{ display: "grid", placeItems: "center", height: "100%", padding: 24 }}>
      <form className="card pairing" style={{ width: 440 }} onSubmit={submit}>
        <Wordmark />
        <h1 className="page-title">{t("Sign in with a code")}</h1>
        <p className="page-sub">{withParts(t("In EchoLedger on the web, open :path (on an older server, :older). Type the code it shows, or paste the QR text."), {
          path: <b>{t("Profile → Devices → Sign in a device")}</b>, older: <b>{t("Devices → Pair a device")}</b>,
        })}</p>
        {notice && <div className="notice small" role="status" style={{ marginBottom: 12 }}>{notice}</div>}
        {!isQr && showServer && (
          <label className="field" htmlFor={serverId}>{defaultServer ? t("Use a different server") : t("Server address")}
            <input id={serverId} className="input" value={server} onChange={(e) => setServer(e.target.value)} placeholder="https://ledger.example.com" required />
          </label>
        )}
        {!isQr && !showServer && (
          <p className="small muted sign-in-email">{t("Server: :host", { host: serverHost(server) })} <button type="button" className="btn text compact" onClick={() => setShowServer(true)}>{t("Use a different server")}</button></p>
        )}
        <label className="field">{t("Sign-in code")}
          <input className="input" value={code} onChange={(e) => setCode(e.target.value)} placeholder="7KQ2-M9XD" autoFocus required />
        </label>
        <label className="field">{t("Name for this computer (optional)")}
          <input className="input" value={name} onChange={(e) => setName(e.target.value)} placeholder={t("Work laptop")} maxLength={64} dir={fieldDir(name, t("Work laptop"))} />
        </label>
        <button className="btn primary" type="submit" disabled={busy} style={{ width: "100%", justifyContent: "center" }}>
          {busy ? t("Signing in…") : t("Sign in with code")}
        </button>
        {onUseAccount && <button type="button" className="btn ghost small sign-in-pair" onClick={onUseAccount}>{t("Sign in with an account instead")}</button>}
        <p className="small muted row" style={{ marginTop: 14 }}><ShieldIcon size={14} />{t("Your data is encrypted on this computer.")}</p>
      </form>
    </div>
  );
}
