// The Library's views and filters (facets.ts, contract 2.0.0-p): each section's options with live counts, "is" and
// "is not", the dates, the search, Needs you, the library views, and filtering 2,000 recordings in a few passes over them.
// The shared cases every app must agree on are facetsFixture.test.ts.
import { describe, expect, it, vi } from "vitest";
import { makeItem } from "../../test/fixtures";
import type { LibraryItem } from "../../lib/ipc";
import {
  activeSections, clearSection, cleanSpec, dateRange, facetCounts, filterFacts, inLibraryView, libraryViewCounts, matchesSearch, needsReason, needsYou,
  foldText, needsYouCount, pillWords, prepare, readSpec, searchWords, setDate, setNot, sourceOf, statusOf, toggleValue, LIBRARY_VIEWS, STUCK_MS, type FilterSpec,
  inTab, kindOf, kindOfItem, kindOfSource, shownTabs, tabCounts, LIBRARY_TAB_NAMES,
} from "./facets";

const NOW = new Date(2026, 10, 23, 12, 0); // Mon 23 Nov 2026, local
const at = (day: number, hour = 9) => new Date(2026, 10, day, hour).toISOString();
const none = { final_status: null, final_transcript_id: null, live_available: false, preview: null };

const ITEMS: LibraryItem[] = [
  makeItem("wa1", { source_app: "whatsapp", source_app_label: "WhatsApp", source_device: "phone", started_at: at(23), client: { id: "c1", name: "Acme" }, labels: ["Q4"], pinned: true, language_chip: "UR" }),
  makeItem("wa2", { source_app: "whatsapp_web", source_app_label: "WhatsApp Web", source_device: "web", started_at: at(20), labels: ["q4", "Invoices"], important: true }),
  makeItem("zo1", { source_app: "zoom", started_at: at(18), client: { id: "c1", name: "Acme" }, keep: true, marker_count: 2, tags: ["Budget"] }),
  makeItem("vn1", { source_app: "voice_note", source_app_label: "Voice note", started_at: at(10), status: "audio_only", transcript: none, opened: false }),
  makeItem("tm1", { source_app: "microsoft_teams", started_at: at(2), status: "failed", transcript: { ...none, final_status: "failed" } }),
  makeItem("up1", { source_app: "zoom", started_at: at(23, 8), status: "uploading", transcript: none, opened: false }),
  makeItem("old", { source_app: "zoom", started_at: at(19), status: "processing", transcript: { ...none, final_status: "processing" } }),
  makeItem("gone", { deleted: true }),
];
const prepared = () => prepare(ITEMS, { now: NOW.getTime(), imported: new Set(["vn1"]) });

describe("a recording's status, one of four", () => {
  it("failed first, then transcribed, processing (uploading or under way), else not transcribed (audio only, nothing asked)", () => {
    expect(ITEMS.slice(0, 7).map(statusOf)).toEqual(["transcribed", "transcribed", "transcribed", "not_transcribed", "failed", "processing", "processing"]);
    expect(statusOf(makeItem("u", { status: "uploaded", transcript: none }))).toBe("not_transcribed");
  });
  it("an app the contract doesn't name is in Recordings (Source other, REC-02), as the server files it; WhatsApp Web is WhatsApp", () => {
    expect(sourceOf(makeItem("u", { source_app: "facetime", source_app_label: "FaceTime" }))).toEqual({ value: "other", label: "Recordings" });
    expect(sourceOf({ ...makeItem("s"), facets: { source: "carrier_pigeon" } } as LibraryItem)).toEqual({ value: "other", label: "Recordings" });
    expect(sourceOf(makeItem("w", { source_app: "whatsapp_web" }))).toEqual({ value: "whatsapp", label: "WhatsApp" });
    expect(sourceOf(makeItem("n", { source_app: undefined }))).toEqual({ value: "other", label: "Recordings" });
  });
  it("the server's facet when it sends one", () => {
    expect(statusOf({ ...makeItem("s"), facets: { status: "processing" } } as LibraryItem)).toBe("processing");
  });
});

describe("Needs you", () => {
  it("failed, or still processing more than 24 hours after its current attempt began (else after it ended, else started)", () => {
    const now = NOW.getTime();
    expect(ITEMS.filter((i) => needsYou(i, now)).map((i) => i.id)).toEqual(["tm1", "old"]);
    const at = (ms: number) => new Date(now - ms).toISOString();
    const processing = (extra: Partial<LibraryItem>) => ({ ...makeItem("p", { status: "processing", transcript: { ...none, final_status: "processing" }, started_at: at(3 * STUCK_MS) }), ...extra }) as LibraryItem;
    // From when it ended, not when it started; exactly 24 hours is not stuck yet.
    expect(needsReason(processing({ ended_at: at(STUCK_MS - 60_000) }), now)).toBeNull();
    expect(needsReason(processing({ ended_at: at(STUCK_MS) }), now)).toBeNull();
    expect(needsReason(processing({ ended_at: at(STUCK_MS + 60_000) }), now)).toBe("stuck");
    // A retry starts the clock again: the current attempt's start counts, however long ago it ended.
    expect(needsReason(processing({ ended_at: at(20 * STUCK_MS), processing_since: at(60 * 60_000) }), now)).toBeNull();
    expect(needsReason(processing({ ended_at: at(STUCK_MS - 60_000), processing_since: at(STUCK_MS + 60_000) }), now)).toBe("stuck");
    // Neither: from when it started.
    expect(needsReason(processing({}), now)).toBe("stuck");
  });
  it("one reason each, the first that holds: waiting (a call still to keep or discard), failed, stuck", () => {
    expect(needsReason(makeItem("w", { status: "recording", transcript: none }), NOW.getTime())).toBe("waiting");
    expect(needsReason(ITEMS[4], NOW.getTime())).toBe("failed");
    expect(needsReason(ITEMS[6], NOW.getTime())).toBe("stuck");
    expect(needsReason(ITEMS[7], NOW.getTime())).toBeNull();
  });
  it("contract 2.0.0-z: a call is waiting only once it is over (ended_at) or started more than 4 hours ago", () => {
    const now = NOW.getTime();
    const ago = (ms: number) => new Date(now - ms).toISOString();
    const call = (extra: Partial<LibraryItem>) => makeItem("live", { source_app: "zoom", status: "recording", transcript: none, ...extra });
    // A call still being recorded (no end, started 3 minutes ago) needs nothing yet, and Needs you doesn't count it.
    const live = call({ started_at: ago(3 * 60_000) });
    expect(needsReason(live, now)).toBeNull();
    expect(needsYouCount([live], { waiting: 0, failedUploads: 0 }, now)).toBe(0);
    // Once its end is sent, it is.
    expect(needsReason(call({ started_at: ago(3 * 60_000), ended_at: ago(60_000) }), now)).toBe("waiting");
    // Without an end: exactly 4 hours is not yet, 4 hours and a second is.
    expect(needsReason(call({ started_at: ago(4 * 3_600_000) }), now)).toBeNull();
    expect(needsReason(call({ started_at: ago(4 * 3_600_000 + 1000) }), now)).toBe("waiting");
    // The server's "waiting" wins; any other state it sent may be stale (synced while the call ran), so the clock still
    // moves it on.
    expect(needsReason(call({ started_at: ago(60_000), facets: { state: "waiting" } }), now)).toBe("waiting");
    expect(needsReason(call({ started_at: ago(4 * 3_600_000 + 1000), facets: { state: "waiting_to_upload" } }), now)).toBe("waiting");
    expect(needsReason(call({ started_at: ago(3 * 60_000), facets: { state: "waiting_to_upload" } }), now)).toBeNull();
    expect(needsReason(call({ started_at: ago(3 * 60_000), ended_at: ago(60_000), facets: { state: "waiting_to_upload" } }), now)).toBe("waiting");
  });
  it("counts the calls waiting and the uploads that failed on this computer on top", () => {
    expect(needsYouCount(ITEMS, { waiting: 2, failedUploads: 1 }, NOW.getTime())).toBe(5);
  });
});

describe("the library views", () => {
  it("All, Needs you, Unread, Important, Audio only (Not transcribed is Audio only since v2.1); a deleted recording is in none", () => {
    const { facts } = prepared();
    expect(LIBRARY_VIEWS).toEqual(["all", "needs", "unread", "important", "audio_only"]);
    expect(libraryViewCounts(facts)).toEqual({ all: 7, needs: 2, unread: 2, important: 1, audio_only: 1 });
    // Audio only is Status's not_transcribed: the same recordings, so the view and the filter agree.
    expect(facts.filter((f) => inLibraryView(f, "audio_only")).map((f) => f.item.id))
      .toEqual(facts.filter((f) => f.values.status[0] === "not_transcribed").map((f) => f.item.id));
    expect(facts.filter((f) => inLibraryView(f, "unread")).map((f) => f.item.id)).toEqual(["vn1", "up1"]);
  });
  it("opened on this computer is read at once, before the server says so", () => {
    const { facts } = prepare(ITEMS, { now: NOW.getTime(), read: new Set(["vn1"]) });
    expect(facts.filter((f) => inLibraryView(f, "unread")).map((f) => f.item.id)).toEqual(["up1"]);
  });
});

describe("the kinds and the page's tabs (contract 2.0.0-q)", () => {
  it("one kind each from its Source, the server's when it sent one; the kind tabs add up to All; Other only while it has some", () => {
    const { facts } = prepared();
    const live = facts.filter((f) => inLibraryView(f, "all"));
    // vn1 came in as a file here (Imported): a voice note's app, but Other.
    expect(Object.fromEntries(live.map((f) => [f.item.id, kindOf(f)]))).toEqual({ wa1: "call", wa2: "call", zo1: "meeting", vn1: "other", tm1: "meeting", up1: "meeting", old: "meeting" });
    const counts = tabCounts(live);
    expect(counts).toEqual({ all: 7, calls: 2, meetings: 4, voice_notes: 0, other: 1 });
    expect(counts.calls + counts.meetings + counts.voice_notes + counts.other).toBe(counts.all);
    expect(live.filter((f) => inTab(f, "other")).map((f) => f.item.id)).toEqual(["vn1"]);
    // REC-02: the other kind's tab is Recordings: Record now's recordings in the room are there (Source "other").
    expect(LIBRARY_TAB_NAMES.other).toBe("Recordings");
    expect(shownTabs(counts, "all")).toEqual(["all", "calls", "meetings", "voice_notes", "other"]);
    // Voice notes always shows, at 0 too; Other only while it has recordings, or while it is the open tab.
    expect(shownTabs({ ...counts, other: 0 }, "all")).toEqual(["all", "calls", "meetings", "voice_notes"]);
    expect(shownTabs({ ...counts, other: 0 }, "other")).toEqual(["all", "calls", "meetings", "voice_notes", "other"]);
    // The server's kind wins; one this app doesn't know, or none, is worked out from the Source; an unknown Source is Other.
    expect(kindOfItem({ ...makeItem("k"), facets: { source: "zoom", kind: "call" } } as LibraryItem, "zoom")).toBe("call");
    expect(kindOfItem({ ...makeItem("k"), facets: { source: "zoom", kind: "podcast" } } as LibraryItem, "zoom")).toBe("meeting");
    expect(["whatsapp", "google_meet", "voice_note", "imported", "carrier_pigeon"].map(kindOfSource)).toEqual(["call", "meeting", "voice_note", "other", "other"]);
  });

  it("REC-02: Record now's recording in the room is in Recordings, a voice note in Voice notes, and the tabs still add up", () => {
    const items = [
      makeItem("room", { source_app: "other", source_app_label: "Other", source_device: "desktop" }),
      makeItem("note", { source_app: "voice_note", source_app_label: "Voice note", source_device: "desktop" }),
      makeItem("call", { source_app: "zoom", source_app_label: "Zoom", source_device: "desktop" }),
    ];
    const { facts } = prepare(items, { now: NOW.getTime() });
    expect(Object.fromEntries(facts.map((f) => [f.item.id, kindOf(f)]))).toEqual({ room: "other", note: "voice_note", call: "meeting" });
    const counts = tabCounts(facts);
    expect(counts).toEqual({ all: 3, calls: 0, meetings: 1, voice_notes: 1, other: 1 });
    expect(counts.calls + counts.meetings + counts.voice_notes + counts.other).toBe(counts.all);
    expect(facts.filter((f) => inTab(f, "other")).map((f) => f.item.id)).toEqual(["room"]);
    expect(shownTabs(counts, "all").map((tab) => LIBRARY_TAB_NAMES[tab])).toEqual(["All", "Calls", "Meetings", "Voice notes", "Recordings"]);
  });
});

describe("each section's options with their counts", () => {
  const counts = (spec: FilterSpec = {}) => {
    const { facts, names } = prepared();
    return facetCounts(facts, spec, names, NOW.getTime());
  };
  const table = (options: { label: string; count: number }[]) => Object.fromEntries(options.map((o) => [o.label, o.count]));
  const pairs = (options: { label: string; count: number }[]) => options.map((o) => [o.label, o.count]);

  it("Date: Today, Last 7 days, This month, Custom, in that order", () => {
    // Last 7 days on Monday the 23rd: the 17th to the 23rd.
    expect(pairs(counts().date)).toEqual([["Today", 2], ["Last 7 days", 5], ["This month", 7], ["Custom", 0]]);
  });
  it("Source: WhatsApp Web counts as WhatsApp; Imported is the server's word; most first", () => {
    expect(pairs(counts().source)).toEqual([["Zoom", 3], ["WhatsApp", 2], ["Imported", 1], ["Teams", 1]]);
  });
  it("Device and Status keep their own order; Project and Language most first", () => {
    expect(pairs(counts().device)).toEqual([["Phone", 1], ["Desktop", 5], ["Web", 1]]);
    expect(pairs(counts().status)).toEqual([["Transcribed", 3], ["Audio only", 1], ["In progress", 2], ["Failed", 1]]);
    expect(pairs(counts().project)).toEqual([["No project", 5], ["Acme", 2]]);
    expect(pairs(counts().language)).toEqual([["Unknown", 6], ["Urdu", 1]]);
  });
  it("Marked (each offered also at 0, ties A–Z), Labels and Bookmarks whatever their case", () => {
    expect(pairs(counts().marked)).toEqual([["Important", 1], ["Keep forever", 1], ["Pinned", 1]]);
    expect(pairs(counts().labels)).toEqual([["Q4", 2], ["Invoices", 1]]);
    expect(pairs(counts().bookmarks)).toEqual([["Any bookmark", 1], ["Budget", 1]]);
  });
  it("every project and label is offered, empty ones too; a subfolder counts in the folder above it", () => {
    const items = [...ITEMS, makeItem("eu", { client: { id: "c2", name: "Acme EU" }, started_at: at(23) })];
    const { facts, names } = prepare(items, {
      now: NOW.getTime(), projects: [{ id: "c1", name: "Acme" }, { id: "c2", name: "Acme EU", parent_id: "c1" }, { id: "c3", name: "Zed" }],
      lists: [{ key: "q4", name: "Q4" }, { key: "later", name: "Later" }],
    });
    const c = facetCounts(facts, {}, names, NOW.getTime());
    expect(pairs(c.project)).toEqual([["No project", 5], ["Acme", 3], ["Acme EU", 1], ["Zed", 0]]);
    expect(pairs(c.labels)).toEqual([["Q4", 2], ["Invoices", 1], ["Later", 0]]);
    expect(filterFacts(facts, toggleValue({}, "project", "c1"), NOW.getTime()).map((f) => f.item.id)).toEqual(["wa1", "zo1", "eu"]);
  });
  it("a section's counts follow the other sections, never its own ticks", () => {
    const c = counts(toggleValue({}, "source", "whatsapp"));
    // Source still offers every source with its own count.
    expect(table(c.source).Zoom).toBe(3);
    // The others count only WhatsApp's two.
    expect(table(c.device)).toEqual({ Phone: 1, Desktop: 0, Web: 1 });
    expect(table(c.date)).toEqual({ Today: 1, "Last 7 days": 2, "This month": 2, Custom: 0 });
  });
  it("is not counts the same way: the other sections count what it keeps", () => {
    const c = counts(setNot(toggleValue({}, "source", "zoom"), "source", true));
    expect(table(c.source).Zoom).toBe(3);
    expect(table(c.status)).toEqual({ Transcribed: 2, "Audio only": 1, "In progress": 0, Failed: 1 });
  });
  it("a ticked value stays offered when nothing has it any more", () => {
    // Most first, the one at 0 last: offered, to take off again or for "is not".
    expect(pairs(counts(toggleValue({}, "labels", "gone")).labels)).toEqual([["Q4", 2], ["Invoices", 1], ["gone", 0]]);
  });
  it("options are offered from the whole library, so the search never takes one away", () => {
    const { facts, names } = prepared();
    const searched = facts.filter((f) => f.item.id === "wa1");
    const c = facetCounts(searched, {}, names, NOW.getTime(), undefined, facts);
    expect(pairs(c.source)).toEqual([["WhatsApp", 1], ["Imported", 0], ["Teams", 0], ["Zoom", 0]]);
  });
});

describe("is, is not, and dates", () => {
  const ids = (spec: FilterSpec) => {
    const { facts } = prepared();
    return filterFacts(facts, spec, NOW.getTime()).map((f) => f.item.id);
  };
  it("ticks inside a section add up; sections narrow each other", () => {
    expect(ids(toggleValue(toggleValue({}, "source", "whatsapp"), "source", "microsoft_teams"))).toEqual(["wa1", "wa2", "tm1"]);
    expect(ids(toggleValue(toggleValue({}, "source", "zoom"), "project", "c1"))).toEqual(["zo1"]);
  });
  it("is not keeps the recordings that have none of the values", () => {
    expect(ids(setNot(toggleValue({}, "source", "zoom"), "source", true))).toEqual(["wa1", "wa2", "vn1", "tm1"]);
    expect(ids(setNot(toggleValue({}, "labels", "q4"), "labels", true))).toEqual(["zo1", "vn1", "tm1", "up1", "old"]);
  });
  it("Today, Last 7 days, This month and a Custom range of days, both ends kept; Date is not too", () => {
    expect(ids(setDate({}, "today"))).toEqual(["wa1", "up1"]);
    expect(ids(setDate({}, "last_7_days"))).toEqual(["wa1", "wa2", "zo1", "up1", "old"]);
    expect(ids(setDate({}, "custom", { from: "2026-11-10", to: "2026-11-18" }))).toEqual(["zo1", "vn1"]);
    expect(ids(setNot(setDate({}, "today"), "date", true))).toEqual(["wa2", "zo1", "vn1", "tm1", "old"]);
    expect(dateRange("this_month", NOW.getTime())).toEqual({ from: "2026-11-01", to: "2026-11-30" });
    expect(dateRange("this_month", new Date(2026, 1, 3, 12).getTime())).toEqual({ from: "2026-02-01", to: "2026-02-28" });
  });
  it("days are counted in the time zone given", () => {
    // 20:00 UTC on the 22nd is the 23rd in Karachi (UTC+5).
    const late = prepare([makeItem("k", { started_at: "2026-11-22T20:00:00Z" })], { now: Date.parse("2026-11-23T10:00:00Z"), tz: "Asia/Karachi" });
    expect(late.facts[0].day).toBe("2026-11-23");
    expect(filterFacts(late.facts, setDate({}, "today"), Date.parse("2026-11-23T10:00:00Z"), "Asia/Karachi")).toHaveLength(1);
  });
  it("a Custom date with no end chosen is not on; Any time clears Date", () => {
    expect(activeSections(setDate({}, "custom"))).toEqual([]);
    expect(activeSections(setDate(setDate({}, "today"), null))).toEqual([]);
  });
});

describe("the search", () => {
  const { facts } = prepare([
    makeItem("a", { title: "Budget call with Acme", transcript: { ...none, preview: "We agreed the invoice." } }),
    makeItem("b", { title: "Standup", transcript: { ...none, preview: "Budget for Acme next week." } }),
    makeItem("c", { title: "Clause review", transcript: { ...none, preview: "Page four." }, client: { id: "p2", name: "Contracts" } }),
    makeItem("d", { title: "Kick-off", transcript: none, client: { id: "p3", name: "Northwind" } }),
  ], { now: NOW.getTime(), projects: [{ id: "p1", name: "Qureshi Holdings" }, { id: "p2", name: "Contracts", parent_id: "p1" }, { id: "p3", name: "Northwind" }] });
  const found = (q: string) => facts.filter((f) => matchesSearch(f, searchWords(q))).map((f) => f.item.id);
  it("every word somewhere among the title, the transcript and the project path, whatever the case", () => {
    expect(found("budget acme")).toEqual(["a", "b"]);
    expect(found("invoice")).toEqual(["a"]);
    // The words may be in different places: Acme in the title, invoice in the transcript.
    expect(found("ACME invoice")).toEqual(["a"]);
    // Every word somewhere: one missing is no match.
    expect(found("acme zebra")).toEqual([]);
  });
  it("the project path: the project's name and the folders above it, with the title and the transcript", () => {
    expect(found("northwind")).toEqual(["d"]);
    // A folder's name finds the recordings in its subfolders.
    expect(found("qureshi")).toEqual(["c"]);
    expect(found("holdings contracts")).toEqual(["c"]);
    expect(found("CONTRACTS")).toEqual(["c"]);
    // A word in the project and another in the title, or in the transcript.
    expect(found("contracts clause")).toEqual(["c"]);
    expect(found("qureshi four")).toEqual(["c"]);
    expect(found("northwind clause")).toEqual([]);
    // No project: nothing to match.
    expect(found("no project")).toEqual([]);
  });
  it("Urdu spellings are one, as the server folds them, in the title, the transcript and the project path alike", () => {
    // Arabic Kaf and Keheh, Arabic Yeh and Farsi Yeh, Heh and Heh Goal, harakat, Arabic-Indic digits.
    expect(foldText("كتاب")).toBe(foldText("کتاب"));
    expect(foldText("علي")).toBe("علی");
    expect(foldText("مُلاقات")).toBe("ملاقات");
    expect(foldText("شاه")).toBe("شاہ");
    expect(foldText("۲۰۲۶ ٣")).toBe("2026 3");
    expect(foldText("Acme")).toBe("acme");
    // One character at a time, as the server's mb_strtolower: a word-final Σ is σ (a whole-string lower case gives ς).
    expect(foldText("ΟΔΟΣ")).toBe("οδοσ");
    expect("ΟΔΟΣ".toLowerCase()).toBe("οδος");
    const { facts: urdu } = prepare([
      makeItem("t", { title: "كراچی کی ملاقات", transcript: none }),
      makeItem("x", { title: "Call", transcript: { ...none, preview: "قيمت پر بات ہوئی" } }),
      makeItem("p", { title: "Call", transcript: none, client: { id: "u2", name: "كراچي دفتر" } }),
    ], { now: NOW.getTime(), projects: [{ id: "u1", name: "پاکستان" }, { id: "u2", name: "كراچي دفتر", parent_id: "u1" }] });
    const hit = (q: string) => urdu.filter((f) => matchesSearch(f, searchWords(q))).map((f) => f.item.id);
    expect(hit("کراچی")).toEqual(["t", "p"]);
    expect(hit("قیمت")).toEqual(["x"]);
    expect(hit("دفتر پاکستان")).toEqual(["p"]);
  });
  it("the words as the server reads them: a quoted phrase is one, punctuation round a word goes, each once, at most 8", () => {
    expect(searchWords('"budget call" acme')).toEqual(["budget call", "acme"]);
    expect(searchWords("(acme) +invoice- ACME")).toEqual(["acme", "invoice"]);
    expect(searchWords("a b c d e f g h i j")).toHaveLength(8);
    expect(searchWords(`${"x".repeat(80)} y`)[0]).toHaveLength(64);
    expect(found('"budget call"')).toEqual(["a"]);
    expect(found('"call budget"')).toEqual([]);
  });
  it("one character, or only punctuation, is no search", () => {
    expect(searchWords("a")).toEqual([]);
    expect(searchWords("--")).toEqual([]);
    expect(found("x")).toEqual(["a", "b", "c", "d"]);
  });
});

describe("the pills, and a filter set kept or read", () => {
  it("say the section, is not, and the values in their words; × clears the section", () => {
    const { names } = prepared();
    let spec = toggleValue(toggleValue({}, "source", "whatsapp"), "source", "zoom");
    expect(pillWords(spec, "source", names)).toBe("Source: WhatsApp, Zoom");
    spec = setNot(spec, "source", true);
    expect(pillWords(spec, "source", names)).toBe("Source is not: WhatsApp, Zoom");
    expect(pillWords(setDate({}, "last_7_days"), "date", names)).toBe("Date: Last 7 days");
    expect(activeSections(clearSection(spec, "source"))).toEqual([]);
  });
  it("kept without empty sections and with every op; read back leaving out what this app doesn't know", () => {
    expect(cleanSpec({ source: { values: ["zoom"] }, labels: { op: "is_not", values: [] } })).toEqual({ source: { op: "is", values: ["zoom"] } });
    expect(readSpec({ source: { op: "is_not", values: ["zoom", 3] }, colour: { values: ["red"] }, date: { values: ["next_year"] }, marked: { op: "maybe", values: ["pinned"] } }))
      .toEqual({ source: { op: "is_not", values: ["zoom"] }, marked: { op: "is", values: ["pinned"] } });
    expect(readSpec(null)).toEqual({});
  });
});

describe("speed", () => {
  // D-215 held the work to 200 ms of processor time; a busy Intel runner still took 207 ms for what takes 40 ms here, as
  // processor time on a shared machine grows with its load too. So the work is counted, not timed: every recording, and
  // its facts, are read through a counter, the same count on any computer. Filtering and counting go through the list
  // once a section, so a recording costs as many reads in 8,000 as in 2,000 (a look through the list for each recording
  // would cost each one thousands more); and the day's formatter is made once a run, not once a recording.
  const apps = ["whatsapp", "zoom", "google_meet", "microsoft_teams", "voice_note", "phone_call"];
  const library = (n: number) => Array.from({ length: n }, (_, i) => makeItem(`r${i}`, {
    source_app: apps[i % apps.length], source_device: (["phone", "desktop", "web"] as const)[i % 3], started_at: at(1 + (i % 28)),
    client: i % 4 ? { id: `c${i % 9}`, name: `Project ${i % 9}` } : null, labels: i % 5 ? [`L${i % 12}`] : [], pinned: i % 17 === 0, tags: i % 7 ? [] : ["t"],
    marker_count: i % 7 ? 0 : 1, language_chip: ["UR", "EN", "UR+EN"][i % 3], important: i % 11 === 0, opened: i % 3 !== 0,
    title: `Call ${i} about budget`, transcript: { ...none, final_status: "completed", preview: `Words of call ${i}, the invoice and the plan.` },
  }));
  const spec: FilterSpec = {
    date: { op: "is", values: ["this_month"] }, source: { op: "is", values: ["whatsapp", "zoom"] }, labels: { op: "is_not", values: ["l3"] },
    status: { op: "is", values: ["transcribed"] },
  };
  /** Prepares, searches, filters and counts n recordings: the reads each recording cost, and the formatters made. */
  const work = (n: number) => {
    const many = library(n);
    let reads = 0;
    const counted = <T extends object>(o: T): T => new Proxy(o, { get: (target, key, receiver) => { reads += 1; return Reflect.get(target, key, receiver); } });
    const formatters = vi.spyOn(Intl, "DateTimeFormat");
    try {
      const { facts, names } = prepare(many.map(counted), { now: NOW.getTime() });
      const all = facts.map(counted);
      const searched = all.filter((f) => matchesSearch(f, searchWords("call budget")));
      const shown = filterFacts(searched, spec, NOW.getTime());
      const counts = facetCounts(searched, spec, names, NOW.getTime(), undefined, all);
      return { perRecording: reads / n, formatters: formatters.mock.calls.length, shown, counts };
    } finally {
      formatters.mockRestore();
    }
  };

  it("filters 2,000 recordings and counts every section in a few passes over them, the same work a recording at 8,000", () => {
    const two = work(2000);
    const eight = work(8000);
    expect(two.shown.length).toBeGreaterThan(0);
    expect(two.counts.source.length).toBe(apps.length);
    expect(eight.perRecording).toBeLessThan(two.perRecording * 1.05);
    expect(two.perRecording).toBeLessThan(80);
    expect(eight.formatters).toBe(two.formatters);
  });
});
