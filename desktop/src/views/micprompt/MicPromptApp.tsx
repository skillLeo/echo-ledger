// The "Record?" prompt's own window (CA-A6, its second look; `mic-prompt`, 360 x 320, at the top right of the main
// display, hidden from screen shares, never focused). The core sends the prompt (`ask:show`, again with its site once the
// Automation permission is given), takes it away (`ask:hide`: its time is the core's alone, held by the pointer, its
// menu or the Automation dialog) and says when something holds it (`ask:held`). Both name their prompt: a word for one
// that another has replaced changes nothing. Only what it draws is a hit region; with nothing drawn the window is off the
// screen (a Mac orders it out; on Windows it is clear and click-through for the moment until it is closed). It speaks the
// main window's language, right to left in Urdu.
import { useCallback, useEffect, useState } from "react";
import { announceReady, listenTo, type AskPayload } from "../../lib/ipc";
import { useHitRegions } from "../../lib/hitRegions";
import { useConcealed } from "../../lib/privacy";
import { keptWindowLanguage, useKeptLanguage } from "../../i18n/language";
import { MicChip } from "../../v2/controls/MicChip";
import "../controls.css";

/** The prompt on the page, and whether anything holds its time. */
interface Shown {
  ask: AskPayload;
  held: boolean;
}

export default function MicPromptApp() {
  const lang = useKeptLanguage();
  const [shown, setShown] = useState<Shown | null>(null);
  // Answered here (gone at once, the core's ask:hide follows), or over as the core says.
  const close = useCallback((id: string) => setShown((now) => (now?.ask.id === id ? null : now)), []);

  useEffect(() => {
    let alive = true;
    const subscriptions = [
      listenTo("ask:show", (ask) => setShown((now) => (ask ? { ask, held: now?.ask.id === ask.id && now.held } : null))),
      listenTo("ask:hide", close),
      listenTo("ask:held", ({ id, held }) => setShown((now) => (now?.ask.id === id ? { ...now, held } : now))),
    ];
    announceReady(subscriptions, () => alive);
    return () => {
      alive = false;
      subscriptions.forEach((p) => p.then((unlisten) => unlisten()).catch(() => undefined));
    };
  }, [close]);

  const concealed = useConcealed();
  useHitRegions([shown?.ask.id ?? null, shown?.ask.site ?? null, concealed]);
  if (concealed || lang !== keptWindowLanguage()) return <div className="review-root el-mic-prompt-root" />;
  return (
    <div className="review-root el-mic-prompt-root">
      {shown && <MicChip key={shown.ask.id} ask={shown.ask} held={shown.held} onClose={close} />}
    </div>
  );
}
