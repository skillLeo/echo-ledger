// How far each upload is, apart from the lists (uploadsNow.ts): a percent alone changes no list, the time left is
// measured and never guessed, and a file that is through stays in sight until the list of recordings has it.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, renderHook } from "@testing-library/react";
import type { UploadItem } from "./ipc";
import { makeUploadItem } from "../test/fixtures";
import {
  dropUpload, landed, LANDING_MS, nextPace, noteUploads, resetUploadsNow, sameButPercent, secondsLeft, useLanding, useSending, useSessionUpload, useUploadNow, watchUploads, type Pace,
} from "./uploadsNow";

vi.mock("@tauri-apps/api/core", async () => (await import("../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../test/tauri")).eventModule);

const file = (id: string, state: UploadItem["state"], progress: number | null = null, more: Partial<UploadItem> = {}) =>
  makeUploadItem(id, { imported: true, sourceApp: "voice_note", state, progress, sessionId: `s-${id}`, ...more });

beforeEach(() => {
  vi.useFakeTimers();
  resetUploadsNow();
});
afterEach(() => {
  resetUploadsNow();
  vi.useRealTimers();
});

describe("the time left", () => {
  const pace = (over: Partial<Pace> = {}): Pace => ({ from: 10, since: 0, percent: 40, at: 60_000, steps: 3, ...over });

  it("is worked out from the speed measured here", () => {
    // 30 percent in a minute: the other 60 take two.
    expect(secondsLeft(pace())).toBe(120);
  });

  it("is not said before there is a measure: too little of the file, too short a time, or one part alone", () => {
    expect(secondsLeft(pace({ percent: 15 }))).toBeNull();
    expect(secondsLeft(pace({ at: 9_000 }))).toBeNull();
    expect(secondsLeft(pace({ steps: 1 }))).toBeNull();
  });

  it("is not said under a minute, nor once all of it is there", () => {
    expect(secondsLeft(pace({ percent: 90, at: 80_000 }))).toBeNull();
    expect(secondsLeft(pace({ percent: 100 }))).toBeNull();
  });

  it("measures afresh when a file starts again, and not at all without a percent", () => {
    const first = nextPace(null, 20, 1_000);
    expect(first).toEqual({ from: 20, since: 1_000, percent: 20, at: 1_000, steps: 0 });
    expect(nextPace(first, 25, 3_000)).toEqual({ from: 20, since: 1_000, percent: 25, at: 3_000, steps: 1 });
    expect(nextPace(first, 20, 9_000)).toBe(first);
    expect(nextPace(first, 5, 9_000)).toEqual({ from: 5, since: 9_000, percent: 5, at: 9_000, steps: 0 });
    expect(nextPace(first, null, 9_000)).toBeNull();
  });
});

describe("how far an upload is", () => {
  it("reaches only what shows it: its row, its recording on the server, and the status line", () => {
    const row = renderHook(() => useUploadNow("a"));
    const other = renderHook(() => useUploadNow("b"));
    const recording = renderHook(() => useSessionUpload("s-a"));
    const line = renderHook(() => useSending(false));
    act(() => noteUploads([file("a", "uploading", 10), file("b", "queued")]));
    const still = other.result.current;
    act(() => noteUploads([file("a", "uploading", 20), file("b", "queued")]));
    expect(row.result.current?.percent).toBe(20);
    expect(recording.result.current?.percent).toBe(20);
    expect(line.result.current).toEqual({ percent: 20, paused: false });
    expect(other.result.current, "the row of a file that waits is not drawn again").toBe(still);
    act(() => noteUploads([file("b", "queued")]));
    expect(row.result.current).toBeNull();
    expect(line.result.current).toEqual({ percent: null, paused: false });
  });

  it("the status line: the file that goes up, else one that is checked, else one that waits for an answer", () => {
    const line = renderHook(() => useSending(false));
    const stopped = { lastError: "The server is busy." };
    act(() => noteUploads([file("a", "queued", 42, stopped), file("b", "verifying", 100), file("c", "uploading", 7)]));
    expect(line.result.current).toEqual({ percent: 7, paused: false });
    act(() => noteUploads([file("a", "queued", 42, stopped), file("b", "verifying", 100)]));
    expect(line.result.current).toEqual({ percent: 100, paused: false });
    act(() => noteUploads([file("a", "queued", 42, stopped), file("b", "queued")]));
    const paused = line.result.current;
    expect(paused).toEqual({ percent: 42, paused: true });
    act(() => noteUploads([file("a", "queued", 42, stopped), file("b", "queued", null, { title: "Renamed" })]));
    expect(line.result.current, "nothing new for it, so it isn't drawn again").toBe(paused);
  });

  it("says the time left once it is measured, and takes it back when nothing comes any more", () => {
    const row = renderHook(() => useUploadNow("a"));
    act(() => noteUploads([file("a", "uploading", 10)], 0));
    act(() => noteUploads([file("a", "uploading", 20)], 20_000));
    expect(row.result.current?.left).toBeNull();
    act(() => noteUploads([file("a", "uploading", 30)], 40_000));
    expect(row.result.current?.left).toBe(140);
    act(() => void vi.advanceTimersByTime(59_000));
    expect(row.result.current?.left).toBe(140);
    act(() => void vi.advanceTimersByTime(2_000));
    expect(row.result.current).toMatchObject({ percent: 30, left: null });
  });

  it("another account's upload is none of this window's", () => {
    const recording = renderHook(() => useSessionUpload("s-a"));
    const line = renderHook(() => useSending(false));
    act(() => noteUploads([file("a", "uploading", 10, { heldFor: "sara@example.com" })]));
    expect(recording.result.current).toBeNull();
    expect(line.result.current).toEqual({ percent: null, paused: false });
  });
});

describe("a percent alone changes no list", () => {
  const queue = [file("a", "uploading", 10), file("b", "queued")];
  it("the same files in the same states are the same list", () => {
    expect(sameButPercent(queue, [file("a", "uploading", 90), file("b", "queued")])).toBe(true);
  });
  it("a file more or less, another state, a title, a reason or the recording's id are not", () => {
    expect(sameButPercent(queue, [queue[0]])).toBe(false);
    expect(sameButPercent(queue, [file("a", "verifying", 100), queue[1]])).toBe(false);
    expect(sameButPercent(queue, [queue[0], file("b", "queued", null, { title: "Board call" })])).toBe(false);
    expect(sameButPercent(queue, [queue[0], file("b", "queued", null, { lastError: "The server is busy." })])).toBe(false);
    expect(sameButPercent(queue, [queue[0], file("b", "queued", null, { sessionId: null })])).toBe(false);
  });
});

describe("a file that is through", () => {
  const through = () => renderHook(() => useLanding().map((u) => u.id));

  it("stays until the list of recordings has it", () => {
    const { result } = through();
    act(() => noteUploads([file("a", "uploading", 100), file("b", "queued")]));
    act(() => noteUploads([file("b", "uploading", null)]));
    expect(result.current).toEqual(["a"]);
    act(() => landed(new Set(["a"])));
    expect(result.current).toEqual([]);
  });

  it("goes by itself when the list never gets it", () => {
    const { result } = through();
    act(() => noteUploads([file("a", "verifying", 100)]));
    act(() => noteUploads([]));
    expect(result.current).toEqual(["a"]);
    act(() => void vi.advanceTimersByTime(LANDING_MS));
    expect(result.current).toEqual([]);
  });

  it("is none when nobody looked meanwhile: what was noted is old", () => {
    const { result } = through();
    const unwatch = watchUploads();
    act(() => noteUploads([file("a", "verifying", 100)]));
    unwatch();
    act(() => noteUploads([]));
    expect(result.current).toEqual([]);
  });

  it("is none that failed, waits for space or for an answer, or is another account's, however much of it was sent", () => {
    const { result } = through();
    const why = { lastError: "The server could not verify this upload." };
    act(() => noteUploads([
      file("a", "failed", 100, why), file("b", "storage_full", 100), file("c", "queued", 100, why), file("d", "queued", 100), file("e", "uploading", 100, { heldFor: "sara@example.com" }),
      file("f", "verifying", 100, { heldFor: "sara@example.com" }),
    ]));
    act(() => noteUploads([]));
    expect(result.current).toEqual([]);
  });

  it("is forgotten with the last list that looks: the next sign-in may be another account's", () => {
    const { result } = through();
    const unwatch = watchUploads();
    act(() => noteUploads([file("a", "verifying", 100)]));
    act(() => noteUploads([]));
    expect(result.current).toEqual(["a"]);
    act(() => unwatch());
    expect(result.current).toEqual([]);
  });

  it("is not one that stopped on the way, one the server never had, one recorded here, or one the person took out", () => {
    const { result } = through();
    act(() => noteUploads([
      file("a", "uploading", 60), file("b", "uploading", 100, { sessionId: null }), file("c", "uploading", 100, { imported: false }), file("d", "uploading", 100),
    ]));
    act(() => void dropUpload("d"));
    act(() => noteUploads([]));
    expect(result.current).toEqual([]);
  });
});
