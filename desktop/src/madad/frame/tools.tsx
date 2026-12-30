// The two tools of the bottom bar that open something: Languages and Look at screen. Each is offered only while its work can be done; else its
// button says why, and nothing is asked of the core by itself but how it stands.
import { useEffect, useMemo, useRef, useState, type ReactNode } from "react";
import { useLanguages } from "../live/languages";
import { useLineStore } from "../store/hooks";
import { word, type WindowLang } from "../words";
import type { FrameViewProps } from "./FrameView";
import { LanguagesPopUp } from "./Languages";
import { languageName } from "./SideHead";
import { LookAnswer, LookPopUp } from "./LookAtScreen";
import { useLookAtScreen } from "./screenLook";
import type { PrivacyKind } from "./privacy";

export interface ToolsOfCall {
  lang: WindowLang;
  assistant: string;
  /** The other side's name; empty while nobody has said it. */
  them: string;
  /** The call runs, also while it is paused. */
  live: boolean;
  /** What the call says of its two languages. */
  sides?: { me: string; them: string };
  /** What only our user may see goes by this one (privacyOfCards), not by the sign. */
  privacy: PrivacyKind;
  /** What the sign says, and the way to hide this window from screen shares. */
  sign: PrivacyKind;
  hide: (hidden: boolean) => void;
  /** The proof that a card opened in the panel. The one that was opened last stands there. */
  other?: string;
}

type Tools = Pick<FrameViewProps, "popUps" | "whyNot" | "proof" | "news">;

export function useTools({ lang, assistant, them, live, sides, privacy, sign, hide, other }: ToolsOfCall): Tools {
  const id = useLineStore().callId();
  const of = live ? id : undefined;
  const languages = useLanguages(of, sides?.me, sides?.them);
  const look = useLookAtScreen(of);
  const [isShown, setShown] = useState(false);
  const { seen } = look;
  // The answer closes with its call, and for a proof that somebody opens after it.
  useEffect(() => { if (!seen) setShown(false); }, [seen]);
  const before = useRef(other);
  useEffect(() => {
    if (other !== undefined && other !== before.current) setShown(false);
    before.current = other;
  }, [other]);

  const mayLook = look.isOffered === true;
  return useMemo(() => ({
    whyNot: { languages: languages.now ? null : word(live ? "langs.notNow" : "L.needCall", lang), look_at_screen: mayLook ? null : word("look.unavailable", lang) },
    popUps: {
      languages: ({ onClose }) => <LanguagesPopUp lang={lang} them={them} languages={languages} onClose={onClose} />,
      look_at_screen: ({ close, onClose }) => {
        const show = () => { setShown(true); close(); };
        return <LookPopUp lang={lang} assistant={assistant} look={look} privacy={privacy} sign={sign} onHide={() => hide(true)} onClose={onClose} onSent={show} onShow={seen && !isShown ? show : null} />;
      },
    },
    news: languages.heard === null ? null : (open) => <button type="button" className="mdf-news" onClick={open}>{word("langs.heard", lang, { language: languageName(languages.heard!, lang) })}</button>,
    proof: isShown && seen ? {
      id: "look_at_screen", label: word("bar.5", lang), onClose: () => setShown(false),
      body: <LookAnswer lang={lang} assistant={assistant} seen={seen} privacy={privacy} onCopy={(text) => void navigator.clipboard?.writeText(text).catch(() => undefined)} onClose={() => setShown(false)} />,
    } : null,
  }), [assistant, hide, isShown, lang, languages, live, look, mayLook, privacy, seen, sign, them]);
}

/** For the window, which draws everything of the call inside of it. */
export const ToolsOf = ({ children, ...of }: ToolsOfCall & { children: (tools: Tools) => ReactNode }) => children(useTools(of));
