// How far each upload is, apart from the lists (uploadsNow.ts): a percent alone changes no list, the time left is
// measured and never guessed, and a file that is through stays in sight until the list of recordings has it.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, renderHook } from "@testing-library/react";
import type { UploadItem } from "./ipc";
import { makeUploadItem } from "../test/fixtures";
import { importingDone, resetImporting } from "./importing";
import {
  dropUpload, landed, listCame, MISSING_MS, nextPace, noteUploads, resetUploadsNow, sameButPercent, secondsLeft, useLanding, useSending, useSessionUpload, useTakenOut, useUploadNow, watchUploads, type Pace,
} from "./uploadsNow";

vi.mock("@tauri-apps/api/core", async () => (await import("../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../test/tauri")).eventModule);

const file = (id: string, state: UploadItem["state"], progress: number | null = null, more: Partial<UploadItem> = {}) =>
  makeUploadItem(id, { imported: true, sourceApp: "voice_note", state, progress, sessionId: `s-${id}`, ...more });

beforeEach(() => {
  vi.useFakeTimers();
  window.localStorage.clear();
  resetImporting();
  resetUploadsNow();
});
afterEach(() => {
  resetUploadsNow();
  vi.useRealTimers();
});

describe("the time left", () => {
  /** An upload as the core tells it: each percent and when it came, in seconds. What is said after the last one. */
  const after = (...came: [percent: number, seconds: number][]) => secondsLeft(came.reduce<Pace | null>((pace, [percent, seconds]) => nextPace(pace, percent, seconds * 1000), null)!);
  /** Percents one by one from `from` to `to`, `every` seconds each, the first at `start`. */
  const steady = (from: number, to: number, every: number, start: number): [number, number][] => Array.from({ length: to - from + 1 }, (_, i) => [from + i, start + i * every]);
  const HOUR = 3600;

  it("is worked out from the speed measured here", () => {
    // 10 percent in 20 seconds: the other 60 take two minutes.
    expect(after([10, 0], [20, 20], [30, 40], [40, 60])).toBe(120);
  });

  it("is not said before there is a measure: too little of the file, too short a time, or one part alone", () => {
    expect(after([10, 0], [12, 20], [15, 50])).toBeNull();
    expect(after([10, 0], [20, 4], [30, 9])).toBeNull();
    expect(after([10, 0], [40, 60])).toBeNull();
  });

  it("is measured to its last seconds, and none are left once all of it is there", () => {
    expect(after([50, 0], [60, 20], [70, 40])).toBe(60);
    expect(after([75, 0], [85, 10], [95, 20])).toBe(5);
    expect(after([60, 0], [80, 60], [100, 120])).toBe(0);
  });

  it("is the newest parts' usual speed: one wave of the network changes little, a speed that stays is followed", () => {
    const even = steady(0, 30, 6, 0);
    expect(after(...even, ...steady(31, 36, 3, 30 * 6 + 3)), "six fast ones of thirty-six").toBe(64 * 6);
    expect(after(...even, ...steady(31, 75, 3, 30 * 6 + 3)), "the newest forty").toBe(25 * 3);
  });

  it("a sleep or a pause never counts: after the gap it is measured anew", () => {
    const night = steady(0, 50, 6, 0);
    const woken = 50 * 6 + HOUR;
    expect(after(...night)).toBe(50 * 6);
    expect(after(...night, [51, woken]), "nobody knows yet how fast it goes now").toBeNull();
    for (let p = 52; p <= 88; p++) {
      const left = after(...night, ...steady(51, p, 6, woken));
      if (left !== null) expect(left, `at ${p} percent`).toBe((100 - p) * 6);
    }
    expect(after(...night, ...steady(51, 61, 6, woken)), "said again once it is measured again").toBe(39 * 6);
  });

  it("nor a sleep in its first part, which there is nothing to compare with", () => {
    expect(after([0, 0], [10, HOUR], [20, HOUR + 20])).toBeNull();
    expect(after([0, 0], [10, HOUR], [20, HOUR + 20], [30, HOUR + 40])).toBe(140);
  });

  it("follows the speed of now: another network is measured anew, one slow part among others says nothing", () => {
    const fast = steady(0, 20, 2, 0);
    expect(after(...fast, [21, 60]), "twenty times slower: nothing is said").toBeNull();
    expect(after(...fast, ...steady(21, 31, 20, 60))).toBe(69 * 20);
    expect(after(...fast, [21, 45], ...steady(22, 24, 2, 47))).toBe(76 * 2);
  });

  it("a clock set back while it goes up is a gap too", () => {
    expect(after([10, 100], [20, 120], [30, 50], [40, 60])).toBeNull();
  });

  it("measures afresh when a file starts again, and not at all without a percent", () => {
    expect(after([40, 0], [60, 40], [5, 80], [10, 90])).toBeNull();
    expect(after([40, 0], [60, 40], [0, 80], [10, 100], [20, 120])).toBe(160);
    expect(nextPace(nextPace(null, 20, 1_000), null, 9_000)).toBeNull();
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
    expect(line.result.current).toEqual({ percent: 20, paused: false, why: null, apart: 0 });
    expect(other.result.current, "the row of a file that waits is not drawn again").toBe(still);
    act(() => noteUploads([file("b", "queued")]));
    expect(row.result.current).toBeNull();
    expect(line.result.current).toEqual({ percent: null, paused: false, why: null, apart: 0 });
  });

  it("a call has no percent and no time left: the core's number is of one of its files, and nobody here knows how many there are", () => {
    const recording = renderHook(() => useSessionUpload("s-c"));
    const line = renderHook(() => useSending(false));
    for (const [progress, at] of [[10, 0], [20, 20_000], [99, 180_000], [100, 190_000], [1, 200_000]]) {
      act(() => noteUploads([file("c", "uploading", progress, { imported: false })], at));
      expect(recording.result.current).toMatchObject({ percent: null, left: null });
      expect(line.result.current).toEqual({ percent: null, paused: false, why: null, apart: 0 });
    }
    act(() => noteUploads([file("c", "verifying", 100, { imported: false })], 210_000));
    expect(line.result.current, "all of them are there").toEqual({ percent: 100, paused: false, why: null, apart: 0 });
  });

  it("the status line: the file that goes up, else one that is checked, else one that waits for an answer", () => {
    const line = renderHook(() => useSending(false));
    const stopped = { lastError: "The server is busy." };
    act(() => noteUploads([file("a", "queued", 42, stopped), file("b", "verifying", 100), file("c", "uploading", 7)]));
    expect(line.result.current).toEqual({ percent: 7, paused: false, why: null, apart: 0 });
    act(() => noteUploads([file("a", "queued", 42, stopped), file("b", "verifying", 100)]));
    expect(line.result.current).toEqual({ percent: 100, paused: false, why: null, apart: 0 });
    act(() => noteUploads([file("a", "queued", 42, stopped), file("b", "queued")]));
    const paused = line.result.current;
    expect(paused).toEqual({ percent: 42, paused: true, why: "The server is busy.", apart: 0 });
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

  it("a time taken back stays away until it is measured again, whatever else changes in the queue", () => {
    const row = renderHook(() => useUploadNow("a"));
    const at = (percent: number, seconds: number, ...others: UploadItem[]) => act(() => noteUploads([file("a", "uploading", percent), ...others], seconds * 1000));
    at(10, 0);
    at(20, 20);
    at(30, 40);
    act(() => void vi.advanceTimersByTime(61_000));
    expect(row.result.current?.left).toBeNull();
    at(30, 600, file("b", "queued"));
    expect(row.result.current?.left, "another file came").toBeNull();
    at(40, 620, file("b", "queued"));
    expect(row.result.current?.left, "the part that took so long says nothing").toBeNull();
    at(50, 640, file("b", "queued"));
    at(60, 660, file("b", "queued"));
    expect(row.result.current?.left).toBe(80);
  });

  it("another file that comes doesn't keep an old time in sight", () => {
    const row = renderHook(() => useUploadNow("a"));
    act(() => noteUploads([file("a", "uploading", 10)], 0));
    act(() => noteUploads([file("a", "uploading", 20)], 20_000));
    act(() => noteUploads([file("a", "uploading", 30)], 40_000));
    act(() => void vi.advanceTimersByTime(50_000));
    act(() => noteUploads([file("a", "uploading", 30), file("b", "queued")], 90_000));
    act(() => void vi.advanceTimersByTime(11_000));
    expect(row.result.current?.left).toBeNull();
  });

  it("one that waited for an answer in between is measured anew", () => {
    const row = renderHook(() => useUploadNow("a"));
    for (const [percent, seconds] of [[10, 0], [20, 20], [30, 40]]) act(() => noteUploads([file("a", "uploading", percent)], seconds * 1000));
    expect(row.result.current?.left).toBe(140);
    act(() => noteUploads([file("a", "queued", 30, { lastError: "The server is busy." })], 50_000));
    expect(row.result.current?.left).toBeNull();
    act(() => noteUploads([file("a", "uploading", 30)], 300_000));
    act(() => noteUploads([file("a", "uploading", 40)], 320_000));
    expect(row.result.current?.left).toBeNull();
    act(() => noteUploads([file("a", "uploading", 50)], 340_000));
    expect(row.result.current?.left).toBe(100);
  });

  it("another account's upload is none of this window's", () => {
    const recording = renderHook(() => useSessionUpload("s-a"));
    const line = renderHook(() => useSending(false));
    act(() => noteUploads([file("a", "uploading", 10, { heldFor: "sara@example.com" })]));
    expect(recording.result.current).toBeNull();
    expect(line.result.current).toEqual({ percent: null, paused: false, why: null, apart: 0 });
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

  it("waits as long as it takes without internet, and goes only when the lists that come have been without it for an hour: it was deleted there", () => {
    const { result } = through();
    const later = (ms: number) => act(() => void vi.advanceTimersByTime(ms));
    act(() => noteUploads([file("a", "verifying", 100), file("b", "verifying", 100)]));
    act(() => noteUploads([]));
    later(24 * 3_600_000);
    act(() => listCame([]));
    later(MISSING_MS - 1);
    act(() => listCame([]));
    expect(result.current, "the core gives the list it had while the server is in maintenance").toEqual(["a", "b"]);
    act(() => listCame([{ id: "s-b", deleted: false }]));
    later(1);
    act(() => listCame([{ id: "s-a", deleted: true }]));
    expect(result.current, "b was there a moment ago").toEqual(["b"]);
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

  it("waits while another page is open, and is forgotten at a sign-out: the next sign-in may be another account's", () => {
    const { result } = through();
    const unwatch = watchUploads();
    act(() => noteUploads([file("a", "verifying", 100)]));
    act(() => noteUploads([]));
    act(() => unwatch());
    expect(result.current).toEqual(["a"]);
    act(() => resetUploadsNow());
    expect(result.current).toEqual([]);
  });

  it("is uploaded, whatever a list saved here says of it; one that is still here, was taken out or is a call isn't by that", () => {
    const at = (session: string) => renderHook(() => useSessionUpload(session)).result.current;
    act(() => noteUploads([file("a", "uploading", 100), file("b", "uploading", 100), file("c", "verifying", 100, { imported: false }), file("d", "uploading", 60)]));
    act(() => void dropUpload("b"));
    act(() => noteUploads([file("d", "uploading", 100)]));
    expect(at("s-a")).toMatchObject({ state: "sent", imported: true, percent: 100, left: null });
    expect([at("s-b"), at("s-c")]).toEqual([null, null]);
    expect(at("s-d")).toMatchObject({ state: "uploading" });
    act(() => resetUploadsNow());
    resetImporting();
    expect(at("s-a"), "after a restart too").toMatchObject({ state: "sent" });
    act(() => importingDone(["s-a"]));
    expect(at("s-a")).toBeNull();
  });

  it("is one the person wanted out too late, whichever came first, the queue without it or the core's refusal", () => {
    const { result } = through();
    const out = renderHook(() => [...useTakenOut()]);
    let back: (() => void)[] = [];
    act(() => noteUploads([file("a", "uploading", 99), file("b", "verifying", 100)]));
    act(() => void (back = [dropUpload("a"), dropUpload("b")]));
    expect(out.result.current).toEqual(["s-a", "s-b"]);
    act(() => noteUploads([file("a", "uploading", 100), file("b", "verifying", 100)]));
    act(back[0]);
    act(() => noteUploads([]));
    expect(result.current).toEqual(["a"]);
    act(back[1]);
    expect(result.current).toEqual(["a", "b"]);
    expect(out.result.current).toEqual([]);
  });

  it("isn't one that is out already: a second Cancel, refused since there is nothing more to take out, changes nothing", () => {
    const { result } = through();
    const out = renderHook(() => [...useTakenOut()]);
    act(() => noteUploads([file("a", "verifying", 100)]));
    act(() => void dropUpload("a"));
    act(() => noteUploads([]));
    act(() => dropUpload("a")());
    expect(result.current).toEqual([]);
    expect(out.result.current).toEqual(["s-a"]);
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
