import { act, cleanup, fireEvent, render, renderHook, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { callsOf, fail, flushAsync, resetTauriMock, respond, respondAll, respondWith } from "../../test/tauri";
import type { Proof } from "../store/events";
import type { StoredLine } from "../store/lineStore";
import { word } from "../words";
import { ASK_AGAIN_MS } from "./hear";
import { hear, proofOfLine, ProofPanel, stopHearing, useAhead, useSound, useStopWith } from ".";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const old = (n: number, playable = true): Proof => ({
  kind: "call", recording_id: `r_${n}`, start_ms: 872_000, end_ms: 875_400, said_by: "them", quote: "Five thousand is fine.", quote_lang: "en",
  at: "2026-12-01T15:12:00+03:00", playable,
});
const now: Proof = { kind: "this_call", line_id: "them-188", start_ms: 3000, end_ms: 5000, said_by: "them", quote: "Four thousand.", quote_lang: "en" };
const rule: Proof = { kind: "rule", rule_id: "r", text: "Never under 4,500 riyals" };
const silent: Proof[] = [
  rule, old(1, false),
  { kind: "document", file_id: "f", name: "Quotation.pdf", quote: "Separate price.", quote_lang: "en" },
  { kind: "user", text: "You heard the yes", at: "2026-12-01T15:12:00+03:00", said_by: "them" },
];

/** One thing the core is still busy with. */
function later<T>() {
  let end!: (value: T) => void;
  const promise = new Promise<T>((done) => { end = done; });
  return { promise, end: async (value: T) => { end(value); await flushAsync(); } };
}
const READY = { cannot: null, levels: [0.5, 1] };

beforeEach(() => {
  vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout", "setInterval", "clearInterval", "Date"] });
  resetTauriMock();
  respondAll({ madad_hear_ready: READY, madad_hear: null, madad_hear_stop: undefined });
});
afterEach(async () => { cleanup(); await stopHearing(); vi.useRealTimers(); });

const CALL = "c_7f3k";
const opened = (open: Proof | null) => renderHook(({ proof, call }: { proof: Proof | null; call?: string }) => useSound(proof, call), { initialProps: { proof: open, call: CALL } });
const press = async (proof: Proof, onText?: (proof: Proof) => void) => act(async () => { void hear(proof, CALL, onText); await flushAsync(); });

describe("what the core is asked", () => {
  it("only where it was said and in which call, never the words", async () => {
    opened(old(1));
    opened(now);
    await act(flushAsync);
    expect(callsOf("madad_hear_ready")).toEqual([
      { proof: { kind: "call", recording_id: "r_1", start_ms: 872_000, end_ms: 875_400, playable: true } },
      { proof: { kind: "this_call", call: CALL, said_by: "them", start_ms: 3000, end_ms: 5000 } },
    ]);
  });

  it("nothing about a rule, a document, or a recording without a sound (D-25)", async () => {
    renderHook(() => useAhead(silent));
    for (const proof of silent) {
      const onText = vi.fn();
      expect(opened(proof).result.current).toBeNull();
      await press(proof, onText);
      expect(onText).toHaveBeenCalledExactlyOnceWith(proof);
    }
    expect([...callsOf("madad_hear_ready"), ...callsOf("madad_hear")]).toEqual([]);
  });

  it("nothing about words of a call that nobody named", async () => {
    const { result } = renderHook(() => useSound(now, undefined));
    await act(async () => { await hear(now, undefined); });
    expect(result.current).toBeNull();
    expect(callsOf("madad_hear_ready")).toEqual([]);
  });

  it("an old recording is fetched when its card comes, once, and words of this call are not", async () => {
    const { rerender } = renderHook(({ proofs }: { proofs: Proof[] }) => useAhead(proofs), { initialProps: { proofs: [old(1), now, old(2)] } });
    await act(flushAsync);
    rerender({ proofs: [old(2), old(1)] });
    await act(flushAsync);
    expect(callsOf("madad_hear_ready").map(({ proof }) => (proof as { recording_id: string }).recording_id)).toEqual(["r_1", "r_2"]);
    expect(callsOf("madad_hear")).toEqual([]);
  });
});

describe("the open proof", () => {
  const Panel = ({ proof }: { proof: Proof }) => {
    const sound = useSound(proof, CALL);
    return <ProofPanel proof={proof} lang="en" name="James" privacy="private" onClose={() => {}} sound={sound} now={Date.parse("2026-12-25T12:00:00+03:00")} />;
  };
  const play = () => screen.getByRole("button", { name: /Five thousand/ });

  it("says that it is coming until it is there, and then plays", async () => {
    const fetching = later<typeof READY>();
    respondWith("madad_hear_ready", () => fetching.promise);
    render(<Panel proof={old(1)} />);
    expect(play().getAttribute("aria-disabled")).toBe("true");
    expect(screen.getByText(word("side.coming", "en"))).toBeTruthy();
    fireEvent.click(play());
    expect(callsOf("madad_hear")).toEqual([]);

    await act(() => fetching.end(READY));
    expect(screen.queryByText(word("side.coming", "en"))).toBeNull();
    const plays = later<null>();
    respondWith("madad_hear", () => plays.promise);
    await act(async () => { fireEvent.click(play()); await flushAsync(); });
    expect(screen.getByRole("button", { name: word("side.stopSound", "en") })).toBeTruthy();
    await act(() => plays.end(null));
    expect(play()).toBeTruthy();
  });

  it.each([
    ["headphones", "side.noHeadphones"],
    ["computer", "side.textOnly"],
    ["no_sound", "side.noSound"],
    ["later", "side.coming"],
    ["off", "after.notYet"],
  ] as const)("%s: it is read, with the reason, and nothing plays", async (cannot, key) => {
    respond("madad_hear_ready", { cannot, levels: [] });
    render(<Panel proof={old(1)} />);
    await act(flushAsync);
    expect(screen.getByText(word(key, "en"))).toBeTruthy();
    expect(screen.getByText(/Five thousand is fine/)).toBeTruthy();
    // Without a sound there is no button at all.
    expect(screen.queryAllByRole("button", { name: /^Hear it/ })).toHaveLength(cannot === "no_sound" ? 0 : 1);
    if (cannot !== "no_sound") fireEvent.click(play());
    await act(flushAsync);
    expect(callsOf("madad_hear")).toEqual([]);
  });

  it("can be heard as soon as headphones are on", async () => {
    respond("madad_hear_ready", { cannot: "headphones", levels: [] });
    const { unmount } = render(<Panel proof={old(1)} />);
    await act(flushAsync);
    respond("madad_hear_ready", READY);
    await act(async () => { vi.advanceTimersByTime(ASK_AGAIN_MS); await flushAsync(); });
    expect(play().getAttribute("aria-disabled")).not.toBe("true");
    // It is there: nobody asks again, and not after it was closed either.
    const asked = callsOf("madad_hear_ready").length;
    await act(async () => { vi.advanceTimersByTime(10 * ASK_AGAIN_MS); await flushAsync(); });
    unmount();
    expect(callsOf("madad_hear_ready")).toHaveLength(asked);
  });

  it("without an answer of the core it is asked again, and is never called silent", async () => {
    fail("madad_hear_ready", "no answer");
    render(<Panel proof={old(1)} />);
    await act(flushAsync);
    expect(screen.getByText(word("side.coming", "en"))).toBeTruthy();
  });
});

describe("one at a time", () => {
  it("shows how far it is, and stops", async () => {
    respondWith("madad_hear", () => new Promise(() => {}));
    const { result } = opened(now);
    await act(flushAsync);
    expect(result.current?.levels).toEqual([0.5, 1]);
    await act(async () => { result.current!.onPlay(); await flushAsync(); });
    act(() => { vi.advanceTimersByTime(1200); });
    expect(result.current?.playing).toBe(1200);
    act(() => result.current!.onStop());
    expect(result.current?.playing).toBeNull();
    expect(callsOf("madad_hear_stop")).toHaveLength(1);
  });

  it("one that was stopped while it was fetched never starts", async () => {
    const fetching = later<typeof READY>();
    const onText = vi.fn();
    respondWith("madad_hear_ready", () => fetching.promise);
    await press(old(1), onText);
    await act(stopHearing);
    await act(() => fetching.end(READY));
    expect(callsOf("madad_hear")).toEqual([]);
    expect(onText).not.toHaveBeenCalled();
  });

  it("the end of the first does not end the second", async () => {
    const [first, second] = [later<null>(), later<null>()];
    const { result } = opened(now);
    await act(flushAsync);
    respondWith("madad_hear", () => first.promise);
    await press(old(1));
    expect(result.current?.playing).toBeNull();
    respondWith("madad_hear", () => second.promise);
    await press(now);
    await act(() => first.end(null));
    expect(result.current?.playing).not.toBeNull();
    await act(() => second.end(null));
    expect(result.current?.playing).toBeNull();
  });

  it("headphones pulled out in the middle: it opens as text and says why", async () => {
    respond("madad_hear", "headphones");
    const { result } = opened(old(1));
    const onText = vi.fn();
    await act(flushAsync);
    await press(old(1), onText);
    expect(onText).toHaveBeenCalledExactlyOnceWith(old(1));
    expect(result.current).toMatchObject({ playing: null, cannot: "headphones" });
  });

  it("the one before ends at the press, not when the next one is there", async () => {
    respondWith("madad_hear", () => new Promise(() => {}));
    await press(now);
    expect(callsOf("madad_hear_stop")).toEqual([]);
    respondWith("madad_hear_ready", () => new Promise(() => {}));
    await press(old(1));
    expect(callsOf("madad_hear_stop")).toHaveLength(1);
    // Nor does it go on under words that have no sound.
    respond("madad_hear_ready", READY);
    await press(now);
    await press(rule);
    expect(callsOf("madad_hear_stop")).toHaveLength(3);
  });

  it.each(["while it plays", "while it is fetched"])("ends when its proof is closed, with the call and with the window: %s", async (when) => {
    respondWith(when === "while it plays" ? "madad_hear" : "madad_hear_ready", () => new Promise(() => {}));
    const { rerender, unmount } = renderHook(({ proof, call }: { proof: Proof | null; call: string }) => useStopWith(proof, call), { initialProps: { proof: null as Proof | null, call: CALL } });
    const stops = () => callsOf("madad_hear_stop").length;
    await press(now);
    rerender({ proof: now, call: CALL });
    rerender({ proof: { ...now }, call: CALL });
    expect(stops()).toBe(0);
    rerender({ proof: null, call: CALL });
    expect(stops()).toBe(1);

    // Another one that is closed does not stop it.
    rerender({ proof: old(2), call: CALL });
    await press(now);
    rerender({ proof: null, call: CALL });
    expect(stops()).toBe(1);
    rerender({ proof: null, call: "c_next" });
    expect(stops()).toBe(2);
    await press(old(1));
    unmount();
    expect(stops()).toBe(3);
  });
});

describe("a device that only the person can name", () => {
  const ASKS = { cannot: "ask", levels: [], device: "External Headphones" };
  const answers = () => callsOf("madad_headset");
  /** The core once the person has said it. */
  const kept = (headset: boolean) => respondWith("madad_headset", () => { respond("madad_hear_ready", headset ? READY : { cannot: "headphones", levels: [] }); return undefined; });
  beforeEach(() => respond("madad_hear_ready", ASKS));

  it("is asked about where the sound would be, and nothing plays before the answer", async () => {
    const { result } = opened(old(1));
    await press(old(1));
    expect(result.current).toMatchObject({ playing: null, ask: { device: "External Headphones" } });
    act(() => { vi.advanceTimersByTime(10 * ASK_AGAIN_MS); });
    await act(flushAsync);
    expect([...callsOf("madad_hear"), ...answers()]).toEqual([]);
  });

  it("a headset: what was pressed plays at once, and the question is gone", async () => {
    kept(true);
    respondWith("madad_hear", () => new Promise(() => {}));
    const { result } = opened(old(1));
    await press(old(1));
    await act(async () => { result.current!.ask!.onAnswer(true); await flushAsync(); });
    expect(answers()).toEqual([{ device: "External Headphones", headset: true }]);
    expect(callsOf("madad_hear")).toHaveLength(1);
    expect(result.current).toMatchObject({ cannot: null, ask: null });
    expect(result.current?.playing).not.toBeNull();
  });

  it("a headset, but nobody pressed Hear it: it can be heard now, and does not start by itself", async () => {
    kept(true);
    // Another proof was wanted before this one was opened.
    await press(old(2));
    const { result } = opened(old(1));
    await act(flushAsync);
    await act(async () => { result.current!.ask!.onAnswer(true); await flushAsync(); });
    expect(result.current).toMatchObject({ cannot: null, ask: null, playing: null });
    expect(callsOf("madad_hear")).toEqual([]);
  });

  it("speakers: it is read, and nothing plays", async () => {
    kept(false);
    const { result } = opened(old(1));
    await press(old(1));
    await act(async () => { result.current!.ask!.onAnswer(false); await flushAsync(); });
    expect(answers()).toEqual([{ device: "External Headphones", headset: false }]);
    expect(result.current).toMatchObject({ cannot: "headphones", ask: null, playing: null });
    expect(callsOf("madad_hear")).toEqual([]);
  });

  it("an answer that was not kept leaves the question and says so, and one for a proof that was closed plays nothing", async () => {
    fail("madad_headset", "disk full");
    const { result } = opened(old(1));
    await press(old(1));
    await act(async () => { result.current!.ask!.onAnswer(true); await flushAsync(); });
    expect(result.current?.ask).toMatchObject({ device: "External Headphones", unkept: true });
    // The device is looked at again: it is still the same question.
    await act(async () => { vi.advanceTimersByTime(ASK_AGAIN_MS); await flushAsync(); });
    expect(result.current?.ask?.unkept).toBe(true);
    respond("madad_hear_ready", { ...ASKS, device: "Another one" });
    await act(async () => { vi.advanceTimersByTime(ASK_AGAIN_MS); await flushAsync(); });
    expect(result.current?.ask).toMatchObject({ device: "Another one", unkept: false });

    const saving = later<undefined>();
    respondWith("madad_headset", () => saving.promise);
    act(() => result.current!.ask!.onAnswer(true));
    await act(async () => { await stopHearing(); respond("madad_hear_ready", READY); await saving.end(undefined); });
    expect(callsOf("madad_hear")).toEqual([]);
  });

  it("another device in the middle: the new one is asked about by its own name", async () => {
    respond("madad_hear_ready", READY);
    respondWith("madad_hear", () => { respond("madad_hear_ready", ASKS); return "ask"; });
    const { result } = opened(old(1));
    const onText = vi.fn();
    await press(old(1), onText);
    expect(onText).toHaveBeenCalledExactlyOnceWith(old(1));
    expect(result.current).toMatchObject({ playing: null, ask: { device: "External Headphones" } });
  });
});

describe("hear it again", () => {
  const record = {
    id: "them-142", side: "them", n: 142, rev: 3, state: "ask", start_ms: 31_000, end_ms: 34_000, lang: "en", ears: 2,
    heard: { text: "I want 50%" }, shown: { text: "I want 50%", from: "ear1" }, facts: [{ id: "them-142/f1", sound: [32_000, 33_100] }],
  };
  const line = (more = {}) => ({ record: { ...record, ...more } }) as unknown as StoredLine;

  it("takes the words of the fact, else the whole line", () => {
    const whole = { kind: "this_call", line_id: "them-142", start_ms: 31_000, end_ms: 34_000, said_by: "them", quote: "I want 50%", quote_lang: "en" };
    expect(proofOfLine(line(), "them-142/f1")).toEqual({ ...whole, fact_id: "them-142/f1", start_ms: 32_000, end_ms: 33_100 });
    expect(proofOfLine(line())).toEqual(whole);
    expect(proofOfLine(line(), "them-142/f9")).toEqual(whole);
  });

  it("nothing while the line moves, or once it was taken back", () => {
    expect(proofOfLine(undefined)).toBeNull();
    expect(proofOfLine(line({ state: "moving" }))).toBeNull();
    expect(proofOfLine({ ...line(), gone: true })).toBeNull();
  });
});
