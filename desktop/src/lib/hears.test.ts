import { act, renderHook } from "@testing-library/react";
import { beforeEach, expect, it, vi } from "vitest";
import { callsOf, fail, flushAsync, resetTauriMock, respond } from "../test/tauri";
import { useHears } from "./hears";

vi.mock("@tauri-apps/api/core", async () => (await import("../test/tauri")).coreModule);

beforeEach(resetTauriMock);

it("a device is only asked about where the app plays, and nobody asks the core without the call window", async () => {
  const hears = async (on: boolean) => {
    const { result } = renderHook(() => useHears(on));
    await act(flushAsync);
    return result.current;
  };
  expect([await hears(false), callsOf("madad_headsets")]).toEqual([false, []]);
  respond("madad_headsets", null);
  expect(await hears(true)).toBe(false);
  respond("madad_headsets", []);
  expect(await hears(true)).toBe(true);
  fail("madad_headsets", "no");
  expect(await hears(true)).toBe(false);
});
