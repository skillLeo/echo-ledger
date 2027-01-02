import { describe, expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import type { LibraryItem } from "./ipc";
import { bookmarksOf, dayGroup, filterByTag, groupItems, itemState, libraryTags, namedVersion, namesIn, recordingName, searchItems, sortItems } from "./library";
import { rowState } from "../v2/library/model";

function item(id: string, extra: Partial<LibraryItem> = {}): LibraryItem {
  return { id, deleted: false, updated_at: "2026-10-24T00:00:00Z", ...extra } as LibraryItem;
}

describe("searchItems", () => {
  const items = [
    item("a", { title: "Google Meet call", transcript: { final_status: "completed", final_transcript_id: null, live_available: false, preview: "Let us discuss the invoice" } }),
    item("b", { title: "Voice note", client: { id: "c1", name: "Acme Holdings" } }),
  ];

  it("matches titles, transcript text and client names, ignoring case", () => {
    expect(searchItems(items, "MEET").map((i) => i.id)).toEqual(["a"]);
    expect(searchItems(items, "invoice").map((i) => i.id)).toEqual(["a"]);
    expect(searchItems(items, "acme").map((i) => i.id)).toEqual(["b"]);
  });

  it("returns everything for a blank query and nothing for no match", () => {
    expect(searchItems(items, "  ")).toHaveLength(2);
    expect(searchItems(items, "zzz")).toHaveLength(0);
  });
});

describe("sortItems", () => {
  const items = [
    item("old", { title: "Beta", started_at: "2026-10-01T10:00:00Z", duration_ms: 1000 }),
    item("new", { title: "Alpha", started_at: "2026-10-20T10:00:00Z", duration_ms: 5000 }),
    item("mid", { title: "Gamma", started_at: "2026-10-10T10:00:00Z", duration_ms: 9000 }),
  ];

  it("sorts by time, length and title without mutating the input", () => {
    expect(sortItems(items, "newest").map((i) => i.id)).toEqual(["new", "mid", "old"]);
    expect(sortItems(items, "oldest").map((i) => i.id)).toEqual(["old", "mid", "new"]);
    expect(sortItems(items, "longest").map((i) => i.id)).toEqual(["mid", "new", "old"]);
    expect(sortItems(items, "title").map((i) => i.id)).toEqual(["new", "old", "mid"]);
    expect(items.map((i) => i.id)).toEqual(["old", "new", "mid"]);
  });
});

describe("a recording's name (D-031)", () => {
  it("is its title, or Recording when it has none", () => {
    expect(recordingName("Kick-off")).toBe("Kick-off");
    expect(recordingName("  Kick-off ")).toBe("Kick-off");
    for (const none of [null, undefined, "", "   "]) expect(recordingName(none)).toBe("Recording");
  });
});

describe("grouping", () => {
  const now = new Date(2026, 9, 24, 12, 0, 0);

  it("labels days relative to now", () => {
    expect(dayGroup(new Date(2026, 9, 24, 9, 0).toISOString(), now)).toBe("Today");
    expect(dayGroup(new Date(2026, 9, 23, 23, 0).toISOString(), now)).toBe("Yesterday");
    expect(dayGroup(new Date(2026, 9, 20, 9, 0).toISOString(), now)).toBe("This week");
    expect(dayGroup(new Date(2026, 8, 1, 9, 0).toISOString(), now)).toBe("Earlier");
    expect(dayGroup(undefined, now)).toBe("Earlier");
  });

  it("groups sorted items under headings, and keeps other sorts flat", () => {
    const items = [
      item("a", { started_at: new Date(2026, 9, 24, 9, 0).toISOString() }),
      item("b", { started_at: new Date(2026, 9, 24, 8, 0).toISOString() }),
      item("c", { started_at: new Date(2026, 8, 1, 8, 0).toISOString() }),
    ];
    expect(groupItems(items, "newest", now).map((g) => [g.label, g.items.length])).toEqual([["Today", 2], ["Earlier", 1]]);
    expect(groupItems(items, "title", now)).toEqual([{ label: null, items }]);
    expect(groupItems([], "newest", now)).toEqual([]);
  });
});

describe("itemState", () => {
  it("maps server statuses to ready / processing / failed", () => {
    expect(itemState({ status: "completed" })).toBe("ready");
    expect(itemState({ status: "processing" })).toBe("processing");
    expect(itemState({ status: "completed", transcript: { final_status: "failed", final_transcript_id: null, live_available: false, preview: null } })).toBe("failed");
    expect(itemState({ status: "failed" })).toBe("failed");
  });

  it("MX-219: a recording kept as audio only is that, not one whose text is being made", () => {
    const none = { final_status: null, final_transcript_id: null, live_available: false, preview: null };
    const kept = { status: "audio_only", transcript: none };
    expect(itemState({ ...kept, facets: { status: "not_transcribed", state: "audio_only" } })).toBe("audio_only");
    // A list saved here before the server sent its words for it: by the session's own status.
    expect(itemState(kept)).toBe("audio_only");
    expect(itemState({ ...kept, transcript: undefined })).toBe("audio_only");
    expect(itemState({ ...kept, facets: null })).toBe("audio_only");
    expect(itemState({ ...kept, facets: { status: "not_transcribed" } })).toBe("audio_only");
    // Asked for: from then on its text is being made, whether its transcript has a place yet or not.
    expect(itemState({ status: "processing", transcript: none, facets: { status: "processing", state: "transcribing" } })).toBe("processing");
    expect(itemState({ status: "processing", transcript: { ...none, final_status: "pending" }, facets: { status: "processing", state: "transcribing" } })).toBe("processing");
    // On its way up nobody here knows yet what was chosen for it.
    expect(itemState({ status: "uploading", transcript: none, facets: { status: "processing", state: "waiting_to_upload" } })).toBe("processing");
    // A start that failed is a failure, with its Try again; a finished text is ready.
    expect(itemState({ ...kept, transcript: { ...none, final_status: "failed" }, facets: { status: "failed", state: "failed" } })).toBe("failed");
    expect(itemState({ status: "completed", transcript: { ...none, final_status: "completed" }, facets: { status: "transcribed", state: "transcribed" } })).toBe("ready");
  });

  it("MX-219: says audio only for the same recordings as the newer Library and the server (web/tests/Fixtures/library-facets.json)", () => {
    const file = join(dirname(fileURLToPath(import.meta.url)), "..", "..", "..", "web", "tests", "Fixtures", "library-facets.json");
    type Row = { id: string; status: string; started_at: string; ended_at: string | null; final_status: string | null; facets: { status: string; state: string } };
    const { now: at, recordings } = JSON.parse(readFileSync(file, "utf8")) as { now: string; recordings: Row[] };
    const said = (id: (r: Row) => boolean) => recordings.filter(id).map((r) => r.id);
    const asItem = (r: Row) => ({ id: r.id, deleted: false, updated_at: r.started_at, started_at: r.started_at, ended_at: r.ended_at, status: r.status,
      transcript: { final_status: r.final_status, final_transcript_id: null, live_available: false, preview: null }, facets: r.facets }) as LibraryItem;
    const kept = said((r) => r.facets.state === "audio_only");
    expect(kept.length).toBeGreaterThan(1);
    expect(said((r) => itemState(asItem(r)) === "audio_only")).toEqual(kept);
    expect(said((r) => rowState(asItem(r), Date.parse(at))?.key === "audio_only")).toEqual(kept);
  });

  it("calls a recording without sound No audio, not failed", () => {
    expect(itemState({ status: "failed", transcript: { final_status: "failed", final_transcript_id: null, live_available: false, preview: null, final_error_code: "no_audio" } })).toBe("no_audio");
    expect(itemState({ status: "failed", transcript: { final_status: "failed", final_transcript_id: null, live_available: false, preview: null, final_error_code: "provider_rejected" } })).toBe("failed");
  });
});

describe("bookmark tags (B3)", () => {
  const items = [
    { id: "a", deleted: false, updated_at: "", title: "Kickoff", marker_count: 3, tags: ["Budget", "Deadline"] },
    { id: "b", deleted: false, updated_at: "", title: "Standup", marker_count: 1, tags: [] },
    { id: "c", deleted: false, updated_at: "", title: "Review" },
    { id: "d", deleted: true, updated_at: "", tags: ["Secret"] },
  ] as LibraryItem[];

  it("lists the tags in use, sorted, without deleted recordings", () => {
    expect(libraryTags(items)).toEqual(["Budget", "Deadline"]);
  });

  it("filters by any bookmark or by one tag", () => {
    expect(filterByTag(items, null)).toHaveLength(4);
    expect(filterByTag(items, "*").map((i) => i.id)).toEqual(["a", "b"]);
    expect(filterByTag(items, "Deadline").map((i) => i.id)).toEqual(["a"]);
  });

  it("finds recordings by tag in the search box", () => {
    expect(searchItems(items, "budget").map((i) => i.id)).toEqual(["a"]);
  });

  it("reads bookmarks from the session detail in time order and skips broken ones", () => {
    const detail = { markers: [{ id: "m2", at_ms: 9_000, tag: "Budget", note: null }, { id: "m1", at_ms: 1_000 }, { at_ms: "x" }, null] };
    expect(bookmarksOf(detail)).toEqual([
      { id: "m1", at_ms: 1_000, tag: null, note: null },
      { id: "m2", at_ms: 9_000, tag: "Budget", note: null },
    ]);
    expect(bookmarksOf({})).toEqual([]);
  });
});

describe("the names at the voices of a version of the text", () => {
  const names = { Me: "Sam", Client: "Jane", "Speaker 1": "Ahmed", A: "Sara" };
  const ofTracks = { Me: "Sam", Client: "Jane" };

  it("are for the version that the same answer calls the recording's final transcript", () => {
    expect(namedVersion({ transcript: { final_transcript_id: "t2" } })).toBe("t2");
    for (const detail of [{}, { transcript: null }, { transcript: {} }, { transcript: { final_transcript_id: null } }]) expect(namedVersion(detail)).toBeNull();
  });

  it.each([
    ["the version they are for", { id: "t2", kind: "final" }, "t2", names],
    ["an answer that says no version", { id: "t2", kind: "final" }, null, names],
    ["captions, while there is no final text", { id: "l1", kind: "live" }, "t2", names],
    ["no transcript on the page yet", null, "t2", names],
    ["the final text of a moment ago", { id: "t1", kind: "final" }, "t2", ofTracks],
    ["an earlier version", { id: "t1", kind: "previous" }, "t2", ofTracks],
    ["an earlier version, and an answer that says none", { id: "t1", kind: "previous" }, null, ofTracks],
    ["the very one, which is an earlier version by now", { id: "t2", kind: "previous" }, "t2", ofTracks],
    ["a second version", { id: "t1", kind: "alternate" }, "t2", ofTracks],
  ])("%s", (_, shown, of, stands) => {
    expect(namesIn(shown, names, of)).toEqual(stands);
  });
});
