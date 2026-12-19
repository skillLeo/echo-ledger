// The "Record?" prompt's own window (CA-A6, its second look; `mic-prompt`, 360 x 320, at the top right of the main
// display, hidden from screen shares, never focused). The core sends the prompt (`ask:show`, again with its site once the
// Automation permission is given), takes it away (`ask:hide`) and says when the pointer is over it (`ask:pointer`, from
// its click-through poll: a floating window never hears the mouse itself). Only what it draws is a hit region; with
// nothing drawn the window is off the screen. It speaks the main window's language, right to left in Urdu.
import { useCallback, useEffect, useState } from "react";
import { announceReady, listenTo, type AskPayload } from "../../lib/ipc";
import { useHitRegions } from "../../lib/hitRegions";
import { useConcealed } from "../../lib/privacy";
import { keptWindowLanguage, useKeptLanguage } from "../../i18n/language";
import { MicChip } from "../../v2/controls/MicChip";
import "../controls.css";

export default function MicPromptApp() {
  const lang = useKeptLanguage();
  const [ask, setAsk] = useState<AskPayload | null>(null);
  const [over, setOver] = useState(false);

  useEffect(() => {
    let alive = true;
    const subscriptions = [
      listenTo("ask:show", (next) => {
        setAsk(next);
        if (!next) setOver(false);
      }),
      listenTo("ask:hide", () => {
        setAsk(null);
        setOver(false);
      }),
      listenTo("ask:pointer", (on) => setOver(!!on)),
    ];
    announceReady(subscriptions, () => alive);
    return () => {
      alive = false;
      subscriptions.forEach((p) => p.then((unlisten) => unlisten()).catch(() => undefined));
    };
  }, []);

  const close = useCallback((id: string) => setAsk((current) => (current?.id === id ? null : current)), []);
  const concealed = useConcealed();
  useHitRegions([ask?.id ?? null, ask?.site ?? null, concealed]);
  if (concealed || lang !== keptWindowLanguage()) return <div className="review-root el-mic-prompt-root" />;
  return (
    <div className="review-root el-mic-prompt-root">
      {ask && <MicChip key={ask.id} ask={ask} over={over} onClose={close} />}
    </div>
  );
}
