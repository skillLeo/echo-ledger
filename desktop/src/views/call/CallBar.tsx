// The small bar's page (`call-bar`): stands in for the call window while it is closed and brings it back with one click.
// Drawn by src/madad/frame/; this file only connects it.
import { useCallback, useState } from "react";
import { api, type CallBarNews } from "../../lib/ipc";
import { listenHere } from "../../lib/listenHere";
import { useKeptLanguage } from "../../i18n/language";
import { useCallPage } from "./useCallPage";

export default function CallBar() {
  useKeptLanguage();
  const [news, setNews] = useState<CallBarNews | null>(null);
  const { shown, parts } = useCallPage(() => [listenHere("call:bar", (next) => setNews(next))]);
  const open = useCallback(() => void api.callWindow("open").catch(() => undefined), []);
  if (!shown || !news) return null;
  if (parts) return <parts.SmallBar news={news} onOpen={open} />;
  return (
    <button type="button" onClick={open} style={{ background: "var(--bg)", color: "var(--text)" }}>
      {news.paused ? "Recording is paused" : "Recording continues"}
    </button>
  );
}
