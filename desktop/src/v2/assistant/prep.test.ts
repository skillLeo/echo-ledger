// The Assistant page's plain parts (V23-22): the boxes as CA-B2 names them, the limits and refusals with the server's
// own numbers (two plans, two lines; nothing said where a number is missing), the tiers the plan has, Get ready's
// progress and the bubbles' lines.
import { afterEach, describe, expect, it } from "vitest";
import type { PrepItem, PrepLimits } from "../../lib/ipc";
import { makeEntitlements } from "../../test/fixtures";
import {
  boxesOf, bubbleLines, clock, filesFull, firstTier, KIND_KEY, kindOf, lastKind, limitsLine, limitsOf, meetingTypeOf, planTiers, progressLine,
  refusalWords, remember, sizesOf, voiceFull,
} from "./prep";

const item = (over: Partial<PrepItem> = {}): PrepItem => ({
  id: "i1", section: "job", kind: "text", name: null, mime: null, size_bytes: null, pages: null, duration_ms: null, library_file_id: null,
  language: null, status: "ready", error: null, edited: null, position: 0, text: "Hello", ...over,
});
const files = (n: number, section = "job") => Array.from({ length: n }, (_, i) => item({ id: `f${i}`, kind: "file", name: `f${i}.pdf`, section }));

afterEach(() => localStorage.clear());

describe("boxes (CA-B2)", () => {
  it("each kind has its own boxes, with CA-B2's labels, top to bottom; Client and Boss use their own templates", () => {
    expect(boxesOf("interview").map((b) => [b.section, b.label])).toEqual([["job", "The job (optional)"], ["cv", "About you"]]);
    expect(boxesOf("client").map((b) => [b.section, b.label])).toEqual([["client_asked", "What did they ask for?"], ["my_work", "What have you done, and what's left?"]]);
    expect(boxesOf("new_client").map((b) => b.section)).toEqual(["client_asked", "notes"]);
    expect(boxesOf("general").map((b) => b.label)).toEqual(["What is the meeting about?"]);
    expect(boxesOf("practice").map((b) => b.section)).toEqual(["job"]);
    expect(meetingTypeOf("client", "client")).toBe("existing_client");
    expect(meetingTypeOf("client", "boss")).toBe("boss");
    expect(meetingTypeOf("client", "team")).toBe("boss");
    expect(meetingTypeOf("practice")).toBe("interview");
    expect(kindOf("boss")).toBe("client");
    expect(kindOf("existing_client")).toBe("client");
  });

  it("nothing chosen the first time; the last choice after that", () => {
    expect(lastKind()).toBeNull();
    remember(KIND_KEY, "client");
    expect(lastKind()).toBe("client");
    remember(KIND_KEY, "something-old");
    expect(lastKind()).toBeNull();
  });
});

describe("limits, from the server only", () => {
  it("two plans, two lines: the composer's footer says each plan's own numbers", () => {
    const items = [...files(3), item({ id: "v", kind: "voice" })];
    expect(limitsLine(items, { files: 10, voice_notes: 10 })).toBe("3 of 10 files · 1 of 10 voice notes");
    expect(limitsLine(items, { files: 25, voice_notes: 3 })).toBe("3 of 25 files · 1 of 3 voice notes");
    // A number the server didn't send is not said.
    expect(limitsLine(items, { files: 5 })).toBe("3 of 5 files");
    expect(limitsLine(items, {})).toBeNull();
    expect(limitsLine(items, null)).toBeNull();
  });

  it("the prep's own limits first, then the entitlements' limits.prep; none when neither came", () => {
    const e = makeEntitlements({ prep_limits: { files: 7 } });
    expect(limitsOf({ limits: { files: 3 } }, e)).toEqual({ files: 3 });
    expect(limitsOf({ limits: null }, e)).toEqual({ files: 7 });
    expect(limitsOf(null, makeEntitlements())).toBeNull();
  });

  it("a full prep or box is refused before sending, with the plan's number; 5 per box only when the server says so", () => {
    const limits: PrepLimits = { files: 10, files_per_box: 5 };
    expect(filesFull(files(4), "job", limits, null)).toBeNull();
    expect(filesFull(files(5), "job", limits, null)).toBe("One box takes 5 files.");
    expect(filesFull(files(5), "cv", limits, null)).toBeNull();
    expect(filesFull([...files(5, "job"), ...files(5, "cv")], "notes", limits, null)).toBe("Your plan takes 10 files in one prep.");
    // No files_per_box from the server: none in the app either, until a refusal says it.
    expect(filesFull(files(6), "job", { files: 10 }, null)).toBeNull();
    expect(filesFull(files(6), "job", { files: 10 }, 6)).toBe("One box takes 6 files.");
    expect(voiceFull([item({ kind: "voice" })], { voice_notes: 1 })).toBe("This prep takes 1 voice note.");
    expect(voiceFull([item({ kind: "voice" })], {})).toBeNull();
    expect(sizesOf({ file_mb: 20 })).toEqual({ fileMb: 20, photoMb: null });
    expect(sizesOf(null)).toBeNull();
  });

  it("a refusal says the server's code in words with the server's number, never one of the app's", () => {
    expect(refusalWords({ code: "limit_reached", limit: "files", value: 10 })).toBe("Your plan takes 10 files in one prep.");
    expect(refusalWords({ code: "limit_reached", limit: "files", value: 25 })).toBe("Your plan takes 25 files in one prep.");
    expect(refusalWords({ code: "limit_reached", limit: "files" })).toBe("This prep has all the files it can take.");
    expect(refusalWords({ code: "limit_reached", limit: "pages", value: 40 })).toBe("Your plan reads 40 pages in a prep.");
    expect(refusalWords({ code: "limit_reached", limit: "saved_cvs", value: 3 })).toBe("Your plan keeps 3 saved CVs.");
    expect(refusalWords({ code: "file_too_large", value: 20 })).toBe("This file is over 20 MB. Save a smaller copy and try again.");
    expect(refusalWords({ code: "file_too_large" })).toBe("This file is too large to send.");
    expect(refusalWords({ code: "voice_too_long" }, { voice_seconds: 180 })).toBe("Voice notes can be up to 3:00.");
    expect(refusalWords({ code: "voice_too_long" }, null)).toBe("This voice note is too long.");
    expect(refusalWords({ code: "corrections_used" })).toBe("Press Get ready again.");
    expect(refusalWords({ code: "feature_not_in_plan", feature: "prep_best", lowest_plan: "business" }, null, (k) => (k === "business" ? "Business" : k)))
      .toBe("Best comes with Business.");
    expect(refusalWords({ code: "feature_not_in_plan" })).toBe("This isn't in your plan.");
    expect(refusalWords({ code: "something_new", text: "The core's words." })).toBe("The core's words.");
  });
});

describe("tiers (CA-A10)", () => {
  it("only the plan's tiers, lightest first; none when the server says nothing", () => {
    expect(planTiers({ tiers: ["best", "light"] }, null)).toEqual(["light", "best"]);
    expect(planTiers(null, makeEntitlements({ call_assistant: { tiers: ["light", "standard"], features: [], trial: null } }))).toEqual(["light", "standard"]);
    expect(planTiers(null, makeEntitlements())).toBeNull();
    expect(planTiers({ tiers: [] }, null)).toBeNull();
  });

  it("the tier kept from last time when the plan has it, else the server's default, else the lightest", () => {
    expect(firstTier(["light", "standard"], "standard", null)).toBe("standard");
    expect(firstTier(["light", "standard"], "best", { default_tier: "standard" })).toBe("standard");
    expect(firstTier(["light", "standard"], null, null)).toBe("light");
    expect(firstTier(null, "best", null)).toBeNull();
  });
});

describe("Get ready's progress and the bubbles", () => {
  const prep = (items: PrepItem[]) => ({ items } as never);

  it("reading the files, then understanding, then writing", () => {
    const reading = [...files(2), item({ id: "r", kind: "file", status: "reading" })];
    expect(progressLine(prep(reading), "interview", 0)).toBe("Reading your files (2 of 3)…");
    expect(progressLine(prep(files(2)), "interview", 1000)).toBe("Understanding the job…");
    expect(progressLine(prep(files(2)), "client", 1000)).toBe("Understanding the meeting…");
    expect(progressLine(prep(files(2)), "client", 9000)).toBe("Writing your answers…");
  });

  it("a bubble says what it is: pages, a voice note's length, Reading…, the reason it failed", () => {
    expect(bubbleLines(item({ kind: "file", name: "CV.pdf", pages: 2 }))).toEqual({ title: "CV.pdf", meta: "2 pages" });
    expect(bubbleLines(item({ kind: "file", name: "CV.pdf", status: "reading" }))).toEqual({ title: "CV.pdf", meta: "Reading…" });
    expect(bubbleLines(item({ kind: "file", name: "scan.pdf", status: "failed", error: "pdf_pages_unknown" })).meta).toMatch(/^I couldn't count this PDF's pages/);
    expect(bubbleLines(item({ kind: "voice", duration_ms: 42_000, text: "I built the app.", edited: true }))).toEqual({ title: "I built the app.", meta: "0:42 · Edited" });
    expect(bubbleLines(item({ kind: "saved_cv", name: "Ali CV.pdf" })).title).toBe("Your saved CV: Ali CV.pdf");
    expect(bubbleLines(item({ kind: "file", mime: "image/png", name: null })).title).toBe("Photo");
    expect(clock(75)).toBe("1:15");
  });
});
