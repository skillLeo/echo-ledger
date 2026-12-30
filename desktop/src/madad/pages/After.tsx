// The page after a call: your next steps, what is still open, and the agreement card in both languages, ready to send. Nothing is
// called agreed that both sides did not say yes to, and nothing goes out by itself.
import { useId, useLayoutEffect, useRef, useState, type ReactNode, type RefObject } from "react";
import type { PageAnswer } from "../agreed/ClientAnswer";
import { langProps } from "../bidi";
import { FrameIcon } from "../frame/icons";
import { word, type WindowLang, type WordKey } from "../words";
import { Act } from "./Act";
import { AgreementCard } from "./AgreementCard";
import type { AfterData, Filing } from "./data";
import { LearnedCards, type LearnedCardsProps } from "./LearnedCards";
import { Looked, type Answers } from "./NotChecked";
import { Words } from "./Words";

export interface AfterProps {
  lang: WindowLang;
  assistant: string;
  data: AfterData;
  /** What the person wanted from this call; empty when nothing was typed. */
  goal: string;
  /** Null: a step cannot be ticked off yet, so it stands there without a box. */
  onStep: ((id: string, done: boolean) => void) | null;
  /** Null: nobody reminds yet, so there is no button for it. */
  onRemind: ((id: string) => void) | null;
  onWhatsApp: (() => void) | null;
  /** Null: the app cannot do it yet, so there is no button for it. The same for `onEdit`. */
  onCopy: (() => void) | null;
  onEdit: (() => void) | null;
  /** The link was just copied. */
  copied?: boolean;
  /** In a low window the strip is one row, so what was learned stands here. */
  learned: Pick<LearnedCardsProps, "onAnswer"> | null;
  /** What our user says about something here that nobody has looked at yet. Null: it is only marked. */
  onAnswer?: Answers;
  /** "Keep it there": the call goes to the file that others can see. */
  onKeep?: (id: number) => Promise<unknown>;
  /** The way of the agreed card to the other side, in the place of the buttons. */
  send?: ReactNode;
  /** `send` can go out now. Before that the page does not call the card ready. */
  isReady?: boolean;
  /** How far the card has come, from the client's page. */
  cardIs?: PageAnswer["state"];
}

/** One sentence in place of the page. */
const Only = ({ children }: { children: ReactNode }) => <div className="mdp mdp--after"><section className="mdp-side"><div className="mdp-empty"><p role="status">{children}</p></div></section></div>;

/** The call was deleted, or this person may not see it. */
export const AfterGone = ({ lang }: { lang: WindowLang }) => <Only>{word("after.gone", lang)}</Only>;

/** Who can see the file, in one or two sentences. */
export function seenBy({ people, link }: Pick<Filing, "people" | "link">, lang: WindowLang): string {
  const says = [
    people === null ? word("after.keepSeenSome", lang) : people === 1 ? word("after.keepSeenOne", lang) : people > 1 && word("after.keepSeen", lang, { n: people }),
    link && word("after.keepSeenLink", lang),
  ];
  return says.filter(Boolean).join(" ");
}

/** The three steps of a card. One that is surely done has a tick, and the next one is the brightest. That a link was made is no sending yet. */
function Steps({ lang, name, cardIs }: { lang: WindowLang; name: string; cardIs?: PageAnswer["state"] }) {
  const done = cardIs === "yes" ? 3 : cardIs === "sent" || cardIs === "different" ? 1 : 0;
  return (
    <ol className="mdp-three">
      {([["after.step1"], ["after.step2", { name }], ["after.step3"]] as const).map(([key, fill], n) => (
        <li key={key} data-done={n < done || undefined} aria-current={n === done ? "step" : undefined}>
          <span aria-hidden="true">{n < done ? <FrameIcon name="check" /> : n + 1}</span>
          <span>{word(key, lang, fill)}{n < done && <span className="mdf-only-heard">{word("bar.13", lang)}</span>}</span>
        </li>
      ))}
    </ol>
  );
}

/** "Keep this call in James's file?", asked once: without the press the call stays where it is. */
function Keep({ lang, filing, onKeep, onKept, heading }: { lang: WindowLang; filing: Filing; onKeep: (id: number) => Promise<unknown>; /** It came through. */ onKept: (id: number) => void; heading: RefObject<HTMLElement | null> }) {
  const box = useRef<HTMLElement>(null);
  // The question goes with its answer; the keyboard stays at the heading above it.
  useLayoutEffect(() => {
    const own = box.current!;
    return () => { if (own.contains(document.activeElement)) heading.current?.focus(); };
  }, [heading]);
  const [is, setIs] = useState<"asked" | "going" | "failed" | "changed">("asked");
  const press = () => { setIs("going"); onKeep(filing.id).then(() => onKept(filing.id), (e: { code?: unknown } | null) => setIs(e?.code === "seen_changed" ? "changed" : "failed")); };
  return (
    <section ref={box} className="mdp-keep" aria-label={word("after.keepAsk", lang, { name: filing.name })}>
      <span className="mdp-words">
        <strong>{word("after.keepAsk", lang, { name: filing.name })}</strong>
        <span className="mdp-quiet">{seenBy(filing, lang)}</span>
        {(is === "failed" || is === "changed") && <span className="mdp-help" role="alert">{word(is === "failed" ? "after.notSaved" : "after.keepChanged", lang)}</span>}
      </span>
      <Act look="tint" reason={is === "going" ? word("after.keepGoing", lang) : null} onPress={press}>{word("after.keep", lang)}</Act>
    </section>
  );
}

export function After({ lang, assistant, data, goal, onStep, onRemind, onWhatsApp, onCopy, onEdit, copied, learned, onAnswer = null, onKeep, send, isReady = false, cardIs }: AfterProps) {
  const id = useId();
  const next = useRef<HTMLHeadingElement>(null);
  // An answered question goes at once, also when the page could not be asked for again. A new one has another id.
  const [kept, setKept] = useState<number | null>(null);
  const name = data.them?.name ?? word("before.they", lang);
  const w = (key: WordKey, fill?: Record<string, string | number>) => word(key, lang, fill);
  const { card, message, heard = [] } = data;
  const waits = card.state !== "agreed" ? w("after.needsYes") : null;
  // No steps, no card and nothing to send: a call that was only read says that once, and nothing beside it.
  if (data.keptNothing) return <Only>{w("after.keptNothing", { assistant })}</Only>;
  return (
    <div className="mdp mdp--after">
      <section className="mdp-side mdp-side--me" aria-labelledby={`${id}-next`}>
        {goal && <p className="mdp-wanted"><span className="mdp-quiet">{w("after.wanted")}</span><bdi>{goal}</bdi></p>}
        <h2 id={`${id}-next`} ref={next} tabIndex={-1} className="mdp-big-title">{w("L.next")}</h2>
        {data.filing && data.filing.id !== kept && onKeep && <Keep lang={lang} filing={data.filing} onKeep={onKeep} onKept={setKept} heading={next} />}
        {data.reading && <p className="mdp-quiet" role="status">{w("after.reading", { assistant })}</p>}
        {data.notReady && <p className="mdp-quiet" role="status">{w("after.language", { assistant })}</p>}
        {data.steps.length === 0 && (heard.length > 0 || !(data.reading || data.notReady)) && <p className="mdp-quiet">{w(heard.length > 0 ? "fact.noStepYet" : "after.noSteps")}</p>}
        <div className="mdp-list">
          {data.steps.map((s) => {
            const words = <span className="mdp-words"><span className="mdp-value"><Words lang={lang}>{s.text}</Words></span><span className="mdp-quiet"><Words lang={lang}>{s.from}</Words></span></span>;
            return onStep ? <label key={s.id} className="mdp-step" data-done={s.done || undefined}><input type="checkbox" checked={s.done} onChange={(e) => onStep(s.id, e.target.checked)} />{words}</label> : <div key={s.id} className="mdp-step"><FrameIcon name="clock" />{words}</div>;
          })}
        </div>
        {heard.length > 0 && <h2 className="mdp-big-title">{w("fact.heard")}</h2>}
        {heard.length > 0 && <div className="mdp-list">
          {heard.map((h) => (
            <Looked key={h.id} lang={lang} known={h} onAnswer={onAnswer} heading={next}>
              {(mark) => <div className="mdp-step"><span className="mdp-words"><span className="mdp-value"><Words lang={lang}>{h.text}</Words></span>{mark}<span className="mdp-quiet"><Words lang={lang}>{h.from}</Words></span></span></div>}
            </Looked>
          ))}
        </div>}
        {data.open.length > 0 && <h2 className="mdp-big-title">{w("L.openT")}</h2>}
        <div className="mdp-list">
          {data.open.map((o) => (
            <Looked key={o.id} lang={lang} known={o} onAnswer={onAnswer} heading={next}>{(mark) => <div className="mdp-open"><FrameIcon name="clock" /><span className="mdp-words"><span className="mdp-value"><Words lang={lang}>{o.text}</Words></span>{mark}<span className="mdp-quiet"><Words lang={lang}>{o.from}</Words></span></span>
              {onRemind && !o.look && <Act look="outlined" icon={o.reminded ? "check" : undefined} label={`${w(o.reminded ? "after.reminderOn" : "L.openB")}: ${o.text}`} pressed={o.reminded ?? false} onPress={() => onRemind(o.id)}>{w(o.reminded ? "after.reminderOn" : "L.openB")}</Act>}</div>}</Looked>
          ))}
        </div>
      </section>
      {/* Nobody read a call in a closed language: then nothing is said about a deal at all. */}
      {!(data.notReady && card.state === "none" && data.learned.length === 0) && <section className="mdp-side" aria-labelledby={`${id}-card`}>
        <div className="mdp-head mdp-head--card"><h2 id={`${id}-card`} className="mdp-big-title">{w("L.cardT")}</h2>{!waits && (send ? isReady : onWhatsApp) && cardIs !== "sent" && cardIs !== "yes" && <span className="mdp-quiet">{w("L.cardS")}</span>}</div>
        {card.state === "none" ? !data.notReady && <p className="mdp-quiet">{w(data.reading ? "before.notReadYet" : data.learned.length > 0 ? "after.noCard" : "after.nothingAgreed")}</p> : (
          <div className="mdp-deal">
            <AgreementCard card={card} />
            {card.state === "agreed" ? <Steps lang={lang} name={name} cardIs={cardIs} /> : <p className="mdp-quiet" role="status">{w("after.saidOnly")}</p>}
            {message && (
              <div className="mdp-message"><span className="mdp-quiet">{w("L.msgT", { name })}</span><span {...langProps(message.text.lang)}><Words lang={message.text.lang}>{message.text.text}</Words></span>{message.meaning && <span className="mdp-meaning" {...langProps(message.meaning.lang)}><Words lang={message.meaning.lang}>{message.meaning.text}</Words></span>}</div>
            )}
            {!waits && send ? send : <div className="mdp-acts">
              {(waits || onWhatsApp) && <Act look="main" icon="chat" reason={waits} reasonAt={`${id}-waits`} onPress={() => onWhatsApp?.()}>{w("L.wa")}</Act>}
              {onCopy && <Act look="outlined" icon={copied ? "check" : undefined} reason={waits} reasonAt={`${id}-waits`} onPress={onCopy}>{w(copied ? "after.copied" : "L.copy")}</Act>}
              {onEdit && <Act look="outlined" onPress={onEdit}>{w("L.edit")}</Act>}
              {waits && <p className="mdp-quiet" id={`${id}-waits`}>{waits}</p>}
            </div>}
          </div>
        )}
        {learned && data.learned.length > 0 && <div className="mdp-learned-inside"><LearnedCards lang={lang} learned={data.learned} onAnswer={learned.onAnswer} /></div>}
      </section>}
    </div>
  );
}
