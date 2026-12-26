// The call window's page (`call`; overlay/call/ in the core opens, places and closes it). What it shows is drawn by
// src/madad/frame/; this file only connects it. The X closes the window, never the recording.
import { useCallback } from "react";
import { api } from "../../lib/ipc";
import { listenHere } from "../../lib/listenHere";
import { useKeptLanguage } from "../../i18n/language";
import { useCallPage } from "./useCallPage";

const ask = (does: "close" | "enlarge") => () => void api.callWindow(does).catch(() => undefined);

export default function CallApp() {
  useKeptLanguage();
  // The core asks whether the page is alive; one that does not answer for a second is loaded again.
  const { shown, parts } = useCallPage(() => [listenHere("call:ask", () => void api.callWindow("alive").catch(() => undefined))]);
  const close = useCallback(ask("close"), []);
  const enlarge = useCallback(ask("enlarge"), []);
  if (!shown) return null;
  if (parts) return <parts.CallFrame onClose={close} onEnlarge={enlarge} />;
  return (
    <main style={{ height: "100%", display: "grid", placeItems: "center", background: "var(--bg)", color: "var(--text)" }}>
      <p role="status">Recording continues</p>
    </main>
  );
}
