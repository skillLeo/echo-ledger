// The Assistant page's plain parts (V23-22): the boxes as CA-B2 names them, the limits and refusals with the server's
// own numbers (two plans, two lines; nothing said where a number is missing), the tiers the plan has, Get ready's
// progress and the bubbles' lines.
import { afterEach, describe, expect, it } from "vitest";
import type { PrepItem, PrepLimits } from "../../lib/ipc";
import { makeEntitlements } from "../../test/fixtures";
import {
  boxesOf, bubbleLines, clock, comingUp, comingUpMeta, filesFull, firstTier, hasContent, KIND_KEY, kindOf, lastKind, limitsLine, limitsOf, localInput,
  meetingTypeOf, pastedPictureName, planTiers, quickRefusalWords, quickVoiceOn, progressLine, spokenRefusal, refusalWords, remember, sizesOf, tierOfMode, voiceFull, voiceNotesUsed,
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

  it("voice notes used are the server's count when it says: a deleted note (a quick answer's) still counts", () => {
    const one = [item({ kind: "voice" })];
    expect(voiceNotesUsed({ items: one })).toBe(1);
    expect(voiceNotesUsed({ items: one, voice_notes_added: 3 })).toBe(3);
    expect(voiceNotesUsed({ items: one, voice_notes_added: null })).toBe(1);
    expect(voiceNotesUsed({ items: [...one, ...one], voice_notes_added: 1 }), "never fewer than are there").toBe(2);
    expect(voiceNotesUsed(null)).toBe(0);
    expect(quickVoiceOn({ voice_words: true }), "the server reads a spoken answer without a voice note").toBe(true);
    expect(quickVoiceOn({ voice_notes: 3 })).toBe(false);
    expect(quickVoiceOn(null)).toBe(false);
    // A quick answer's refusals: when the server can't hear now, the microphones go and that question says to type (a note, not an error); unreadable audio is an answer unheard.
    expect(spokenRefusal({ code: "voice_not_set_up", status: 503 })).toBe("off");
    expect(spokenRefusal({ code: "voice_unreadable" })).toBe("unheard");
    expect(spokenRefusal({ code: "voice_type_not_supported" })).toBe("unheard");
    for (const other of [{ code: "limit_reached", limit: "voice_notes_month" }, { code: "budget_exceeded" }, { code: "voice_too_long" }, "offline", null]) {
      expect(spokenRefusal(other), JSON.stringify(other)).toBeNull();
    }
    // Too long is an answer, never a voice note; the rest as a voice note's.
    expect(quickRefusalWords({ code: "voice_too_long" }, { voice_seconds: 90 })).toBe("Answers can be up to 1:30.");
    expect(quickRefusalWords({ code: "voice_too_long" }, null)).toBe("This answer is too long.");
    expect(quickRefusalWords({ code: "budget_exceeded" })).toBe(refusalWords({ code: "budget_exceeded" }));
    expect(voiceNotesUsed({ items: one }, 2), "the ones removed here still count").toBe(3);
    expect(voiceNotesUsed({ items: one, voice_notes_added: 4 }, 2), "the server's count has them already").toBe(4);
    expect(voiceFull(voiceNotesUsed({ items: [], voice_notes_added: 3 }), { voice_notes: 3 })).toBe("This prep takes 3 voice notes.");
    expect(limitsLine([], { voice_notes: 3 }, voiceNotesUsed({ items: [], voice_notes_added: 2 }))).toBe("2 of 3 voice notes");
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
    expect(voiceFull(1, { voice_notes: 1 })).toBe("This prep takes 1 voice note.");
    expect(voiceFull(0, { voice_notes: 1 })).toBeNull();
    expect(voiceFull(1, {})).toBeNull();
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
    expect(refusalWords({ code: "turned_off", text: "AI is paused" })).toBe("Get ready is paused for now. Your recordings are safe: try again later.");
    expect(refusalWords({ code: "voice_not_set_up", status: 503 })).toBe("Voice notes are not set up on the server yet.");
    expect(refusalWords({ code: "prep_not_set_up" })).toBe("Get ready isn’t set up on the server yet.");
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

  it("a saved prep opens with its own tier (its mode) when the plan has it; the kept one is only for a new prep", () => {
    expect([tierOfMode("fast"), tierOfMode("balanced"), tierOfMode("deep"), tierOfMode("max"), tierOfMode(null)]).toEqual(["light", "standard", "best", null, null]);
    expect(firstTier(["light", "standard", "best"], "light", null, { mode: "deep" })).toBe("best");
    expect(firstTier(["light", "standard", "best"], "best", null, { mode: "fast" })).toBe("light");
    // Its tier isn't in this plan: the server's default, never the kept one.
    expect(firstTier(["light", "standard"], "standard", { default_tier: "light" }, { mode: "deep" })).toBe("light");
    expect(firstTier(["light", "standard"], "standard", null, { mode: "max" })).toBe("light");
  });
});

describe("Coming up", () => {
  const listed = (over: Record<string, unknown>) => ({
    status: "draft", title: "", counterpart: "", company: "", goals: "", done: "", not_done: "", to_discuss: "", instructions: "", scheduled_at: null,
    documents: [], items: [], prep: { status: "none" }, updated_at: null, ...over,
  }) as Parameters<typeof hasContent>[0] & { id?: string };

  it("a draft with nothing in it is left out: the server's Get ready that never ran (status none) is nothing", () => {
    expect(hasContent(listed({}))).toBe(false);
    expect(hasContent(listed({ prep: null }))).toBe(false);
    expect(hasContent(listed({ prep: { status: "ready" } }))).toBe(true);
    expect(hasContent(listed({ items: [{ name: null }] }))).toBe(true);
    expect(hasContent(listed({ goals: " A React job " }))).toBe(true);
  });

  it("armed first, then the soonest scheduled, then the drafts last changed first", () => {
    const rows = comingUp([
      listed({ id: "d-old", updated_at: "2026-12-01T09:00:00Z", goals: "x" }),
      listed({ id: "s-late", status: "scheduled", scheduled_at: "2026-12-30T10:00:00Z" }),
      listed({ id: "empty" }),
      listed({ id: "a", status: "armed", scheduled_at: "2026-12-22T10:00:00Z" }),
      listed({ id: "d-new", updated_at: "2026-12-20T09:00:00Z", goals: "y" }),
      listed({ id: "s-soon", status: "scheduled", scheduled_at: "2026-12-23T10:00:00Z" }),
      listed({ id: "done", status: "done", goals: "z" }),
    ]);
    expect(rows.map((r) => r.id)).toEqual(["a", "s-soon", "s-late", "d-new", "d-old"]);
  });

  it("an untitled row isn't named by its kind twice: who and when, else its first file, else when it was saved", () => {
    const when = (iso: string) => `when ${iso.slice(0, 10)}`;
    const day = (iso: string) => `day ${iso.slice(5, 10)}`;
    expect(comingUpMeta(listed({ title: "Acme", counterpart: "Bilal" }), "Client meeting", when, day)).toEqual(["Client meeting", "Bilal"]);
    expect(comingUpMeta(listed({ counterpart: "Bilal", scheduled_at: "2026-12-30T10:00:00Z" }), "Client meeting", when, day)).toEqual(["Bilal", "when 2026-12-30"]);
    expect(comingUpMeta(listed({ items: [{ name: null }, { name: "job-post.pdf" }], updated_at: "2026-12-03T10:00:00Z" }), "Job interview", when, day)).toEqual(["job-post.pdf"]);
    expect(comingUpMeta(listed({ updated_at: "2026-12-03T10:00:00Z" }), "Job interview", when, day)).toEqual(["Saved day 12-03"]);
    expect(comingUpMeta(listed({}), "Job interview", when, day)).toEqual([]);
  });
});

describe("times and pasted pictures", () => {
  it("a meeting's UTC time fills the field with the local time it is here", () => {
    const local = localInput("2026-12-23T10:00:00Z");
    const at = new Date("2026-12-23T10:00:00Z");
    const two = (n: number) => String(n).padStart(2, "0");
    expect(local).toBe(`${at.getFullYear()}-${two(at.getMonth() + 1)}-${two(at.getDate())}T${two(at.getHours())}:${two(at.getMinutes())}`);
    expect(new Date(local).toISOString()).toBe("2026-12-23T10:00:00.000Z");
    expect(localInput(null)).toBe("");
    expect(localInput("not a time")).toBe("");
  });

  it("a pasted picture's extension comes from its type; only JPEG, PNG and WebP", () => {
    expect(pastedPictureName("image/png", "")).toBe("Pasted picture.png");
    expect(pastedPictureName("image/jpeg", "image.png")).toBe("image.jpg");
    expect(pastedPictureName("image/webp", "shot")).toBe("shot.webp");
    expect(pastedPictureName("image/gif", "a.gif")).toBeNull();
    expect(pastedPictureName("image/heic", "a.heic")).toBeNull();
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
    expect(bubbleLines(item({ kind: "file", name: "photo.jpg", status: "failed", error: "turned_off" })).meta).toBe("Get ready is paused for now. Your recordings are safe: try again later.");
    expect(bubbleLines(item({ kind: "voice", duration_ms: 42_000, text: "I built the app.", edited: true }))).toEqual({ title: "I built the app.", meta: "0:42 · Edited" });
    expect(bubbleLines(item({ kind: "saved_cv", name: "Ali CV.pdf" })).title).toBe("Your saved CV: Ali CV.pdf");
    expect(bubbleLines(item({ kind: "file", mime: "image/png", name: null })).title).toBe("Photo");
    expect(clock(75)).toBe("1:15");
  });
});
