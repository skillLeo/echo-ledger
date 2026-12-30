// The two parts as the call window's pages load them (views/call/frame.ts). The page gives the window's own buttons; all that
// is about the call comes from the core: its lines, moment and names through live/, the state of the window from useCallCore.
// What the core has not said is not shown as known: a window whose hiding nobody checked is never called private, and a
// button whose work is not connected says why.
import { useLanguage } from "../../i18n";
import { AdjustPanel, StripChoices, useCallTheme, useChoices } from "../adjust";
import { SendCard, toSend } from "../agreed";
import { CallLines, Guard, LiveCall, type LiveView } from "../live";
import { NowOf } from "../now";
import { AfterOf, calledName, FileOf, LiveBefore } from "../pages";
import { hasChoice, LiveKeep, LiveReadOnlyStrip, LiveReadOnlyYes, readWaits, readYesAt, useReadOnly } from "../readonly";
import { SideOf } from "../side";
import { callFor, CallStrip, inDigits, stripOpen } from "../strip";
import { word, type WindowLang } from "../words";
import { LiveTheirYes, LiveYesStep, startWhy, useYes } from "../yes";
import { FrameView, type FrameAction, type FrameViewProps } from "./FrameView";
import { useOnlyYou } from "./onlyYou";
import { privacyOfCards } from "./privacy";
import { isRecorder, RECORDER, RecorderOf, type Recorder } from "./Recorder";
import { SmallBarView } from "./SmallBarView";
import { ToolsOf } from "./tools";
import { useCallCore } from "./useCallCore";
import { useCallZoom } from "./useCallZoom";

export interface CallFrameProps {
  /** The X closes the window, never the recording: during a call the small bar stays. */
  onClose: () => void;
  /** Windows' middle button: as large as the screen allows, and back. */
  onEnlarge: () => void;
}

export interface SmallBarProps {
  news: { paused: boolean; why: "closed" | "failed" | "away" };
  onOpen: () => void;
}


/** What is connected so far. Everything else is grey and says so. */
const WORKS: readonly FrameAction[] = ["file", "adjust", "small_bar", "bigger", "whole_window", "close", "languages", "look_at_screen", "read_back", "open_recording", "done", ...RECORDER];

/** For the side view, whose bar has no room for them. A pause ends the captions, and going on brings them back. A call that is only read
 *  is nothing without them. */
function switches(lang: WindowLang, { moment, them, captionsOn }: Pick<LiveView, "moment" | "them" | "captionsOn">, { voicesOff, press }: Recorder, keepsNothing: boolean) {
  const voices = voicesOff ? [
    { label: word("bar.0", lang), on: !voicesOff.me, turn: () => press("your_voice") },
    { label: word("bar.1", lang, { name: them || word("before.they", lang) }), on: !voicesOff.them, turn: () => press("their_voice") },
  ] : [];
  return moment === "live" && !keepsNothing ? [...voices, { label: word("adjust.captions", lang), on: captionsOn, turn: () => press("captions") }] : voices;
}

/** What the small bar says by why it stands there: of a call that is recorded, and of one that is paused. */
const BAR_SAYS = { closed: "recording", failed: "crashed", away: "coming" } as const;
const PAUSED_BAR_SAYS = { closed: "paused", failed: "paused", away: "comingPaused" } as const;

/** A Mac has the system's own three buttons above the page. */
const drawsButtons = () => document.documentElement.dataset.platform !== "macos";

/** What is opened in the panel's place. A mistake in it takes only that away. */
const opened = (proof: FrameViewProps["proof"]) => proof && { ...proof, body: <Guard of={proof.id} instead={null}>{proof.body}</Guard> };

export function CallFrame({ onClose, onEnlarge }: CallFrameProps) {
  const lang: WindowLang = useLanguage();
  const [choices, change] = useChoices();
  useCallTheme(choices.theme);
  useCallZoom();
  const core = useCallCore();
  const onlyYou = useOnlyYou();
  const { facts } = core;
  const yes = useYes();
  const read = useReadOnly();
  const keepsNothing = read.now !== null;
  /** The recording that waited when "Read only" was chosen goes on waiting; it holds nothing back in a call that is read. */
  const waits = yes.step !== null && !keepsNothing;
  const act = (action: FrameAction) => {
    if (action === "close" || action === "small_bar" || action === "done") onClose();
    if (action === "bigger") onEnlarge();
    if (action === "whole_window") core.bigWindow();
  };
  // The sign says how the window is now; a card that is only for the user needs a window that stays so (privacyOfCards).
  const privacy = facts?.line ?? "not_checked";
  const forCards = privacyOfCards(facts);
  const assistant = word("brand.assistant", lang);
  return (
    <LiveCall waits={waits} reads={read.now}>
      {({ call: whole, fact, whose, lineStart, captionLang, actions, onLevel, send, ...live }) => {
        const call = callFor(whole, forCards);
        const isBefore = live.moment === "before";
        const step = yes.step && <LiveYesStep lang={lang} yes={yes} onNotYet={onClose} />;
        return (
        <FileOf lang={lang} assistant={assistant} state={call.state} runs={live.moment === "live" || live.moment === "paused"}>{(who) => (
        <AfterOf lang={lang} assistant={assistant} call={call} them={who.file?.called ?? calledName({ name: live.them, kind: null })} over={live.moment === "after"} privacy={forCards}>{(after, openRecording) => (
        <SideOf lang={lang} digits={choices.digits} assistant={assistant} call={call} whole={call.whole} them={live.them} facts={keepsNothing ? null : who.facts} live={live.moment === "live" || live.moment === "paused"} keepsNothing={keepsNothing} privacy={forCards}
          send={send} ask={send && actions.onAsk && ((text) => send("say.ask", { text }))}>{(side) => (
        <ToolsOf lang={lang} assistant={assistant} them={live.them} live={(live.moment === "live" || live.moment === "paused") && !keepsNothing} sides={call.state && { me: call.state.sides.me.lang, them: call.state.sides.them.lang }} privacy={forCards} sign={privacy} hide={core.hide} other={side.proof?.id}>{(tools) => (
        <NowOf lang={lang} call={call} them={who.file?.called ?? calledName({ name: live.them, kind: null })} over={live.moment === "after"} keepsNothing={keepsNothing} after={after} choices={choices} onChange={change} onHear={side.hear}>{(now) => (
        <RecorderOf lang={lang} moment={live.moment} waits={waits} captionsOn={live.captionsOn} read={keepsNothing ? read : null}>{(recorder) => (
        <FrameView {...live} lang={lang} assistant={assistant} file={who.file && { name: who.file.name ?? (live.them || word("before.they", lang)), about: who.facts?.about && inDigits(who.facts.about, lang, choices.digits) }} picker={who.picker} fileFixed={live.moment === "after" || (keepsNothing && !isBefore)} keepsNothing={keepsNothing} privacy={privacy} sideView={facts?.side ?? null} layout={choices.layout} onLayout={(layout) => change({ layout })}
          signs={keepsNothing ? readYesAt(read) !== null && <LiveReadOnlyYes lang={lang} read={read} onFailed={recorder.failed} /> : yes.given && <LiveTheirYes lang={lang} yes={yes} />} startReason={keepsNothing ? readWaits(read, lang) : startWhy(yes.step, lang)}
          noRecording={!openRecording} toSend={toSend(side.card)} works={WORKS} whyNot={tools.whyNot} popUps={tools.popUps} busy={recorder.busy} said={recorder.said} voicesOff={recorder.voicesOff} onlyYou={onlyYou}
          onAction={(action) => (action === "read_back" ? side.readBack?.() : action === "open_recording" ? openRecording?.() : isRecorder(action) ? recorder.press(action) : act(action))} ownButtons={drawsButtons()} panelShown={choices.panel} noStrip={now.asks}
          panel={(tab) => { const page = side.panel(tab); return page && <Guard of={call} instead={null}>{page}</Guard>; }}
          proof={opened(tools.proof ?? side.proof)} news={tools.news}
          stripHead={after ? after.head : live.moment !== "after" && !keepsNothing && <StripChoices lang={lang} level={call.state?.level ?? null} onLevel={onLevel} choices={choices} onChange={change} />}
          // Before the first word nothing is checked, so nothing is called right either: its places say what will stand there.
          stripOpen={isBefore || keepsNothing || (after ? after.hasStrip : stripOpen(call, choices))}
          strip={keepsNothing ? ((as) => <LiveReadOnlyStrip lang={lang} as={as} read={read} onFailed={recorder.failed} onRecord={recorder.startAfterReading} />) : isBefore ? undefined : after ? after.strip : ((as, low) => <Guard of={call} instead={null}><CallStrip key={whose} lang={lang} as={as} low={low} call={call} fact={fact} lineStart={lineStart} choices={choices} privacy={forCards}
            actions={{ ...actions, onHear: side.hear, onHearAgain: side.again, onOpen: side.open, onAsk: side.ask }} /></Guard>)}
          adjust={(as) => <AdjustPanel {...as} lang={lang} captionLang={captionLang ?? lang} choices={choices} onChange={change} onSideView={facts && core.sideView}
            hidden={facts && { on: !facts.shown, set: core.hide }} onTop={facts && { on: facts.onTop, set: core.keepOnTop }} level={onLevel && { now: call.state?.level ?? null, set: onLevel }} inCall={switches(lang, live, recorder, keepsNothing)} asks={now.often} />}>
          {/* After the call its lines stay until the server has read it: a page that says "no next steps" before would not be true. */}
          {({ stacked, strip }, openPicker) => isBefore ? <LiveBefore lang={lang} assistant={assistant} oneColumn={stacked} file={who.file} looks={who.looks} onPick={openPicker} onGone={who.forget} privacy={forCards}
              // What only can be chosen comes with the page. What waits for an answer, or says how the last call ended, brings it at once.
              first={hasChoice(read) ? <LiveKeep lang={lang} read={read} onFailed={recorder.failed} onNotYet={onClose}>{step}</LiveKeep> : step} atOnce={step !== null || keepsNothing || Boolean(read.facts?.says)} keepsNothing={keepsNothing} />
            : now.around(after ? <Guard of={call} instead={<p className="mdf-notice" role="status">{word("window.openForCaptions", lang)}</p>}>{after.page(strip, side.card && <SendCard card={side.card} lang={lang} digits={choices.digits} isDrawn />, side.card?.reason === null, side.card?.cardIs)}</Guard>
            : <CallLines lang={lang} them={live.them || word("before.they", lang)} stacked={stacked} choices={choices} onChange={change} isRecorded={live.moment === "live" && !keepsNothing && onlyYou !== "voice.nothing"} />)}
        </FrameView>
        )}</RecorderOf>
        )}</NowOf>
        )}</ToolsOf>
        )}</SideOf>
        )}</AfterOf>
        )}</FileOf>
        );
      }}
    </LiveCall>
  );
}

export function SmallBar({ news, onOpen }: SmallBarProps) {
  const lang: WindowLang = useLanguage();
  const { facts } = useCallCore();
  const onlyYou = useOnlyYou();
  const [{ theme }] = useChoices();
  useCallTheme(theme);
  // Paused goes first: "Recording continues" would not be true.
  return <SmallBarView lang={lang} state={(news.paused ? PAUSED_BAR_SAYS : BAR_SAYS)[news.why]} privacy={facts?.line ?? "not_checked"} onlyYou={onlyYou} onOpen={onOpen} />;
}
