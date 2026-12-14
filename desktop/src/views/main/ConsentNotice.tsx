// The recording-consent notice of the first-run setup and Settings → Privacy & consent (since v1.5), and the server's
// Terms and Privacy pages when the server has them (a v1.5 server, which sends a plan).
import { api } from "../../lib/ipc";
import { CONSENT_NOTICE, LEGAL_HINT, RECORDING_SHOWN } from "../../lib/consent";
import { useT } from "../../i18n";

/** In the window's language: English in classic and the setup; Urdu in the new look's Urdu Settings (FIX-09). */
export function ConsentNotice({ legal }: { legal: boolean }) {
  const { t } = useT();
  return (
    <div className="consent-notice" data-testid="consent-notice">
      <p className="small" dir="auto">{t(CONSENT_NOTICE)} {t(RECORDING_SHOWN)}</p>
      {legal && (
        <div className="row small">
          <span className="muted" dir="auto">{t(LEGAL_HINT)}</span>
          <span className="spacer" />
          <button type="button" className="btn ghost compact" onClick={() => void api.openServerPage("terms").catch(() => undefined)}>{t("Terms")}</button>
          <button type="button" className="btn ghost compact" onClick={() => void api.openServerPage("privacy").catch(() => undefined)}>{t("Privacy")}</button>
        </div>
      )}
    </div>
  );
}
