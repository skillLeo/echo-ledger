import { act, renderHook } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { after } from "../../../scripts/screens/madadPagesData";
import type { AfterData } from "./data";
import type { LearnedAnswer } from "./LearnedCards";
import { AFTER_EVERY_MS, AFTER_LATER_MS, useAfter, type AfterCore } from "./useAfter";

/** The answers here stand as the page shows them. */
type Core = AfterCore<AfterData>;
const read = (now: AfterData) => now;

beforeEach(() => { vi.useFakeTimers(); });
afterEach(() => { vi.useRealTimers(); });
const wait = (ms = 0) => act(() => vi.advanceTimersByTimeAsync(ms));
const page = (core: Partial<Core>) => renderHook(() => useAfter("a", { load: async () => after("en", "agreed"), answer: async () => undefined, read, ...core }));

describe("the page after a call", () => {
  it("looks again until the call is read, and then no more", async () => {
    const load = vi.fn<Core["load"]>().mockResolvedValue(after("en", "reading"));
    const { result } = page({ load });
    expect(result.current.data).toBeNull();
    await wait();
    expect(result.current.data?.reading).toBe(true);
    load.mockResolvedValue(after("en", "agreed"));
    await wait(AFTER_EVERY_MS - 1);
    expect(load).toHaveBeenCalledTimes(1);
    await wait(1);
    expect([load.mock.calls.length, result.current.data?.steps.length]).toEqual([2, 3]);
    await wait(10 * AFTER_EVERY_MS);
    expect(load).toHaveBeenCalledTimes(2);
  });

  it("keeps what is there when a look fails, and looks again", async () => {
    const half = { ...after("en", "agreed"), reading: true };
    const load = vi.fn<Core["load"]>().mockResolvedValueOnce(half).mockRejectedValueOnce(new Error("offline")).mockResolvedValue(after("en", "agreed"));
    const { result } = page({ load });
    await wait();
    await wait(AFTER_EVERY_MS);
    expect([load.mock.calls.length, result.current.data?.learned.length]).toEqual([2, 3]);
    await wait(AFTER_EVERY_MS);
    expect([load.mock.calls.length, result.current.data?.reading]).toEqual([3, false]);
  });

  it("asks nothing more once the window is closed", async () => {
    const load = vi.fn<Core["load"]>().mockResolvedValue(after("en", "reading"));
    const { unmount } = page({ load });
    await wait();
    unmount();
    await wait(5 * AFTER_EVERY_MS);
    expect(load).toHaveBeenCalledTimes(1);
  });

  it("shows an answer at once, and a new look does not take it back", async () => {
    let done = () => {};
    const answer = vi.fn((_id: string, _answer: LearnedAnswer) => new Promise<void>((ok) => { done = ok; }));
    const { result } = page({ load: async () => ({ ...after("en", "agreed"), reading: true }), answer });
    await wait();
    act(() => { void result.current.onAnswer("l0", { answer: "fix", text: "40% before the work starts" }); });
    const shown = () => result.current.data!.learned.map(({ text, answer: says, failed }) => [text, says, failed]);
    const fixed = ["40% before the work starts", "fixed", undefined];
    expect([answer.mock.calls, shown()[0], shown()[1][1]]).toEqual([[["l0", { answer: "fix", text: "40% before the work starts" }]], fixed, undefined]);
    done();
    await wait(AFTER_EVERY_MS);
    expect(shown()[0]).toEqual(fixed);
  });

  it("an answer that did not arrive is asked for again, with what was typed", async () => {
    const answer = vi.fn<Core["answer"]>().mockRejectedValueOnce(new Error("offline")).mockResolvedValue(undefined);
    const { result } = page({ answer });
    await wait();
    const first = () => result.current.data!.learned[0];
    const before = first().text;
    await act(() => result.current.onAnswer("l0", { answer: "fix", text: "40%" }));
    expect([first().text, first().answer, first().failed]).toEqual([before, undefined, { typed: "40%" }]);
    await act(() => result.current.onAnswer("l0", { answer: "right" }));
    expect([first().text, first().answer, first().failed]).toEqual([before, "right", undefined]);
  });

  it("shows what the server has when a correction arrived after all, but keeps the words that it refused", async () => {
    const page_ = { ...after("en", "agreed"), reading: true };
    const load = vi.fn<Core["load"]>().mockResolvedValue(page_);
    const answer = vi.fn<Core["answer"]>().mockRejectedValueOnce(new Error("offline")).mockRejectedValueOnce({ code: "fix_needs_value" });
    const { result } = page({ load, answer });
    await wait();
    await act(() => result.current.onAnswer("l0", { answer: "fix", text: "40%" }));
    await act(() => result.current.onAnswer("l1", { answer: "fix", text: "soon" }));
    load.mockResolvedValue({ ...page_, learned: page_.learned.map((one, n) => (n > 1 ? one : { ...one, text: "40% before the work starts", answer: "fixed" as const, now: `n${n}` })) });
    await wait(AFTER_EVERY_MS);
    expect(result.current.data!.learned.slice(0, 2).map(({ text, answer: says, failed }) => [text, says, failed])).toEqual([
      ["40% before the work starts", "fixed", undefined],
      ["40% before the work starts", undefined, { typed: "soon", why: "value" }],
    ]);
  });

  it("says what is missing in a correction, and shows the value as the server has read it", async () => {
    const page_ = after("en", "agreed");
    const load = vi.fn<Core["load"]>().mockResolvedValue(page_);
    const answer = vi.fn<Core["answer"]>().mockRejectedValueOnce({ code: "fix_needs_value" }).mockRejectedValueOnce({ code: "fix_needs_day" }).mockResolvedValue(undefined);
    const { result } = page({ load, answer });
    await wait();
    const first = () => result.current.data!.learned[0];
    const fix = (text: string) => act(() => result.current.onAnswer("l0", { answer: "fix", text }));
    await fix("about 4,500");
    expect(first().failed).toEqual({ typed: "about 4,500", why: "value" });
    await fix("soon");
    expect(first().failed).toEqual({ typed: "soon", why: "day" });
    expect(load).toHaveBeenCalledTimes(1);
    load.mockResolvedValue({ ...page_, learned: page_.learned.map((one, n) => (n ? one : { ...one, text: "4,500 SAR", answer: "fixed" as const })) });
    await fix("4,500");
    await wait();
    expect([load.mock.calls.length, first().text, first().answer, first().failed]).toEqual([2, "4,500 SAR", "fixed", undefined]);
  });

  it("looks again when the fact was changed somewhere else meanwhile", async () => {
    const page_ = after("en", "agreed");
    const load = vi.fn<Core["load"]>().mockResolvedValueOnce(page_).mockResolvedValue({ ...page_, learned: page_.learned.slice(1) });
    const { result } = page({ load, answer: async () => { throw { code: "fact_changed" }; } });
    await wait();
    await act(() => result.current.onAnswer("l0", { answer: "right" }));
    await wait();
    expect([load.mock.calls.length, result.current.data!.learned.map(({ id }) => id)]).toEqual([2, page_.learned.slice(1).map(({ id }) => id)]);
  });

  it("starts new for the next call, and takes nothing from the call before", async () => {
    const one = { ...after("en", "agreed"), reading: true };
    const two = { ...after("en", "agreed"), them: { name: "Sara" } };
    let late = (_page: typeof one) => {};
    let failed = (_error: unknown) => {};
    const first = { read, load: vi.fn<Core["load"]>().mockResolvedValueOnce(one).mockImplementation(() => new Promise((ok) => { late = ok; })), answer: () => new Promise<void>((_ok, no) => { failed = no; }) };
    const second = { read, load: vi.fn<Core["load"]>().mockResolvedValue(two), answer: async () => undefined };
    const { result, rerender } = renderHook(({ call, core }: { call: string; core: Core }) => useAfter(call, core), { initialProps: { call: "a", core: first } });
    await wait();
    act(() => { void result.current.onAnswer("l0", { answer: "right" }); });
    expect(result.current.data?.learned[0].answer).toBe("right");
    await wait(AFTER_EVERY_MS);
    expect(first.load).toHaveBeenCalledTimes(2);
    rerender({ call: "b", core: second });
    expect(result.current.data).toBeNull();
    await wait();
    // Both of the first call come back only now: what it holds, and that its answer did not arrive.
    late(one);
    failed(new Error("offline"));
    await wait(5 * AFTER_EVERY_MS);
    const { them, learned } = result.current.data!;
    expect([them?.name, learned[0].answer, learned[0].failed, first.load.mock.calls.length, second.load.mock.calls.length]).toEqual(["Sara", undefined, undefined, 2, 1]);
  });

  it.each([{ status: 404 }, { status: 403 }, { code: "not_found" }, { code: "not_allowed" }])("stops at a call that is gone or not for this person (%o), and says so", async (error) => {
    const load = vi.fn<Core["load"]>().mockResolvedValueOnce(after("en", "reading")).mockRejectedValue(error);
    const { result } = page({ load });
    await wait();
    expect(result.current.gone).toBe(false);
    await wait(60 * 60_000);
    expect([load.mock.calls.length, result.current.data, result.current.gone]).toEqual([2, null, true]);
  });

  it("asks less often when the reading takes long or nobody answers", async () => {
    const load = vi.fn<Core["load"]>().mockRejectedValue(new Error("offline"));
    const { result } = page({ load });
    await wait(60 * 60_000);
    expect(load.mock.calls.length).toBeLessThan(80);
    expect(result.current.gone).toBe(false);
    load.mockResolvedValue(after("en", "agreed"));
    await wait(AFTER_LATER_MS);
    expect(result.current.data?.reading).toBe(false);
  });

  it("asks for the page again after each answer: an answered promise leaves the other lists", async () => {
    const page_ = after("en", "agreed");
    for (const answer of ["right", "not_important"] as const) {
      const load = vi.fn<Core["load"]>().mockResolvedValueOnce(page_).mockResolvedValue({ ...page_, open: [] });
      const { result } = page({ load });
      await wait();
      expect(result.current.data!.open).not.toEqual([]);
      await act(() => result.current.onAnswer("l0", { answer }));
      await wait();
      expect([load.mock.calls.length, result.current.data!.open, result.current.data!.learned[0].answer]).toEqual([2, [], answer]);
    }
  });
});
