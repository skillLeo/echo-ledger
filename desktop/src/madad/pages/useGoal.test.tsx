import { act, fireEvent, render, renderHook, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { before } from "../../../scripts/screens/madadPagesData";
import { Before } from "./Before";
import { GOAL_PAUSE_MS, useGoal } from "./useGoal";

beforeEach(() => vi.useFakeTimers());
afterEach(() => vi.useRealTimers());
const pass = (ms = 0) => act(async () => { await vi.advanceTimersByTimeAsync(ms); });
const core = (kept = "") => ({ read: vi.fn(async () => kept), write: vi.fn(async (_goal: string): Promise<void> => {}) });
const written = (of: Pick<ReturnType<typeof core>, "write">) => of.write.mock.calls.map(([goal]) => goal);

describe("what our user wants from the call", () => {
  it("shows what the core kept, and writes nothing for it", async () => {
    const kept = core("A signed offer");
    const { result, unmount } = renderHook(() => useGoal("a", kept));
    await pass();
    expect(result.current.goal).toBe("A signed offer");
    unmount();
    await pass(GOAL_PAUSE_MS);
    expect(kept.write).not.toHaveBeenCalled();
  });

  it("writes once when the typing pauses, not at each letter, and an empty field takes it back", async () => {
    const kept = core();
    const { result } = renderHook(() => useGoal("a", kept));
    await pass();
    for (const text of ["P", "Pr", "Pri", "Price"]) { act(() => result.current.onGoal(text)); await pass(GOAL_PAUSE_MS - 1); }
    expect(kept.write).not.toHaveBeenCalled();
    await pass(1);
    expect(written(kept)).toEqual(["Price"]);
    act(() => result.current.onGoal(""));
    await pass(GOAL_PAUSE_MS);
    expect(written(kept)).toEqual(["Price", ""]);
  });

  it("writes at once when the field is left or the page goes, and before the call starts, each text once", async () => {
    const kept = core();
    function Page() {
      const { goal, onGoal, keep } = useGoal("a", kept);
      return <><Before lang="en" assistant="Madad" data={before("en", "ready")} goal={goal} onGoal={onGoal} onGoalLeft={() => void keep()} onCheck={() => {}} onPick={() => {}} onHear={null} /><button onClick={() => void keep()}>Go</button></>;
    }
    const { unmount } = render(<Page />);
    await pass();
    const field = screen.getByRole("textbox");
    fireEvent.change(field, { target: { value: "Agree on the price" } });
    fireEvent.blur(field);
    fireEvent.click(screen.getByRole("button", { name: "Go" }));
    await pass(GOAL_PAUSE_MS);
    expect(written(kept)).toEqual(["Agree on the price"]);
    fireEvent.change(field, { target: { value: "Agree on the date" } });
    unmount();
    await pass(GOAL_PAUSE_MS);
    expect(written(kept)).toEqual(["Agree on the price", "Agree on the date"]);
  });

  it("does not put back what stood there over what is being typed, also when the core answers late or never", async () => {
    let answer = (_text: string) => {};
    const late = { ...core(), read: () => new Promise<string>((done) => { answer = done; }) };
    const { result } = renderHook(() => useGoal("a", late));
    act(() => result.current.onGoal("The new one"));
    await act(async () => answer("The old one"));
    expect(result.current.goal).toBe("The new one");
    await pass(GOAL_PAUSE_MS);
    expect(written(late)).toEqual(["The new one"]);
    const never = { ...core(), read: () => Promise.reject(new Error("no core")) };
    const { result: other } = renderHook(() => useGoal("a", never));
    await pass();
    expect(other.current.goal).toBe("");
  });

  it("an emptied field takes back what stood there, also when the core said late what that was", async () => {
    for (const first of ["", "The new one"]) {
      let answer = (_text: string) => {};
      const late = { ...core(), read: () => new Promise<string>((done) => { answer = done; }) };
      const { result } = renderHook(() => useGoal("a", late));
      act(() => result.current.onGoal(first || "x"));
      if (first) await pass(GOAL_PAUSE_MS);
      await act(async () => answer("The old one"));
      act(() => result.current.onGoal(""));
      await pass(GOAL_PAUSE_MS);
      expect(written(late)).toEqual(first ? [first, ""] : [""]);
    }
  });

  it("a page that goes before the core has answered writes nothing over what it keeps", async () => {
    const late = { ...core(), read: () => new Promise<string>(() => {}) };
    renderHook(() => useGoal("a", late)).unmount();
    await pass(GOAL_PAUSE_MS);
    expect(late.write).not.toHaveBeenCalled();
  });

  it("tries again when a text could not be kept", async () => {
    const kept = core();
    kept.write.mockRejectedValueOnce(new Error("disk full"));
    const { result } = renderHook(() => useGoal("a", kept));
    await pass();
    act(() => result.current.onGoal("A discount"));
    await pass(GOAL_PAUSE_MS);
    await act(() => result.current.keep());
    expect(written(kept)).toEqual(["A discount", "A discount"]);
    await act(() => result.current.keep());
    expect(kept.write).toHaveBeenCalledTimes(2);
  });

  it("belongs to one call: the next field starts new, and what waits goes out through the core it was typed for", async () => {
    const [one, two] = [core(), core("From the second call")];
    const { result, rerender } = renderHook(({ call, of }: { call: string; of: ReturnType<typeof core> }) => useGoal(call, of), { initialProps: { call: "a", of: one } });
    await pass();
    act(() => result.current.onGoal("Never under 4,000"));
    rerender({ call: "b", of: two });
    expect(result.current.goal).toBe("");
    await pass(GOAL_PAUSE_MS);
    expect([result.current.goal, written(one), written(two)]).toEqual(["From the second call", ["Never under 4,000"], []]);
  });

  it("stays with a call that gets its id only now, and leaves the page without one again when that call is over", async () => {
    const kept = core();
    const { result, rerender } = renderHook(({ call }: { call: string | null }) => useGoal(call, kept), { initialProps: { call: null as string | null } });
    await pass();
    act(() => result.current.onGoal("Agree on the date"));
    rerender({ call: "a" });
    expect(result.current.goal).toBe("Agree on the date");
    await pass(GOAL_PAUSE_MS);
    expect([written(kept), kept.read.mock.calls.length]).toEqual([["Agree on the date"], 1]);
    rerender({ call: null });
    await pass();
    expect([result.current.goal, kept.read.mock.calls.length]).toEqual(["", 2]);
  });

  it("keep waits for a write that still runs, and the newest text is the last to arrive", async () => {
    const ends: (() => void)[] = [];
    const slow = { ...core(), write: vi.fn((_goal: string) => new Promise<void>((ok) => { ends.push(ok); })) };
    const { result } = renderHook(() => useGoal("a", slow));
    await pass();
    act(() => result.current.onGoal("Price"));
    void result.current.keep();
    act(() => result.current.onGoal("Price and date"));
    let through = false;
    void result.current.keep().then(() => { through = true; });
    await pass(GOAL_PAUSE_MS);
    expect([written(slow), through]).toEqual([["Price"], false]);
    ends[0]();
    await pass();
    expect([written(slow), through]).toEqual([["Price", "Price and date"], false]);
    ends[1]();
    await pass();
    expect([written(slow).length, through]).toEqual([2, true]);
  });
});
