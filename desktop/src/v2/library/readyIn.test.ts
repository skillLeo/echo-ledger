// "Ready in about 6 min" (readyIn.ts): the rest of the upload by its real speed, then what transcribing and improving take
// by the server's word and by the person's newest recordings. Not said while one of the numbers isn't known, rounded up,
// and what stands there changes once a minute at most and never goes up and down.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, renderHook } from "@testing-library/react";
import type { LibraryItem, UploadItem } from "../../lib/ipc";
import { resetTauriMock, respond } from "../../test/tauri";
import { makeItem, makeUploadItem } from "../../test/fixtures";
import { resetImporting } from "../../lib/importing";
import { nextPace, noteUploads, resetUploadsNow, secondsLeft, type Pace } from "../../lib/uploadsNow";
import { forgetTook, type Took } from "../../lib/took";
import { resetSyncClock, syncLibrary } from "./syncClock";
import { isLong, nextSaid, noteRecordings, resetReadyIn, secondsToReady, soonWords, useReadyIn, type Known, type Said } from "./readyIn";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

/** Nine seconds for the words of a minute of sound, six for its Roman Urdu. */
const TOOK: Took[] = [{ sound: 10, words: 90, views: 60 }];
const known = (over: Partial<Known>): Known => ({ step: "words", upload: null, sound: 10, eta: null, done: 0, since: 0, ...over });

describe("the seconds until it is ready", () => {
  const left = (over: Partial<Known>, took = TOOK) => secondsToReady(known(over), took);

  it("going up: what is left of the upload, and its words and its view after that", () => {
    expect(left({ step: "upload", upload: 120 })).toBe(120 + 90 + 60);
    expect(left({ step: "upload", upload: 0 }), "all of it is there").toBe(150);
    expect(left({ step: "upload", upload: 0, since: 20 })).toBe(130);
  });

  it("nothing while one of the numbers isn't known: the upload's speed, how long its sound is, or what others took", () => {
    expect(left({ step: "upload", upload: null })).toBeNull();
    expect(left({ step: "upload", upload: 120, sound: null })).toBeNull();
    expect(left({ step: "upload", upload: 120 }, [])).toBeNull();
    expect(left({ eta: 40 }, []), "the server knows its words, and nobody its view").toBeNull();
    expect(left({ step: "views" }, [{ sound: 10, words: 90, views: 0 }]), "nobody's view was ever written").toBeNull();
  });

  it("of an Urdu one nothing while only English ones were learned: nobody knows how long its Roman Urdu takes", () => {
    const english: Took[] = [{ sound: 10, words: 90, views: 0, plain: true }];
    expect(left({ since: 30 }, english)).toBeNull();
    expect(left({ step: "upload", upload: 120 }, english)).toBeNull();
    expect(left({ step: "views" }, english)).toBeNull();
    expect(left({ since: 30, plain: true }, english), "an English one has none").toBe(60);
    expect(left({ since: 30 }, [...english, ...TOOK]), "one that had it is enough").toBe(60 + 60);
    expect(isLong(known({ step: "views", ran: 9_000 }), english)).toBe(false);
  });

  it("being transcribed: the server's own time where it has one, else what others took; and its view after that", () => {
    expect(left({ eta: 200, since: 500 })).toBe(260);
    expect(left({ since: 30 })).toBe(60 + 60);
    expect(left({ done: 2 / 3, since: 10 }), "two of three parts, the last ten seconds ago").toBeCloseTo(30 - 10 + 60);
  });

  it("being improved: the lines that are left", () => {
    expect(left({ step: "views", done: 0.6, since: 4 })).toBeCloseTo(24 - 4);
  });

  it("over its time: soon for a minute, then nobody knows", () => {
    expect(left({ step: "views", since: 110 })).toBe(0);
    expect(left({ step: "views", since: 121 })).toBeNull();
    expect(left({ eta: -30 })).toBe(60);
    expect(left({ eta: -61 })).toBeNull();
  });
});

describe("what stands there", () => {
  /** What is said for what the numbers say, every five seconds. */
  const play = (seconds: readonly number[], every = 5) => {
    let said: Said | null = null;
    return seconds.map((s, i) => (said = nextSaid(said, s, i * every * 1000)).minutes);
  };
  const steady = (from: number, steps: number, every = 5) => Array.from({ length: steps }, (_, i) => from - i * every);
  const changes = (said: readonly number[]) => said.flatMap((m, i) => (i && m !== said[i - 1] ? [{ at: i * 5, by: m - said[i - 1] }] : []));

  it("is rounded up, and never less than a minute", () => {
    expect(play([301])).toEqual([6]);
    expect(play([300])).toEqual([5]);
    expect(play([0])).toEqual([1]);
  });

  it("counts down, one minute at a time", () => {
    const said = play(steady(355, 72));
    expect([...new Set(said)]).toEqual([6, 5, 4, 3, 2, 1]);
    expect(changes(said).every((c) => c.by === -1)).toBe(true);
  });

  it("stays through a slow part and a fast one: a number that the next moment takes back never stands there", () => {
    const noisy = steady(600, 60).map((s, i) => s * (i % 2 ? 1.6 : 0.8));
    const moved = changes(play(noisy));
    expect(moved.filter((c) => c.by > 0), "never up").toEqual([]);
    for (const [i, c] of moved.entries()) if (i) expect(c.at - moved[i - 1].at, "once a minute at most").toBeGreaterThanOrEqual(60);
  });

  it("goes up once it is clearly later, and stays there", () => {
    const said = play([...steady(300, 24), ...steady(900, 60)]);
    const up = changes(said).filter((c) => c.by > 0);
    expect(up).toHaveLength(1);
    expect(said.at(-1)).toBe(11);
  });

  it("over a restless network: sixty uploads, each with its own waves and slow parts; no number is ever taken back", () => {
    /** The same numbers each time, as a die would give them. */
    const die = (seed: number) => () => (seed = (seed * 1_664_525 + 1_013_904_223) % 4_294_967_296) / 4_294_967_296;
    for (let run = 1; run <= 60; run++) {
      const roll = die(run * 7919);
      const [parts, usual, sound] = [6 + Math.floor(roll() * 120), 3 + roll() * 17, 2 + roll() * 40];
      let at = 0;
      const came = [{ at, percent: 0 }];
      for (let part = 1; part <= parts; part++) {
        at += usual * (1 + 0.5 * Math.sin(part / (3 + (run % 9)))) * (0.7 + roll() * 0.6) * (roll() < 0.08 ? 2.5 : 1);
        came.push({ at, percent: Math.floor((part * 100) / parts) });
      }
      let pace: Pace | null = null;
      let said: Said | null = null;
      const shown: { at: number; minutes: number }[] = [];
      for (let now = 0; now < at; now += 5) {
        while (came.length && came[0].at <= now) { const { at: when, percent } = came.shift()!; pace = nextPace(pace, percent, when * 1000); }
        const seconds = secondsToReady(known({ step: "upload", upload: pace && secondsLeft(pace), sound }), TOOK);
        if (seconds === null) continue;
        said = nextSaid(said, seconds, now * 1000);
        if (shown.at(-1)?.minutes !== said.minutes) shown.push({ at: now, minutes: said.minutes });
      }
      const turns = shown.filter((s, i) => i > 1 && Math.sign(s.minutes - shown[i - 1].minutes) !== Math.sign(shown[i - 1].minutes - shown[i - 2].minutes));
      expect(turns, `run ${run}: ${shown.map((s) => s.minutes).join(" ")}`).toEqual([]);
      for (const [i, s] of shown.entries()) if (i) expect(s.at - shown[i - 1].at).toBeGreaterThanOrEqual(60);
      const truth = at - (shown[0]?.at ?? at) + 15 * sound;
      if (shown.length) expect(shown[0].minutes * 60 / truth, `run ${run}: the first number against the truth`).toBeGreaterThan(0.7);
    }
  });

  it("over an hour in tens: nobody reads seventy-three minutes", () => {
    expect(play([73 * 60])).toEqual([80]);
  });

  it("in words", () => {
    expect(soonWords(6)).toBe("Ready in about 6 min");
    expect(soonWords(60)).toBe("Ready in about 1 hour");
    expect(soonWords(80)).toBe("Ready in about 1 h 20 min");
    expect(soonWords(120)).toBe("Ready in about 2 hours");
  });
});

describe("the whole way of a film", () => {
  const NOW = Date.parse("2026-10-24T09:00:00Z");
  const iso = (at: number) => new Date(at).toISOString();
  const film = (state: UploadItem["state"], progress: number | null, over: Partial<UploadItem> = {}) =>
    makeUploadItem("u1", { imported: true, title: "Site visit", sessionId: "s1", durationMs: 600_000, state, progress, ...over });
  const row = (over: Partial<LibraryItem> = {}) => makeItem("s1", { title: "Site visit", duration_ms: null, status: "processing", processing_since: iso(Date.now()), updated_at: iso(Date.now()),
    transcript: { final_status: "processing", final_transcript_id: null, live_available: false, preview: null }, ...over });
  const making = (done: number) => row({ status: "completed", transcript: { final_status: "completed", final_transcript_id: "t1", live_available: false, preview: "Haan ji.", views: { status: "making", default: "roman", progress: { roman: { done, total: 10 } } } } });
  const later = (ms: number) => act(() => void vi.advanceTimersByTime(ms));
  const took = (given: readonly Took[] = TOOK) => {
    window.localStorage.setItem("echoledger-took", JSON.stringify({ at: NOW, took: given }));
    forgetTook({ restart: true });
  };
  const list = async (items: LibraryItem[]) => {
    respond("library_refresh", items);
    await act(async () => void (await syncLibrary()));
    act(() => void noteRecordings(items));
  };

  beforeEach(() => {
    resetTauriMock();
    window.localStorage.clear();
    resetUploadsNow();
    resetImporting();
    resetSyncClock();
    resetReadyIn();
    vi.useFakeTimers({ now: NOW });
    took();
  });
  afterEach(() => {
    resetReadyIn();
    vi.useRealTimers();
  });

  it("is one line from its first measured percent to the end, through every step, a minute less each minute", async () => {
    const { result } = renderHook(() => useReadyIn("s1"));
    const said: (string | null)[] = [];
    const note = () => void (said.at(-1) !== result.current && said.push(result.current));
    // Five minutes of upload: 20 percent a minute.
    for (let p = 0; p <= 100; p += 2) {
      act(() => noteUploads([film("uploading", p)]));
      note();
      later(6_000);
      note();
    }
    act(() => noteUploads([]));
    note();
    await list([row()]);
    for (let s = 0; s < 90; s += 5) { later(5_000); note(); }
    for (let done = 0; done < 10; done++) { await list([making(done)]); note(); later(6_000); note(); }
    await list([row({ status: "completed", transcript: { final_status: "completed", final_transcript_id: "t1", live_available: false, preview: "Haan ji.", views: { status: "ready", default: "roman", progress: {} } } })]);
    note();
    expect(said).toEqual([null, ...[7, 6, 5, 4, 3, 2, 1].map((m) => `Ready in about ${m} min`), null]);
  });

  it("is not there while its length isn't known, and no other file's row says anything", () => {
    const { result } = renderHook(() => [useReadyIn("s1"), useReadyIn("u2"), useReadyIn(null)]);
    for (const p of [0, 10, 20, 30]) { act(() => noteUploads([film("uploading", p, { durationMs: 0 }), makeUploadItem("u2", { imported: true, durationMs: 600_000 })])); later(20_000); }
    expect(result.current).toEqual([null, null, null]);
  });

  it("goes while it waits for an answer, and when the percents stop coming", () => {
    const { result } = renderHook(() => useReadyIn("s1"));
    const go = () => { for (const p of [0, 10, 20, 30]) { act(() => noteUploads([film("uploading", p)])); later(20_000); } };
    go();
    expect(result.current).toBe("Ready in about 6 min");
    act(() => noteUploads([film("queued", 30, { lastError: "You're offline. Check your internet connection and try again." })]));
    expect(result.current).toBeNull();
    act(() => noteUploads([]));
    go();
    expect(result.current).not.toBeNull();
    later(60_000);
    expect(result.current, "no percent for three times as long as one took").toBeNull();
  });

  it("without internet it isn't said of one whose news can't come", async () => {
    const { result } = renderHook(() => useReadyIn("s1"));
    act(() => noteUploads([film("uploading", 100)]));
    act(() => noteUploads([]));
    expect(result.current).toBe("Ready in about 3 min");
    later(95_000);
    expect(result.current, "nobody has heard of it since it was sent").toBeNull();
    await list([row()]);
    expect(result.current).toBe("Ready in about 2 min");
    respond("library_refresh", Promise.reject("You're offline. Check your internet connection and try again."));
    await act(async () => void (await syncLibrary().catch(() => undefined)));
    later(5_000);
    expect(result.current).toBeNull();
  });

  it("of a call it is the server's time, and counts down between the server's words; it is known to need no view where it is in English", async () => {
    const { result } = renderHook(() => useReadyIn("s1"));
    const call = (eta: number, over: Partial<LibraryItem> = {}) => row({ source_app: "zoom", duration_ms: 1_200_000, updated_at: iso(NOW), transcript: { ...row().transcript!, final_progress: { done: 0, total: 1, eta_seconds: eta } }, ...over });
    await list([call(170)]);
    expect(result.current, "170 seconds, and 120 for its view").toBe("Ready in about 5 min");
    later(100_000);
    await list([call(170)]);
    later(5_000);
    expect(result.current, "the list still has the server's old word of it").toBe("Ready in about 4 min");
    resetReadyIn();
    await list([call(170, { language: "en" })]);
    later(5_000);
    expect(result.current).toBe("Ready in about 3 min");
    resetReadyIn();
    await list([call(170, { language: "fr" })]);
    later(5_000);
    expect(result.current, "only Urdu opens in another writing").toBe("Ready in about 3 min");
  });

  it("says that it takes longer than usual once it has had half as long again and a minute, in the same place; and its view has a time of its own", async () => {
    window.localStorage.setItem("echoledger-imported-sound", '["s1 600000"]');
    resetImporting();
    const { result } = renderHook(() => useReadyIn("s1"));
    await list([row()]);
    const said = [result.current];
    for (let s = 5; s <= 420; s += 5) {
      later(5_000);
      // The list still comes, with nothing new in it.
      if (s % 30 === 0) await act(async () => void (await syncLibrary()));
      if (said.at(-1) !== result.current) said.push(result.current);
    }
    expect(said, "ninety seconds are usual: a minute over that nobody knows, and soon after it is long").toEqual(["Ready in about 3 min", "Ready in about 2 min", "Ready in about 1 min", null, "Taking longer than usual"]);
    await list([making(0)]);
    expect(result.current).toBe("Ready in about 1 min");
  });

  it("isn't long for a while over its time, as half of all are; of a second's work a minute more is", () => {
    const at = (ran: number, sound = 10) => isLong({ step: "words", upload: 0, sound, eta: null, done: 0, since: ran, ran }, TOOK);
    expect([at(90), at(150), at(195), at(196)]).toEqual([false, false, false, true]);
    expect([at(60, 0.1), at(62, 0.1)]).toEqual([false, true]);
    expect(at(10_000, 1000), "nobody knows what is usual of one so much longer").toBe(false);
  });

  it("of a call the server's own time is its usual one; where nobody knows what is usual, nothing is long", async () => {
    took([]);
    const { result } = renderHook(() => [useReadyIn("call"), useReadyIn("note")]);
    const of = (id: string, eta: number | null) => row({ id, duration_ms: 1_200_000, updated_at: iso(NOW), transcript: { ...row().transcript!, final_progress: { done: 0, total: 1, eta_seconds: eta } } });
    const both = [of("call", 100), of("note", null)];
    for (let s = 0; s < 330; s += 30) { await list(both); later(30_000); }
    expect(result.current).toEqual(["Taking longer than usual", null]);
  });

  it("the time it went up is none of its transcription's: before that has begun nothing of it has passed", async () => {
    window.localStorage.setItem("echoledger-imported-sound", '["s1 600000"]');
    resetImporting();
    // The server says since when its upload goes on, as it has no run of its words yet.
    await list([row({ processing_since: iso(NOW - 900_000), transcript: null })]);
    const { result } = renderHook(() => useReadyIn("s1"));
    expect(result.current).toBe("Ready in about 3 min");
  });

  it("one that was transcribed for a while when the app started counts from the server's own start", async () => {
    window.localStorage.setItem("echoledger-imported-sound", '["s1 600000"]');
    resetImporting();
    await list([row({ processing_since: iso(NOW - 60_000), updated_at: iso(NOW) })]);
    const { result } = renderHook(() => useReadyIn("s1"));
    expect(result.current, "90 seconds less the minute it has had, and 60 for its view").toBe("Ready in about 2 min");
  });
});
