// What came back from the client's page. It says only what is known: somebody who had the link pressed a button (security D-15). Never a
// name, and what was written there is text and nothing else, without the signs that turn the words behind them round (D-29).
import { menuProps } from "../frame/menuText";
import { Said, type Digits } from "../cards/Said";
import { FrameIcon, type FrameIconName } from "../frame/icons";
import { Act } from "../pages/Act";
import { word, type WindowLang, type WordKey } from "../words";
import { clockOf, dayOf, plainWords } from "./points";
import "../styles";
import "../pages/pages.css";
import "./agreed.css";

/** The newest thing known about the card's page. `ready`: there is a link, and nobody knows whether it was sent. `at`: date and time
 *  with offset. */
export type PageAnswer =
  | { state: "ready"; version: number; at: string }
  | { state: "sent"; version: number; at: string }
  | { state: "yes"; version: number; at: string }
  | { state: "different"; version: number; at: string; words: string }
  | { state: "taken_back" }
  | { state: "ended" };

export interface ClientAnswerProps {
  answer: PageAnswer;
  lang: WindowLang;
  digits?: Digits;
  onTakeBack?: () => void;
  onSendAgain?: () => void;
}

const LOOK: Record<PageAnswer["state"], { icon: FrameIconName; tone: "agreed" | "said" | "open"; title: WordKey }> = {
  ready: { icon: "clock", tone: "open", title: "agreed.pageReady" },
  sent: { icon: "clock", tone: "open", title: "agreed.pageSent" },
  yes: { icon: "readBack", tone: "agreed", title: "agreed.pageYes" },
  different: { icon: "warn", tone: "said", title: "agreed.pageDifferent" },
  taken_back: { icon: "close", tone: "open", title: "agreed.pageTakenBack" },
  ended: { icon: "clock", tone: "open", title: "agreed.pageEnded" },
};

export function ClientAnswer({ answer, lang, digits, onTakeBack, onSendAgain }: ClientAnswerProps) {
  const { icon, tone, title } = LOOK[answer.state];
  const open = answer.state !== "taken_back" && answer.state !== "ended";
  const when = open && [word("agreed.pageVersion", lang, { n: answer.version }), dayOf(answer.at, lang, { short: true, year: true }), clockOf(answer.at, lang)].filter(Boolean).join(" · ");
  return (
    <section className="mdg mdg-answer" data-tone={tone} {...menuProps(lang)}>
      <p className="mdg-answer-title" role="status"><FrameIcon name={icon} /><Said text={word(title, lang)} lang={lang} own /></p>
      {answer.state === "different" && (
        <>
          {/* Whoever wrote it chose the language, so the letters decide. */}
          {answer.words.trim() && <Said as="p" className="mdg-their-words" text={plainWords(answer.words)} lang="" />}
          <Said className="mdg-quiet" text={word("agreed.pageWrote", lang)} lang={lang} own />
        </>
      )}
      {when && <Said className="mdg-quiet" text={when} lang={lang} digits={digits} own />}
      {((open && onTakeBack) || (!open && onSendAgain)) && (
        <div className="mdg-acts">
          {open && onTakeBack && <Act look="quiet" onPress={onTakeBack}>{word("agreed.takeBack", lang)}</Act>}
          {!open && onSendAgain && <Act look="outlined" icon="chat" onPress={onSendAgain}>{word("L.wa", lang)}</Act>}
        </div>
      )}
    </section>
  );
}
