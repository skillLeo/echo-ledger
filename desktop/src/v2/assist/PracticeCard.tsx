// The practice card (V23-23): practice for people who know the answer but freeze. The question is read aloud on this
// computer (Normal or Slower), its microphone held meanwhile, and shown as text with Repeat and Explain in Urdu; then
// "Listening. Answer when you're ready." with a timer. Stuck: Show a hint in steps (key words, the first sentence, the
// answer only once they have tried), or Say it in Urdu first and get it back in English. After I'm done (or a pause
// once they spoke): Good and Try, the pace and filler words in kind words, one English fix, never a score. The end:
// what went well and two questions to practise again. A relay that takes the beginner practice gets this card; one
// before it keeps the card's practice area (PracticeArea.tsx).
import { useEffect, useRef, useState, type PointerEvent, type ReactNode } from "react";
import { ResizeHandles } from "../../components/ResizeHandles";
import { dragsFromHeader } from "../../lib/floatingDrag";
import { formatTimer } from "../../lib/controls";
import type { ResizeEdge } from "../../lib/ipc";
import { lineDir, t, tc, useLanguage } from "../../i18n";
import { Button, Icons, RadioGroup, Segmented } from "../components";
import type { PracticeLevel, PracticeQuestionSpec } from "./adapter";
import { errorText, parseSuggestion, practiceHint, practiceStoppedWords, streamTrouble, type CardState } from "./card";
import { scriptLang } from "./AssistCardV2";
import {
  PAUSE_LINE_MS, PRACTICE_LEVELS, SILENCE_AFTER_SPEECH_MS, SLOWER_RATE, againQuestions, askerWords, canReadAloud, endFillerWords,
  hintShown, hintText, lastFillerRate, numbersLine, practiceSummary, readAloud, rememberFillerRate, rememberLevel, rememberVoice,
  rememberedLevel, rememberedVoice, type HintStep, type Voice,
} from "./practice";

export type PracticeCardActions = {
  /** The bar's ×: ends the practice. */
  onHide: () => void;
  onDragStart?: () => void;
  onResize?: (edge: ResizeEdge) => void;
  /** The level was chosen: the first question, asked at that level. */
  onBegin: (level: PracticeLevel) => void;
  onNext: () => void;
  /** I'm done, or a pause after they spoke: feedback on the answer to `questionId`. */
  onAnswered: (questionId: string) => void;
  /** Try again: the same question once more (no model call). */
  onRetry: (questionId: string) => void;
  /** Make it English: the answer said in Urdu, back as simple English. */
  onInEnglish: (questionId: string) => void;
  /** Say it in Urdu first is on or over: the microphone listens in Urdu with English meanwhile. */
  onUrduMode?: (on: boolean) => void;
  /** A hint for the question asked for (Show a hint, Explain in Urdu) when none came with it. */
  onHint: () => void;
  onUnmute: () => void;
  /** Practice these again (only `questions`), or the same practice again (none). */
  onPracticeAgain: (questions: PracticeQuestionSpec[] | null) => void;
  /** Start the call: the prep waits for the call (true once it does). */
  onStartCall?: () => Promise<boolean>;
};

/** The Explain button names the practice's language help (pure wording): Urdu unless it is Roman Urdu or Arabic. */
export function explainWords(language: string | null): string {
  switch (language) {
    case "roman_urdu": return t("Explain in Roman Urdu");
    case "arabic": return t("Explain in Arabic");
    default: return t("Explain in Urdu");
  }
}

function dragStart(e: PointerEvent, actions: PracticeCardActions) {
  if (dragsFromHeader(e.target, e.button)) actions.onDragStart?.();
}

const LEVEL_WORDS: Record<PracticeLevel, { label: () => string; hint: () => string }> = {
  gentle: { label: () => t("Gentle"), hint: () => t("Easy questions, one at a time. No follow-ups.") },
  real: { label: () => t("Real"), hint: () => t("Like the real meeting, with some follow-up questions.") },
  tough: { label: () => t("Tough"), hint: () => t("More follow-ups, and one question you may not expect.") },
};

/** The latest words of theirs on the card (pure): what changes each time the person says something. */
function lastMine(state: CardState): string {
  const mine = state.captions.filter((c) => c.channel === "me");
  const last = mine[mine.length - 1];
  return last ? `${last.turnId}:${last.final ? "f" : "p"}:${last.text}` : "";
}

/** Ticks once a second while `on`. */
function useNow(on: boolean): number {
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    if (!on) return;
    setNow(Date.now());
    const timer = window.setInterval(() => setNow(Date.now()), 1000);
    return () => window.clearInterval(timer);
  }, [on]);
  return now;
}

export function PracticeCard({ state, muted, paused = false, badge, shareLine, frame = null, actions, name }: {
  state: CardState;
  muted: boolean;
  /** Paused by the core's settings: the microphone is held as when muted. */
  paused?: boolean;
  badge?: ReactNode;
  shareLine?: ReactNode;
  frame?: "hidden" | "shown" | null;
  actions: PracticeCardActions;
  name?: string;
}) {
  useLanguage();
  const framed = frame ? ` el-share-frame el-share-frame--${frame}` : "";
  const q = state.practiceQuestion;
  const key = q ? `${q.id}:${state.practiceAttempt}` : "";
  const quiet = muted || paused;

  // Before the first question: the level (Gentle the first time), then a client meeting's opening.
  const [level, setLevel] = useState<PracticeLevel>(() => rememberedLevel());
  const [chosen, setChosen] = useState(false);
  const [opening, setOpening] = useState<"rehearse" | "done">("rehearse");
  const [openingShown, setOpeningShown] = useState(false);
  const [openingTried, setOpeningTried] = useState(false);
  const begin = (picked: PracticeLevel) => {
    rememberLevel(picked);
    actions.onBegin(picked);
  };
  const choose = () => {
    setChosen(true);
    if (!state.practiceOpening) begin(level);
  };

  // The question read aloud, then listening. A window without a voice listens at once.
  const [voice, setVoice] = useState<Voice>(() => rememberedVoice());
  const [speaking, setSpeaking] = useState(false);
  const [listeningSince, setListeningSince] = useState<number | null>(null);
  const [heard, setHeard] = useState<number | null>(null);
  const stopVoice = useRef<(() => void) | null>(null);
  const read = (text: string) => {
    stopVoice.current?.();
    setListeningSince(null);
    setHeard(null);
    if (!canReadAloud()) {
      setListeningSince(Date.now());
      return;
    }
    setSpeaking(true);
    stopVoice.current = readAloud(text, voice === "slower" ? SLOWER_RATE : 1, "en-US", () => {
      stopVoice.current = null;
      setSpeaking(false);
      setListeningSince(Date.now());
    });
  };
  useEffect(() => {
    if (!q) return;
    read(q.text);
    // Each question (and each Try again) once; Repeat reads it again.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [key]);
  useEffect(() => () => stopVoice.current?.(), []);
  // The opening's rehearsal listens from when it shows.
  const rehearsing = !q && chosen && !!state.practiceOpening && opening === "rehearse" && !state.practiceDone;
  useEffect(() => {
    if (rehearsing) {
      setListeningSince(Date.now());
      setHeard(null);
    }
  }, [rehearsing, openingTried]);

  // Their words, as they come: the pause line goes, and a pause after them counts as I'm done.
  const mine = lastMine(state);
  const seen = useRef(mine);
  useEffect(() => {
    if (mine === seen.current) return;
    seen.current = mine;
    if (listeningSince !== null && mine) setHeard(Date.now());
  }, [mine, listeningSince]);

  // Per question: the hint ladder, Explain in Urdu, Say it in Urdu first and the better answer start closed.
  const [step, setStep] = useState<HintStep>(0);
  const [explain, setExplain] = useState(false);
  const [hintAsked, setHintAsked] = useState(false);
  const [urdu, setUrdu] = useState(false);
  const [better, setBetter] = useState(false);
  const [armed, setArmed] = useState(false);
  useEffect(() => {
    setStep(0);
    setExplain(false);
    setHintAsked(false);
  }, [q?.id]);
  useEffect(() => {
    setUrdu(false);
    setBetter(false);
  }, [key]);
  // Say it in Urdu first listens in Urdu with English meanwhile; the try in English (or the next question) in English.
  const urduWas = useRef(false);
  useEffect(() => {
    if (urdu === urduWas.current) return;
    urduWas.current = urdu;
    actions.onUrduMode?.(urdu);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [urdu]);

  const waiting = state.practiceWaiting;
  const feedback = state.practiceFeedback;
  const listening = !!q && !speaking && listeningSince !== null && !waiting && !feedback;
  const now = useNow((listening || rehearsing) && listeningSince !== null);

  // I'm done after a pause once they spoke (never while the Urdu answer is coming, muted or reading aloud).
  const sent = useRef("");
  const answered = () => {
    if (!q || sent.current === key) return;
    sent.current = key;
    actions.onAnswered(q.id);
  };
  useEffect(() => {
    if (!q || !state.practiceKinds || !listening || urdu || quiet || !state.practiceSpoke || heard === null || sent.current === key) return;
    const timer = window.setTimeout(answered, Math.max(0, SILENCE_AFTER_SPEECH_MS - (Date.now() - heard)));
    return () => window.clearTimeout(timer);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [heard, listening, urdu, quiet, state.practiceSpoke, key, state.practiceKinds]);
  // A failed I'm done (said nothing yet, a busy relay) may be pressed again.
  useEffect(() => {
    if (!waiting && !feedback && state.error) sent.current = "";
  }, [waiting, feedback, state.error]);

  const hint = practiceHint(state);
  const language = hint ? parseSuggestion(hint.text).language : null;
  const hintWords = hint ? hintText(hint.text) : null;
  // Once they have tried (or nothing they say can arrive), the whole answer may show.
  const tried = state.practiceSpoke || streamTrouble(state);
  const askHint = () => {
    if (hint || hintAsked) return;
    setHintAsked(true);
    actions.onHint();
  };
  const moreHint = () => {
    askHint();
    setStep((s) => (s < 2 ? ((s + 1) as HintStep) : tried ? 3 : s));
  };
  const showing = hintShown(step, hintWords, tried);
  const hintWaiting = step > 0 && (!hint || (hint.status === "streaming" && !hintWords));

  const title = state.title ?? t("Practice");
  const errorLine = state.error ? errorText(state.error, undefined, true) : "";
  const error = state.error && errorLine && <p className="el-field__error" role="alert" dir={lineDir(errorLine)}>{errorLine}</p>;
  const timer = listeningSince !== null && (listening || rehearsing) ? formatTimer(Math.max(0, now - listeningSince)) : null;
  const pauseLine = (listening || rehearsing) && heard === null && listeningSince !== null && now - listeningSince >= PAUSE_LINE_MS;
  const featureName = name ?? t("Practice");

  // The line that says the microphone hears them: muted, starting, or listening with its time.
  const hearing = quiet ? (
    <div className="el-assist__practice-hold" role="status">
      <p className="el-caption">{t("Your microphone is muted, so practice can't hear you.")}</p>
      <Button size="sm" onClick={actions.onUnmute}>{t("Unmute")}</Button>
    </div>
  ) : state.starting ? (
    <p className="el-assist__listening" role="status"><span className="el-assist__listening-dot" aria-hidden="true" />{t("Starting…")}</p>
  ) : speaking ? (
    <p className="el-assist__listening el-practice__status" role="status">{t("Reading the question…")}</p>
  ) : timer !== null ? (
    // The ticking time is out of the status, so a screen reader says the line once, never each second.
    <div className="el-assist__listening el-practice__status">
      <span className="el-assist__listening-dot" aria-hidden="true" />
      <span className="el-practice__grow" role="status">{t("Listening. Answer when you're ready.")}</span>
      <span className="el-practice__time" aria-hidden="true" data-testid="practice-time">{timer}</span>
    </div>
  ) : null;
  const pause = pauseLine && !quiet && (
    <p className="el-caption el-practice__pause" role="status">{t("It's fine to pause. You can say \"Let me think for a second.\"")}</p>
  );

  let body: ReactNode;
  let foot: ReactNode = null;
  if (state.practiceDone) {
    const minutes = state.startedAt ? Math.max(1, Math.round((Date.now() - state.startedAt) / 60_000)) : null;
    body = (
      <>
        <PracticeEnd state={state} minutes={minutes} />
        {armed && <p className="el-caption" role="status">{t("Live Assist will start when your call starts.")}</p>}
        {error}
      </>
    );
    const again = practiceSummary(state.practiceLog, minutes ?? 0, null).again;
    // This month's Practice time used up (API 2.0.0-ax): nothing to practise again until next month.
    const outOfTime = state.practiceDone.stopped === "budget";
    foot = (
      <div className="el-assist__actions el-practice__foot">
        {outOfTime ? null : again.length > 0 ? (
          <Button size="sm" variant="primary" onClick={() => actions.onPracticeAgain(againQuestions(again))}>
            {again.length === 1 ? t("Practice this one again") : t("Practice these :count again", { count: again.length })}
          </Button>
        ) : (
          <Button size="sm" variant="primary" onClick={() => actions.onPracticeAgain(null)}>{t("Practice again")}</Button>
        )}
        {state.prepId && actions.onStartCall && (
          <Button size="sm" disabled={armed} onClick={() => void actions.onStartCall!().then((ok) => ok && setArmed(true))}>{t("Start the call")}</Button>
        )}
        <Button size="sm" variant="quiet" className="el-practice__end" onClick={actions.onHide}>{t("Done")}</Button>
      </div>
    );
  } else if (!q && !state.connected) {
    body = <p className="el-assist__listening" role="status"><span className="el-assist__listening-dot" aria-hidden="true" />{t("Connecting…")}</p>;
  } else if (!q && !chosen && !state.practiceAsking) {
    body = (
      <div className="el-practice__levels" data-testid="practice-levels">
        <RadioGroup legend={t("How should they ask?")} name="practice-level" value={level}
          options={PRACTICE_LEVELS.map((l) => ({ value: l, label: LEVEL_WORDS[l].label(), hint: LEVEL_WORDS[l].hint() }))} onChange={setLevel} />
      </div>
    );
    foot = (
      <div className="el-assist__actions el-practice__foot">
        <Button size="sm" variant="primary" className="el-practice__end" onClick={choose}>{t("Start practice")}</Button>
      </div>
    );
  } else if (rehearsing) {
    body = (
      <div className="el-practice__question" data-testid="practice-opening">
        <p className="el-practice__title">{t("First, your opening")}</p>
        <p className="el-caption">{t("Say your opening out loud, as you would start the meeting.")}</p>
        {hearing}
        {pause}
        {(openingShown || openingTried) && (
          <div className="el-practice__box">
            <p className="el-caption">{t("Your opening")}</p>
            <p className="el-practice__answer" dir="auto">{state.practiceOpening}</p>
          </div>
        )}
        {error}
      </div>
    );
    foot = (
      <div className="el-assist__actions el-practice__foot">
        <Button size="sm" disabled={openingShown || openingTried} onClick={() => setOpeningShown(true)}>{t("Show my opening")}</Button>
        <Button size="sm" disabled={!openingTried} onClick={() => { setOpeningTried(false); setOpeningShown(false); }}>{t("Try again")}</Button>
        {openingTried ? (
          <Button size="sm" variant="primary" className="el-practice__end" onClick={() => { setOpening("done"); begin(level); }}>{t("Next: their questions")}</Button>
        ) : (
          <Button size="sm" variant="primary" className="el-practice__end" onClick={() => setOpeningTried(true)}>{t("I'm done")}</Button>
        )}
      </div>
    );
  } else if (!q) {
    const again = state.connected && state.practiceStuck && !state.practiceAsking;
    body = (
      <>
        <p className="el-assist__listening" role="status"><span className="el-assist__listening-dot" aria-hidden="true" />{t("Getting your first question…")}</p>
        {error}
      </>
    );
    foot = again ? (
      <div className="el-assist__actions el-practice__foot">
        <Button size="sm" variant="primary" className="el-practice__end" onClick={actions.onNext}>{t("Next question")}</Button>
      </div>
    ) : null;
  } else {
    const english = state.practiceEnglish;
    const record = state.practiceLog.find((r) => r.id === q.id);
    const earlierWpm = state.practiceLog.filter((r) => r.id !== q.id && r.feedback?.wpm).map((r) => r.feedback!.wpm!);
    body = (
      <div className="el-practice__question" data-testid="practice-question">
        <p className="el-caption">{askerWords(state.meetingType)}</p>
        <p className="el-assist__practice-question" dir="auto" lang={scriptLang(q.text)} aria-live="polite">{q.text}</p>
        <div className="el-practice__tools">
          <Button size="sm" variant="quiet" icon={Icons.RefreshIcon} disabled={!canReadAloud()} onClick={() => read(q.text)}>{t("Repeat")}</Button>
          <Button size="sm" variant="quiet" aria-expanded={explain} onClick={() => { setExplain(true); askHint(); }}>{explainWords(state.practiceLanguage)}</Button>
          <span className="el-practice__grow" />
          <Segmented label={t("Voice")} value={voice} onChange={(v) => { setVoice(v); rememberVoice(v); }}
            options={[{ value: "normal", label: t("Normal") }, { value: "slower", label: t("Slower") }]} />
        </div>
        {/* One live region from "Explaining…" on, so the explanation itself is read out when it comes. */}
        {explain && (
          <div aria-live="polite" data-testid="practice-explain-live">
            {language ? (
              <p className="el-assist__language" lang={language.label === "Arabic" ? "ar" : language.label === "Urdu" ? "ur" : "en"}
                dir={language.label === "Roman Urdu" ? "ltr" : "rtl"} data-testid="practice-explain">{language.text.replace(/[⟦⟧*]/g, "")}</p>
            ) : hint?.status === "done" ? (
              <p className="el-caption">{t("No explanation came for this one.")}</p>
            ) : (
              <p className="el-caption">{t("Explaining…")}</p>
            )}
          </div>
        )}
        {feedback ? (
          <Feedback feedback={feedback} earlierWpm={earlierWpm} lastFillers={record?.earlierFillers ?? null} better={better} onBetter={() => setBetter((b) => !b)} />
        ) : waiting === "feedback" ? (
          <p className="el-assist__listening" role="status"><span className="el-assist__listening-dot" aria-hidden="true" />{t("Looking at your answer…")}</p>
        ) : waiting === "english" ? null : (
          <>
            {hearing}
            {pause}
            {/* While its run reopens in Urdu (or back), the line above says it starts instead. */}
            {urdu && !english && !state.starting && <p className="el-caption" role="status">{t("Say your answer in Urdu. Then press Make it English.")}</p>}
          </>
        )}
        {/* One live region from "Putting it into English…" on, so the English itself is read out when it comes. */}
        {!feedback && (waiting === "english" || english) && (
          <div aria-live="polite" data-testid="practice-english-live">
            {waiting === "english" ? (
              <p className="el-assist__listening"><span className="el-assist__listening-dot" aria-hidden="true" />{t("Putting it into English…")}</p>
            ) : (
              <div className="el-practice__box" data-testid="practice-english">
                <p className="el-caption">{t("In English:")}</p>
                <p className="el-practice__answer" lang="en" dir="ltr">{english}</p>
              </div>
            )}
          </div>
        )}
        {step > 0 && !feedback && (
          <div className="el-practice__box" data-testid="practice-hint" aria-live="polite">
            {hintWaiting ? (
              <p className="el-caption">{t("Finding a hint…")}</p>
            ) : (
              <>
                {showing.words.length > 0 && (
                  <p className="el-practice__keys" lang={scriptLang(showing.words.join(" "))} dir="auto">{showing.words.map((w) => <mark key={w} className="el-assist__key">{w}</mark>)}</p>
                )}
                {showing.sentence && !showing.answer && <p className="el-practice__answer" lang={scriptLang(showing.sentence)} dir="auto">{showing.sentence}</p>}
                {showing.answer && <p className="el-practice__answer" lang={scriptLang(showing.answer)} dir="auto">{showing.answer}</p>}
                {step >= 2 && !tried && <p className="el-caption">{t("The whole answer shows after you've tried.")}</p>}
              </>
            )}
          </div>
        )}
        {error}
      </div>
    );
    foot = feedback ? (
      <div className="el-assist__actions el-practice__foot">
        <Button size="sm" onClick={() => actions.onRetry(q.id)}>{t("Try again")}</Button>
        <Button size="sm" variant="primary" className="el-practice__end" loading={state.practiceAsking} onClick={actions.onNext}>{t("Next question")}</Button>
      </div>
    ) : (
      <div className="el-assist__actions el-practice__foot">
        <Button size="sm" disabled={!!waiting || (step >= 2 && !tried) || step === 3} onClick={moreHint}>
          {step === 0 ? t("Show a hint") : step === 1 ? t("Show more") : t("Show the answer")}
        </Button>
        {english && state.practiceEnglishAttempt === state.practiceAttempt ? (
          <Button size="sm" disabled={!!waiting} onClick={() => actions.onRetry(q.id)}>{t("Try again in English")}</Button>
        ) : urdu ? (
          <Button size="sm" disabled={!!waiting || !state.practiceSpoke} onClick={() => actions.onInEnglish(q.id)}>{t("Make it English")}</Button>
        ) : (
          <Button size="sm" disabled={!!waiting || !state.practiceKinds} onClick={() => setUrdu(true)}>{t("Say it in Urdu first")}</Button>
        )}
        {state.error?.code === "no_answer" || state.error?.code === "not_practice" ? (
          <Button size="sm" variant="primary" className="el-practice__end" loading={state.practiceAsking} onClick={actions.onNext}>{t("Next question")}</Button>
        ) : (
          <Button size="sm" variant="primary" className="el-practice__end" disabled={!!waiting || urdu || speaking} loading={waiting === "feedback"} onClick={answered}>{t("I'm done")}</Button>
        )}
      </div>
    );
  }

  return (
    <section className={`el-assist el-assist--v2 el-practice${framed}`} data-hit aria-label={featureName} data-testid="practice-card">
      <div className="el-assist__bar" onPointerDown={(e) => dragStart(e, actions)}>
        <span className="el-assist__session" data-testid="practice-session">
          <span className="el-assist__title" dir="auto">{t("Practice · :title", { title })}</span>
        </span>
        {q && !state.practiceDone && (
          <span className="el-caption el-practice__count">{t("Question :index of :total", { index: q.index, total: q.total })}</span>
        )}
        <span className="el-assist__privacy">{badge}</span>
        <Button size="sm" variant="quiet" icon={Icons.CloseIcon} aria-label={t("End practice")} title={t("End practice")} onClick={actions.onHide} />
      </div>
      <div className="el-assist__scroll">{body}</div>
      {foot}
      {shareLine}
      {actions.onResize && <ResizeHandles onResize={actions.onResize} />}
    </section>
  );
}

/** Gentle feedback on one answer: Good and Try, the numbers in kind words, one English fix; the better answer when asked. */
function Feedback({ feedback, earlierWpm, lastFillers, better, onBetter }: {
  feedback: NonNullable<CardState["practiceFeedback"]>; earlierWpm: number[]; lastFillers: number | null; better: boolean; onBetter: () => void;
}) {
  const numbers = numbersLine(feedback, earlierWpm, lastFillers);
  // The better answer opens below the feedback: brought into view (a small window, or Urdu's taller lines, hide it).
  const box = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (better) box.current?.scrollIntoView?.({ block: "nearest" });
  }, [better]);
  return (
    <div className="el-practice__feedback" data-testid="practice-feedback" aria-live="polite">
      {feedback.good && <p dir="auto"><strong>{t("Good:")}</strong> <bdi>{feedback.good}</bdi></p>}
      {feedback.tip && <p dir="auto"><strong>{t("Try:")}</strong> <bdi>{feedback.tip}</bdi></p>}
      {numbers && <p className="el-caption" dir="auto">{numbers}</p>}
      {feedback.englishFix && <p dir="auto"><strong>{t("English:")}</strong> <bdi lang="en">{feedback.englishFix}</bdi></p>}
      {(feedback.betterAnswer || feedback.preparedAnswer) && (
        <div>
          <Button size="sm" variant="quiet" aria-expanded={better} onClick={onBetter}>{better ? t("Hide the better answer") : t("Show a better answer")}</Button>
        </div>
      )}
      {better && (
        <div className="el-practice__box" data-testid="practice-better" ref={box}>
          {feedback.betterAnswer && (
            <>
              <p className="el-caption">{t("A better answer")}</p>
              <p className="el-practice__answer" lang={scriptLang(feedback.betterAnswer)} dir="auto">{feedback.betterAnswer}</p>
            </>
          )}
          {feedback.preparedAnswer && (
            <>
              <p className="el-caption">{t("Your prepared answer")}</p>
              <p className="el-practice__answer" lang={scriptLang(feedback.preparedAnswer)} dir="auto">{feedback.preparedAnswer}</p>
            </>
          )}
        </div>
      )}
    </div>
  );
}

/** The end: how many questions and minutes, what went well, the two to practise again, the pace and filler words against last time. */
function PracticeEnd({ state, minutes }: { state: CardState; minutes: number | null }) {
  // Last time's rate is read once, before this practice's is kept for the next.
  const [last] = useState(() => lastFillerRate(state.prepId));
  const summary = practiceSummary(state.practiceLog, minutes ?? 0, last);
  useEffect(() => {
    if (summary.fillerRate != null) rememberFillerRate(state.prepId, summary.fillerRate);
    // Once, when the practice is done.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);
  const asked = state.practiceDone?.asked ?? summary.asked;
  const head = [tc(":count question|:count questions", asked), minutes != null ? tc(":count minute|:count minutes", minutes) : null].filter(Boolean).join(" · ");
  const pace = summary.pace === "calm" ? t("Your pace stayed calm.") : summary.pace === "fast" ? t("Your pace was a bit fast.") : summary.pace === "slow" ? t("Your pace was a bit slow.") : null;
  const fillers = endFillerWords(summary.fillerRate, summary.lastFillerRate);
  return (
    <div className="el-practice__done" data-testid="practice-done" role="status">
      <p className="el-assist__practice-title">{state.practiceDone?.stopped ? t("Practice stopped") : t("Practice done")}</p>
      {state.practiceDone?.stopped && <p dir="auto" data-testid="practice-stopped">{practiceStoppedWords(state.practiceDone.stopped)}</p>}
      <p className="el-caption">{head}</p>
      {summary.wentWell.length > 0 && (
        <div>
          <p className="el-caption">{t("What went well")}</p>
          <ul className="el-practice__list">{summary.wentWell.map((w, i) => <li key={i} dir="auto">{w}</li>)}</ul>
        </div>
      )}
      {summary.again.length > 0 && (
        <div>
          <p className="el-caption">{t("Practice these again")}</p>
          <ul className="el-practice__list">{summary.again.map((r) => <li key={r.id} dir="auto" lang={scriptLang(r.text)}>{r.text}</li>)}</ul>
        </div>
      )}
      {(pace || fillers) && <p dir="auto">{[pace, fillers].filter(Boolean).join(" ")}</p>}
    </div>
  );
}
