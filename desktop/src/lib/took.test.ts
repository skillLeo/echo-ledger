// What the person's newest recordings took at the server, for a minute of sound (took.ts): by the server's own times,
// asked for once a day and only numbers kept.
import { beforeEach, describe, expect, it, vi } from "vitest";
import type { LibraryItem } from "./ipc";
import { callsOf, fail, resetTauriMock, respond, respondWith } from "../test/tauri";
import { makeItem, makeTranscript, makeUploadItem } from "../test/fixtures";
import { keepImporting, resetImporting } from "./importing";
import { forgetTook, learnTook, perMinute, tookNow, type Took } from "./took";

vi.mock("@tauri-apps/api/core", async () => (await import("../test/tauri")).coreModule);

const START = Date.parse("2026-10-24T09:00:00Z");
const at = (seconds: number) => new Date(START + seconds * 1000).toISOString();
/** A finished recording of so many minutes; its words were there after `words` seconds, its Roman Urdu after `views` more. */
const MADE = new Map<string, { words: number; views: number }>();
const finished = (id: string, minutes: number, words: number, views = 0, over: Partial<LibraryItem> = {}): LibraryItem => {
  MADE.set(`t-${id}`, { words, views });
  return makeItem(id, {
    duration_ms: minutes * 60_000, processing_since: at(0), status: "completed",
    transcript: { final_status: "completed", final_transcript_id: `t-${id}`, live_available: false, preview: "Haan ji.", views: views ? { status: "ready", default: "roman", progress: {} } : { status: "none", default: "original", progress: {} } },
    ...over,
  });
};
const asked = () => callsOf("transcript_detail").map((a) => (a as { id: string }).id);

beforeEach(() => {
  resetTauriMock();
  window.localStorage.clear();
  forgetTook();
  resetImporting();
  MADE.clear();
  vi.useFakeTimers({ toFake: ["Date"], now: START + 3_600_000 });
  respondWith("transcript_detail", ({ id }) => makeTranscript({ id: id as string, completed_at: at(MADE.get(id as string)!.words) }));
  respondWith("transcript_views", ({ id }) => {
    const made = MADE.get(id as string)!;
    return { status: "ready", available: ["roman"], roman: [], english: null, model: "m", made_at: at(made.words + made.views), error: null };
  });
});

describe("what it took", () => {
  it("is read from the server's own times: until its words were there, and then its view, if it needed one", async () => {
    await learnTook([finished("a", 10, 90, 40), finished("b", 4, 50)]);
    expect(tookNow()).toEqual([{ sound: 10, words: 90, views: 40 }, { sound: 4, words: 50, views: 0 }]);
    expect(callsOf("transcript_views")).toEqual([{ id: "t-a" }]);
  });

  it("asks about a few of the newest, those nearest to an hour, one after the other, once a day", async () => {
    const minutes = (i: number) => (i === 35 ? 60 : i === 3 ? 200 : i === 7 ? 45 : i === 9 ? 75 : 1 + (i % 7));
    const items = Array.from({ length: 40 }, (_, i) => finished(`r${i}`, minutes(i), 60));
    await learnTook(items);
    expect(asked(), "the hour itself is too long ago, and the three hours are much to read").toEqual(["t-r9", "t-r7", "t-r3", "t-r6"]);
    expect(tookNow().map((t) => t.sound)).toEqual([75, 45, 200, 7]);
    await learnTook(items);
    expect(asked()).toHaveLength(4);
    vi.setSystemTime(Date.now() + 25 * 3_600_000);
    await learnTook(items);
    expect(asked()).toHaveLength(8);
  });

  it("is nothing of the account before, when somebody signs out while it is still being asked", async () => {
    let answer = (_: unknown): void => undefined;
    respondWith("transcript_detail", () => new Promise((resolve) => { answer = resolve; }));
    const learning = learnTook([finished("a", 10, 90), finished("b", 4, 50)]);
    await vi.waitFor(() => expect(asked()).toHaveLength(1));
    forgetTook();
    respondWith("transcript_detail", ({ id }) => makeTranscript({ id: id as string, completed_at: at(MADE.get(id as string)!.words) }));
    // The next account's is learned at once, and the late answer changes nothing of it.
    await learnTook([finished("c", 20, 60)]);
    answer(makeTranscript({ id: "t-a", completed_at: at(90) }));
    await learning;
    expect(tookNow()).toEqual([{ sound: 20, words: 60, views: 0 }]);
    expect(JSON.parse(window.localStorage.getItem("echoledger-took")!).took).toEqual([{ sound: 20, words: 60, views: 0 }]);
    expect(asked(), "and nothing more is asked for the one before").toEqual(["t-a", "t-c"]);
  });

  it("says of a language that has no other writing that it says nothing of one", async () => {
    await learnTook([finished("a", 10, 90, 0, { language: "en" }), finished("b", 4, 50, 0, { language: "ur" })]);
    expect(tookNow()).toEqual([{ sound: 10, words: 90, views: 0, plain: true }, { sound: 4, words: 50, views: 0 }]);
  });

  it("keeps numbers only, and has them after a restart", async () => {
    await learnTook([finished("a", 10, 90, 40, { title: "Call with the bank" })]);
    expect(JSON.stringify({ ...window.localStorage })).not.toMatch(/bank|t-a|Haan/);
    forgetTook({ restart: true });
    expect(tookNow()).toEqual([{ sound: 10, words: 90, views: 40 }]);
    forgetTook();
    expect(tookNow(), "at a sign-out nothing of the account is left").toEqual([]);
    window.localStorage.setItem("echoledger-took", "not json");
    forgetTook({ restart: true });
    expect(tookNow()).toEqual([]);
  });

  it("leaves out what says nothing of the next one: no length, still on its way, edited since, a run that waited for hours, a few seconds of sound", async () => {
    const edited = finished("edited", 10, 90, 40);
    respondWith("transcript_detail", ({ id }) => makeTranscript({ id: id as string, completed_at: at(MADE.get(id as string)!.words), edited_at: id === "t-edited" ? at(9_000) : null }));
    await learnTook([
      finished("no-length", 0, 90), finished("no-start", 10, 90, 0, { processing_since: null }), finished("short", 0.1, 20), edited, finished("waited", 10, 5 * 3600),
      finished("making", 10, 90, 40, { transcript: { ...edited.transcript!, final_transcript_id: "t-making", views: { status: "making", default: "roman", progress: {} } } }),
      finished("good", 10, 80),
    ]);
    expect(tookNow()).toEqual([{ sound: 10, words: 80, views: 0 }]);
  });

  it("knows the length of a film brought in here, which the server doesn't", async () => {
    keepImporting([makeUploadItem("u1", { imported: true, sessionId: "film", durationMs: 240_000 })]);
    await learnTook([finished("film", 0, 60, 20, { duration_ms: null })]);
    expect(tookNow()).toEqual([{ sound: 4, words: 60, views: 20 }]);
  });

  it("without internet asks again later, and with nothing finished yet as soon as something is", async () => {
    fail("transcript_detail", "You're offline. Check your internet connection and try again.");
    const a = finished("a", 10, 90);
    await learnTook([a]);
    await learnTook([a]);
    expect(asked(), "not at every look").toHaveLength(1);
    vi.setSystemTime(Date.now() + 6 * 60_000);
    respond("transcript_detail", makeTranscript({ id: "t-a", completed_at: at(90) }));
    await learnTook([a]);
    expect(tookNow()).toEqual([{ sound: 10, words: 90, views: 0 }]);
    forgetTook();
    await learnTook([]);
    respond("transcript_detail", makeTranscript({ id: "t-b", completed_at: at(30) }));
    await learnTook([finished("b", 5, 30)]);
    expect(tookNow()).toEqual([{ sound: 5, words: 30, views: 0 }]);
  });
});

describe("seconds for a minute of sound", () => {
  const took: Took[] = [{ sound: 10, words: 100, views: 50 }, { sound: 20, words: 180, views: 0 }, { sound: 12, words: 600, views: 72 }];
  it("are what most needed, so one that took five times as long changes nothing", () => {
    expect(perMinute(took, 10)).toEqual({ words: 10, views: 5.5 });
  });
  it("of its view: what those needed that had one; none where none had", () => {
    expect(perMinute([took[1]], 10)).toEqual({ words: 9, views: 0 });
  });
  it("of its view: nobody knows, while all of them are of languages that have none", () => {
    const english: Took = { sound: 10, words: 90, views: 0, plain: true };
    expect(perMinute([english], 10)).toEqual({ words: 9, views: null });
    expect(perMinute([english, took[0]], 10)).toEqual({ words: 9.5, views: 5 });
  });
  it("aren't said of a recording much longer than any of them: in a short one the waiting counts most", () => {
    expect(perMinute([{ sound: 0.5, words: 20, views: 0 }], 2)).toEqual({ words: 40, views: 0 });
    expect(perMinute([{ sound: 0.5, words: 20, views: 0 }], 60)).toBeNull();
    expect(perMinute([], 1)).toBeNull();
  });
});
