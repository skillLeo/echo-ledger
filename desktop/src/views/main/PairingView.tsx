import { useId, useState } from "react";
import { api, errorMessage, type AppStatus } from "../../lib/ipc";
import { ShieldIcon } from "../../components/Icons";
import { NO_TARGET, type Notify } from "../../lib/notice";
import { fieldDir, t, withParts } from "../../i18n";
import { SignInAdvanced, SignInFrame } from "./SignInFrame";

/**
 * Sign in with a one-time code (or pasted QR text): servers older than accounts, and "Sign in a device" in the console
 * (since v1.5). `serverUrl` is the sign-in screen's server. With a built-in server (v1.6) a customer reads nothing about
 * servers: its field and this computer's name are under Advanced, open from the start only when the sign-in screen had
 * another server. `notice` says why the sign-in screen sent the person here; `onUseAccount` goes back to it.
 * Its words are in the window's language, as the sign-in screen's are.
 */
export function PairingView({ onPaired, notify, notice, onUseAccount, serverUrl = "", defaultServer = "", inSetup = false }: {
  onPaired: (s: AppStatus) => void;
  notify: Notify;
  notice?: string | null;
  onUseAccount?: () => void;
  serverUrl?: string;
  defaultServer?: string;
  /** Inside the new design's setup (SignInFrame). */
  inSetup?: boolean;
}) {
  const given = serverUrl.trim();
  const [server, setServer] = useState(given || defaultServer || "https://");
  const [advanced, setAdvanced] = useState(!!given && given !== defaultServer);
  const [code, setCode] = useState("");
  const [name, setName] = useState("");
  const [busy, setBusy] = useState(false);
  const serverId = useId();

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      onPaired(await api.pair(server.trim() || defaultServer, code.trim(), name.trim()));
      notify(t("Signed in. Your library will sync now."), false, NO_TARGET);
    } catch (err) {
      notify(errorMessage(err), true);
    } finally {
      setBusy(false);
    }
  };

  const isQr = code.trim().startsWith("{");
  const serverField = !isQr && (
    <label className="field" htmlFor={serverId}>{defaultServer ? t("Use a different server") : t("Server address")}
      <input id={serverId} className="input" value={server} onChange={(e) => setServer(e.target.value)} placeholder="https://ledger.example.com" required />
    </label>
  );
  const nameField = (
    <label className="field">{t("Name for this computer (optional)")}
      <input className="input" value={name} onChange={(e) => setName(e.target.value)} placeholder={t("Work laptop")} maxLength={64} dir={fieldDir(name, t("Work laptop"))} />
    </label>
  );
  // An older server names the page differently; a customer of the built-in one never hears of it.
  const usual = !!defaultServer && !notice && (!given || given === defaultServer);
  const path = <b>{t("Profile → Devices → Sign in a device")}</b>;
  return (
    <SignInFrame className="pairing" title={t("Sign in with a code")} inSetup={inSetup} onSubmit={submit}>
      <p className="page-sub">{usual
        ? withParts(t("In EchoLedger on the web, open :path. Type the code it shows."), { path })
        : withParts(t("In EchoLedger on the web, open :path (on an older server, :older). Type the code it shows, or paste the QR text."), {
          path, older: <b>{t("Devices → Pair a device")}</b>,
        })}</p>
      {notice && <div className="notice small" role="status" style={{ marginBottom: 12 }}>{notice}</div>}
      {!defaultServer && serverField}
      <label className="field">{t("Sign-in code")}
        <input className="input" value={code} onChange={(e) => setCode(e.target.value)} autoFocus required />
      </label>
      {!defaultServer && nameField}
      <button className="btn primary" type="submit" disabled={busy || !code.trim()} style={{ width: "100%", justifyContent: "center" }}>
        {busy ? t("Signing in…") : t("Sign in with code")}
      </button>
      {onUseAccount && <button type="button" className="btn text small sign-in-pair" onClick={onUseAccount}>{t("Sign in with an account instead")}</button>}
      {defaultServer && <SignInAdvanced open={advanced} onToggle={() => setAdvanced((a) => !a)}>{serverField}{nameField}</SignInAdvanced>}
      <p className="small muted row" style={{ marginTop: 14 }}><ShieldIcon size={14} />{t("Your sign-in is kept encrypted on this computer.")}</p>
    </SignInFrame>
  );
}
