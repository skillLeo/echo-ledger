// A recording in a window of its own (the row menu's "Open in new window"): the recording page as the Library shows it,
// without the list and without Back (the window's own close); the window's title is the recording's. It follows the Library (a rename, a
// transcript that finishes) and says so when the recording is no longer on this computer. The core builds it through
// the privacy service as the main window's kind and closes it when EchoLedger locks or signs out (recording_window.rs).
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { getCurrentWebviewWindow } from "@tauri-apps/api/webviewWindow";
import { api, listenTo, type LibraryItem } from "../../lib/ipc";
import { useKeptLanguage } from "../../i18n/language";
import { t } from "../../i18n";
import { Button, EmptyState, Loading, SkeletonRow, Toast, ToastRegion } from "../../v2/components";
import { useDesignMark } from "../../v2/components/designMark";
import { RecordingPage } from "../../v2/library/RecordingPage";
import { useReadyTimes } from "../../v2/library/readyIn";
import type { RecordingMenuParts } from "../../v2/library/recordingMenuParts";
import type { MenuItem } from "../../v2/components/Menu";
import "../../v2/styles/v2.css";

/** The recording this window shows, from its label (`recording-<id>`, recording_window.rs). */
export function recordingIdOf(label: string): string | null {
  const id = label.startsWith("recording-") ? label.slice("recording-".length) : "";
  return /^[A-Za-z0-9_-]{1,64}$/.test(id) ? id : null;
}

/** The page's own menu parts, in the order the Library gives them, with nothing of the Library's (no Move, no Delete). */
export function ownMenu(own: RecordingMenuParts): MenuItem[] {
  return [...(own.organise ?? []), ...(own.export ? [own.export] : []), ...(own.export_more ?? [])];
}

type Message = { id: number; text: string; action?: { label: string; run: () => void }; error?: boolean };

export default function RecordingWindowApp() {
  useKeptLanguage();
  useDesignMark(true);
  const label = getCurrentWebviewWindow().label;
  const id = recordingIdOf(label);
  // undefined: still reading; null: not on this computer (deleted, or another account's).
  const [item, setItem] = useState<LibraryItem | null | undefined>(undefined);
  const [message, setMessage] = useState<Message | null>(null);
  const seq = useRef(0);
  const read = useCallback(async () => {
    try {
      const list = await api.library();
      setItem(list.find((i) => i.id === id) ?? null);
    } catch {
      setItem((now) => now ?? null);
    }
  }, [id]);
  useEffect(() => {
    void read();
    const un = listenTo("library:updated", () => void read());
    return () => void un.then((f) => f());
  }, [read]);
  // Its page says when it will be ready, as in the main window.
  useReadyTimes(useMemo(() => (item ? [item] : null), [item]), undefined, { one: true });
  const title = item?.title?.trim() || t("Recording");
  useEffect(() => {
    void getCurrentWebviewWindow().setTitle(item === null ? "EchoLedger" : `${title} — EchoLedger`).catch(() => undefined);
  }, [item, title]);
  const close = () => void getCurrentWebviewWindow().close().catch(() => undefined);
  const say = (text: string, action?: { label: string; run: () => void }, error?: boolean) => setMessage({ id: ++seq.current, text, action, error });
  return (
    <div className="el-root el-embedded el-recording-window" data-v2="recording-window">
      {/* The main window's frame for a page: its margins, and the page scrolling inside the window. */}
      <main className="content">
        {item ? (
          <RecordingPage key={item.id} item={item} alone onBack={close} onMessage={say}
            onItemChanged={(changed) => setItem((now) => (now && now.id === changed.id ? { ...now, ...changed } : now))}
            menu={ownMenu} />
        ) : item === null ? (
          <EmptyState title={t("This recording isn't on this computer any more")} body={t("It was deleted, or it belongs to another account.")}
            action={<Button variant="primary" onClick={close}>{t("Close window")}</Button>} />
        ) : (
          <Loading label={t("Loading the recording")}><SkeletonRow end={false} /><SkeletonRow end={false} /></Loading>
        )}
      </main>
      <ToastRegion>
        {message && (
          <Toast key={message.id} message={message.text} actionLabel={message.action?.label} onAction={message.action?.run} error={message.error}
            onClose={() => setMessage((m) => (m?.id === message.id ? null : m))} />
        )}
      </ToastRegion>
    </div>
  );
}
