// "What now?" after a call (design picture 35), and "What was heard" beside it. It shows and reports; it decides nothing, and nothing is sent
// from here. What cannot be pressed stays in its place, grey, and says why.
import { useId, useState, type ReactNode } from "react";
import type { CallChoices } from "../adjust";
import { Pick } from "../adjust/Pick";
import { langProps, localDigits } from "../bidi";
import { timeText } from "../frame/clock";
import { AssistantMark, Drawn, FrameIcon } from "../frame/icons";
import type { AfterData, Known } from "../pages";
import type { Proof } from "../store/events";
import { Looked } from "../pages/NotChecked";
import { Words } from "../pages/Words";
import { word, type WindowLang } from "../words";
import type { HeardAt } from "./heard";
import type { Best, Why } from "./best";
import { say } from "./words";
import "./now.css";

export type Ask = CallChoices["ask"];

const EAR = "M4 14v-2a8 8 0 0 1 16 0v2M4 14.5A1.5 1.5 0 0 1 5.5 13H7v6H5.5A1.5 1.5 0 0 1 4 17.5zM20 14.5a1.5 1.5 0 0 0-1.5-1.5H17v6h1.5a1.5 1.5 0 0 0 1.5-1.5z";
const SIGN = "M3.5 16.5c2.5 0 3.2-9.5 5.2-9.5 1.7 0-.6 8.5 1 8.5 1.4 0 1.7-3.7 3-3.7 1.1 0 .6 3.2 2 3.2 1.2 0 1.5-1.6 2.8-1.6 1 0 1.5.8 3 .8M3.5 20.5h17";
const PLANE = "M20.5 3.5 10 14M20.5 3.5 14 20.5 10 14 3.5 10z";
const PEN = "M6 28c10-2 15-22 20-21 4 1-6 24-1 24 5-1 7-14 12-14 4 0-1 12 4 12s7-11 11-11c4 1 0 10 4 10 6 0 6-16 11-17 4 0-4 18 1 18 6 0 9-11 14-11 3 0 1 9 5 9 7 0 12-6 26-7 10-1 18 1 28-1";
const Sign = ({ d }: { d: string }) => <Drawn d={d} className="mdf-icon" />;

export interface QuestionProps {
  lang: WindowLang;
  /** The other side, as the window calls them. */
  name: string;
  best: Best;
  why: Why;
  /** The newest clear price, for the small picture of what the other side gets. */
  sample?: string;
  /** The server has read the whole call. */
  isRead: boolean;
  /** Why no page can be opened now. */
  reason: string | null;
  /** What came of the last press. */
  said: { text: string; bad?: boolean } | null;
  busy: boolean;
  onOpen: (copy: boolean) => void;
  onKeep: () => void;
  ask: Ask;
  onAsk: (ask: Ask) => void;
}

/** One of the ways. Grey, it says why where it stands, so nobody has to find a tip. */
function Way({ kind, icon, title, about, isBest, reason, reasonId, busy, onPress, children }: { kind: "big" | "small"; icon: ReactNode; title: string; about: ReactNode; isBest?: string | false; reason?: string | null; reasonId?: string; busy?: boolean; onPress?: () => void; children?: ReactNode }) {
  return (
    <button type="button" className={`mdn-way mdn-way--${kind}`} data-best={isBest ? true : undefined} aria-describedby={reason ? reasonId : undefined} aria-disabled={reason ? true : undefined} aria-busy={busy || undefined}
      onClick={() => { if (!reason && !busy) onPress?.(); }}>
      {/* The title is read first, though the sign and the mark stand above it (now.css). */}
      <span className="mdn-way-words"><strong>{title}</strong>{" "}<span className="mdn-quiet">{isBest && kind === "small" && <><span className="mdn-best">{isBest}</span>{" "}</>}{about}</span></span>{" "}
      <span className="mdn-way-top"><span className="mdn-tile">{icon}</span>{isBest && kind === "big" && <span className="mdn-best">{isBest}</span>}</span>{" "}
      {children}
    </button>
  );
}

const Because = ({ icon, children }: { icon: ReactNode; children: ReactNode }) => <span className="mdn-because">{icon}<span>{children}</span></span>;
export const ASK: readonly Ask[] = ["always", "needed", "never"];

export function Question({ lang, name, best, why, sample, isRead, reason, said, busy, onOpen, onKeep, ask, onAsk }: QuestionProps) {
  const id = useId();
  const [changes, setChanges] = useState(false);
  const w = (key: Parameters<typeof say>[0], fill?: Record<string, string>) => say(key, lang, fill);
  // Signing is not built yet, so a call that it would suit gets the summary, and says why in the same words as the web.
  const suggests = best === "confirm" || best === "agreement";
  const because = why === "private" ? null : w(`why.${why}`);
  return (
    <section className="mdn-question" aria-labelledby={`${id}-title`}>
      <header>
        <h2 id={`${id}-title`} className="mdn-title">{w("title")}</h2>
        <p className="mdn-lead">{w(isRead ? "about" : "aboutReading")}</p>
      </header>
      {because && best !== "confirm" && <p className="mdn-note">{because}</p>}
      <div className="mdn-ways">
        <Way kind="big" icon={<FrameIcon name="readBack" />} title={w("confirm")} about={<Words lang={lang}>{w("confirmAbout", { name })}</Words>} isBest={suggests && w("best")} reason={reason} reasonId={`${id}-why`} busy={busy} onPress={() => onOpen(false)}>
          <span className="mdn-paper" aria-hidden="true"><b>{sample && <Words lang={lang} whole>{sample}</Words>}</b><span className="mdn-paper-yes"><FrameIcon name="readBack" />{w("sampleYes")}</span></span>
          {because && best === "confirm" && <Because icon={<Sign d={EAR} />}>{because}</Because>}
        </Way>
        <Way kind="big" icon={<Sign d={SIGN} />} title={w("sign")} about={w("signAbout")} reason={w("soon")}>
          <span className="mdn-paper" dir="ltr" aria-hidden="true"><svg className="mdn-pen" viewBox="0 0 150 40" focusable="false"><path d={PEN} /></svg></span>
          <Because icon={<FrameIcon name="clock" />}>{w("soon")}</Because>
        </Way>
        <Way kind="small" icon={<Sign d={PLANE} />} title={w("copy")} about={w("copyAbout")} reason={reason} reasonId={`${id}-why`} busy={busy} onPress={() => onOpen(true)} />
        <Way kind="small" icon={<FrameIcon name="folder" />} title={w("keep")} about={w("keepAbout")} isBest={best === "keep" && w("best")} onPress={onKeep} />
      </div>
      {/* What came of a press counts more than what is still missing, and there is always one line of it at most. */}
      {reason ? <p id={`${id}-why`} className="mdn-lead" role="status">{reason}</p> : said && <p className="mdn-lead" data-bad={said.bad || undefined} role={said.bad ? "alert" : "status"}>{said.text}</p>}
      <div className="mdn-when">
        <span>{w(ask === "always" ? "asksWhen.always" : "asksWhen.needed")} <button type="button" className="mdn-link" aria-expanded={changes} aria-controls={changes ? `${id}-when` : undefined} onClick={() => setChanges(!changes)}>{w("change")}</button></span>
        {changes && <span id={`${id}-when`}><Pick label={w("ask")} value={ask} options={ASK.map((value) => ({ value, label: w(`ask.${value}`) }))} onPick={onAsk} /></span>}
      </div>
    </section>
  );
}

export interface HeardProps {
  lang: WindowLang;
  digits: CallChoices["digits"];
  name: string;
  values: readonly HeardAt[];
  /** What the server found once it has read the call; null before. */
  data: Pick<AfterData, "steps" | "heard" | "open" | "reading"> | null;
  /** Today's page stands beside it and has the steps and what is open itself: nothing is there twice. */
  isTwice?: boolean;
  /** The server gets this call, so more can still come. */
  comes: boolean;
  onHear: (proof: Proof) => void;
}

const List = ({ lang, all }: { lang: WindowLang; all: readonly Known[] }) => (
  <ul>{all.map((one) => (
    // It is only marked here; the question to it stands on the page of the call.
    <li key={one.id}><Looked lang={lang} known={one} onAnswer={null}>{(mark) => <span className="mdn-point"><FrameIcon name="clock" /><span><span><Words lang={lang}>{one.text}</Words></span>{mark}<span className="mdn-quiet"><Words lang={lang}>{one.from}</Words></span></span></span>}</Looked></li>
  ))}</ul>
);

/** Beside the question, or beside the lines while there is none. */
export function Heard({ lang, digits, name, values, data, isTwice, comes, onHear }: HeardProps) {
  const id = useId();
  const w = (key: Parameters<typeof say>[0], fill?: Record<string, string>) => say(key, lang, fill);
  const own = (text: string) => (digits === "local" ? localDigits(text, langProps(lang)["data-face"]) : text);
  const steps = isTwice ? [] : [...(data?.steps ?? []), ...(data?.heard ?? [])];
  const open = isTwice ? [] : data?.open ?? [];
  const more = comes && (!data || data.reading);
  return (
    <aside className="mdn-heard" aria-labelledby={`${id}-title`} tabIndex={0}>
      <header className="mdn-heard-top"><AssistantMark /><span><h2 id={`${id}-title`}>{w("heard")}</h2><span className="mdn-quiet">{w("heardIn")}</span></span></header>
      {values.length > 0 && (
        <section className="mdn-box" aria-labelledby={`${id}-prices`}>
          <h3 id={`${id}-prices`}>{w("prices")}</h3>
          <ul>{values.map(({ id: of, values: said, side, about, quote, proof }) => {
            const at = proof && timeText(proof.start_ms);
            const from = quote?.lang || lang;
            return (
              <li key={of}>
                <span className="mdn-value">
                  <span className="mdn-quiet">{about && <Words lang={lang}>{about}</Words>}{quote && <><bdi>{side === "me" ? word("L.you", lang) : name}</bdi>: <q {...langProps(from)}><Words lang={from}>{quote.text}</Words></q></>}</span>
                  <strong><Words lang={lang} whole>{own(said.join(" · "))}</Words></strong>
                </span>
                {proof && at && <button type="button" className="mdn-hear" aria-label={w("hear", { time: at })} onClick={() => onHear(proof)}><FrameIcon name="play" /><bdi dir="ltr">{at}</bdi></button>}
              </li>
            );
          })}</ul>
        </section>
      )}
      {steps.length > 0 && <section aria-labelledby={`${id}-who`}><h3 id={`${id}-who`}>{w("who")}</h3><List lang={lang} all={steps} /></section>}
      {open.length > 0 && <section className="mdn-open" aria-labelledby={`${id}-open`}><h3 id={`${id}-open`}><FrameIcon name="clock" />{w("open")}</h3><List lang={lang} all={open} /></section>}
      {(more || (values.length === 0 && steps.length === 0 && open.length === 0)) && <p className="mdn-quiet" role="status">{w(more ? "reading" : "noneYet")}</p>}
    </aside>
  );
}
