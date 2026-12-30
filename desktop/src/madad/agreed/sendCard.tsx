// "Send on WhatsApp" in the real call: the server's saved agreement, a new address for the client, the picture with its text, and what came
// back. Nothing goes out by itself: the press opens WhatsApp or the system's share, and the person sends it there.
import { useCallback, useEffect, useId, useMemo, useRef, useState } from "react";
import { api, type CardWent, type SavedCard } from "../../lib/ipc";
import { uuidV4 } from "../../lib/sites";
import { menuProps } from "../frame/menuText";
import { Said, type Digits } from "../cards/Said";
import { Act } from "../pages/Act";
import type { Agreed } from "../store/events";
import { word, type WindowLang } from "../words";
import { CardPicture } from "./CardPicture";
import { ClientAnswer, type PageAnswer } from "./ClientAnswer";
import { drawCard } from "./drawCard";
import { cardOf, makeHandover } from "./handover";
import { own } from "./points";
import "../styles";
import "./agreed.css";
import "./live.css";

/** An agreement is saved some seconds after the yes, so it is looked for this often at first. */
export const SAVE_EVERY_MS = 4000;
/** Then, and for what the client answers. */
export const LOOK_EVERY_MS = 60_000;
const OFTEN = 15;
/** What to do in WhatsApp stands so long: who comes back to read it again has looked for the chat there first. */
export const WENT_MS = 600_000;
/** An address that surely nobody got is used for the next press, for so long. */
const KEPT_MS = 10 * 60_000;
/** The address stands at the end of the message, so a very long name must not push it out. */
const NAME_ROOM = 60;

/** The newest thing known about the card, from the client's page. The server knows that a link was made, and never whether it was sent. */
export function pageAnswer({ page: { state, sent, first_yes, answers } }: SavedCard): PageAnswer | null {
  if (state === "taken_back" || state === "ended") return { state };
  if (state !== "open" || !sent) return null;
  const { version } = sent;
  const newest = answers.find((one) => one.version === version && (one.answer === "yes" || one.answer === "different"));
  if (!newest) return { state: "ready", version, at: sent.at ?? "" };
  if (newest.answer === "different") return { state: "different", version, at: newest.at, words: newest.words ?? "" };
  return { state: "yes", version, at: (first_yes?.version === version && first_yes.at) || newest.at };
}

/** One moment, however it is written. NaN when there is none, and that is no other moment's. */
const second = (at: string | null | undefined) => Math.floor(Date.parse(at ?? "") / 1000);
/** One version of one agreement: the next agreement of a call counts its versions from 1 again. */
const versionOf = (agreement: string, version: number) => `${agreement} ${version}`;
/** The version that a press sends, and the newest answer to it by then: another one came after the press. */
const pressedFor = ({ agreement, version, page: { answers } }: SavedCard) => `${versionOf(agreement, version)} ${answers.find((one) => one.version === version)?.at}`;
/** What both said yes to. A point that nobody said a value for comes and goes with the file, and is on no card and in no saved version. */
const dealOf = ({ items }: Agreed) => JSON.stringify(items.flatMap(({ id, topic, deal }) => (deal ? [[id, topic.names, deal.value]] : [])));

function base64(file: Blob): Promise<string> {
  return new Promise((done, failed) => {
    const reader = new FileReader();
    reader.onload = () => done(String(reader.result).split(",")[1] ?? "");
    reader.onerror = () => failed(reader.error);
    reader.readAsDataURL(file);
  });
}

export interface CardToSend {
  /** The server has what our user sees, so it stands in the person's file too. */
  saved: boolean;
  /** Null: it cannot be sent now, and `reason` says why. */
  send: (() => void) | null;
  reason: "saving" | "cannot" | null;
  busy: boolean;
  /** Undefined while it is drawn; null: it could not be. */
  picture: Blob | null | undefined;
  went: CardWent | { kind: "failed" } | null;
  /** The newest thing known, also when it is of a version before: it says of which one. */
  answer: PageAnswer | null;
  /** How far the version on the screen has come. Undefined while it is not saved, and while nothing is known of it: a yes to the version
   *  before is none to this one. */
  cardIs?: PageAnswer["state"];
  takeBack: () => void;
}

/** Something is still to be sent: the card can go or soon can, and as far as anybody knows it did not go yet. A link alone is no sending. */
export const toSend = (card: CardToSend | null): boolean =>
  card !== null && card.reason !== "cannot" && (card.went === null || card.went.kind === "failed") && !["sent", "yes", "different"].includes(card.cardIs ?? "");

export interface CardOfCall {
  /** The call. */
  of: string | undefined;
  agreed: Agreed | undefined;
  /** The two languages of the call. */
  mine: string;
  theirs: string;
  name?: string;
}

/** Null while nothing is agreed. */
export function useSendCard({ of, agreed, mine, theirs, name }: CardOfCall): CardToSend | null {
  const deal = agreed?.state === "agreed" ? agreed : undefined;
  const wants = deal !== undefined && of !== undefined;
  const at = second(deal?.agreed_at);
  const says = deal ? dealOf(deal) : "";

  // What was agreed at which moment. A yes to the same words again is no new version for the server: then the older one is this one.
  const seen = useRef(new Map<string, string>());
  if (wants) seen.current.set(`${of} ${at}`, says);
  // The words that each saved version was found with. When a point is taken out, the time of the yes stays: then the version from before
  // still has that point, and the next one is waited for.
  const foundWith = useRef(new Map<string, string>());
  const isThis = (card: SavedCard | null | undefined) => {
    if (!wants || !card || card.taken_back) return false;
    const when = second(card.agreed_at);
    if (when !== at && seen.current.get(`${of} ${when}`) !== says) return false;
    const version = versionOf(card.agreement, card.version);
    if (!foundWith.current.has(version)) foundWith.current.set(version, says);
    return foundWith.current.get(version) === says;
  };

  const [found, setFound] = useState<{ of?: string; card: SavedCard | null }>({ card: null });
  const card = found.of === of ? found.card : null;
  const look = useRef(() => {});
  useEffect(() => {
    if (!wants) return;
    let [gone, timer, looks, waits] = [false, 0, 0, 0];
    look.current = async () => {
      window.clearTimeout(timer);
      const mine = ++looks;
      // Offline: what is known stays.
      const now = await api.madadCard(of).catch(() => undefined);
      if (gone || mine !== looks) return;
      if (now !== undefined) setFound({ of, card: now });
      timer = window.setTimeout(() => look.current(), isThis(now) || waits++ >= OFTEN ? LOOK_EVERY_MS : SAVE_EVERY_MS);
    };
    const again = () => look.current();
    again();
    window.addEventListener("focus", again);
    return () => {
      gone = true;
      look.current = () => {};
      window.clearTimeout(timer);
      window.removeEventListener("focus", again);
    };
    // `isThis` follows from these.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [wants, of, at, says]);

  // The picture is drawn once for each deal, before anybody presses, and the one that is shown is the one that goes.
  const toDraw = useMemo(() => (deal ? cardOf(deal, mine, theirs) : undefined), [says, at, mine, theirs, Boolean(deal)]); // eslint-disable-line react-hooks/exhaustive-deps
  const drawn = useRef<{ card: unknown; picture: Promise<Blob | null> }>({ card: undefined, picture: Promise.resolve(null) });
  const [picture, setPicture] = useState<{ card: unknown; blob: Blob | null }>();
  useEffect(() => {
    if (!toDraw) return;
    let gone = false;
    drawn.current = { card: toDraw, picture: drawCard(toDraw).catch(() => null) };
    void drawn.current.picture.then((blob) => { if (!gone) setPicture({ card: toDraw, blob }); });
    return () => { gone = true; };
  }, [toDraw]);

  /** What this window did with the card of a call, so that an answer that comes late never stands at the next call. `about`: what `went`
   *  is about (`pressedFor`). `shared`: the version that the system said was shared (`versionOf`). */
  const [did, setDid] = useState<{ of?: string; busy?: boolean; went?: CardToSend["went"]; about?: string; shared?: string }>({});
  const mineNow = did.of === of ? did : {};
  const now = useRef(of);
  now.current = of;
  const tell = useCallback((next: Omit<typeof did, "of">) => { if (now.current === of) setDid({ of, ...next }); }, [of]);
  const kept = useRef<{ agreement: string; version: number; url: string; at: number } | null>(null);
  /** The deal on the screen. What was pressed for another one goes nowhere. */
  const deals = useRef("");
  deals.current = wants ? `${of} ${at} ${says}` : "";
  const { went: last = null, about } = mineNow;
  useEffect(() => {
    if (!last || last.kind === "failed") return;
    const end = setTimeout(() => setDid((old) => ({ ...old, went: null })), WENT_MS);
    return () => clearTimeout(end);
  }, [last]);
  const isSaved = isThis(card);
  // What to do in WhatsApp is over once another version is on the screen, or somebody answered on the page.
  const went = about === undefined || (card && isSaved && pressedFor(card) === about) ? last : null;

  const ready = isSaved && toDraw !== undefined;
  const send = useCallback(async () => {
    if (!deal || !card || !toDraw) return;
    const { agreement, version, page } = card;
    const { shared } = mineNow;
    // Taken before anything is waited for: the picture, the words and the link are of one deal.
    const pressed = deals.current;
    const picture = drawn.current.card === toDraw ? drawn.current.picture : drawCard(toDraw).catch(() => null);
    tell({ busy: true, shared });
    try {
      const last = kept.current;
      const url = last && last.agreement === agreement && last.version === version && page.state === "open" && Date.now() - last.at < KEPT_MS ? last.url : await api.madadCardLink(agreement, uuidV4());
      kept.current = { agreement, version, url, at: Date.now() };
      const hand = await makeHandover(deal, { mine, theirs, name: name && [...name].slice(0, NAME_ROOM).join(""), link: url }, () => picture);
      const png = hand?.picture ? await base64(hand.picture) : null;
      if (!hand || deals.current !== pressed) throw new Error("no card of this deal");
      const went = await api.madadCardShare({ picture: png, day: deal.agreed_at?.slice(0, 10) ?? null, text: hand.text });
      const cancelled = went.kind === "cancelled";
      if (!cancelled) kept.current = null;
      tell({ went: cancelled ? null : went, about: pressedFor(card), shared: went.kind === "shared" ? versionOf(agreement, version) : shared });
    } catch {
      tell({ went: { kind: "failed" }, shared });
    }
    look.current();
  }, [tell, deal, card, toDraw, mine, theirs, name, mineNow.shared]);

  const takeBack = useCallback(async () => {
    if (!card) return;
    kept.current = null;
    try {
      await api.madadCardTakeBack(card.agreement);
      tell({});
    } catch {
      tell({ went: { kind: "failed" } });
    }
    look.current();
  }, [tell, card]);

  if (!wants) return null;
  const known = card && pageAnswer(card);
  const answer: PageAnswer | null = card && known?.state === "ready" && versionOf(card.agreement, known.version) === mineNow.shared ? { ...known, state: "sent" } : known;
  return {
    saved: isSaved,
    send: ready && !mineNow.busy ? () => void send() : null,
    reason: ready ? null : isSaved ? "cannot" : "saving",
    busy: mineNow.busy ?? false,
    picture: picture?.card === toDraw ? picture?.blob : undefined,
    went,
    answer,
    cardIs: isSaved && answer && "version" in answer && answer.version === card?.version ? answer.state : undefined,
    takeBack: () => void takeBack(),
  };
}

function wentText(went: CardToSend["went"], lang: WindowLang): string {
  switch (went?.kind) {
    case "open": return word("agreed.wentOpen", lang);
    case "paste": return word("agreed.wentPaste", lang, { keys: own(went.keys) });
    case "text": return word("agreed.wentText", lang);
    case "failed": return word("agreed.failed", lang);
    default: return "";
  }
}

/** `isDrawn`: the card itself stands beside it already, so its picture does not stand there twice. */
export function SendCard({ card, lang, digits, isDrawn }: { card: CardToSend; lang: WindowLang; digits?: Digits; isDrawn?: boolean }) {
  const { answer, busy, picture } = card;
  const why = useId();
  const reason = card.reason && word(card.reason === "saving" ? "agreed.savedFirst" : "after.notYet", lang);
  const says = wentText(card.went, lang);
  const box = useRef<HTMLElement>(null);
  // What came of the press grows under the button, and there the page may end.
  useEffect(() => { if (says) box.current?.scrollIntoView?.({ block: "nearest" }); }, [says, answer?.state]);
  return (
    <section ref={box} className="mdg mdg-send" aria-label={word("L.wa", lang)} {...menuProps(lang)}>
      <div className="mdg-acts">
        <Act look={toSend(card) && !reason ? "main" : "outlined"} icon="chat" busy={busy} reason={reason} reasonAt={why} onPress={() => card.send?.()}>{word("L.wa", lang)}</Act>
        {reason && <p className="mdg-quiet" id={why}>{reason}</p>}
      </div>
      {/* It stands before it says something, so a screen reader hears it. */}
      <p className="mdg-quiet mdg-went" role="status">{says && <Said text={says} lang={lang} own />}</p>
      {answer && <ClientAnswer answer={answer} lang={lang} digits={digits} onTakeBack={card.takeBack} />}
      {!isDrawn && picture !== undefined && <CardPicture picture={picture} lang={lang} />}
    </section>
  );
}
