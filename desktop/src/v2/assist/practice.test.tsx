// Practice for nervous beginners (V23-23): the practice card, its pure rules (pace, filler words, the hint ladder, the
// end screen), the read-aloud voice that holds the microphone, and the one entry every Practice button calls.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import type { AssistMessage } from "./adapter";
import { EMPTY_CARD, cardReducer, practiceHint, type CardState, type PracticeRecord } from "./card";
import { PracticeCard, type PracticeCardActions } from "./PracticeCard";
import {
  AFTER_VOICE_MS, againQuestions, endFillerWords, fillerRate, fillerWords, firstSentence, hintShown, hintText, keyWords, numbersLine, paceBand,
  practiceSummary, readAloud, rememberedLevel, voiceLimitMs,
} from "./practice";
import { practiceFrom, replacePractice, startPractice } from "../assistant/practiceEntry";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import { setNewNames } from "../../i18n/names";
import ur from "../../i18n/ur.json";
import AssistApp, { reduce } from "./AssistApp";

const v2css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");

/** The practice window's foot: its buttons under the end. */
const foot = () => document.querySelector(".el-practice__foot") as HTMLElement;

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const catalogue = ur as Record<string, string>;
const play = (messages: readonly AssistMessage[], from: CardState = EMPTY_CARD) => messages.reduce(cardReducer, from);
const STARTED = { type: "started", session_id: "as-p", practice: true, mode: "fast", allowed_modes: ["fast"], meeting_type: "interview", prep_id: "pr1", title: "Mehran Foods" } as unknown as AssistMessage;
/** A relay that takes the beginner practice: its ready lists `prep` and `practice_feedback`. */
const READY = { type: "ready", session_id: "as-p", mode: "fast", requested_mode: "fast", allowed_modes: ["fast"], resumed: false, practice: true, meeting_type: "interview",
  features: ["prep", "prepared", "practice_feedback"] } as AssistMessage;
const question = (index: number, text: string, over: Partial<Extract<AssistMessage, { type: "practice_question" }>> = {}): AssistMessage =>
  ({ type: "practice_question", question_id: `pq-${index}`, turn_id: `q-${index}`, index, total: 8, text, prepared: false, follow_up: false, attempt: 1, ...over });
const hintStart = (id: string, turn: string): AssistMessage =>
  ({ type: "suggestion_start", suggestion_id: id, turn_id: turn, kind: "answer", speculative: false, replaces: null, mode: "fast", model: "haiku", draft: false });
const token = (id: string, text: string): AssistMessage => ({ type: "token", suggestion_id: id, text });
const end = (id: string): AssistMessage => ({ type: "suggestion_end", suggestion_id: id, status: "done" });
const mine = (id: string, text: string, final = true): AssistMessage => ({ type: "turn", turn_id: id, channel: "me", text, final });
const feedback = (over: Record<string, unknown> = {}): AssistMessage => ({
  type: "practice_feedback", question_id: "pq-1", attempt: 1, good: "You gave a clear reason.", tip: "End with why this job fits you.",
  better_answer: "I want to grow in field sales, and this role lets me lead a route.", english_fix: "\"I am working there since 2024\" → \"I've worked there since 2024\"",
  words: 84, wpm: 126, fillers: 2, prepared_answer: null, ...over,
} as AssistMessage);
const HINT = "I want ⟦more responsibility⟧ and a ⟦bigger team⟧. My current role has no room to grow.\nUrdu: وہ پوچھ رہے ہیں کہ آپ موجودہ نوکری کیوں چھوڑنا چاہتے ہیں۔";

const actions = (): PracticeCardActions & Record<string, ReturnType<typeof vi.fn>> => ({
  onHide: vi.fn(), onDragStart: vi.fn(), onBegin: vi.fn(), onNext: vi.fn(), onAnswered: vi.fn(), onRetry: vi.fn(), onInEnglish: vi.fn(),
  onHint: vi.fn(), onUnmute: vi.fn(), onPracticeAgain: vi.fn(), onStartCall: vi.fn(async () => true), onUrduMode: vi.fn(),
}) as PracticeCardActions & Record<string, ReturnType<typeof vi.fn>>;

/** No number score anywhere: no "/10", no percent, no "score" or "points". */
function noScore() {
  expect(document.body.textContent ?? "").not.toMatch(/score|points|\d+\s*\/\s*10|\d+\s*%|out of 10/i);
}

beforeEach(() => {
  localStorage.clear();
  resetTauriMock();
});
afterEach(() => {
  vi.useRealTimers();
  cleanup();
  setNewNames(false);
});

describe("the pure rules", () => {
  it("pace: calm at about 100-160 words a minute; after 3 answers it follows the person's own average", () => {
    expect(paceBand(126, [])).toBe("calm");
    expect(paceBand(100, [])).toBe("calm");
    expect(paceBand(165, [])).toBe("calm");
    expect(paceBand(180, [])).toBe("fast");
    expect(paceBand(80, [])).toBe("slow");
    expect(paceBand(null, [])).toBeNull();
    // A person who speaks at 80 calmly: 80 is their calm, 110 is fast for them.
    expect(paceBand(80, [78, 82, 80])).toBe("calm");
    expect(paceBand(110, [78, 82, 80])).toBe("fast");
    expect(paceBand(180, [170, 180, 175])).toBe("calm");
  });

  it("filler words only above about 4 in 100 words, with last time's count", () => {
    expect(fillerWords(4, 100, null)).toBeNull();
    expect(fillerWords(5, 100, null)).toBe("Filler words: 5");
    expect(fillerWords(5, 100, 9)).toBe("Filler words: 5 (last time 9)");
    expect(fillerWords(3, 0, null)).toBeNull();
    const line = numbersLine({ attempt: 1, good: "", tip: "", betterAnswer: "", englishFix: null, words: 84, wpm: 126, fillers: 6, preparedAnswer: null }, [], 9);
    expect(line).toBe("Pace: calm · Filler words: 6 (last time 9) · 40 seconds");
    expect(line).not.toMatch(/score|%|\/10/i);
  });

  it("the hint ladder: key words, the first sentence, then the answer only once the person has tried", () => {
    const text = hintText(HINT);
    expect(text).not.toContain("Urdu:");
    expect(keyWords(text)).toEqual(["more responsibility", "bigger team"]);
    expect(keyWords("Say that you enjoy customers and travelling between cities.")).toEqual(["enjoy", "customers", "travelling", "between", "cities"].filter((w) => w !== "between"));
    expect(hintShown(0, text, false)).toEqual({ words: [], sentence: null, answer: null });
    expect(hintShown(1, text, false)).toMatchObject({ words: ["more responsibility", "bigger team"], sentence: null, answer: null });
    expect(hintShown(2, text, false).sentence).toBe("I want more responsibility and a bigger team.");
    expect(hintShown(3, text, false).answer, "never before they tried").toBeNull();
    expect(hintShown(3, text, true).answer).toBe("I want more responsibility and a bigger team. My current role has no room to grow.");
    // **bold** marks are key words too.
    expect(keyWords("Say you **enjoy customers** and **travel**.")).toEqual(["enjoy customers", "travel"]);
  });

  it("the first sentence never gives the whole hint: an outline's first point, at most 12 words", () => {
    const outline = "- retry with no idempotency key on the payment call\n- added the key and a test for it\n- double charges stopped the same day";
    expect(firstSentence(outline)).toBe("retry with no idempotency key on the payment call");
    const long = "I fixed a payment bug where customers were charged twice because the retry had no key and nobody noticed for weeks\nThen I added a test";
    expect(firstSentence(long).split(" ")).toHaveLength(12);
    expect(firstSentence(long).endsWith("…")).toBe(true);
    // A whole hint in one long line: at most half of it.
    expect(firstSentence(long.split("\n")[0]).split(" ")).toHaveLength(10);
    // One short sentence alone: its first half, never all of it.
    expect(firstSentence("I added an idempotency key to the retry")).toBe("I added an idempotency…");
    for (const hint of [outline, long, "I added an idempotency key to the retry", hintText(HINT)]) {
      expect(firstSentence(hint)).not.toBe(hint.replace(/\n/g, " "));
      expect(hintShown(2, hint, false).sentence).not.toBe(hintShown(3, hint, true).answer);
    }
  });

  it("the end: what went well, and the two answers with the most to work on to practise again", () => {
    const f = (over: Partial<NonNullable<PracticeRecord["feedback"]>>) => ({ attempt: 1, good: "Clear.", tip: "", betterAnswer: "", englishFix: null, words: 80, wpm: 120, fillers: 1, preparedAnswer: null, ...over });
    const log: PracticeRecord[] = [
      { id: "1", text: "Tell me about yourself.", prepared: true, feedback: f({ good: "A warm start." }), earlierFillers: null },
      { id: "2", text: "Why this company?", prepared: true, feedback: f({ englishFix: "x", fillers: 9, words: 60, preparedAnswer: "Because…" }), earlierFillers: null },
      { id: "3", text: "Your weakness?", prepared: false, feedback: null, earlierFillers: null },
      { id: "4", text: "Where in 5 years?", prepared: false, feedback: f({ good: "You stayed calm." }), earlierFillers: null },
    ];
    const summary = practiceSummary(log, 14, 15);
    expect(summary.again.map((r) => r.text)).toEqual(["Why this company?", "Your weakness?"]);
    expect(summary.wentWell).toEqual(["Clear.", "You stayed calm."]);
    expect(summary).toMatchObject({ asked: 4, minutes: 14, pace: "calm", fillers: 11, fillerRate: 5, lastFillerRate: 15 });
    // Filler words against last time in every 100 words (a longer practice isn't "worse" for its length).
    expect(fillerRate(9, 90)).toBe(10);
    expect(fillerRate(3, 0)).toBeNull();
    expect(endFillerWords(10, 15)).toBe("Filler words: about 10 in every 100 words (last time 15).");
    expect(endFillerWords(10, null)).toBe("Filler words: about 10 in every 100 words.");
    expect(endFillerWords(3, 15), "below the line: nothing").toBeNull();
    expect(againQuestions(summary.again)).toEqual([
      { q: "Why this company?", answer: "Because…", type: "prepared" },
      { q: "Your weakness?", answer: "", type: "likely" },
    ]);
  });
});

describe("the read-aloud voice is never heard as the answer", () => {
  it("holds the practice's microphone while it speaks, and a moment after", async () => {
    vi.useFakeTimers();
    respond("assist_practice_voice", null);
    const spoken: { text: string; rate: number; onend: (() => void) | null }[] = [];
    class Utterance {
      text: string; rate = 1; lang = ""; voice: unknown = null; onend: (() => void) | null = null; onerror: (() => void) | null = null;
      constructor(text: string) { this.text = text; }
    }
    vi.stubGlobal("SpeechSynthesisUtterance", Utterance);
    vi.stubGlobal("speechSynthesis", { speak: (u: Utterance) => spoken.push(u), cancel: vi.fn(), getVoices: () => [] });
    try {
      const onEnd = vi.fn();
      readAloud("Why do you want to leave your current job?", 0.85, "en-US", onEnd);
      expect(callsOf("assist_practice_voice")).toEqual([{ on: true }]);
      expect(spoken[0]).toMatchObject({ text: "Why do you want to leave your current job?", rate: 0.85 });
      spoken[0].onend!();
      expect(callsOf("assist_practice_voice")).toHaveLength(1);
      expect(onEnd).not.toHaveBeenCalled();
      vi.advanceTimersByTime(AFTER_VOICE_MS);
      expect(callsOf("assist_practice_voice")).toEqual([{ on: true }, { on: false }]);
      expect(onEnd).toHaveBeenCalledTimes(1);
      // A voice that never says it ended lets the microphone go after its own length.
      readAloud("Tell me about yourself.", 1, "en-US", onEnd);
      vi.advanceTimersByTime(voiceLimitMs("Tell me about yourself.", 1) + AFTER_VOICE_MS);
      expect(callsOf("assist_practice_voice").at(-1)).toEqual({ on: false });
      expect(onEnd).toHaveBeenCalledTimes(2);
    } finally {
      vi.unstubAllGlobals();
    }
  });
});

describe("the practice card", () => {
  it("starts with the level, Gentle the first time, then remembers the one chosen", () => {
    const a = actions();
    const { unmount } = render(<PracticeCard state={play([STARTED, READY])} muted={false} actions={a} />);
    const levels = screen.getByTestId("practice-levels");
    expect(within(levels).getByRole("radio", { name: "Gentle" })).toBeChecked();
    expect(within(levels).getByText("Easy questions, one at a time. No follow-ups.")).toBeInTheDocument();
    fireEvent.click(within(levels).getByRole("radio", { name: "Tough" }));
    fireEvent.click(screen.getByRole("button", { name: "Start practice" }));
    expect(a.onBegin).toHaveBeenCalledWith("tough");
    expect(rememberedLevel()).toBe("tough");
    unmount();
    render(<PracticeCard state={play([STARTED, READY])} muted={false} actions={actions()} />);
    expect(screen.getByRole("radio", { name: "Tough" })).toBeChecked();
    expect(screen.getByTestId("practice-session")).toHaveTextContent("Practice · Mehran Foods");
  });

  it("the question as text with Repeat, Explain in Urdu and the voice; listening with its time; no score", () => {
    render(<PracticeCard state={play([STARTED, READY, question(2, "Why do you want to leave your current job?")])} muted={false} actions={actions()} />);
    const q = screen.getByTestId("practice-question");
    expect(q).toHaveTextContent("The interviewer asks:");
    expect(q).toHaveTextContent("Why do you want to leave your current job?");
    expect(screen.getByText("Question 2 of 8")).toBeInTheDocument();
    expect(within(q).getByRole("button", { name: "Repeat" })).toBeInTheDocument();
    expect(within(q).getByRole("button", { name: "Explain in Urdu" })).toBeInTheDocument();
    expect(within(q).getByRole("radio", { name: "Normal" })).toBeInTheDocument();
    expect(within(q).getByRole("radio", { name: "Slower" })).toBeInTheDocument();
    expect(screen.getByText("Listening. Answer when you're ready.")).toBeInTheDocument();
    // The ticking time is never in a live region (a screen reader would say it every second).
    const time = screen.getByTestId("practice-time");
    expect(time).toHaveTextContent("0:00");
    expect(time).toHaveAttribute("aria-hidden", "true");
    expect(time.closest("[role=status], [role=alert], [aria-live]")).toBeNull();
    for (const name of ["Show a hint", "Say it in Urdu first", "I'm done"]) expect(screen.getByRole("button", { name })).toBeInTheDocument();
    noScore();
  });

  it("a long pause before answering: it's fine to pause", () => {
    vi.useFakeTimers();
    const state = play([STARTED, READY, question(1, "Tell me about yourself.")]);
    const { rerender } = render(<PracticeCard state={state} muted={false} actions={actions()} />);
    expect(screen.queryByText(/It's fine to pause/)).toBeNull();
    act(() => void vi.advanceTimersByTime(3_000));
    expect(screen.getByText("It's fine to pause. You can say “Let me think for a second.”")).toBeInTheDocument();
    rerender(<PracticeCard state={play([mine("m-1", "So I", false)], state)} muted={false} actions={actions()} />);
    expect(screen.queryByText(/It's fine to pause/)).toBeNull();
  });

  it("I'm done, or 4 s of silence after they spoke, asks for feedback once", () => {
    vi.useFakeTimers();
    const a = actions();
    const asked = play([STARTED, READY, question(1, "Tell me about yourself.")]);
    const { rerender } = render(<PracticeCard state={asked} muted={false} actions={a} />);
    // Silence before a word: nothing.
    act(() => void vi.advanceTimersByTime(10_000));
    expect(a.onAnswered).not.toHaveBeenCalled();
    const spoke = play([mine("m-1", "I am Ayesha, I did sales for two years.")], asked);
    rerender(<PracticeCard state={spoke} muted={false} actions={a} />);
    act(() => void vi.advanceTimersByTime(3_000));
    // More words: the pause starts again.
    const more = play([mine("m-2", "Mostly in Karachi", false)], spoke);
    rerender(<PracticeCard state={more} muted={false} actions={a} />);
    act(() => void vi.advanceTimersByTime(3_000));
    expect(a.onAnswered).not.toHaveBeenCalled();
    act(() => void vi.advanceTimersByTime(1_000));
    expect(a.onAnswered).toHaveBeenCalledWith("pq-1");
    fireEvent.click(screen.getByRole("button", { name: "I'm done" }));
    expect(a.onAnswered).toHaveBeenCalledTimes(1);
    // A fresh question (or Try again): pressed by hand.
    cleanup();
    const b = actions();
    render(<PracticeCard state={play([STARTED, READY, question(1, "Tell me about yourself.")])} muted={false} actions={b} />);
    fireEvent.click(screen.getByRole("button", { name: "I'm done" }));
    expect(b.onAnswered).toHaveBeenCalledWith("pq-1");
  });

  it("the hint ladder ends with the answer, shown only once they have tried; Explain in Urdu explains the question only", () => {
    const a = actions();
    const asked = play([STARTED, READY, question(1, "Why do you want to leave your current job?"), hintStart("h1", "q-1"), token("h1", HINT), end("h1")]);
    const { rerender } = render(<PracticeCard state={asked} muted={false} actions={a} />);
    expect(screen.queryByText(/more responsibility/)).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Explain in Urdu" }));
    expect(screen.getByTestId("practice-explain")).toHaveTextContent("وہ پوچھ رہے ہیں کہ آپ موجودہ نوکری کیوں چھوڑنا چاہتے ہیں۔");
    // Read out when it comes: the explanation and the hint are in live regions.
    expect(screen.getByTestId("practice-explain").closest("[aria-live=polite]")).toHaveAttribute("data-testid", "practice-explain-live");
    expect(screen.queryByText(/room to grow/)).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Show a hint" }));
    const hint = screen.getByTestId("practice-hint");
    expect(hint).toHaveAttribute("aria-live", "polite");
    const chips = within(hint).getAllByText(/more responsibility|bigger team/);
    expect(chips.map((m) => m.textContent)).toEqual(["more responsibility", "bigger team"]);
    // The row in the page's direction (its first chip on the page's side), each chip's words in their own.
    expect(chips[0].parentElement).not.toHaveAttribute("dir");
    for (const chip of chips) expect(chip).toHaveAttribute("dir", "auto");
    fireEvent.click(screen.getByRole("button", { name: "Show more" }));
    expect(hint).toHaveTextContent("I want more responsibility and a bigger team.");
    expect(hint).not.toHaveTextContent("room to grow");
    expect(hint).toHaveTextContent("The whole answer shows after you've tried.");
    expect(screen.getByRole("button", { name: "Show the answer" })).toBeDisabled();
    expect(a.onHint, "the relay's hint came with the question").not.toHaveBeenCalled();
    rerender(<PracticeCard state={play([mine("m-1", "I want to grow.")], asked)} muted={false} actions={a} />);
    fireEvent.click(screen.getByRole("button", { name: "Show the answer" }));
    expect(screen.getByTestId("practice-hint")).toHaveTextContent("My current role has no room to grow.");
    expect(screen.getByTestId("practice-hint")).not.toHaveTextContent("Urdu");
  });

  it("a prepared question has no hint until asked: Show a hint asks once; its prepared answer comes only with the feedback", () => {
    const a = actions();
    const asked = play([STARTED, READY, question(1, "Why this company?", { prepared: true })]);
    const { rerender } = render(<PracticeCard state={asked} muted={false} actions={a} />);
    fireEvent.click(screen.getByRole("button", { name: "Show a hint" }));
    // "Finding a hint…" and then the hint, in the same live region, so the hint itself is read out.
    expect(screen.getByText("Finding a hint…").closest("[aria-live=polite]")).toBe(screen.getByTestId("practice-hint"));
    fireEvent.click(screen.getByRole("button", { name: "Show more" }));
    fireEvent.click(screen.getByRole("button", { name: "Explain in Urdu" }));
    // "Explaining…" and then the explanation, in one live region.
    const explaining = screen.getByText("Explaining…");
    expect(explaining.closest("[aria-live=polite]")).toBe(screen.getByTestId("practice-explain-live"));
    expect(explaining.closest("[role=status]")).toBeNull();
    expect(a.onHint).toHaveBeenCalledTimes(1);
    expect(screen.queryByText("Because you export to the Gulf.")).toBeNull();
    const done = play([mine("m-1", "I like your products."), feedback({ prepared_answer: "Because you export to the Gulf." })], asked);
    rerender(<PracticeCard state={done} muted={false} actions={a} />);
    expect(screen.queryByText("Because you export to the Gulf.")).toBeNull();
    // The better answer opens into view (a small window hides it below the feedback).
    const into = vi.fn();
    Element.prototype.scrollIntoView = into;
    fireEvent.click(screen.getByRole("button", { name: "Show a better answer" }));
    let better = screen.getByTestId("practice-better");
    expect(into).toHaveBeenCalledTimes(1);
    expect(into).toHaveBeenCalledWith({ block: "nearest" });
    expect(into.mock.contexts[0]).toBe(better);
    fireEvent.click(screen.getByRole("button", { name: "Hide the better answer" }));
    expect(into, "closing scrolls nothing").toHaveBeenCalledTimes(1);
    fireEvent.click(screen.getByRole("button", { name: "Show a better answer" }));
    expect(into).toHaveBeenCalledTimes(2);
    delete (Element.prototype as Partial<Element>).scrollIntoView;
    better = screen.getByTestId("practice-better");
    expect(better).toHaveTextContent("Your prepared answer");
    expect(better).toHaveTextContent("Because you export to the Gulf.");
    expect(better).toHaveTextContent("I want to grow in field sales");
  });

  it("feedback: Good and Try, the numbers in kind words, one English fix; Try again and Next question stay in place", () => {
    const a = actions();
    const state = play([STARTED, READY, question(1, "Tell me about yourself."), mine("m-1", "I am Ayesha."), feedback()]);
    render(<PracticeCard state={state} muted={false} actions={a} />);
    const f = screen.getByTestId("practice-feedback");
    expect(f).toHaveTextContent("Good: You gave a clear reason.");
    expect(f).toHaveTextContent("Try: End with why this job fits you.");
    expect(f).toHaveTextContent("Pace: calm · 40 seconds");
    expect(f).not.toHaveTextContent("Filler words", "2 in 84 words is below the line");
    // The English fix in its own left-to-right block under its label, its quotes and arrow in order in any window.
    const fix = within(f).getByText("\"I am working there since 2024\" → \"I've worked there since 2024\"");
    expect(fix).toHaveAttribute("dir", "ltr");
    expect(fix).toHaveAttribute("lang", "en");
    expect(fix.previousElementSibling).toHaveTextContent("English:");
    noScore();
    // Next question, the main one, at the end; Show a better answer in the feedback itself.
    const foot = screen.getByRole("button", { name: "Try again" }).parentElement!;
    expect(within(foot).getAllByRole("button").map((b) => b.textContent)).toEqual(["Try again", "Next question"]);
    expect(within(foot).getByRole("button", { name: "Next question" })).toHaveClass("el-practice__end");
    expect(within(f).getByRole("button", { name: "Show a better answer" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(a.onRetry).toHaveBeenCalledWith("pq-1");
    fireEvent.click(screen.getByRole("button", { name: "Next question" }));
    expect(a.onNext).toHaveBeenCalledTimes(1);
    // Try again: the same question, attempt 2, without the feedback; the next feedback's filler words against the first.
    const again = play([question(1, "Tell me about yourself.", { attempt: 2, turn_id: "q-1-2" })], state);
    expect(again).toMatchObject({ practiceFeedback: null, practiceSpoke: false, practiceAttempt: 2 });
    expect(again.practiceLog).toHaveLength(1);
    const second = play([mine("m-2", "I am Ayesha, a sales executive."), feedback({ attempt: 2, fillers: 6, words: 80 })], again);
    expect(second.practiceLog[0].earlierFillers).toBe(2);
    cleanup();
    render(<PracticeCard state={second} muted={false} actions={actions()} />);
    expect(screen.getByTestId("practice-feedback")).toHaveTextContent("Filler words: 6 (last time 2)");
  });

  it("Say it in Urdu first: the answer in Urdu, Make it English, then Try again in English", () => {
    const a = actions();
    const asked = play([STARTED, READY, question(1, "Why sales?")]);
    const { rerender } = render(<PracticeCard state={asked} muted={false} actions={a} />);
    fireEvent.click(screen.getByRole("button", { name: "Say it in Urdu first" }));
    expect(a.onUrduMode, "the microphone listens in Urdu meanwhile").toHaveBeenCalledWith(true);
    expect(screen.getByText("Say your answer in Urdu. Then press Make it English.")).toBeInTheDocument();
    // While its run reopens in Urdu the card says it starts, not to answer yet; heard again, the Urdu line is back.
    const reopening = play([{ type: "stream_starting" } as AssistMessage], asked);
    rerender(<PracticeCard state={reopening} muted={false} actions={a} />);
    expect(screen.getByText("Starting…")).toBeInTheDocument();
    expect(screen.queryByText("Say your answer in Urdu. Then press Make it English.")).toBeNull();
    rerender(<PracticeCard state={play([{ type: "hearing" } as AssistMessage], reopening)} muted={false} actions={a} />);
    expect(screen.queryByText("Starting…")).toBeNull();
    expect(screen.getByText("Say your answer in Urdu. Then press Make it English.")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Make it English" })).toBeDisabled();
    expect(screen.getByRole("button", { name: "I'm done" }), "no feedback on the Urdu answer").toBeDisabled();
    const spoke = play([mine("m-1", "مجھے لوگوں سے بات کرنا اچھا لگتا ہے")], asked);
    rerender(<PracticeCard state={spoke} muted={false} actions={a} />);
    fireEvent.click(screen.getByRole("button", { name: "Make it English" }));
    expect(a.onInEnglish).toHaveBeenCalledWith("pq-1");
    // "Putting it into English…" and then the English, in one live region, so the English itself is read out.
    rerender(<PracticeCard state={{ ...spoke, practiceWaiting: "english" }} muted={false} actions={a} />);
    const live = screen.getByTestId("practice-english-live");
    expect(live).toHaveAttribute("aria-live", "polite");
    expect(live).toHaveTextContent("Putting it into English…");
    rerender(<PracticeCard state={play([{ type: "practice_english", question_id: "pq-1", text: "I like talking to people." }], { ...spoke, practiceWaiting: "english" })} muted={false} actions={a} />);
    expect(screen.getByTestId("practice-english-live")).toBe(live);
    expect(screen.getByTestId("practice-english")).toHaveTextContent("In English:I like talking to people.");
    expect(live).not.toHaveTextContent("Putting it into English…");
    fireEvent.click(screen.getByRole("button", { name: "Try again in English" }));
    expect(a.onRetry).toHaveBeenCalledWith("pq-1");
    // The try in English keeps the English to read, back in English, and Try again in English goes once its question came.
    const retried = play([{ type: "practice_english", question_id: "pq-1", text: "I like talking to people." }, question(1, "Why sales?", { attempt: 2 })], spoke);
    expect(retried.practiceEnglish).toBe("I like talking to people.");
    rerender(<PracticeCard state={retried} muted={false} actions={a} />);
    expect(screen.getByTestId("practice-english")).toHaveTextContent("I like talking to people.");
    expect(screen.queryByRole("button", { name: "Try again in English" })).toBeNull();
    expect(screen.getByRole("button", { name: "Say it in Urdu first" })).toBeInTheDocument();
    expect(a.onUrduMode).toHaveBeenLastCalledWith(false);
  });

  it("muted: the microphone line with Unmute; a stream that gave up lets the answer show", () => {
    const a = actions();
    const asked = play([STARTED, READY, question(1, "Why sales?"), hintStart("h1", "q-1"), token("h1", "I enjoy ⟦meeting people⟧. Sales lets me do it daily."), end("h1")]);
    const { rerender } = render(<PracticeCard state={asked} muted actions={a} />);
    expect(screen.getByText("Your microphone is muted, so practice can't hear you.")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Unmute" }));
    expect(a.onUnmute).toHaveBeenCalledTimes(1);
    const gaveUp = play([{ type: "error", code: "captions_unavailable", message: "", retry: false, suggestion_id: null, in_reply_to: null, fatal: false }], asked);
    rerender(<PracticeCard state={gaveUp} muted={false} actions={a} />);
    expect(screen.getByRole("alert")).toHaveTextContent("Can't hear you right now. Try again in a moment.");
    fireEvent.click(screen.getByRole("button", { name: "Show a hint" }));
    fireEvent.click(screen.getByRole("button", { name: "Show more" }));
    fireEvent.click(screen.getByRole("button", { name: "Show the answer" }));
    expect(screen.getByTestId("practice-hint")).toHaveTextContent("Sales lets me do it daily.");
    // I'm done before a word: the card says so and offers the next question.
    rerender(<PracticeCard state={play([{ type: "error", code: "no_answer", message: "", retry: false, suggestion_id: null, in_reply_to: 9, fatal: false }], asked)} muted={false} actions={a} />);
    expect(screen.getByRole("alert")).toHaveTextContent("Answer out loud first, then press I'm done.");
    fireEvent.click(screen.getByRole("button", { name: "Next question" }));
    expect(a.onNext).toHaveBeenCalledTimes(1);
  });

  it("out of Practice time (API 2.0.0-ax): stopped with the plan's line, what was done so far, nothing to practise again; an ended one is parked with it", () => {
    const a = actions();
    const asked = play([STARTED, READY, question(1, "Tell me about yourself."), mine("m-1", "I am Ayesha."), feedback({ question_id: "pq-1", good: "A warm start.", words: 40 }),
      question(2, "Why this company?")]);
    const { rerender } = render(<PracticeCard state={play([{ type: "ended", reason: "practice_budget", message: null }], asked)} muted={false} actions={a} />);
    const done = screen.getByTestId("practice-done");
    expect(done).toHaveTextContent("Practice stopped");
    expect(screen.getByTestId("practice-stopped")).toHaveTextContent("This month's Practice time is used up. It starts again next month.");
    expect(done).toHaveTextContent("2 questions");
    expect(done).toHaveTextContent("A warm start.");
    expect(screen.queryByRole("button", { name: /^Practice/ })).toBeNull();
    fireEvent.click(within(foot()).getByRole("button", { name: "Close" }));
    expect(a.onHide).toHaveBeenCalledTimes(1);
    rerender(<PracticeCard state={play([{ type: "ended", reason: "practice_parked", message: null }], asked)} muted={false} actions={a} />);
    expect(screen.getByTestId("practice-stopped")).toHaveTextContent("This practice has ended. You can start a new one.");
    expect(screen.getByRole("button", { name: /^Practice/ })).toBeInTheDocument();
  });

  it("the end: what went well, two to practise again, the pace and filler words against last time; no score", async () => {
    setNewNames(true);
    localStorage.setItem("echoledger-practice-fillers", JSON.stringify({ pr1: 15 }));
    const a = actions();
    const state = play([STARTED, READY,
      question(1, "Tell me about yourself."), mine("m-1", "I am Ayesha."), feedback({ question_id: "pq-1", good: "A warm start.", fillers: 3, words: 50 }),
      question(2, "Why this company?", { prepared: true }), mine("m-2", "Good products."), feedback({ question_id: "pq-2", good: "Short and clear.", english_fix: "x", fillers: 6, words: 40 }),
      question(3, "Your weakness?"),
      { type: "practice_done", asked: 3 }, { type: "ended", reason: "practice_done" } as AssistMessage]);
    render(<PracticeCard state={state} muted={false} actions={a} />);
    const done = screen.getByTestId("practice-done");
    expect(done).toHaveTextContent("Practice done");
    expect(done).toHaveTextContent("3 questions");
    expect(done).toHaveTextContent("A warm start.");
    expect(done).toHaveTextContent("Short and clear.");
    expect(done).toHaveTextContent("Why this company?");
    expect(done).toHaveTextContent("Your weakness?");
    expect(done).toHaveTextContent("Practice these again");
    expect(done).toHaveTextContent("Filler words: about 10 in every 100 words (last time 15).");
    // Each line its own block in its own direction (a wrapped English question starts on the left in Urdu), beside its
    // marker; the Urdu headings in Urdu's body size, with English's room before each part.
    const lines = [...done.querySelectorAll(".el-practice__list > li")];
    expect(lines).toHaveLength(4);
    for (const li of lines) expect(li.firstElementChild).toHaveClass("el-practice__line");
    expect(v2css).toContain(".el-practice__list > li > .el-practice__line { display: block; inline-size: fit-content; max-inline-size: 100%; text-align: start; }");
    expect(v2css).toContain(":lang(ur) .el-practice__heading { font-size: var(--el-text-urdu-body-size); line-height: var(--el-text-urdu-body-line); }");
    expect(v2css).not.toMatch(/:lang\(ur\) \.el-practice__done > \.el-practice__part/);
    noScore();
    fireEvent.click(screen.getByRole("button", { name: "Practice these 2 again" }));
    expect(a.onPracticeAgain).toHaveBeenCalledWith([{ q: "Why this company?", answer: "", type: "prepared" }, { q: "Your weakness?", answer: "", type: "likely" }]);
    fireEvent.click(screen.getByRole("button", { name: "Start the call" }));
    expect(a.onStartCall).toHaveBeenCalledTimes(1);
    expect(await screen.findByText("Call Assistant will start when your call starts.")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Start the call" })).toBeDisabled();
    expect(a.onHide, "the card stays until Close").not.toHaveBeenCalled();
    // One word for leaving the end, under it and on the ×: Close (End practice is for a practice still running).
    expect(screen.queryByRole("button", { name: "Done" })).toBeNull();
    expect(screen.queryByRole("button", { name: "End practice" })).toBeNull();
    expect(screen.getAllByRole("button", { name: "Close" })).toHaveLength(2);
    fireEvent.click(within(foot()).getByRole("button", { name: "Close" }));
    expect(a.onHide).toHaveBeenCalledTimes(1);
    // This practice's rate is kept for the next one's "last time".
    expect(JSON.parse(localStorage.getItem("echoledger-practice-fillers")!)).toEqual({ pr1: 10 });
  });

  it("an end longer than the card shows where it is cut: a hairline over the buttons while more is below, under the bar once scrolled", () => {
    const sizes = { scrollHeight: 600, clientHeight: 300 };
    for (const name of ["scrollHeight", "clientHeight"] as const) {
      Object.defineProperty(HTMLElement.prototype, name, { configurable: true, get(this: HTMLElement) { return this.classList.contains("el-assist__scroll") ? sizes[name] : 0; } });
    }
    try {
      const state = play([STARTED, READY, question(1, "Tell me about yourself."), { type: "practice_done", asked: 1 }, { type: "ended", reason: "practice_done" } as AssistMessage]);
      render(<PracticeCard state={state} muted={false} actions={actions()} />);
      const scroll = screen.getByTestId("practice-done").closest(".el-assist__scroll") as HTMLElement;
      expect(scroll).toHaveClass("el-practice__scroll--below");
      expect(scroll).not.toHaveClass("el-practice__scroll--above");
      act(() => {
        scroll.scrollTop = 300;
        fireEvent.scroll(scroll);
      });
      expect(scroll).toHaveClass("el-practice__scroll--above");
      expect(scroll).not.toHaveClass("el-practice__scroll--below");
    } finally {
      for (const name of ["scrollHeight", "clientHeight"] as const) delete (HTMLElement.prototype as Partial<Record<typeof name, number>>)[name];
    }
  });

  it("a client meeting rehearses its opening first, then asks the client's questions at the level chosen", () => {
    const a = actions();
    const client = { ...STARTED, meeting_type: "existing_client", opening: "Hi everyone, a quick update on the order portal." } as AssistMessage;
    const state = play([client, { ...READY, meeting_type: "existing_client" } as AssistMessage]);
    const { rerender } = render(<PracticeCard state={state} muted={false} actions={a} />);
    fireEvent.click(screen.getByRole("button", { name: "Start practice" }));
    expect(a.onBegin, "not before the opening").not.toHaveBeenCalled();
    const opening = screen.getByTestId("practice-opening");
    expect(opening).toHaveTextContent("Say your opening out loud, as you would start the meeting.");
    expect(opening).not.toHaveTextContent("a quick update on the order portal");
    fireEvent.click(screen.getByRole("button", { name: "I'm done" }));
    expect(screen.getByTestId("practice-opening")).toHaveTextContent("Hi everyone, a quick update on the order portal.");
    fireEvent.click(screen.getByRole("button", { name: "Next: their questions" }));
    expect(a.onBegin).toHaveBeenCalledWith("gentle");
    rerender(<PracticeCard state={play([question(1, "When is the payment page live?")], state)} muted={false} actions={a} />);
    expect(screen.getByTestId("practice-question")).toHaveTextContent("The client asks:");
  });

  it("Explain names the practice's language: Roman Urdu or Arabic when the prep chose it", () => {
    for (const [language, words] of [[null, "Explain in Urdu"], ["urdu", "Explain in Urdu"], ["roman_urdu", "Explain in Roman Urdu"], ["arabic", "Explain in Arabic"]] as const) {
      const started = { ...STARTED, language_help: language } as AssistMessage;
      render(<PracticeCard state={play([started, READY, question(1, "Why sales?")])} muted={false} actions={actions()} />);
      expect(screen.getByRole("button", { name: words })).toBeInTheDocument();
      cleanup();
    }
  });

  it("the hint is the latest suggestion after the question; one from before it never counts", () => {
    const before = play([STARTED, READY, question(1, "Q1?"), hintStart("h1", "q-1"), token("h1", "Old hint."), end("h1")]);
    const next = play([question(2, "Q2?", { prepared: true })], before);
    expect(practiceHint(next)).toBeNull();
    expect(practiceHint(play([hintStart("h2", "q-2"), token("h2", "New hint.")], next))?.id).toBe("h2");
  });

  it("in Urdu: the card's words are Urdu, the question stays as asked", async () => {
    resetLanguageForTests(catalogue);
    try {
      await act(() => setLanguage("ur", { root: false }));
      render(<PracticeCard state={play([STARTED, READY, question(2, "Why sales?")])} muted={false} actions={actions()} />);
      expect(screen.getByRole("button", { name: "اشارہ دکھائیں" })).toBeInTheDocument();
      expect(screen.getByRole("button", { name: "پہلے اردو میں کہیں" })).toBeInTheDocument();
      expect(screen.getByRole("button", { name: "میرا جواب ہو گیا" })).toBeInTheDocument();
      expect(screen.getByText("انٹرویو لینے والا پوچھتا ہے:")).toBeInTheDocument();
      expect(stripIsolates(document.querySelector(".el-practice__count")?.textContent ?? "")).toBe("سوال 2 از 8");
      expect(screen.getByText("Why sales?")).toHaveAttribute("lang", "en");
      expect(document.body.textContent).not.toMatch(/\bAI\b/);
    } finally {
      resetLanguageForTests();
    }
  });
});

describe("in the assist window", () => {
  beforeEach(() => {
    respond("assist_state", null);
    respond("set_hit_regions", null);
    respond("assist_send", null);
    respond("assist_practice", null);
    respond("assist_practice_voice", null);
    respond("ui_flags", { ui_flags: { live_assist: true, "ui_v2.live": true } });
  });

  it("a relay that takes it gets the practice card: begin with the level, I'm done, Try again with no model call", async () => {
    render(<AssistApp />);
    await act(flushAsync);
    for (const m of [STARTED, READY]) await act(() => emitEvent("assist:message", m));
    fireEvent.click(await screen.findByRole("button", { name: "Start practice" }));
    await act(flushAsync);
    expect(callsOf("assist_practice")).toEqual([{ kind: "begin", questionId: null, level: "gentle" }]);
    await act(() => emitEvent("assist:message", question(1, "Tell me about yourself.")));
    await act(() => emitEvent("assist:message", mine("m-1", "I am Ayesha.")));
    fireEvent.click(screen.getByRole("button", { name: "I'm done" }));
    await act(flushAsync);
    expect(callsOf("assist_practice").at(-1)).toEqual({ kind: "answered", questionId: "pq-1", level: null });
    expect(screen.getByText("Looking at your answer…")).toBeInTheDocument();
    await act(() => emitEvent("assist:message", feedback()));
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await act(flushAsync);
    expect(callsOf("assist_practice").at(-1)).toEqual({ kind: "retry", questionId: "pq-1", level: null });
    // Try again is the relay's same question: nothing sent that asks a model.
    expect(callsOf("assist_send")).toEqual([]);
    // No hint is reported as shown before it is asked for.
    expect(callsOf("assist_shown")).toEqual([]);
  });

  it("Say it in Urdu first listens in Urdu; a Next question the app couldn't send may be pressed again", async () => {
    respond("assist_practice_language", null);
    render(<AssistApp />);
    await act(flushAsync);
    for (const m of [STARTED, READY, question(1, "Why sales?")]) await act(() => emitEvent("assist:message", m));
    fireEvent.click(await screen.findByRole("button", { name: "Say it in Urdu first" }));
    await act(flushAsync);
    expect(callsOf("assist_practice_language")).toEqual([{ urdu: true }]);
    await act(() => emitEvent("assist:message", mine("m-1", "مجھے لوگوں سے بات کرنا اچھا لگتا ہے")));
    await act(() => emitEvent("assist:message", { type: "practice_english", question_id: "pq-1", text: "I like talking to people." }));
    fireEvent.click(screen.getByRole("button", { name: "Try again in English" }));
    await act(() => emitEvent("assist:message", question(1, "Why sales?", { attempt: 2 })));
    await act(flushAsync);
    expect(callsOf("assist_practice_language")).toEqual([{ urdu: true }, { urdu: false }]);
    // The app's own failure while Next question waited: it may be pressed again.
    const asking = reduce(play([STARTED, READY, question(1, "Why sales?")]), { type: "practice_asked" });
    expect(reduce(asking, { type: "local_error", text: "Offline" })).toMatchObject({ practiceAsking: false, practiceStuck: true, practiceWaiting: null });
  });

  it("Practice these 2 again starts a practice of those two, with the start", async () => {
    respond("assist_start", { session_id: "as-q", auto_saved: false, mode: "fast", allowed_modes: ["fast"], seconds_left: null, practice: true });
    render(<AssistApp />);
    await act(flushAsync);
    for (const m of [STARTED, READY,
      question(1, "Why this company?", { prepared: true }), mine("m-1", "Good products."), feedback({ question_id: "pq-1", good: "Clear.", fillers: 1, words: 40 }),
      question(2, "Your weakness?"),
      { type: "practice_done", asked: 2 }, { type: "ended", reason: "practice_done" } as AssistMessage]) await act(() => emitEvent("assist:message", m));
    fireEvent.click(await screen.findByRole("button", { name: "Practice these 2 again" }));
    await act(flushAsync);
    expect(callsOf("assist_start")).toEqual([{ prepId: "pr1", mode: null, practice: true, clientRef: null,
      practiceFrom: { questions: [{ q: "Why this company?", answer: "", type: "prepared" }, { q: "Your weakness?", answer: "", type: "likely" }] } }]);
    expect(callsOf("assist_start_replacing"), "the practice had ended: nothing to end").toEqual([]);
  });

  it("a relay before it keeps the card's practice area", async () => {
    render(<AssistApp />);
    await act(flushAsync);
    for (const m of [STARTED, { ...READY, features: null } as AssistMessage, question(1, "Tell me about yourself.")]) await act(() => emitEvent("assist:message", m));
    expect(await screen.findByTestId("practice-question")).toHaveTextContent("Your turn · Question 1 of 8");
    expect(screen.queryByTestId("practice-card")).toBeNull();
  });
});

describe("the one entry every Practice button calls", () => {
  beforeEach(() => {
    respond("assist_start", { session_id: "as-q", auto_saved: false, mode: "fast", allowed_modes: ["fast"], seconds_left: null, practice: true });
    respond("assist_start_replacing", { session_id: "as-r", auto_saved: false, mode: "fast", allowed_modes: ["fast"], seconds_left: null, practice: true });
  });

  it("says with the start what the practice asks: a question to start from, the opening, or only the chosen questions", async () => {
    const chosen = [{ q: "Why this company?", answer: "", type: "prepared" }];
    await startPractice({ prepId: "pr1", question: 3 });
    await startPractice({ prepId: "pr1", opening: true });
    await startPractice({ prepId: "pr1", questions: chosen });
    await replacePractice("as-p", { prepId: "pr1", questions: chosen });
    expect(callsOf("assist_start")).toEqual([
      { prepId: "pr1", mode: null, practice: true, clientRef: null, practiceFrom: { question: 3 } },
      { prepId: "pr1", mode: null, practice: true, clientRef: null, practiceFrom: { opening: true } },
      { prepId: "pr1", mode: null, practice: true, clientRef: null, practiceFrom: { questions: chosen } },
    ]);
    expect(callsOf("assist_start_replacing")).toEqual([{ sessionId: "as-p", prepId: "pr1", mode: null, practice: true, clientRef: null, practiceFrom: { questions: chosen } }]);
    expect(practiceFrom({ prepId: "pr1", questions: [] }), "none chosen: from the beginning").toBeNull();
  });
});
