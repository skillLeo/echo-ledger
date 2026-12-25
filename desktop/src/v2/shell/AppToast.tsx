// The app's own messages in the new design (classic's toast: views/main/MainApp's toastView): one at a time, an error
// read out at once, gone after a while unless the pointer or the keyboard is on it; a message about something is itself
// the button that goes there (classic's), and Esc (on it) or × closes it. The two live regions (polite, and assertive
// for errors) stay in the page from the start, so screen readers hear a message the moment its words come in. Their
// names are the window's language (D-259).
import { Toast } from "../components";
import { lineDir, t, useLanguage } from "../../i18n";

export type AppMessage = {
  id: number; text: string; error: boolean; onOpen?: () => void;
  /** One action on the message (Undo after a label is deleted, labels_v2): pressing it runs it and closes the message. */
  action?: { label: string; run: () => void };
};

export function AppToastV2({ message, onClose, duration }: {
  /** The message on screen, or none. */
  message: AppMessage | null;
  onClose: () => void;
  duration: (message: AppMessage) => number;
}) {
  useLanguage();
  // The core's own English sentences (an "app:error") in the window's language when the catalogue has them.
  const toast = (m: AppMessage) => (
    <div className="el-app-toast__item" data-testid="app-toast" key={m.id}>
      <Toast message={m.onOpen ? <button type="button" className="el-toast__open" dir={lineDir(t(m.text))} onClick={() => { m.onOpen!(); onClose(); }}>{t(m.text)}</button> : t(m.text)}
        actionLabel={m.action?.label} onAction={m.action?.run} undo={!!m.action && m.action.label === t("Undo")}
        error={m.error} onClose={onClose} duration={duration(m)} />
    </div>
  );
  return (
    <>
      <div className="el-toast-region el-app-toast" role="status" aria-live="polite" aria-label={t("Messages")} data-testid="app-messages">
        {message && !message.error && toast(message)}
      </div>
      <div className="el-toast-region el-app-toast el-app-toast--error" role="alert" aria-live="assertive" aria-label={t("Problems")} data-testid="app-problems">
        {message?.error && toast(message)}
      </div>
    </>
  );
}
