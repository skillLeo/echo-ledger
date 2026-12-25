import { act, renderHook } from "@testing-library/react";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { beforeEach, describe, expect, it, vi } from "vitest";
import type { ReadOnlyFacts } from "../../lib/ipc";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { sayIt } from "./said";
import { useReadOnly } from "./useReadOnly";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const facts = (now: Partial<ReadOnlyFacts> = {}): ReadOnlyFacts => ({ moment: "off", run: 0, says: null, asks: false, back: false, untranslated: false, refused: false, yesAt: null, elapsedMs: 0, offered: true, ...now });
const asked = () => callsOf("read_only").map((a) => [a?.does, a?.run].filter((v) => v !== undefined));

async function open() {
  const hook = renderHook(() => useReadOnly());
  await flushAsync();
  return hook;
}

beforeEach(() => {
  resetTauriMock();
  respond("read_only", facts());
});

describe("read only, as the core tells it", () => {
  it("knows nothing before the core has answered, and nothing more when it never does", async () => {
    fail("read_only", "Only the call window can do that.");
    const { result } = await open();
    expect(result.current.facts).toBeNull();
    // Without an answer there is no question a yes could be to.
    await act(() => result.current.yes());
    expect(asked()).toEqual([["look"]]);
  });

  it("changes nothing on a press: only the core's answer or its news does", async () => {
    const { result } = await open();
    let answer: (now: ReadOnlyFacts) => void = () => {};
    respondWith("read_only", () => new Promise<ReadOnlyFacts>((done) => { answer = done; }));
    act(() => void result.current.choose());
    await flushAsync();
    expect(result.current.facts?.moment).toBe("off");
    await act(async () => answer(facts({ moment: "before", run: 4 })));
    expect(result.current.facts).toMatchObject({ moment: "before", run: 4 });
    await emitEvent("read-only:changed", facts({ moment: "live", run: 4, elapsedMs: 1200 }));
    expect(result.current.now).toEqual({ moment: "live", time: { ms: 1200, running: true }, back: false });
    await emitEvent("read-only:changed", facts({ moment: "paused", run: 4, elapsedMs: 5200 }));
    expect(result.current.now).toEqual({ moment: "paused", time: { ms: 5200, running: false }, back: false });
    await emitEvent("read-only:changed", facts({ says: "over", run: 4, elapsedMs: 5200 }));
    expect(result.current.now).toBeNull();
  });

  it("sends the yes with the number of the question that stood there", async () => {
    respond("read_only", facts({ moment: "before", run: 7 }));
    const { result } = await open();
    await act(() => result.current.yes());
    await flushAsync();
    expect(asked()).toEqual([["look"], ["yes", 7]]);
  });

  it("says why the core refused a press, and changes nothing", async () => {
    const { result } = await open();
    fail("read_only", "EchoLedger is locked.");
    await expect(result.current.choose()).rejects.toBe("EchoLedger is locked.");
    expect(result.current.facts).toEqual(facts());
  });

  it("does not let an old answer stand over newer news, and asks once more", async () => {
    const { result } = await open();
    let answer: (now: ReadOnlyFacts) => void = () => {};
    respondWith("read_only", () => new Promise<ReadOnlyFacts>((done) => { answer = done; }));
    act(() => void result.current.pause());
    await flushAsync();
    // The call ended while the answer to "pause" was on its way.
    await emitEvent("read-only:changed", facts({ says: "over" }));
    respond("read_only", facts({ says: "over" }));
    await act(async () => answer(facts({ moment: "paused", run: 1 })));
    await flushAsync();
    expect(result.current.facts).toMatchObject({ moment: "off", says: "over" });
    expect(asked()).toEqual([["look"], ["pause"], ["look"]]);
  });

  it("has a press for everything the core does, and the core's own names for it", async () => {
    const { result } = await open();
    const core = result.current;
    for (const press of [core.choose, core.yes, core.no, core.askAgain, core.pause, core.goOn, core.end, core.keepReading, core.stopAndRecord]) act(() => void press());
    const rust = (file: string) => readFileSync(join(process.cwd(), "src-tauri/src", file), "utf8");
    const names = (file: string, name: string) => [...(rust(file).match(new RegExp(`pub enum ${name} \\{([\\s\\S]*?)\\n\\}`))?.[1] ?? "").matchAll(/^ {4}([A-Z]\w+)/gm)].map(([, v]) => v.replace(/(?!^)[A-Z]/g, (c) => `_${c}`).toLowerCase());
    expect(asked().map(([does]) => does)).toEqual(names("read_only/app.rs", "Does"));
    // Every sentence the core can ask for stands in the window's words.
    const says = [...names("read_only/shown.rs", "Note"), ...names("read_only.rs", "Why")];
    expect(says.length).toBeGreaterThan(8);
    for (const why of says) expect(sayIt(why as Parameters<typeof sayIt>[0], "en")).toMatch(/\S \S/);
    const fields = [...(rust("read_only/shown.rs").match(/pub struct Facts \{([\s\S]*?)\n\}/)?.[1] ?? "").matchAll(/^ {4}pub (\w+):/gm)].map(([, v]) => v.replace(/_(\w)/g, (_, c: string) => c.toUpperCase()));
    expect(fields.sort()).toEqual(Object.keys(facts()).sort());
  });
});
