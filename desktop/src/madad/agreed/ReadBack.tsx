// The moment after "Read back": the sentence to read aloud, big and in their language, and then the wait for their yes. Nothing here can
// make a deal: the user's presses go out as commands, and what is agreed comes back in the message.
import { langProps } from "../bidi";
import { Said, type Digits } from "../cards/Said";
import { FrameIcon } from "../frame/icons";
import { Act } from "../pages/Act";
import type { Agreed, Say } from "../store/events";
import { word, type WindowLang } from "../words";
import { inReadBack, nameOf, pointOf } from "./points";
import "../styles";
import "../pages/pages.css";
import "./agreed.css";

export interface ReadBackProps {
  agreed: Agreed;
  /** The sentence (`say.text` with the purpose `read_back`). It can come a moment after the state. */
  say?: Say;
  lang: WindowLang;
  name?: string;
  assistant: string;
  digits?: Digits;
  /** The second ear is off or away: Madad cannot hear their yes itself, so only the user can say that it came. */
  cannotHear?: boolean;
  onSaidIt?: () => void;
  onSendCard?: () => void;
  onStop?: () => void;
  /** Only while `cannotHear`: "I heard the yes". */
  onHeardYes?: () => void;
}

export function ReadBack({ agreed, say, lang, name, assistant, digits, cannotHear = false, onSaidIt, onSendCard, onStop, onHeardYes }: ReadBackProps) {
  const waiting = agreed.state === "waiting_them";
  // The other side read it back. Nobody sends this yet (contract 1.3.0): it is only said, and there is nothing to press for it.
  const yours = agreed.state === "waiting_me";
  const them = nameOf(name, lang);
  const sentence = say?.purpose === "read_back" && say.text !== undefined ? say : undefined;
  const points = inReadBack(agreed).map((item) => pointOf(item, lang, name));
  return (
    <section className="mdg" aria-label={word("card.readBack", lang)} {...langProps(lang)}>
      {/* Told when it changes, and still a heading: a role on the heading itself would take that away. */}
      <div role="status">
        <h2 className="mdg-title mdg-title--now"><FrameIcon name={waiting || yours ? "clock" : "readBack"} />{waiting ? <Said text={word("agreed.waiting", lang, { name: them })} lang={lang} /> : word(yours ? "agreed.yoursMissing" : "card.readBack", lang)}</h2>
      </div>
      {sentence && (
        <div className="mdg-say" data-waiting={waiting || yours || undefined}>
          {!waiting && !yours && <Said className="mdg-quiet" text={word("agreed.readAloud", lang, { name: them })} lang={lang} />}
          {/* It is read aloud as it stands: its digits are its own. */}
          <Said as="p" className="mdg-sentence" text={sentence.text} lang={sentence.lang} />
          <Said as="p" className="mdg-meaning" text={sentence.meaning.text} lang={sentence.meaning.lang} digits={digits} />
        </div>
      )}
      {cannotHear && <p className="mdg-why"><FrameIcon name="warn" /><Said text={word("agreed.cannotHear", lang, { assistant, name: them })} lang={lang} /></p>}
      <div className="mdg-acts">
        {!waiting && !yours && onSaidIt && <Act look="main" icon="check" onPress={onSaidIt}>{word("agreed.iSaidIt", lang)}</Act>}
        {waiting && cannotHear && onHeardYes && <Act look="main" icon="check" onPress={onHeardYes}>{word("agreed.iHeardYes", lang)}</Act>}
        {onSendCard && <Act look="outlined" icon="chat" onPress={onSendCard}>{word("agreed.sendNow", lang)}</Act>}
        {onStop && <Act look="quiet" onPress={onStop}>{word("agreed.stop", lang)}</Act>}
      </div>
      <h3 className="mdg-quiet">{word("agreed.covers", lang)}</h3>
      <dl className="mdg-covers">
        {points.map(({ id, topic, parts }) => {
          const { value, proof } = parts[parts.length - 1];
          return (
            <div key={id}>
              <dt><Said className="mdg-topic" text={topic} lang={lang} /></dt>
              <dd>{value !== undefined ? <Said className="mdg-value" text={value} lang={lang} digits={digits} /> : proof?.quote && <Said className="mdg-value" text={proof.quote.text} lang={proof.quote.lang} />}</dd>
            </div>
          );
        })}
      </dl>
    </section>
  );
}
