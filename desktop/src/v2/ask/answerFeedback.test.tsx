// What a person says about an AI answer (Google Play's AI content rule): Helpful, Not helpful and Report this answer on
// Ask's answers and on the Live Assist card's, sent through the core (`ai_feedback`, POST /api/v1/ai-feedback, mocked
// here) with the place, the choice and the answer's first 2 000 characters.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { callsOf, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { resetLanguageForTests, setLanguage } from "../../i18n";
import ur from "../../i18n/ur.json";
import { AskV2 } from "./AskV2";
import { AnswerFeedback, EXCERPT_MAX, NOTE_MAX, excerpt } from "./AnswerFeedback";
import { AssistCard } from "../assist/AssistCard";
import { EMPTY_CARD, cardReducer, type CardState } from "../assist/card";
import { FIXTURE_SESSION } from "../assist/fixture";
import type { AssistMessage } from "../assist/adapter";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const ANSWER = "Bilal agreed to 40% in advance and the balance against the bill of lading.";
const SENT = { surface: "ask", rating: null, reason: null, note: null, answerExcerpt: ANSWER };

beforeEach(() => {
  resetTauriMock();
  respond("ai_feedback", { id: "fb_1" });
});
afterEach(() => resetLanguageForTests());

async function askAndAnswer() {
  respond("client_ask", { data: { answer: ANSWER, citations: [] } });
  render(<AskV2 projects={[{ id: "c1", name: "Qureshi Textiles" }]} onOpenAt={vi.fn()} onOpenProject={vi.fn()} onLibrary={vi.fn()} />);
  fireEvent.change(screen.getByRole("textbox", { name: "Your question" }), { target: { value: "What did Bilal agree?" } });
  fireEvent.click(screen.getByRole("button", { name: "Ask" }));
  await act(flushAsync);
  return screen.getByRole("region", { name: "Answer" });
}

describe("on Ask's answer", () => {
  it("Helpful and Not helpful send the rating with the answer, and say thanks", async () => {
    const answer = await askAndAnswer();
    const rate = within(answer).getByRole("group", { name: "How was this answer?" });
    fireEvent.click(within(rate).getByRole("button", { name: "Helpful" }));
    await act(flushAsync);
    expect(callsOf("ai_feedback")).toEqual([{ ...SENT, rating: "up" }]);
    expect(within(rate).getByRole("button", { name: "Helpful" })).toHaveAttribute("aria-pressed", "true");
    expect(within(rate).getByRole("status")).toHaveTextContent("Thanks for telling us.");
    // The same again sends nothing; the other one changes it.
    fireEvent.click(within(rate).getByRole("button", { name: "Helpful" }));
    fireEvent.click(within(rate).getByRole("button", { name: "Not helpful" }));
    await act(flushAsync);
    expect(callsOf("ai_feedback")).toEqual([{ ...SENT, rating: "up" }, { ...SENT, rating: "down" }]);
    expect(within(rate).getByRole("button", { name: "Not helpful" })).toHaveAttribute("aria-pressed", "true");
    expect(within(rate).getByRole("button", { name: "Helpful" })).toHaveAttribute("aria-pressed", "false");
  });

  it("Report this answer: a reason (Wrong, Harmful, Offensive, Other) and an optional note, then thanks", async () => {
    const answer = await askAndAnswer();
    fireEvent.click(within(answer).getByRole("button", { name: "Report this answer" }));
    const reasons = within(answer).getByRole("group", { name: "What's wrong with this answer?" });
    expect(within(reasons).getAllByRole("radio").map((r) => r.closest("label")!.textContent)).toEqual(["Wrong", "Harmful", "Offensive", "Other"]);
    const send = within(answer).getByRole("button", { name: "Send report" });
    expect(send).toBeDisabled();
    fireEvent.click(within(reasons).getByRole("radio", { name: "Harmful" }));
    const note = within(answer).getByRole("textbox", { name: "Add a note (optional)" });
    expect(note).toHaveAttribute("maxLength", String(NOTE_MAX));
    fireEvent.change(note, { target: { value: "  It told me to hide the invoice.  " } });
    fireEvent.click(send);
    await act(flushAsync);
    expect(callsOf("ai_feedback")).toEqual([{ ...SENT, reason: "harmful", note: "It told me to hide the invoice." }]);
    expect(within(answer).getByRole("status")).toHaveTextContent("Thanks. We'll look at this answer.");
    expect(within(answer).queryByRole("button", { name: "Report this answer" })).toBeNull();
    expect(within(answer).queryByRole("group", { name: "What's wrong with this answer?" })).toBeNull();
  });

  it("Cancel closes the report without sending; a report that can't be sent says so and keeps what was written", async () => {
    const answer = await askAndAnswer();
    fireEvent.click(within(answer).getByRole("button", { name: "Report this answer" }));
    fireEvent.click(within(answer).getByRole("radio", { name: "Wrong" }));
    fireEvent.click(within(answer).getByRole("button", { name: "Cancel" }));
    expect(within(answer).queryByRole("group", { name: "What's wrong with this answer?" })).toBeNull();
    expect(callsOf("ai_feedback")).toEqual([]);

    fail("ai_feedback", "Server returned 404");
    fireEvent.click(within(answer).getByRole("button", { name: "Report this answer" }));
    fireEvent.click(within(answer).getByRole("radio", { name: "Other" }));
    fireEvent.change(within(answer).getByRole("textbox", { name: "Add a note (optional)" }), { target: { value: "Made up a date" } });
    fireEvent.click(within(answer).getByRole("button", { name: "Send report" }));
    await act(flushAsync);
    expect(within(answer).getByRole("alert")).toHaveTextContent("Couldn't send. Try again.");
    expect(within(answer).getByRole("textbox", { name: "Add a note (optional)" })).toHaveValue("Made up a date");
    respond("ai_feedback", { id: "fb_2" });
    fireEvent.click(within(answer).getByRole("button", { name: "Send report" }));
    await act(flushAsync);
    expect(within(answer).getByRole("status")).toHaveTextContent("Thanks. We'll look at this answer.");
  });

  it("a rating that can't be sent is taken back and says so", async () => {
    fail("ai_feedback", "Network error: offline");
    const answer = await askAndAnswer();
    fireEvent.click(within(answer).getByRole("button", { name: "Not helpful" }));
    await act(flushAsync);
    expect(within(answer).getByRole("button", { name: "Not helpful" })).toHaveAttribute("aria-pressed", "false");
    expect(within(answer).getByRole("alert")).toHaveTextContent("Couldn't send. Try again.");
  });

  it("sends the answer's first 2 000 characters at most, in whole letters", () => {
    const long = "ب".repeat(EXCERPT_MAX + 30);
    expect(Array.from(excerpt(long))).toHaveLength(EXCERPT_MAX);
    respondWith("ai_feedback", () => ({ id: "x" }));
    render(<AnswerFeedback surface="ask" answer={`  ${long}`} />);
    fireEvent.click(screen.getByRole("button", { name: "Helpful" }));
    expect(Array.from(String(callsOf("ai_feedback")[0].answerExcerpt))).toHaveLength(EXCERPT_MAX);
  });

  it("the newest thumb wins: a choice made while one is sending stands, whatever the older one answers", async () => {
    const answers: { ok: (v: unknown) => void; no: (e: unknown) => void }[] = [];
    respondWith("ai_feedback", () => new Promise((ok, no) => answers.push({ ok, no })));
    render(<AnswerFeedback surface="ask" answer={ANSWER} />);
    fireEvent.click(screen.getByRole("button", { name: "Helpful" }));
    fireEvent.click(screen.getByRole("button", { name: "Not helpful" }));
    expect(callsOf("ai_feedback").map((c) => c.rating)).toEqual(["up", "down"]);
    expect(screen.getByRole("button", { name: "Not helpful" })).toHaveAttribute("aria-pressed", "true");
    await act(async () => answers[1].ok({ id: "b" }));
    await act(async () => answers[0].no(new Error("Network error")));
    expect(screen.getByRole("button", { name: "Not helpful" })).toHaveAttribute("aria-pressed", "true");
    expect(screen.queryByRole("alert"), "the older one's failure is not this choice's").toBeNull();
    expect(screen.getByRole("status")).toHaveTextContent("Thanks for telling us.");
  });

  it("each error shows with its own action: a thumb's beside the thumbs, a report's in the report; starting a report clears the thumb's", async () => {
    fail("ai_feedback", "Network error: offline");
    render(<AnswerFeedback surface="ask" answer={ANSWER} />);
    fireEvent.click(screen.getByRole("button", { name: "Not helpful" }));
    await act(flushAsync);
    expect(within(screen.getByRole("group", { name: "How was this answer?" })).getByRole("alert")).toHaveTextContent("Couldn't send. Try again.");
    fireEvent.click(screen.getByRole("button", { name: "Report this answer" }));
    expect(screen.queryByRole("alert"), "a new report starts clean").toBeNull();
    fireEvent.click(screen.getByRole("radio", { name: "Wrong" }));
    fireEvent.click(screen.getByRole("button", { name: "Send report" }));
    await act(flushAsync);
    expect(screen.getAllByRole("alert")).toHaveLength(1);
    expect(within(screen.getByRole("group", { name: "How was this answer?" })).queryByRole("alert")).toBeNull();
  });

  it("on the card too: a thumb's error goes once a report starts, and a report's shows once, in the report", async () => {
    fail("ai_feedback", "Network error: offline");
    render(<AnswerFeedback compact surface="live_assist" answer={ANSWER} />);
    fireEvent.click(screen.getByRole("button", { name: "Helpful" }));
    await act(flushAsync);
    expect(screen.getAllByRole("alert")).toHaveLength(1);
    fireEvent.click(screen.getByRole("button", { name: "Report this answer" }));
    expect(screen.queryByRole("alert")).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Wrong" }));
    await act(flushAsync);
    expect(within(screen.getByRole("group", { name: "Report this answer" })).getByRole("alert")).toHaveTextContent("Couldn't send. Try again.");
    expect(screen.getAllByRole("alert")).toHaveLength(1);
  });

  it("two answers' reports on one page keep their own reasons (each list has its own name)", () => {
    render(<><AnswerFeedback surface="ask" answer="One" /><AnswerFeedback surface="ask" answer="Two" /></>);
    for (const b of screen.getAllByRole("button", { name: "Report this answer" })) fireEvent.click(b);
    const groups = screen.getAllByRole("group", { name: "What's wrong with this answer?" });
    const names = groups.map((g) => within(g).getAllByRole("radio")[0].getAttribute("name"));
    expect(new Set(names).size).toBe(2);
    fireEvent.click(within(groups[0]).getByRole("radio", { name: "Wrong" }));
    fireEvent.click(within(groups[1]).getByRole("radio", { name: "Other" }));
    expect(within(groups[0]).getByRole("radio", { name: "Wrong" })).toBeChecked();
  });

  it("a report's thanks stays when a thumb still sending as the report went fails later", async () => {
    const thumbs: { no: (e: unknown) => void }[] = [];
    respondWith("ai_feedback", (args) => (args.rating ? new Promise((_, no) => thumbs.push({ no })) : { id: "r" }));
    render(<AnswerFeedback surface="ask" answer={ANSWER} />);
    fireEvent.click(screen.getByRole("button", { name: "Not helpful" }));
    fireEvent.click(screen.getByRole("button", { name: "Report this answer" }));
    fireEvent.click(screen.getByRole("radio", { name: "Wrong" }));
    fireEvent.click(screen.getByRole("button", { name: "Send report" }));
    await act(flushAsync);
    expect(screen.getByRole("status")).toHaveTextContent("Thanks. We'll look at this answer.");
    await act(async () => thumbs[0].no(new Error("Network error")));
    expect(screen.getByRole("status")).toHaveTextContent("Thanks. We'll look at this answer.");
  });

  it("an older thumb's late success never stands over a newer one the server already took", async () => {
    const replies: { ok: (v: unknown) => void; no: (e: unknown) => void }[] = [];
    respondWith("ai_feedback", () => new Promise((ok, no) => replies.push({ ok, no })));
    render(<AnswerFeedback surface="ask" answer={ANSWER} />);
    fireEvent.click(screen.getByRole("button", { name: "Helpful" }));
    fireEvent.click(screen.getByRole("button", { name: "Not helpful" }));
    await act(async () => replies[1].ok({ id: "down" }));
    await act(async () => replies[0].ok({ id: "up" }));
    // A third choice fails: the thumbs go back to what the server last took, Not helpful.
    fireEvent.click(screen.getByRole("button", { name: "Helpful" }));
    await act(async () => replies[2].no(new Error("Network error")));
    expect(screen.getByRole("button", { name: "Not helpful" })).toHaveAttribute("aria-pressed", "true");
    expect(screen.getByRole("button", { name: "Helpful" })).toHaveAttribute("aria-pressed", "false");
  });

  it("in English when asked (the classic Projects page is English), whatever the window's language", async () => {
    await act(() => setLanguage("ur", { root: false }));
    render(<AnswerFeedback surface="ask" answer={ANSWER} lang="en" />);
    expect(screen.getByRole("group", { name: "How was this answer?" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Report this answer" }));
    expect(screen.getByRole("group", { name: "What's wrong with this answer?" })).toBeInTheDocument();
    expect(screen.getByRole("radio", { name: "Harmful" })).toBeInTheDocument();
    expect(screen.getByRole("textbox", { name: "Add a note (optional)" })).toBeInTheDocument();
  });

  it("speaks Urdu in an Urdu window", async () => {
    await act(() => setLanguage("ur", { root: false }));
    render(<AnswerFeedback surface="ask" answer={ANSWER} />);
    expect(screen.getByRole("group", { name: ur["How was this answer?"] })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: ur["Helpful"] })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: ur["Not helpful"] })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: ur["Report this answer"] }));
    expect(screen.getByRole("group", { name: ur["What's wrong with this answer?"] })).toBeInTheDocument();
    for (const word of ["Wrong", "Harmful", "Offensive", "Other", "Add a note (optional)", "Send report"] as const) {
      expect(ur[word], word).toMatch(/[؀-ۿ]/);
    }
  });
});

const play = (messages: readonly AssistMessage[], from: CardState = EMPTY_CARD) => messages.reduce(cardReducer, from);
const actions = () => ({ onSend: vi.fn(), onMode: vi.fn(), onHint: vi.fn(), onThinking: vi.fn(), onMute: vi.fn(), onHide: vi.fn(), onCopyConsent: vi.fn(), onStartOffer: vi.fn(), onDismissOffer: vi.fn(), onEndAndStart: vi.fn(), onKeepRunning: vi.fn() });
const SUGGESTION = (FIXTURE_SESSION.filter((m) => m.type === "token" && m.suggestion_id === "s2") as { text: string }[]).map((m) => m.text).join("");

describe("on the Live Assist card", () => {
  it("a written suggestion has Helpful, Not helpful and Report; a report is one tap on its reason, with no note", async () => {
    render(<AssistCard state={play(FIXTURE_SESSION)} hint="outline" muted={false} actions={actions()} />);
    const card = screen.getByRole("region", { name: "Live Assist" });
    fireEvent.click(within(card).getByRole("button", { name: "Not helpful" }));
    await act(flushAsync);
    expect(callsOf("ai_feedback")).toEqual([{ surface: "live_assist", rating: "down", reason: null, note: null, answerExcerpt: SUGGESTION.trim() }]);
    const short = within(card).getByRole("button", { name: "Report this answer" });
    expect(short).toHaveTextContent(/^Report$/);
    expect(short).toHaveAttribute("title", "Report this answer");
    fireEvent.click(short);
    const report = within(card).getByRole("group", { name: "Report this answer" });
    expect(within(report).queryByRole("textbox")).toBeNull();
    expect(within(report).getAllByRole("button").map((b) => b.textContent)).toEqual(["Wrong", "Harmful", "Offensive", "Other", "Cancel"]);
    fireEvent.click(within(report).getByRole("button", { name: "Offensive" }));
    await act(flushAsync);
    expect(callsOf("ai_feedback")[1]).toEqual({ surface: "live_assist", rating: null, reason: "offensive", note: null, answerExcerpt: SUGGESTION.trim() });
    // The thanks is its own status line (the card's call lines keep another live region, empty here).
    expect(within(card).getByText("Thanks. We'll look at this answer.")).toHaveAttribute("role", "status");
  });

  it("in a practice session they are said about practice", async () => {
    const practice = play(FIXTURE_SESSION.map((m) => (m.type === "ready" ? { ...m, practice: true } : m)));
    expect(practice.practice).toBe(true);
    render(<AssistCard state={practice} hint="outline" muted={false} actions={actions()} />);
    fireEvent.click(screen.getByRole("button", { name: "Helpful" }));
    await act(flushAsync);
    expect(callsOf("ai_feedback")[0]).toMatchObject({ surface: "practice", rating: "up" });
  });

  it("sits outside the answer's live region, so screen readers don't read it out with each answer", () => {
    render(<AssistCard state={play(FIXTURE_SESSION)} hint="outline" muted={false} actions={actions()} />);
    const thumbs = screen.getByRole("button", { name: "Helpful" });
    expect(thumbs.closest("[aria-live]")).toBeNull();
    expect(screen.getByText(/Talk about the Qureshi Textiles/).closest("[aria-live]")).toHaveAttribute("aria-live", "polite");
  });

  it("nothing to rate while a suggestion is still being written", () => {
    const writing = play(FIXTURE_SESSION.filter((m) => !(m.type === "suggestion_end" && m.suggestion_id === "s2")));
    render(<AssistCard state={writing} hint="outline" muted={false} actions={actions()} />);
    expect(screen.queryByRole("button", { name: "Helpful" })).toBeNull();
    expect(screen.queryByRole("button", { name: "Report this answer" })).toBeNull();
  });
});
