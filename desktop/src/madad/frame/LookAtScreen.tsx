// What stands over the button "Look at screen", and the answer on the right side. A look needs a press on "Look at this window" every time, and
// the window it goes by is named beside it. What stands in the way is said here, in the window's own words. The title of a window can be an
// email's subject or a client's name: it stands here only while nobody else sees this window.
import { useEffect, useId, useState } from "react";
import { Switch } from "../adjust/Switch";
import { Said } from "../cards/Said";
import { Act } from "../pages/Act";
import { word, type WindowLang, type WordKey } from "../words";
import { FrameIcon } from "./icons";
import { nthOf, type LookAtScreen, type LookedAt, type Seen, type Step } from "./screenLook";
import { menuProps } from "./menuText";
import { PRIVACY, type PrivacyKind } from "./privacy";
import { IconButton } from "./BarButton";
import { CheckPlace } from "./CheckPlace";
import { ToolPage } from "./ToolPage";

/** What is said where no press can look: the reason, and nothing else to press but what takes it away. */
const FIRST: Partial<Record<Step, WordKey>> = {
  unavailable: "look.unavailable", noAssistant: "look.noAssistant", off: "look.off", permission: "look.noPermission", connecting: "look.connecting", usedUp: "look.usedUp",
};
/** What a window is called here. `isMine`: only our user sees this. Otherwise it goes by its app, and by `nth` where that has more of them. */
const windowName = (at: LookedAt, lang: WindowLang, isMine: boolean, nth: number | null = null) => {
  const app = at.app || (isMine && at.title) || word("look.unnamed", lang);
  const name = isMine || nth === null ? app : `${app} ${nth}`;
  return at.kind === "meeting" ? word("look.meeting", lang, { app: name }) : name;
};
const Named = ({ at, lang, isMine, nth }: { at: LookedAt; lang: WindowLang; isMine: boolean; nth: number | null }) => (
  <>
    <strong><bdi>{windowName(at, lang, isMine, nth)}</bdi></strong>
    {isMine && at.app && at.title && at.title !== at.app && <bdi className="mdt-quiet">{at.title}</bdi>}
  </>
);

export function LookPopUp({ lang, assistant, look, privacy, sign, onHide, onClose, onSent, onShow }: {
  lang: WindowLang;
  assistant: string;
  look: LookAtScreen;
  /** The titles of windows go by the same rule as the answer (privacyOfCards). */
  privacy: PrivacyKind;
  /** What the window's privacy sign says. */
  sign: PrivacyKind;
  /** Hides this window from screen shares. */
  onHide: () => void;
  /** Given where it covers the page. */
  onClose: (() => void) | null;
  /** The look went off: its answer comes on the right side. */
  onSent: () => void;
  /** Shows the last answer again. Null: there is none, or it stands there. */
  onShow: (() => void) | null;
}) {
  const w = (key: WordKey, fill?: Record<string, string>) => word(key, lang, fill);
  const { state, step, windows, watch } = look;
  const title = useId();
  useEffect(() => watch(), [watch]);
  const go = async (anyway: boolean) => { if (await look.look(anyway)) onSent(); };
  const first = FIRST[step];
  const asks = step === "secret" || step === "unchecked";
  const canLook = step === "ready" || step === "pick";
  const hasSwitch = step !== "noAssistant" && step !== "unavailable";
  const isMine = privacy === "private";
  // Others would see the answer, so it would be held back and the look would count all the same: no press can take one then.
  const held = isMine ? null : w("side.privateOnly");
  // Hiding is off: one press here is enough. Any other window is not private for a reason that no press here takes away.
  const canHide = held !== null && sign === "visible";
  // Where that button stood no look goes: when it is gone its place stays empty, for a second press that comes too fast.
  const [twoStood, setTwoStood] = useState(canHide);
  if (canHide && !twoStood) setTwoStood(true);
  // On the grey button: what comes first where a press helps, and else what it waits for.
  const reason = canHide ? w("look.hideFirst") : held;
  // The button says the rule. In words it stands only where the sign does not say what is wrong.
  const why = held && <><p className="mdt-why">{sign === "private" ? held : w(PRIVACY[sign].about)}</p><CheckPlace lang={lang} sign={sign} /></>;
  const hide = canHide && <Act look={asks ? "outlined" : "main"} icon="lock" onPress={onHide}>{w("phone.hideWindow")}</Act>;
  const goNow = <Act look="main" icon="screen" reason={reason} busy={look.isBusy || look.seen?.stands === "looking"} onPress={() => { if (!look.isBusy) void go(false); }}>{w(look.isBusy ? "look.taking" : "look.go")}</Act>;
  const namesOne = windows ? windows !== "coming" && windows.length > 0 : state.window !== null;
  return (
    <ToolPage lang={lang} heading={w("bar.5")} isSaid={hasSwitch} onClose={onClose}>
      {hasSwitch && <Switch label={w("look.switch")} on={state.on} onChange={look.turn} />}
      {first && <p className="mdt-why" role="status"><Said own text={w(first, { assistant })} lang={lang} /></p>}
      {step === "permission" && <Act look="main" onPress={look.allow}>{w("look.openSettings")}</Act>}
      {asks && (
        <>
          <p className="mdt-why" role="alert">{w(step === "secret" ? "look.secret" : "look.unchecked")}</p>
          {why}
          {/* Before the two answers: they stay where they are when it goes, so a second press on it sends nothing. */}
          {hide}
          <div className="mdt-two">
            <Act look="main" onPress={look.dontSend}>{w("look.dontSend")}</Act>
            <Act look="outlined" reason={reason} busy={look.isBusy} onPress={() => { if (!look.isBusy) void go(true); }}>{w("look.sendAnyway")}</Act>
          </div>
        </>
      )}
      {canLook && state.window && !windows && (
        <div className="mdt-window">
          <FrameIcon name="screen" />
          <span><Named at={state.window} lang={lang} isMine={isMine} nth={look.nth} /></span>
          <Act look="quiet" onPress={look.choose}>{w("look.other")}</Act>
        </div>
      )}
      {canLook && windows === "coming" && <p className="mdt-quiet" role="status">{w("pick.loading")}</p>}
      {canLook && Array.isArray(windows) && (windows.length === 0 ? <p className="mdt-quiet" role="status">{w("look.noWindows")}</p> : (
        <div className="mdt-row">
          <span id={title}>{w("look.pick")}</span>
          <ul className="mdt-windows" aria-labelledby={title}>
            {windows.map((one) => (
              <li key={one.id}>
                <button type="button" onClick={() => look.pick(one.id)}><Named at={{ ...one, kind: one.meeting ? "meeting" : "window" }} lang={lang} isMine={isMine} nth={nthOf(one, windows)} /></button>
              </li>
            ))}
          </ul>
        </div>
      ))}
      {canLook && namesOne && !isMine && <p className="mdt-quiet">{w("look.noTitles")}</p>}
      {look.why && !first && <p className="mdt-why" role="alert">{w(look.why, { assistant })}</p>}
      {step === "pick" && !windows && <Act look="main" onPress={look.choose}>{w("look.pick")}</Act>}
      {step === "ready" && !windows && <>{why}{twoStood ? <div className="mdt-two">{hide || <span />}{goNow}</div> : goNow}</>}
      {onShow && <Act look="outlined" onPress={onShow}>{w("look.show")}</Act>}
      {/* While others may see this window no press sends one. */}
      {canLook && !windows && isMine && <p className="mdt-quiet">{w("look.about", { assistant })}{state.looks_left !== null && ` ${w("look.left", { count: String(state.looks_left) })}`}</p>}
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
          {isMine && seen.window && <p className="mdx-quiet"><bdi>{windowName(seen.window, lang, isMine)}</bdi></p>}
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
