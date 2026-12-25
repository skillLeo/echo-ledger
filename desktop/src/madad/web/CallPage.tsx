// The web page that follows a call: the same frame, lines, cards and side panel as the call window, and nothing that would
// change the call. It has no way to send anything: its source only gives (source.ts). What can be chosen here is the look
// of this page alone, kept in this browser.
//
// A tab is seen in a screen share, and a page can always be shared: so the title never says who is called, and of a card
// with a rule of the person's own only its title is known here (withoutRules.ts).
import { Component, useEffect, useState, useSyncExternalStore, type ReactNode } from "react";
import { AdjustPanel, useCallTheme, useChoices, type CallChoices } from "../adjust";
import { SHOWN, Switch } from "../adjust/Switch";
import { answersOf, CheckCardView, SayCard, type AnyCard } from "../cards";
import { EmptyStrip, FrameView, type Moment } from "../frame/FrameView";
import { FrameIcon } from "../frame/icons";
import { menuProps } from "../frame/menuText";
import { LineStoreProvider, useCall, useLine, useLineStore } from "../store/hooks";
import type { CallState, Fact } from "../store/events";
import { word, type WindowLang, type WordKey } from "../words";
import "../styles";
import { follow, type FollowStatus, type Follower } from "./follow";
import { Lines } from "./Lines";
import type { CallSource } from "./source";
import { withoutRules } from "./withoutRules";
import "./web.css";

export const TITLE = "Call · EchoLedger";

export interface CallPageProps {
  source: CallSource;
  lang: WindowLang;
  assistant: string;
  /** Whose file the call reads, as the website knows it. */
  file: { name: string; about?: string } | null;
  /** Pages of the website. They open beside this one, so the call stays. */
  links: { home: string; file?: string; recording?: (id: string) => string };
  /** What the file says: the page's own, or nothing yet. */
  filePanel?: ReactNode;
  /** What both said yes to. Without it there is no page for it: an empty one would say that nothing was agreed. */
  agreedPanel?: ReactNode;
}

const MOMENTS: Record<CallState["state"], Moment> = { before: "before", live: "live", paused: "paused", after: "after", ended: "after" };

/** One stream for as long as the page stands, also when React draws the page twice while building. */
function useFollower(source: CallSource): Follower | undefined {
  const [follower, setFollower] = useState<Follower>();
  useEffect(() => {
    const mine = follow(withoutRules(source));
    setFollower(mine);
    return () => mine.stop();
  }, [source]);
  return follower;
}

export function CallPage(props: CallPageProps) {
  const { lang, links } = props;
  useEffect(() => {
    document.title = TITLE;
  }, []);
  return (
    <Guard lang={lang} home={links.home}>
      <Page {...props} />
    </Guard>
  );
}

const nothing = () => () => undefined;

function Page(props: CallPageProps) {
  const follower = useFollower(props.source);
  const following = useSyncExternalStore(follower?.subscribe ?? nothing, () => follower?.now());
  if (!follower || !following) return null;
  if (following.status === "refused") return <OnlyWords lang={props.lang} says="web.refused" home={props.links.home} />;
  return (
    <LineStoreProvider value={follower.store()}>
      <Call {...props} status={following.status} time={following.time} />
    </LineStoreProvider>
  );
}

function Call({ lang, assistant, file, links, filePanel, agreedPanel, status, time }: CallPageProps & { status: FollowStatus; time: { ms: number; running: boolean } }) {
  const { state, card, say } = useCall();
  const store = useLineStore();
  const [choices, change] = useChoices();
  useCallTheme(choices.theme);
  const moment = state ? MOMENTS[state.state] : "before";
  const them = state?.sides.them.name || word("before.they", lang);
  const captionLang = state?.sides.me.lang ?? lang;
  const recording = moment === "after" && state?.recording_id && links.recording?.(state.recording_id);
  return (
    <FrameView
      lang={lang} moment={moment} time={time} assistant={assistant} file={file} fileFixed them={them} app={state?.app}
      privacy="web" ownButtons={false} captionsOn layout={choices.layout} onLayout={(layout) => change({ layout })} onAction={() => undefined}
      tabs={agreedPanel ? ["file", "agreed"] : ["file"]} panelShown={choices.panel}
      signs={moment !== "after" && <span className="mdww-follows"><FrameIcon name="screen" /><span>{word("web.follows", lang)}</span></span>}
      stripHead={<Shown lang={lang} level={state?.level} choices={choices} onChange={change} />}
      strip={(as) => {
        const cards = [
          choices.check && card && <CardGuard key="check" of={card}><div className="mdww-card mdww-card--check"><Check card={card} lang={lang} name={state?.sides.them.name} digits={choices.digits} row={as === "row"} /></div></CardGuard>,
          choices.say && say && <CardGuard key="say" of={say}><div className="mdww-card"><SayCard say={say} lang={lang} name={state?.sides.them.name} lineStart={(id) => store.line(id)?.record.start_ms} digits={choices.digits} row={as === "row"} /></div></CardGuard>,
        ].filter(Boolean);
        if (!cards.length) return <EmptyStrip lang={lang} as={as} />;
        return as === "row" ? cards[0] : cards;
      }}
      panel={(tab) => (tab === "agreed" ? agreedPanel : tab === "file" ? <FilePanel lang={lang} href={links.file}>{filePanel}</FilePanel> : null)}
      adjust={({ onClose, side }) => <AdjustPanel lang={lang} captionLang={captionLang} choices={choices} onChange={change} side={side} onClose={onClose} />}
      foot={
        <div className="mdww-foot">
          <FootWords lang={lang} status={status} moment={moment} known={state !== undefined} />
          {recording && <Away href={recording}>{word("bar.12", lang)}</Away>}
        </div>
      }
    >
      {({ stacked }) => (
        <div className="mdww-middle">
          {state && moment !== "before" ? <Lines lang={lang} them={them} stacked={stacked} choices={choices} onChange={change} /> : <p className="mdww-quiet" role="status">{word(state ? "web.notRecording" : status === "lost" ? "web.reconnecting" : "web.opening", lang)}</p>}
        </div>
      )}
    </FrameView>
  );
}

/** What a check found. A question names the two things it is between, and they stand in the line the card is about. */
function Check({ card, lang, ...rest }: { card: AnyCard; lang: WindowLang; name?: string; digits: CallChoices["digits"]; row: boolean }) {
  const line = useLine(card.why?.line_id ?? "");
  // While a line still moves nothing in it is asked yet.
  const record = card.check === 7 && line?.record.state !== "moving" ? line?.record : undefined;
  const fact = record?.facts.find(({ id }) => id === card.why?.fact_id) as Fact | undefined;
  return <CheckCardView card={card} lang={lang} readings={answersOf(fact, lang).map(({ text }) => text)} spoken={record?.lang} {...rest} />;
}

const LEVELS: Record<CallState["level"], WordKey> = { captions: "level.captionsOnly", needed: "level.whenNeeded", every_line: "level.everyLine" };

/** The four things that can be shown or not, for this page alone. How much help there is, is chosen on the computer: here it
 *  is only said. */
function Shown({ lang, level, choices, onChange }: { lang: WindowLang; level?: CallState["level"]; choices: CallChoices; onChange: (change: Partial<CallChoices>) => void }) {
  return (
    <>
      {level && LEVELS[level] && <span className="mdww-level">{word(LEVELS[level], lang)}</span>}
      <span className="mdf-gap" />
      <div className="mda-strip-switches" role="group" aria-label={word("L.show", lang)}>
        {SHOWN.map(([what, name]) => <Switch key={what} small label={word(name, lang)} on={choices[what]} onChange={(on) => onChange({ [what]: on })} />)}
      </div>
    </>
  );
}

/** Where the window has its buttons: one quiet line. It is the page's one place for news about the line to the call. */
function FootWords({ lang, status, moment, known }: { lang: WindowLang; status: FollowStatus; moment: Moment; known: boolean }) {
  const lost = known && status === "lost";
  const says: WordKey = lost ? "web.reconnecting" : moment === "after" ? "web.over" : "web.onComputer";
  return <p className="mdww-foot-words" data-lost={lost || undefined} role="status">{word(says, lang)}</p>;
}

function FilePanel({ lang, href, children }: { lang: WindowLang; href?: string; children: ReactNode }) {
  return (
    <div className="mdww-file">
      {children ?? <p className="mdf-hold-about">{word("web.fileThere", lang)}</p>}
      {href && <Away href={href} wide>{word("L.openFile", lang)}</Away>}
    </div>
  );
}

/** Another page of the website, in a tab of its own. It learns nothing about this one. */
const Away = ({ href, wide, children }: { href: string; wide?: boolean; children: ReactNode }) => <a className="mdww-away" data-wide={wide || undefined} href={href} target="_blank" rel="noopener noreferrer">{children}</a>;

/** Nothing of a call: fixed words and the way on. */
function OnlyWords({ lang, says, home, again }: { lang: WindowLang; says: WordKey; home: string; again?: boolean }) {
  return (
    <main className="mdw mdww-only" {...menuProps(lang)}>
      <p role="alert">{word(says, lang)}</p>
      {again && <button type="button" className="mdww-away" onClick={() => window.location.reload()}>{word("web.again", lang)}</button>}
      <a className="mdww-away" href={home}>{word("web.home", lang)}</a>
    </main>
  );
}

/** A card with a part missing is not drawn. The lines stay, and the next card has its place again. */
class CardGuard extends Component<{ of: object; children: ReactNode }, { of: object; broken: boolean }> {
  state = { of: this.props.of, broken: false };
  static getDerivedStateFromError = () => ({ broken: true });
  static getDerivedStateFromProps = ({ of }: { of: object }, before: { of: object }) => (of === before.of ? null : { of, broken: false });
  render() {
    return this.state.broken ? null : this.props.children;
  }
}

/** A mistake in the page takes all of the call off the screen. What went wrong can hold words of it, so none of that is
 *  shown or written anywhere. */
class Guard extends Component<{ lang: WindowLang; home: string; children: ReactNode }, { broken: boolean }> {
  state = { broken: false };
  static getDerivedStateFromError = () => ({ broken: true });
  render() {
    return this.state.broken ? <OnlyWords lang={this.props.lang} says="web.broken" home={this.props.home} again /> : this.props.children;
  }
}
