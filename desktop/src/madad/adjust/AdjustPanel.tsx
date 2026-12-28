// "Make it yours": every choice of the call window in one small panel. Each change is seen at once behind it and kept, so there
// is no Save. What only the core can do (the side view, hiding in screen sharing, keeping on top) shows what the core reads
// back, and is grey with its reason while the core cannot do it.
import { useId, type ReactNode } from "react";
import { IconButton } from "../frame/BarButton";
import { FrameIcon } from "../frame/icons";
import { word, type WindowLang, type WordKey } from "../words";
import { LETTERS, normalLetters, type CallChoices } from "./choices";
import { Pick } from "./Pick";
import { levelsIn, type Level } from "./StripChoices";
import { SHOWN, Switch } from "./Switch";
import type { ChangeChoices } from "./useChoices";

/** Something the core does for this window: how it is now, and how to change it. */
export interface CoreChoice {
  on: boolean;
  set: (on: boolean) => void;
}

export interface AdjustPanelProps {
  lang: WindowLang;
  /** The language the captions are read in: it gives the normal size and the local digits. */
  captionLang: string;
  choices: CallChoices;
  onChange: ChangeChoices;
  /** Hidden in screen sharing. Null: the core cannot do it now, so it is grey with the reason. Left out: this window never has
   *  it, so its row is not there. The same goes for the next two. */
  hidden?: CoreChoice | null;
  onTop?: CoreChoice | null;
  onSideView?: (() => void) | null;
  /** How much help comes, as the core says it. It stands here only in the side view, where the strip has no head for it. Null or left out:
   *  nothing can change it now, so its row is not there. */
  level?: { now: Level | null; set: (level: Level) => void } | null;
  /** What can be switched off in the call that runs: the two voices and the captions. It stands here only in the side view, whose bar has no
   *  room for it. Left out or empty: no call runs. */
  inCall?: readonly { label: string; on: boolean; turn: () => void }[];
  /** "What now?" after a call is on for this person: how often it comes. Left out: its row is not there. */
  asks?: { name: string; options: readonly { value: CallChoices["ask"]; label: string }[] };
  /** In the side view itself, which is always one column: the choices about the big window's layout are not there. */
  side: boolean;
  /** Given when the panel covers the page. */
  onClose: (() => void) | null;
}

const LAYOUTS = [["split", "layout.0"], ["column", "layout.1"], ["focus", "layout.2"]] as const satisfies readonly (readonly [CallChoices["layout"], WordKey])[];

/** One choice with its words before it. The words are the group's name, so they are read once. */
const Row = ({ name, children }: { name: string; children: ReactNode }) => <div className="mda-row"><span aria-hidden="true">{name}</span>{children}</div>;

export function AdjustPanel({ lang, captionLang, choices, onChange, hidden, onTop, onSideView, level, inCall = [], asks, side, onClose }: AdjustPanelProps) {
  const why = useId();
  const w = (key: WordKey) => word(key, lang);
  const letters = choices.letters ?? normalLetters(captionLang);
  const missing = hidden === null || onTop === null || (!side && onSideView === null);
  /** Two answers; the first one means yes. */
  const yesNo = (name: WordKey, yes: WordKey, no: WordKey, now: CoreChoice | null) => (
    <Row name={w(name)}>
      <Pick label={w(name)} value={now ? (now.on ? "yes" : "no") : null} options={[{ value: "yes", label: w(yes) }, { value: "no", label: w(no) }]} onPick={(v) => now?.set(v === "yes")} reasonId={now ? undefined : why} />
    </Row>
  );
  return (
    <div className="mda">
      <div className="mda-head">
        <h2 className="mda-title">{w("L.adjT")}</h2>
        {onClose && <IconButton icon="close" label={w("adjust.close")} onPress={onClose} />}
      </div>
      {!side && (
        <>
          <Pick label={w("L.layout")} look="tiles" value={choices.layout} onPick={(layout) => onChange({ layout })}
            options={LAYOUTS.map(([value, name]) => ({ value, label: w(name), icon: <FrameIcon name={value} turns /> }))} />
          {onSideView !== undefined && <button type="button" className="mda-side" aria-disabled={onSideView ? undefined : true} aria-describedby={onSideView ? undefined : why} onClick={() => onSideView?.()}><FrameIcon name="side" turns /><span>{w("side.open")}</span></button>}
        </>
      )}
      {side && level && <Row name={w("L.level")}><Pick label={w("L.level")} value={level.now} options={levelsIn(lang)} onPick={level.set} /></Row>}
      {side && inCall.length > 0 && (
        <div className="mda-switches" role="group" aria-label={w("adjust.inCall")}>
          {inCall.map(({ label, on, turn }) => <Switch key={label} label={label} on={on} onChange={turn} />)}
        </div>
      )}
      <label className="mda-size">
        <span className="mda-size-words"><span>{w("L.size")}</span><bdi dir="ltr">{letters} px</bdi></span>
        <span className="mda-slider">
          <input type="range" min={LETTERS.min} max={LETTERS.max} step={LETTERS.step} value={letters} aria-valuetext={`${letters} px`} onChange={(e) => onChange({ letters: Number(e.target.value) })} />
          <progress aria-hidden="true" value={letters - LETTERS.min} max={LETTERS.max - LETTERS.min} />
        </span>
      </label>
      <div className="mda-switches" role="group" aria-label={w("L.showT")}>
        {SHOWN.map(([what, name]) => <Switch key={what} label={w(name)} on={choices[what]} onChange={(on) => onChange({ [what]: on })} />)}
      </div>
      <Row name={w("adjust.theme")}>
        <Pick label={w("adjust.theme")} value={choices.theme} onPick={(theme) => onChange({ theme })} options={[{ value: "app", label: w("adjust.asApp") }, { value: "dark", label: w("value.dark") }, { value: "light", label: w("value.light") }]} />
      </Row>
      <Row name={w("adjust.numbers")}>
        <Pick label={w("adjust.numbers")} value={choices.digits} onPick={(digits) => onChange({ digits })} options={[{ value: "latin", label: "123" }, { value: "local", label: captionLang === "ur" ? "۱۲۳" : "١٢٣" }]} />
      </Row>
      {hidden !== undefined && yesNo("adjust.inScreenSharing", "value.hidden", "value.shown", hidden)}
      {!side && yesNo("adjust.sidePanel", "value.shown", "value.hidden", { on: choices.panel, set: (panel) => onChange({ panel }) })}
      {onTop !== undefined && yesNo("adjust.keepOnTop", "value.on", "value.off", onTop)}
      {asks && <Row name={asks.name}><Pick label={asks.name} value={choices.ask} options={asks.options} onPick={(ask) => onChange({ ask })} /></Row>}
      {missing && <p id={why} className="mda-why">{w("adjust.notYet")}</p>}
    </div>
  );
}
