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
    const { result, unmount } = renderHook(() => useGoal(kept));
    await pass();
    expect(result.current.goal).toBe("A signed offer");
    unmount();
    await pass(GOAL_PAUSE_MS);
    expect(kept.write).not.toHaveBeenCalled();
  });

  it("writes once when the typing pauses, not at each letter, and an empty field takes it back", async () => {
    const kept = core();
    const { result } = renderHook(() => useGoal(kept));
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
      const { goal, onGoal, keep } = useGoal(kept);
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
    const { result } = renderHook(() => useGoal(late));
    act(() => result.current.onGoal("The new one"));
    await act(async () => answer("The old one"));
    expect(result.current.goal).toBe("The new one");
    await pass(GOAL_PAUSE_MS);
    expect(written(late)).toEqual(["The new one"]);
    const never = { ...core(), read: () => Promise.reject(new Error("no core")) };
    const { result: other } = renderHook(() => useGoal(never));
    await pass();
    expect(other.current.goal).toBe("");
  });

  it("an emptied field takes back what stood there, also when the core said late what that was", async () => {
    for (const first of ["", "The new one"]) {
      let answer = (_text: string) => {};
      const late = { ...core(), read: () => new Promise<string>((done) => { answer = done; }) };
      const { result } = renderHook(() => useGoal(late));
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
    renderHook(() => useGoal(late)).unmount();
    await pass(GOAL_PAUSE_MS);
    expect(late.write).not.toHaveBeenCalled();
  });

  it("tries again when a text could not be kept", async () => {
    const kept = core();
    kept.write.mockRejectedValueOnce(new Error("disk full"));
    const { result } = renderHook(() => useGoal(kept));
    await pass();
    act(() => result.current.onGoal("A discount"));
    await pass(GOAL_PAUSE_MS);
    await act(() => result.current.keep());
    expect(written(kept)).toEqual(["A discount", "A discount"]);
    await act(() => result.current.keep());
    expect(kept.write).toHaveBeenCalledTimes(2);
  });
});
