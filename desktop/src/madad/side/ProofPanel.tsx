// An opened proof: where it was said or written, its sound, and the words around it. The page itself never plays: what is played in the
// page would be heard on the other side, so a press only asks the core, and the core says what it plays.
import { useEffect, useId, useLayoutEffect, useRef } from "react";
import { dayText } from "../cards";
import { CardIcon } from "../cards/CardIcon";
import { countryText, proofText } from "../cards/cardText";
import { Said, type Digits } from "../cards/Said";
import { IconButton } from "../frame/BarButton";
import { FrameIcon, SoundWave } from "../frame/icons";
import { menuProps } from "../frame/menuText";
import { Act } from "../pages/Act";
import type { PrivacyKind } from "../frame/privacy";
import type { Proof } from "../store/events";
import { word, type WindowLang, type WordKey } from "../words";
import { isSpoken, mayOpen, proofAbout, proofTitle, type Around, type SpokenLine } from "./proofs";

/** Why a proof is only read now: nobody is certain of headphones; this computer would record what it plays; there is no sound; it is
 *  still being fetched. */
export type Cannot = "headphones" | "computer" | "no_sound" | "coming";
const CANNOT: Record<Cannot, WordKey> = { headphones: "side.noHeadphones", computer: "side.textOnly", no_sound: "side.noSound", coming: "side.coming" };

/** The sound of the proof, as the core has it. */
export interface ProofSound {
  onPlay: () => void;
  onStop: () => void;
  /** How far it is, in ms from the quote's start. Null: it is still. */
  playing: number | null;
  cannot: Cannot | null;
  /** Only the person can say whether this device is a headset. Until they do, nothing plays. */
  ask?: { device: string; /** The answer could not be saved. */ unkept?: boolean; onAnswer: (headset: boolean) => void } | null;
  /** How loud each part of it is, 0 to 1. Without them the bar is one line. */
  levels?: readonly number[];
}

export interface ProofPanelProps {
  proof: Proof;
  lang: WindowLang;
  digits?: Digits;
  /** The other side's name, when it is known. */
  name?: string;
  privacy: PrivacyKind;
  onClose: () => void;
  /** Null: playing is not connected yet. */
  sound: ProofSound | null;
  around?: Around;
  now?: number;
}

/** 14:32, in minutes also past the hour, as the line under the title says it. */
const minuteOf = (ms: number) => `${Math.floor(ms / 60_000)}:${String(Math.floor(ms / 1000) % 60).padStart(2, "0")}`;

export function ProofPanel(props: ProofPanelProps) {
  const { proof, lang, digits, name, privacy, onClose, now = Date.now() } = props;
  if (!mayOpen(proof, privacy)) return null;
  const about = proofAbout(proof, lang, now);
  return (
    <div className="mdx" {...menuProps(lang)}>
      <header className="mdx-head">
        <span>
          <h2><Said own text={proofTitle(proof, lang, name)} lang={lang} /></h2>
          {about && <Said own as="p" className="mdx-quiet" text={about} lang={lang} digits={digits} />}
        </span>
        <IconButton icon="close" label={word("side.closeProof", lang)} onPress={onClose} />
      </header>
      {isSpoken(proof) ? <Spoken {...props} proof={proof} /> : <Written {...props} />}
    </div>
  );
}

function Spoken({ proof, lang, digits, name, sound, around }: ProofPanelProps & { proof: Extract<Proof, { start_ms: number }> }) {
  const silent = proof.kind !== "this_call" && !proof.playable;
  const cannot = silent ? "no_sound" : sound?.cannot ?? null;
  const ask = (!silent && sound?.ask) || null;
  const reason = ask ? word("side.isHeadset", lang) : cannot ? word(CANNOT[cannot], lang) : sound ? null : word("after.notYet", lang);
  const quote: SpokenLine = { said_by: proof.said_by, start_ms: proof.start_ms, text: proof.quote, lang: proof.quote_lang };
  const line = (which: "before" | "quote" | "after", one: SpokenLine | undefined) => one && <OneLine key={which} line={one} lang={lang} digits={digits} name={name} marked={which === "quote"} />;
  return (
    <>
      {/* Without a sound there is no player: a wave and a play sign would promise one. */}
      {cannot === "no_sound" && !ask ? <p className="mdx-quiet"><Said own text={word(CANNOT.no_sound, lang)} lang={lang} /></p> : <PlayBar ms={proof.end_ms - proof.start_ms} lang={lang} digits={digits} quote={proof.quote} sound={sound} reason={reason} ask={ask} />}
      <ol className="mdx-lines">{line("before", around?.before)}{line("quote", quote)}{line("after", around?.after)}</ol>
      {!reason && <Said own as="p" className="mdx-quiet mdx-foot" text={name ? word("L.pfNote", lang, { name }) : word("side.noteAny", lang)} lang={lang} />}
    </>
  );
}

function OneLine({ line: { said_by, start_ms, text, lang: said, unsure }, lang, digits, name, marked }: { line: SpokenLine; lang: WindowLang; digits?: Digits; name?: string; marked: boolean }) {
  const who = said_by === "me" ? word("L.you", lang) : said_by === "them" ? name : undefined;
  return (
    <li className="mdx-line" data-side={said_by} aria-current={marked || undefined}>
      <span className="mdx-who">{who && <b><bdi>{who}</bdi></b>}<Said own text={minuteOf(start_ms)} lang={lang} digits={digits} />{unsure && <span className="mdx-unsure"><CardIcon name="unsure" />{word("card.notSure", lang)}</span>}</span>
      {/* What was said stays as it was said, its numbers too. */}
      <Said as="p" text={text} lang={said} />
    </li>
  );
}

/** One button, how far it is, and how long it is. Like every player it runs from left to right in all languages. */
function PlayBar({ ms, lang, digits, quote, sound, reason, ask }: { ms: number; lang: WindowLang; digits?: Digits; quote: string; sound: ProofSound | null; reason: string | null; ask: ProofSound["ask"] }) {
  const [why, because] = [useId(), useId()];
  const playing = reason === null ? sound?.playing ?? null : null;
  // Its sound ends with it, whatever closes it.
  const last = useRef({ sound, playing });
  last.current = { sound, playing };
  useEffect(() => () => { if (last.current.playing !== null) last.current.sound?.onStop(); }, []);
  // The answer takes its own buttons away: the keyboard goes on at the button that plays.
  const [play, answered] = [useRef<HTMLButtonElement>(null), useRef(false)];
  const question = useRef<HTMLDivElement>(null);
  const asks = Boolean(ask);
  useLayoutEffect(() => {
    if (!asks && answered.current && document.activeElement === document.body) play.current?.focus({ preventScroll: true });
    answered.current = false;
    // In a low window its two answers would stand under the edge.
    question.current?.scrollIntoView?.({ block: "nearest" });
  }, [asks]);
  const answer = (headset: boolean) => () => { answered.current = true; ask?.onAnswer(headset); };
  const played = playing === null || ms <= 0 ? 0 : Math.min(1, playing / ms);
  return (
    <div className="mdx-player">
      <div className="mdx-play" dir="ltr">
        <button ref={play} type="button" className="mdx-play-button" aria-label={playing === null ? `${word("L.hear", lang)}: ${quote}` : word("side.stopSound", lang)} aria-disabled={reason ? true : undefined} aria-describedby={reason ? why : undefined}
          onClick={() => { if (!reason) (playing === null ? sound?.onPlay : sound?.onStop)?.(); }}>
          <FrameIcon name={playing === null ? "play" : "stop"} />
        </button>
        <SoundWave className="mdx-wave" levels={sound?.levels} played={played} />
        <Said own className="mdx-quiet mdx-length" text={minuteOf(Math.max(1000, Math.round(ms / 1000) * 1000))} lang={lang} digits={digits} />
      </div>
      {reason && !ask && <p id={why} className="mdx-quiet mdx-why"><Said own text={reason} lang={lang} /></p>}
      {ask && (
        <div ref={question} className="mdx-headset" role="group" aria-labelledby={why} aria-describedby={because}>
          <p id={why}><Said own text={reason ?? ""} lang={lang} /></p>
          <p className="mdx-quiet"><bdi>{ask.device}</bdi></p>
          <p id={because} className="mdx-quiet"><Said own text={word("side.headsetWhy", lang)} lang={lang} /></p>
          <div>
            <Act look="outlined" onPress={answer(true)}>{word("side.headset", lang)}</Act>
            <Act look="outlined" onPress={answer(false)}>{word("side.speakers", lang)}</Act>
          </div>
          {ask.unkept && <p className="mdx-unkept" role="alert"><Said own text={word("after.notSaved", lang)} lang={lang} /></p>}
        </div>
      )}
    </div>
  );
}

/** What was written, or a day of the calendar. A website is named and quoted; nothing leads to it. */
function Written({ proof, lang, digits }: ProofPanelProps) {
  if (proof.kind === "calendar") {
    const rows: [WordKey, string | undefined][] = [["side.day", dayText(proof.date, lang, { year: true })], ["side.holiday", proof.names?.[lang]], ["side.country", countryText(proof.country, lang)], ["side.source", proof.source]];
    return <dl className="mdx-rows">{rows.map(([key, text]) => text && <div key={key}><dt>{word(key, lang)}</dt><dd><Said own text={text} lang={key === "side.source" ? "" : lang} digits={digits} /></dd></div>)}</dl>;
  }
  const text = proofText(proof, lang);
  if (proof.kind === "web") {
    return (
      <>
        <div className="mdx-site"><CardIcon name="globe" /><span><Said own as="strong" text={text?.quote?.text ?? ""} lang="en" /><Said own as="p" className="mdx-quiet" text={[proof.title, proof.place].filter(Boolean).join(" · ")} lang="" /></span></div>
        <blockquote className="mdx-line" aria-current><Said as="p" text={proof.quote} lang="" /></blockquote>
      </>
    );
  }
  // Of a rule only that it is one.
  if (proof.kind === "rule" || !text?.quote) return null;
  const plain = proof.kind === "document" ? proof.quote : text.quote.text;
  return <blockquote className="mdx-line" aria-current><Said as="p" text={plain} lang={text.quote.lang} /></blockquote>;
}
