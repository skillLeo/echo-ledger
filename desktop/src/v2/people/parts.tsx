// The small parts every screen of People & projects draws: the square with a letter, the state of a fact, the words of a
// proof, words in their own language, and the page's answers when something is loading, empty or failed.
import { useLayoutEffect, useRef, useState, type ReactNode } from "react";
import { Button, EmptyState, Icon, Icons, Loading, Skeleton, type IconType } from "../components";
import { bidiRuns, isRtl, langProps } from "../../madad/bidi";
import { word } from "../../madad/words";
import { timestamp } from "../../lib/format";
import { firstLetter, type CallKind, type PeopleError, type Proof, type ReadState, type Topic } from "./data";
import { useWords } from "./context";
import { dayFull, dayShort, dayYear, timeOf } from "./when";
import type { WordKey, Words } from "./words";

const runs = (text: string, rtl: boolean) => bidiRuns(text, rtl).map((run, i) => (run.isolate ? <bdi key={i}>{run.text}</bdi> : run.text));
const RTL_FIRST = /^\P{L}*[\p{Script=Arabic}\p{Script=Hebrew}]/u;
/** A number and the short word after it ("3,200 SAR", "4,000 ريال") stay on one line. */
const withUnit = (text: string) => text.replace(/(\p{Nd}) (?=\p{L}{1,5}(?!\p{L}))/gu, "$1\u00a0");
/** Words whose language nobody told us, for a place with `dir="auto"`: a number in an Arabic or Urdu line keeps its own order ("50%"). */
export const inOrder = (text: string) => runs(withUnit(text), RTL_FIRST.test(text));

/** The language of a quote, for the voice that reads it and the letters it stands in. What is not known is told by its letters. */
export const saidIn = ({ text, lang }: { text: string; lang: string }) => lang || (/[ٹڈڑںےہھگچپژکی]/.test(text) ? "ur" : RTL_FIRST.test(text) ? "ar" : "en");

/** Words that are not ours (a quote, a sentence to say): their own language, direction and letters. */
export function Said({ text, lang: given, className }: { text: string; lang: string; className?: string }) {
  const lang = saidIn({ text, lang: given });
  return <span {...langProps(lang)} className={["el-people-said", isRtl(lang) && "el-people-said--rtl", className].filter(Boolean).join(" ")}>{runs(text, isRtl(lang))}</span>;
}

/**
 * The sentence a point was said with, two lines of it at most. `data-more`: it is longer than that. The tall strokes of
 * an Urdu third line reach into the second, so they are taken away there (people.css); the words' own end is asked, not
 * the box's, which is as high as what was taken away.
 */
export function Quote({ text, lang }: { text: string; lang: string }) {
  const box = useRef<HTMLParagraphElement>(null);
  useLayoutEffect(() => {
    const p = box.current;
    if (!p?.firstChild) return;
    const words = document.createRange();
    words.selectNodeContents(p.firstChild);
    const look = () => { p.toggleAttribute("data-more", (words.getBoundingClientRect?.().bottom ?? 0) > p.getBoundingClientRect().bottom); };
    look();
    // The Urdu letters may come after the page does, and they are wider.
    void document.fonts?.ready.then(look);
    if (typeof ResizeObserver === "undefined") return;
    const size = new ResizeObserver(look);
    size.observe(p);
    return () => size.disconnect();
  }, [text, lang]);
  return <p ref={box} className="el-people-fact__quote" {...langProps(saidIn({ text, lang }))} title={text}><Said text={text} lang={lang} /></p>;
}

export function Square({ name, on = false, icon, big = false }: { name: string; on?: boolean; icon?: IconType; big?: boolean }) {
  return (
    <span className={`el-people-square${on ? " el-people-square--on" : ""}${big ? " el-people-square--big" : ""}`} aria-hidden="true">
      {icon ? <Icon icon={icon} size={big ? "lg" : "md"} /> : <bdi>{firstLetter(name)}</bdi>}
    </span>
  );
}

const STATE_ICON: Record<Topic["state"], IconType> = {
  agreed: Icons.BothAgreedIcon, document: Icons.TranscriptIcon, changed: Icons.RefreshIcon, open: Icons.ClockIcon, said: Icons.ChatAppIcon, noted: Icons.RenameIcon, unsure: Icons.HelpIcon, cancelled: Icons.CloseIcon,
};

export function stateWords(topic: Topic, name: string, words: Words): string {
  if (topic.state === "said") return topic.saidBy === "me" ? words.w("state.me") : topic.saidBy ? words.w("state.them", { name }) : words.w("state.said");
  // It says when it was agreed, never that it is.
  if (topic.state === "unsure") return topic.at ? words.w("state.unsure", { day: dayShort(topic.at, words.lang) }) : words.w("state.open");
  return words.w(`state.${topic.state}` as WordKey);
}

export function StateMark({ topic, name }: { topic: Topic; name: string }) {
  const words = useWords();
  return <span className="el-people-state" data-state={topic.state}><Icon icon={STATE_ICON[topic.state]} />{stateWords(topic, name, words)}</span>;
}

/** "Not checked yet", at a value that nobody has looked at. Where nothing can be pressed the answers stand beside it. */
export const NotCheckedYet = () => <span className="el-people-mark">{word("fact.notChecked", useWords().lang)}</span>;

const READ_ICON: Record<ReadState, IconType> = { read: Icons.CheckIcon, reading: Icons.PendingIcon, unread: Icons.WarningIcon };
export function ReadMark({ state }: { state: ReadState }) {
  const { w } = useWords();
  return <span className="el-people-source__state" data-state={state}><Icon icon={READ_ICON[state]} />{w(state)}</span>;
}

/** Where one proof stands, in words: "Call · Tue 1 Dec 2026, 3:12 PM · minute 14:32", "Quotation-v2.pdf · page 2". */
export function proofWords(proof: Proof, words: Words, { time = false, weekday = true }: { time?: boolean; weekday?: boolean } = {}): string {
  const { w, lang } = words;
  const day = proof.at && (weekday ? dayFull(proof.at, lang) : dayYear(proof.at, lang));
  if (proof.kind === "document") return words.dots(proof.name ?? w("state.document"), proof.page !== null && w("page", { n: proof.page }));
  const when = day && time && proof.kind === "call" ? w("dayAndTime", { day, time: timeOf(new Date(proof.at!), lang) }) : day;
  const moment = proof.ms !== null && (proof.kind === "call" ? w("minute", { time: timestamp(proof.ms) }) : timestamp(proof.ms));
  return words.dots(w(`source.${proof.kind}` as WordKey), when, moment);
}

/** At most this many proofs stand in one line. */
const PROOFS_IN_LINE = 3;

/** All the proofs of one topic: of several calls only their day and minute, anything else each by its own name. */
export function proofsWords(proofs: readonly Proof[], words: Words): string {
  const { w } = words;
  const open = proofs.filter((p) => p.opens).slice(0, PROOFS_IN_LINE);
  if (open.length < 2) return open[0] ? proofWords(open[0], words, { time: true }) : "";
  if (!open.every((p) => p.kind === "call")) return words.dots(...open.map((p) => proofWords(p, words, { weekday: false })));
  const moment = ({ at, ms }: Proof) => {
    const day = at && dayShort(at, words.lang);
    const minute = ms !== null && w("minute", { time: timestamp(ms) });
    return day && minute ? w("dayAndTime", { day, time: minute }) : day || minute;
  };
  return words.dots(w("onlyCalls"), ...[...open].reverse().map(moment));
}

export const callIcon = (kind: CallKind): IconType => (kind === "voice_note" ? Icons.MicIcon : kind === "phone" ? Icons.PhoneIcon : Icons.ScreenIcon);

export const proofIcon = (proof: Proof): IconType =>
  proof.kind === "document" ? Icons.TranscriptIcon : proof.kind === "email" ? Icons.MailIcon : proof.kind === "web" ? Icons.WebIcon
    : proof.kind === "voice" || proof.kind === "voice_note" ? Icons.MicIcon : proof.kind === "user" ? Icons.RenameIcon : Icons.PhoneIcon;

/** While a page loads: the shapes to come, still, and one line for a screen reader. */
export function Waiting({ cards = 6, rows = false }: { cards?: number; rows?: boolean }) {
  const { w } = useWords();
  return (
    <Loading label={w("loading")} className={rows ? "el-people-rows" : "el-people-grid"}>
      {Array.from({ length: cards }, (_, i) => (
        <div key={i} className={rows ? "el-people-row" : "el-people-card"} aria-hidden="true">
          <Skeleton shape="title" width="medium" />
          <Skeleton width="long" />
          {!rows && <Skeleton width="short" />}
        </div>
      ))}
    </Loading>
  );
}

/** A page's own failure; what else can be wrong is said where it was pressed. */
export function Failed({ why, onAgain, menu }: { why: PeopleError["why"]; onAgain: () => void; /** The app's own menu of this place. */ menu?: ReactNode }) {
  const { w } = useWords();
  return (
    <EmptyState tone="error" icon={why === "offline" ? Icons.WebIcon : Icons.WarningIcon} title={w(why === "offline" ? "offline" : "failed")} body={w(why === "offline" ? "offlineAbout" : "failedAbout")}
      action={<><Button variant="primary" onClick={onAgain}>{w("again")}</Button>{menu}</>} />
  );
}

/** A quiet line in place of a list that is empty. */
export function Quiet({ title, children, action }: { title: string; children?: ReactNode; action?: ReactNode }) {
  return (
    <div className="el-people-quiet">
      <p className="el-body-strong">{title}</p>
      {children && <p className="el-secondary">{children}</p>}
      {action}
    </div>
  );
}

/** One press at a time: a second one, before the first is answered, does nothing. */
export function useOnce(): [boolean, (work: () => Promise<unknown>) => void] {
  const [busy, setBusy] = useState(false);
  const running = useRef(false);
  return [busy, (work) => {
    if (running.current) return;
    running.current = true;
    setBusy(true);
    void work().finally(() => { running.current = false; setBusy(false); });
  }];
}
