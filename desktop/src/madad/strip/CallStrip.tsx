// The strip during a call: one check and one sentence to say, side by side, under each other in the side view, and in a low window as one
// line that opens. Its places keep their size whatever stands in them. It decides nothing: the card, the sentence and the level are
// the core's; the two switches and the digits are the user's.
import { useEffect, useId, useLayoutEffect, useRef, useState, type ReactNode } from "react";
import type { CallChoices } from "../adjust/choices";
import { BothYes } from "../agreed/BothYes"; // not from "../agreed": that also loads the sending of a card
import { CheckCardView, type CheckCardViewProps, pointFrom, SayCard, sentenceOf, titleOf, trialOf } from "../cards";
import { FrameIcon, type FrameIconName } from "../frame/icons";
import { Hold } from "../frame/FrameView";
import { PopUp } from "../frame/PopUp";
import type { PrivacyKind } from "../frame/privacy";
import { languageName } from "../frame/SideHead";
import type { FrameSize } from "../frame/size";
import { Act } from "../pages/Act";
import type { AgreedItem, Fact } from "../store/events";
import type { CallView } from "../store/lineStore";
import { faces } from "../styles";
import { word, type WindowLang, type WordKey } from "../words";
import { Answers, Away, HELP_ME, MissedButton, ProofButton, SayButtons, useMissed, type StripActions } from "./actions";
import { DealTiles, TILES } from "./DealTiles";
import { useFolds } from "./folds";
import { answersOf, cardFor, cardNow, checksUsedUp, inDigits, isOver, notChecked, notCheckedKey, notKnown, notReady, placesFor, sayFor, stillOpen, toldOf, usedUp, usedUpWords, whyNoAskWords, type Card } from "./shown";

/** So long an opened place waits for what comes after the card or the sentence that left. */
const REPLACED_MS = 400;
/** The longest question or wish. */
export const ASK_LETTERS = 300;

export interface CallStripProps {
  lang: WindowLang;
  as: FrameSize["strip"];
  /** The side view on a laptop: no room for a whole card and a whole sentence. */
  low?: boolean;
  /** The call around its lines, from the line store. */
  call: CallView;
  /** The fact the open card is about: the readings of an open question stand in it. */
  fact: Fact | undefined;
  choices: Pick<CallChoices, "check" | "say" | "digits">;
  /** When a line began, in ms of the recording: a point of what was missed says where it is from. */
  lineStart?: (line_id: string) => number | undefined;
  /** What the system said about this window in screen shares. */
  privacy: PrivacyKind;
  actions: StripActions;
  /** The button "What did I miss?". */
  missed?: boolean;
  /** The button "Help me answer". */
  helps?: boolean;
}

/** False: the user wants no help at all, or the call is over and left nothing here, so the captions get the room. */
export const stripOpen = (call: CallView, choices: Pick<CallChoices, "check" | "say">) => Object.values(placesFor(call, choices)).some(Boolean);

/** What a card needs beside its own message: the other side's name, and what was heard where the question is open. */
interface Around {
  name?: string;
  readings: string[];
}
type Place = CallStripProps & { card: Card | undefined; around: Around };

/** Its place keeps its height, so many words get smaller letters; only what does not fit even then can be scrolled. Nothing is cut off.
 *  Each size is tried with more air first (`data-airy`): lines farther apart, and a long quote in two lines. */
const FITS = [["", true], ["", false], ["small", true], ["small", false], ["scroll", false]] as const;
function fit(box: HTMLElement) {
  for (const [step, airy] of FITS) {
    box.toggleAttribute("data-airy", airy);
    box.dataset.fit = step;
    if (![...box.querySelectorAll(".mdc, .mdc-main, .mdc-pair, .mdc-points")].some((el) => el.scrollHeight > el.clientHeight + 1)) return;
  }
}

/** When it goes while the keyboard is on something in it, the keyboard stays at the place it stood in. */
function useStays<Box extends HTMLElement>(placeOf: (box: Box) => HTMLElement | null | undefined) {
  const box = useRef<Box>(null);
  useLayoutEffect(() => {
    const own = box.current!;
    const place = placeOf(own);
    return () => { if (own.contains(document.activeElement)) place?.focus(); };
  }, []);
  return box;
}

/** A card or a sentence as it comes. When it goes while the keyboard is on one of its buttons, the keyboard stays at its place. */
function Coming({ children }: { children: ReactNode }) {
  const box = useStays<HTMLDivElement>((own) => own.parentElement);
  useLayoutEffect(() => { fit(box.current!); });
  useEffect(() => {
    const own = box.current!;
    let here = true;
    // A font that is read for the first time comes after the first drawing, and is higher or wider than the one in its place. WebKit can call
    // its fonts "ready" before the last of them is there, so the window's own are waited for one by one.
    void Promise.all([document.fonts?.ready, ...faces]).then(() => { if (here) fit(own); });
    const watch = typeof ResizeObserver === "undefined" ? null : new ResizeObserver(() => fit(own));
    watch?.observe(own);
    return () => { here = false; watch?.disconnect(); };
  }, []);
  return <div ref={box} className="mds-in">{children}</div>;
}

/** "Nothing to fix", or what is still open: the sign and the words, in the place and in a low window alike. */
const calmOf = (call: CallView): { icon: FrameIconName; key: WordKey; tone: "good" | "care" | "busy" } => {
  const key = stillOpen(call);
  if (!key) return { icon: "check", key: "L.okQuiet", tone: "good" };
  return key === "line.listening" ? { icon: "again", key, tone: "busy" } : { icon: "warn", key, tone: "care" };
};

/** What a check found. The yes of both sides has a card of its own, with the deal and the time in it. */
function Found({ agreed, ...of }: CheckCardViewProps & { agreed: CallView["agreed"] }) {
  if (of.card.check !== 9) return <CheckCardView {...of} />;
  return agreed && <BothYes card={of.card} agreed={agreed} lang={of.lang} digits={of.digits} name={of.name} row={of.row} proof={of.actions?.proof} />;
}

function CheckPlace({ lang, call, card, fact, choices: { digits }, actions, around }: Place) {
  const { state, agreed } = call;
  const items = agreed?.items ?? [];
  const tiles = (some: AgreedItem[]) => <DealTiles items={some} lang={lang} digits={digits} name={around.name || word("before.they", lang)} />;
  if (card) {
    const { proof } = card;
    return (
      <Coming key={card.id}>
        <Found card={card} agreed={agreed} lang={lang} digits={digits} {...around} actions={{
          // The deal both said yes to, and help with a word, are not something to wave away.
          end: card.level === "amber" || card.level === "red" ? <Away card={card} lang={lang} {...actions} /> : undefined,
          choices: card.check === 7 ? <Answers card={card} fact={fact} lang={lang} digits={digits} {...actions} /> : undefined,
          day: actions.onDay ? (date) => actions.onDay?.(card, date) : undefined,
          proof: proof && ((n) => <ProofButton proof={proof[n]} lang={lang} {...actions} />),
        }} />
      </Coming>
    );
  }
  const over = isOver(state);
  // While something is not checked nobody can say that nothing is wrong.
  const missing = over ? null : notChecked(state, lang);
  if (missing) return <Hold icon="warn" name={word("switch.check", lang)} about={missing} />;
  const calm = calmOf(call);
  return (
    <section className="mds-good">
      {/* After the call only the deal stands here: "nothing to fix" would say more than anybody checked. */}
      {!over && <h2 data-tone={calm.tone}><FrameIcon name={calm.icon} />{word(calm.key, lang)}</h2>}
      {items.length > 0 && (
        <>
          <p className="mds-quiet">{word("L.deal", lang)}{items.length > TILES && <bdi className="mds-count">{inDigits(`${TILES}/${items.length}`, lang, digits)}</bdi>}</p>
          {tiles(items)}
        </>
      )}
    </section>
  );
}

interface Asking {
  text: string;
  onText: (text: string) => void;
}

function SayPlace({ lang, call: { state, say }, choices: { digits }, lineStart, actions, around, missed = true, helps = HELP_ME, text, onText }: Place & Asking) {
  const { now, ask } = useMissed(say, actions.onMissed);
  const used = usedUp(state);
  if (say) {
    return <Coming key={say.id}><SayCard say={say} lang={lang} digits={digits} name={around.name} lineStart={lineStart} actions={{ end: <SayButtons say={say} lang={lang} used={used} {...actions} />, source: say.sources && ((n) => <ProofButton proof={say.sources![n]} lang={lang} {...actions} />) }} /></Coming>;
  }
  const sides = state?.sides;
  const hint = sides ? word("strip.type", lang, { mine: languageName(sides.me.lang, lang), theirs: languageName(sides.them.lang, lang) }) : word("switch.say", lang);
  const why = whyNoAskWords(state, lang);
  // Nothing can go out now: the field says so before anybody writes, and what is written waits under the reason.
  const cannot = actions.onAsk ? null : why;
  return (
    <section className="mds-ask">
      <div className="mds-ask-head">
        <h2><FrameIcon name="say" />{word("L.whatT", lang)}</h2>
        {missed && !used && <MissedButton lang={lang} asked={now === "asked"} why={actions.onMissed ? null : why} onPress={ask} />}
      </div>
      {/* No field and no button beside it: what is asked now would wait for an answer that cannot come. */}
      {state && used ? <p className="mds-quiet mds-used">{usedUpWords(state, lang)}</p> : (
        <>
          {helps && now !== "nothing" && <p className="mds-quiet">{word("strip.sayIdle", lang)}</p>}
          {missed && <p className="mds-news" role="status">{now === "nothing" && word("missed.nothing", lang)}</p>}
          <p className="mds-why" role="status">{text.trim() && cannot}</p>
          <AskRow onSubmit={() => { if (!actions.onAsk || (!helps && !text.trim())) return; actions.onAsk(text.trim()); onText(""); }}>
            <input type="text" aria-label={hint} placeholder={cannot ?? hint} value={text} maxLength={ASK_LETTERS} dir={text ? "auto" : undefined} onChange={(e) => onText(e.target.value)} />
            {helps && <Act look="tint" submit reason={cannot}>{word("L.helpMe", lang)}</Act>}
          </AskRow>
        </>
      )}
    </section>
  );
}

function AskRow({ onSubmit, children }: { onSubmit: () => void; children: ReactNode }) {
  const form = useStays<HTMLFormElement>((own) => own.closest<HTMLElement>("[tabindex]"));
  return <form ref={form} className="mds-ask-row" onSubmit={(e) => { e.preventDefault(); onSubmit(); }}>{children}</form>;
}

/** Low windows: what is there in one line, and the whole of it over the captions after a press. */
function RowStrip(props: Place & Asking & { places: { check: boolean; say: boolean } }) {
  const { lang, call, card, choices: { digits }, places, around } = props;
  const { state, say, agreed } = call;
  const [open, setOpen] = useState<"check" | "say" | null>(null);
  const from = { check: useRef<HTMLSpanElement>(null), say: useRef<HTMLSpanElement>(null) };
  const id = useId();
  const over = isOver(state);
  const unchecked = notChecked(state, lang);
  // After the call the tick is the yes of both sides, and a deal without it only waits.
  const calm: ReturnType<typeof calmOf> = over ? (agreed?.state === "agreed" ? { icon: "check", key: "L.deal", tone: "good" } : { icon: "clock", key: "L.deal", tone: "busy" })
    : unchecked ? { icon: "warn", key: notCheckedKey(state), tone: state ? "care" : "busy" } : calmOf(call);
  /** A doubt is a whole sentence, and its last word says what is wrong: in a narrow window the calm button beside it makes room. */
  const isDoubt = !over && !unchecked && calm.tone === "care";
  // What was opened closes when it goes, and what comes next never opens by itself over the captions. One that only takes the other's
  // place ("Say it another way") is there again before that.
  const has = open === "check" ? !!card : open === "say" && !!say;
  const had = useRef(false);
  useEffect(() => {
    if (has || !open) had.current = has;
    if (has || !had.current) return;
    const end = setTimeout(() => setOpen(null), REPLACED_MS);
    return () => clearTimeout(end);
  }, [open, has]);
  const line: Record<"check" | "say", { full: boolean; name: string; content: ReactNode }> = {
    check: { full: !!card, name: word("switch.check", lang), content: card ? <Found row card={card} agreed={agreed} lang={lang} digits={digits} {...around} /> : <span className="mds-line" data-tone={calm.tone} data-doubt={isDoubt || undefined}><FrameIcon name={calm.icon} /><span>{word(calm.key, lang)}</span></span> },
    say: { full: !!say, name: word("L.whatT", lang), content: say ? <SayCard row say={say} lang={lang} digits={digits} /> : <span className="mds-line"><FrameIcon name="say" /><span>{word("L.whatT", lang)}</span></span> },
  };
  return (
    <>
      {(["check", "say"] as const).filter((what) => places[what]).map((what) => (
        <span key={what} ref={from[what]} className="mdf-holder mds-row" data-full={line[what].full || undefined}>
          <button type="button" aria-expanded={open === what} aria-controls={open === what ? id : undefined} onClick={() => setOpen(open === what ? null : what)}>{line[what].content}{line[what].full && <span className="mds-more"><FrameIcon name="down" /></span>}</button>
          <span className="mdf-tip mdf-tip--below" aria-hidden="true">{what === "check" ? word(calm.key, lang) : line[what].name}</span>
        </span>
      ))}
      {open && <PopUp key={open} id={id} label={line[open].name} from={from[open]} onClose={() => setOpen(null)} className="mdf-over mds-over">{open === "check" ? <CheckPlace {...props} /> : <SayPlace {...props} />}</PopUp>}
    </>
  );
}

/** A low side view: the card in two lines that open, so that what to say stands whole under it. When it goes, the keyboard stays at its place. */
function ShortCheck(props: Place & Asking) {
  const box = useStays<HTMLDivElement>((own) => own.parentElement);
  return <div ref={box} className="mds-short"><RowStrip {...props} places={{ check: true, say: false }} /></div>;
}

export function CallStrip(props: CallStripProps) {
  const { lang, as, low, fact, privacy } = props;
  // From here on there is only what this window may show.
  const call = { ...props.call, card: cardFor(cardNow(props.call), privacy), say: sayFor(props.call.say, privacy) };
  // Kept while a card or a sentence takes the field's place, so nothing half written is lost.
  const [text, setText] = useState("");
  const { card } = call;
  const places = placesFor(call, props.choices);
  const around = { name: call.state?.sides.them.name || undefined, readings: answersOf(fact, lang).map((answer) => answer.text) };
  const all = { ...props, call, card, around, text, onText: setText };
  // Beside the call a card over a sentence gives way to it. A question is answered in its card, so that one stays whole.
  const mayFold = as === "stack" && places.say && call.say && card && card.check !== 7;
  const check = useRef<HTMLDivElement>(null);
  const folds = useFolds(check, mayFold ? card.id : undefined);
  const short = mayFold && (low || folds);
  const told = [
    places.check && card ? [titleOf(card, lang, around.name), trialOf(card, lang), sentenceOf(card, lang, around)].filter(Boolean).join(lang === "ur" ? "۔ " : ". ") : "",
    places.say && call.say ? toldOf(call.say, (line_id) => pointFrom(line_id, undefined, lang, around.name)) : "",
    places.say && usedUp(call.state) ? word("strip.usedUp", lang) : "",
    places.check && checksUsedUp(call.state) ? word("strip.checksUsedUp", lang) : "",
    places.check && notReady(call.state) ? word("strip.language", lang) : "",
    places.check && notKnown(call.state) ? word("strip.languageUnknown", lang) : "",
  ];
  return (
    <>
      {as === "row" ? <RowStrip {...all} places={places} /> : (
        <>
          {places.check && <div ref={check} className="mds-place mds-place--check" tabIndex={-1}>{short ? <ShortCheck {...all} /> : <CheckPlace {...all} />}</div>}
          {places.say && <div className="mds-place mds-place--say" tabIndex={-1}><SayPlace {...all} /></div>}
        </>
      )}
      {/* A screen reader hears what a card says, the sentence, that no other one comes, and that the checks are used up, each once when it comes, and not their buttons. */}
      {told.map((text, n) => <p key={n} className="mds-told" role="status">{text}</p>)}
    </>
  );
}
