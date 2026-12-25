import { act, cleanup, fireEvent, render, renderHook, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { callsOf, fail, flushAsync, resetTauriMock, respond, respondAll, respondWith } from "../../test/tauri";
import type { Proof } from "../store/events";
import type { StoredLine } from "../store/lineStore";
import { word } from "../words";
import { ASK_AGAIN_MS } from "./hear";
import { proofOfLine, ProofPanel, useHear } from ".";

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
afterEach(() => { cleanup(); vi.useRealTimers(); });

const hearing = (open: Proof | null, ahead?: readonly Proof[]) => {
  const onText = vi.fn();
  return { onText, ...renderHook(({ open: proof }: { open: Proof | null }) => useHear({ open: proof, ahead, onText }), { initialProps: { open } }) };
};

describe("what the core is asked", () => {
  it("only where it was said, never the words", async () => {
    hearing(old(1));
    hearing(now);
    await act(flushAsync);
    expect(callsOf("madad_hear_ready")).toEqual([
      { proof: { kind: "call", recording_id: "r_1", start_ms: 872_000, end_ms: 875_400, playable: true } },
      { proof: { kind: "this_call", said_by: "them", start_ms: 3000, end_ms: 5000 } },
    ]);
  });

  it("nothing about a rule, a document, or a recording without a sound (D-25)", async () => {
    for (const proof of silent) {
      const { result, onText } = hearing(proof, silent);
      expect(result.current.sound).toBeNull();
      await act(async () => { result.current.hear(proof); await flushAsync(); });
      expect(onText).toHaveBeenCalledExactlyOnceWith(proof);
    }
    expect([...callsOf("madad_hear_ready"), ...callsOf("madad_hear")]).toEqual([]);
  });

  it("an old recording is fetched when its card comes, once, and words of this call are not", async () => {
    const { rerender, onText } = hearing(null, [old(1), now, old(2)]);
    await act(flushAsync);
    rerender({ open: null });
    await act(flushAsync);
    expect(callsOf("madad_hear_ready").map(({ proof }) => (proof as { recording_id: string }).recording_id)).toEqual(["r_1", "r_2"]);
    expect(callsOf("madad_hear")).toEqual([]);
    expect(onText).not.toHaveBeenCalled();
  });
});

describe("the open proof", () => {
  const Panel = ({ proof }: { proof: Proof }) => {
    const { sound } = useHear({ open: proof, onText: () => {} });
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
    fireEvent.click(play());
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
    const { result } = hearing(now);
    await act(flushAsync);
    expect(result.current.sound?.levels).toEqual([0.5, 1]);
    await act(async () => { result.current.sound!.onPlay(); await flushAsync(); });
    act(() => { vi.advanceTimersByTime(1200); });
    expect(result.current.sound?.playing).toBe(1200);
    act(() => result.current.sound!.onStop());
    expect(result.current.sound?.playing).toBeNull();
    expect(callsOf("madad_hear_stop")).toHaveLength(1);
  });

  it("one that was stopped while it was fetched never starts", async () => {
    const fetching = later<typeof READY>();
    const { result, onText } = hearing(now);
    await act(flushAsync);
    respondWith("madad_hear_ready", () => fetching.promise);
    act(() => { result.current.hear(old(1)); result.current.sound!.onStop(); });
    await act(() => fetching.end(READY));
    expect(callsOf("madad_hear")).toEqual([]);
    expect(onText).not.toHaveBeenCalled();
  });

  it("the end of the first does not end the second", async () => {
    const [first, second] = [later<null>(), later<null>()];
    const { result } = hearing(now);
    await act(flushAsync);
    respondWith("madad_hear", () => first.promise);
    await act(async () => { result.current.hear(old(1)); await flushAsync(); });
    expect(result.current.sound?.playing).toBeNull();
    respondWith("madad_hear", () => second.promise);
    await act(async () => { result.current.hear(now); await flushAsync(); });
    await act(() => first.end(null));
    expect(result.current.sound?.playing).not.toBeNull();
    await act(() => second.end(null));
    expect(result.current.sound?.playing).toBeNull();
  });

  it("headphones pulled out in the middle: it opens as text and says why", async () => {
    respond("madad_hear", "headphones");
    const { result, onText } = hearing(old(1));
    await act(flushAsync);
    await act(async () => { result.current.hear(old(1)); await flushAsync(); });
    expect(onText).toHaveBeenCalledExactlyOnceWith(old(1));
    expect(result.current.sound).toMatchObject({ playing: null, cannot: "headphones" });
  });

  it("ends with the page", async () => {
    respondWith("madad_hear", () => new Promise(() => {}));
    const { result, unmount } = hearing(null);
    await act(async () => { result.current.hear(now); await flushAsync(); });
    unmount();
    expect(callsOf("madad_hear_stop")).toHaveLength(1);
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
