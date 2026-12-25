// @vitest-environment jsdom
import { cleanup, renderHook } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { callsOf, emitEvent, fail, flushAsync, listenerCount, resetTauriMock, respond } from "../../test/tauri";
import { useHearsOlder } from "./older";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

beforeEach(() => resetTauriMock());
afterEach(cleanup);

describe("whether older lines can be heard again", () => {
  it("is asked once, and changes with the core's word", async () => {
    respond("madad_hears_older", true);
    const { result } = renderHook(useHearsOlder);
    expect(result.current, "no, until the core has said it").toBe(false);
    await flushAsync();
    expect(result.current).toBe(true);
    await emitEvent("madad:older", false);
    expect(result.current).toBe(false);
    expect(callsOf("madad_hears_older")).toHaveLength(1);
    cleanup();
    await flushAsync();
    expect(listenerCount("madad:older")).toBe(0);
  });

  it("is no when the core has no answer", async () => {
    fail("madad_hears_older", "command madad_hears_older not found");
    const { result } = renderHook(useHearsOlder);
    await flushAsync();
    expect(result.current).toBe(false);
  });
});
