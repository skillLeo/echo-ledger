// What stands over the button "Look at screen", and the answer on the right side. A look needs a press on "Look at this window" every time, and
// the window it goes by is named beside it. What stands in the way is said here, in the window's own words.
import { useEffect } from "react";
import { Switch } from "../adjust/Switch";
import { Said } from "../cards/Said";
import { Act } from "../pages/Act";
import { word, type WindowLang, type WordKey } from "../words";
import { FrameIcon } from "./icons";
import type { LookAtScreen, LookedAt, Seen, Step } from "./screenLook";
import { menuProps } from "./menuText";
import type { PrivacyKind } from "./privacy";
import { IconButton } from "./BarButton";
import { ToolPage } from "./ToolPage";

/** What is said where no press can look: the reason, and nothing else to press but what takes it away. */
const FIRST: Partial<Record<Step, WordKey>> = {
  unavailable: "look.unavailable", noAssistant: "look.noAssistant", off: "look.off", permission: "look.noPermission", connecting: "look.connecting", usedUp: "look.usedUp",
};
const windowName = (at: LookedAt, lang: WindowLang) => (at.kind === "meeting" ? word("look.meeting", lang, { app: at.app }) : at.app || at.title);

export function LookPopUp({ lang, assistant, look, onClose, onSent, onShow }: {
  lang: WindowLang;
  assistant: string;
  look: LookAtScreen;
  /** Given where it covers the page. */
  onClose: (() => void) | null;
  /** The look went off: its answer comes on the right side. */
  onSent: () => void;
  /** Shows the last answer again. Null: there is none, or it stands there. */
  onShow: (() => void) | null;
}) {
  const w = (key: WordKey, fill?: Record<string, string>) => word(key, lang, fill);
  const { state, step, windows, watch } = look;
  useEffect(() => watch(), [watch]);
  const go = async (anyway: boolean) => { if (await look.look(anyway)) onSent(); };
  const first = FIRST[step];
  const asks = step === "secret" || step === "unchecked";
  const canLook = step === "ready" || step === "pick";
  return (
    <ToolPage lang={lang} heading={w("bar.5")} onClose={onClose}>
      {step !== "noAssistant" && step !== "unavailable" && <Switch label={w("look.switch")} on={state.on} onChange={look.turn} />}
      {first && <p className="mdt-why" role="status"><Said own text={w(first, { assistant })} lang={lang} /></p>}
      {step === "permission" && <Act look="main" onPress={look.allow}>{w("look.openSettings")}</Act>}
      {asks && (
        <>
          <p className="mdt-why" role="alert">{w(step === "secret" ? "look.secret" : "look.unchecked")}</p>
          <div className="mdt-two">
            <Act look="outlined" onPress={look.dontSend}>{w("look.dontSend")}</Act>
            <Act look="main" busy={look.isBusy} onPress={() => { if (!look.isBusy) void go(true); }}>{w("look.sendAnyway")}</Act>
          </div>
        </>
      )}
      {canLook && state.window && !windows && (
        <div className="mdt-window">
          <FrameIcon name="screen" />
          <span><strong><bdi>{windowName(state.window, lang)}</bdi></strong>{state.window.title && state.window.title !== state.window.app && <bdi className="mdt-quiet">{state.window.title}</bdi>}</span>
          <Act look="quiet" onPress={look.choose}>{w("look.other")}</Act>
        </div>
      )}
      {canLook && windows === "coming" && <p className="mdt-quiet" role="status">{w("pick.loading")}</p>}
      {canLook && Array.isArray(windows) && (windows.length === 0 ? <p className="mdt-quiet" role="status">{w("look.noWindows")}</p> : (
        <ul className="mdt-windows" aria-label={w("look.pick")}>
          {windows.map((one) => (
            <li key={one.id}>
              <button type="button" onClick={() => look.pick(one.id)}><strong><bdi>{windowName({ ...one, kind: one.meeting ? "meeting" : "window" }, lang)}</bdi></strong>{one.title && one.title !== one.app && <bdi className="mdt-quiet">{one.title}</bdi>}</button>
            </li>
          ))}
        </ul>
      ))}
      {look.why && !first && <p className="mdt-why" role="alert">{w(look.why, { assistant })}</p>}
      {step === "pick" && !windows && <Act look="main" onPress={look.choose}>{w("look.pick")}</Act>}
      {step === "ready" && !windows && <Act look="main" icon="screen" busy={look.isBusy || look.seen?.stands === "looking"} onPress={() => { if (!look.isBusy) void go(false); }}>{w(look.isBusy ? "look.taking" : "look.go")}</Act>}
      {onShow && <Act look="outlined" onPress={onShow}>{w("look.show")}</Act>}
      {canLook && <p className="mdt-quiet">{w("look.about", { assistant })}{state.looks_left !== null && ` ${w("look.left", { count: String(state.looks_left) })}`}</p>}
    </ToolPage>
  );
}

/** The answer, in the place of an opened proof. Only our user may see it, so it goes by the same rule as every such card. */
export function LookAnswer({ lang, assistant, seen, privacy, onCopy, onClose }: { lang: WindowLang; assistant: string; seen: Seen; privacy: PrivacyKind; onCopy: (text: string) => void; onClose: () => void }) {
  const w = (key: WordKey, fill?: Record<string, string>) => word(key, lang, fill);
  const isMine = privacy === "private";
  return (
    <div className="mdx" {...menuProps(lang)}>
      <header className="mdx-head">
        <span>
          <h2>{w("bar.5")}</h2>
          {isMine && seen.window && <p className="mdx-quiet"><bdi>{windowName(seen.window, lang)}</bdi></p>}
        </span>
        <IconButton icon="close" label={w("agreed.close")} onPress={onClose} />
      </header>
      {!isMine ? <p className="mdx-quiet mdx-held"><FrameIcon name="lock" /><Said own text={w("side.privateOnly")} lang={lang} /></p> : (
        <>
          <div className="mdx-question" aria-live="polite" aria-busy={seen.stands === "looking" || undefined}>
            {seen.stands === "looking" && !seen.say && <p className="mdx-quiet mdx-looking"><FrameIcon name="again" /><Said own text={w("look.looking")} lang={lang} /></p>}
            {seen.say && (
              <div className="mdx-say">
                <span className="mdx-say-title"><FrameIcon name="say" />{w("L.sayT")}</span>
                <Said as="p" className="mdx-sentence" text={seen.say} lang="" />
              </div>
            )}
            {seen.stands === "failed" && seen.why && <p className="mdx-quiet">{w(seen.why, { assistant })}</p>}
          </div>
          {seen.where && <p className="mdx-quiet"><Said text={seen.where} lang="" /></p>}
          {seen.code.map((one, n) => (
            <figure key={n} className="mdx-code">
              {one.note && <figcaption className="mdx-quiet"><Said text={one.note} lang="" /></figcaption>}
              <pre dir="ltr" tabIndex={0}>{one.text}</pre>
              <Act look="outlined" icon="copy" onPress={() => onCopy(one.text)}>{w("strip.copy")}</Act>
            </figure>
          ))}
          {(seen.goesOn || seen.isCut) && <p className="mdx-quiet">{w(seen.goesOn ? "look.goesOn" : "look.cut")}</p>}
        </>
      )}
    </div>
  );
}
