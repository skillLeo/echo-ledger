import { act, renderHook } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { FloatSize } from "./compactFloating";
import { IDLE_DIM_AFTER_MS } from "./compactFloating";
import { useFloatingFrame, type FloatingBridge } from "./useFloatingFrame";

/** A core that remembers its listeners, so a test can move the pointer and change the size. */
function fakeCore(saved: FloatSize | null = "S") {
  let pointer: (inside: boolean) => void = () => {};
  let sized: (size: FloatSize | null) => void = () => {};
  const unsubscribed = vi.fn();
  const bridge: FloatingBridge = {
    state: vi.fn(async () => ({ size: saved })),
    setSize: vi.fn(async () => {}),
    onPointer: vi.fn(async (l) => { pointer = l; return unsubscribed; }),
    onSize: vi.fn(async (l) => { sized = l; return unsubscribed; }),
  };
  return { bridge, unsubscribed, pointer: (v: boolean) => act(() => pointer(v)), sized: (v: FloatSize | null) => act(() => sized(v)) };
}

const settle = () => act(async () => { await Promise.resolve(); });

describe("useFloatingFrame", () => {
  beforeEach(() => vi.useFakeTimers());
  afterEach(() => vi.useRealTimers());

  it("starts at the size the core saved and follows the core's later changes", async () => {
    const core = fakeCore("L");
    const { result } = renderHook(() => useFloatingFrame(core.bridge));
    await settle();
    expect(result.current.size).toBe("L");
    core.sized(null);
    expect(result.current.size).toBeNull();
    core.sized("M");
    expect(result.current.size).toBe("M");
  });

  it("shows the tab while the pointer is over the window, and dims 4 seconds after it left", async () => {
    const core = fakeCore();
    const { result } = renderHook(() => useFloatingFrame(core.bridge));
    await settle();
    core.pointer(true);
    expect(result.current).toMatchObject({ shown: true, dimmed: false });
    act(() => vi.advanceTimersByTime(IDLE_DIM_AFTER_MS * 2));
    expect(result.current.dimmed).toBe(false);
    core.pointer(false);
    expect(result.current.shown).toBe(false);
    act(() => vi.advanceTimersByTime(IDLE_DIM_AFTER_MS));
    expect(result.current.dimmed).toBe(true);
  });

  it("shows the tab while the keyboard is in the window, until focus leaves it", async () => {
    const core = fakeCore();
    const { result } = renderHook(() => useFloatingFrame(core.bridge));
    await settle();
    const root = document.createElement("div");
    const inner = document.createElement("button");
    root.append(inner);
    act(() => result.current.focusProps.onFocus());
    expect(result.current.shown).toBe(true);
    act(() => result.current.focusProps.onBlur({ currentTarget: root, relatedTarget: inner }));
    expect(result.current.shown).toBe(true);
    act(() => result.current.focusProps.onBlur({ currentTarget: root, relatedTarget: null }));
    expect(result.current.shown).toBe(false);
  });

  it("asks the core for a new size with the window's script, and keeps the old one when the core says no", async () => {
    const core = fakeCore("S");
    const { result } = renderHook(() => useFloatingFrame(core.bridge, { urdu: true }));
    await settle();
    act(() => result.current.setSize("M"));
    expect(result.current.size).toBe("M");
    expect(core.bridge.setSize).toHaveBeenLastCalledWith("M", true);
    act(() => result.current.setSize("M"));
    expect(core.bridge.setSize).toHaveBeenCalledTimes(1);
    vi.mocked(core.bridge.setSize).mockRejectedValueOnce(new Error("closed"));
    act(() => result.current.setSize("L"));
    await settle();
    expect(result.current.size).toBe("M");
  });

  it("tells the core again when the script changes at S or M, so Urdu lines get their height", async () => {
    const core = fakeCore("S");
    const { rerender } = renderHook(({ urdu }) => useFloatingFrame(core.bridge, { urdu }), { initialProps: { urdu: false } });
    await settle();
    expect(core.bridge.setSize).not.toHaveBeenCalled();
    rerender({ urdu: true });
    expect(core.bridge.setSize).toHaveBeenLastCalledWith("S", true);
    core.sized("L");
    rerender({ urdu: false });
    expect(core.bridge.setSize).toHaveBeenCalledTimes(1);
  });

  it("wakes a dimmed window for something new to read", async () => {
    const core = fakeCore();
    const { result, rerender } = renderHook(({ wake }) => useFloatingFrame(core.bridge, { wake }), { initialProps: { wake: 1 } });
    await settle();
    act(() => vi.advanceTimersByTime(IDLE_DIM_AFTER_MS));
    expect(result.current.dimmed).toBe(true);
    rerender({ wake: 2 });
    expect(result.current.dimmed).toBe(false);
  });

  it("subscribes once and lets go when the window closes", async () => {
    const core = fakeCore();
    const { rerender, unmount } = renderHook(() => useFloatingFrame({ ...core.bridge }));
    await settle();
    rerender();
    expect(core.bridge.onPointer).toHaveBeenCalledTimes(1);
    unmount();
    await settle();
    expect(core.unsubscribed).toHaveBeenCalledTimes(2);
  });
});
