import { beforeEach, describe, expect, it } from "vitest";
import { DEFAULT_CHOICE, groupBy, groupPick, loadChoice, loadOpened, rememberOpened, saveChoice, sourceOne, toggleGroup } from "./libraryGroups";
import { sortItems } from "./library";
import { makeItem } from "../test/fixtures";

const now = new Date("2026-11-08T12:00:00");
const items = [
  makeItem("a", { started_at: "2026-11-08T09:00:00", client: { id: "c1", name: "Acme" }, language_chip: "UR", duration_ms: 10_000 }),
  makeItem("b", { started_at: "2026-11-07T09:00:00", client: null, language_chip: "Auto", duration_ms: 90_000 }),
  makeItem("c", { started_at: "2026-10-01T09:00:00", client: { id: "c2", name: "Beta" }, language_chip: "EN", duration_ms: null }),
];

beforeEach(() => window.localStorage.clear());

describe("Group by", () => {
  it("groups by date in time order, reversed for Oldest", () => {
    expect(groupBy(sortItems(items, "newest"), "date", "newest", now).map((g) => [g.label, g.items.length])).toEqual([["Today", 1], ["Yesterday", 1], ["Earlier", 1]]);
    expect(groupBy(sortItems(items, "oldest"), "date", "oldest", now).map((g) => g.label)).toEqual(["Earlier", "Yesterday", "Today"]);
    expect(groupBy(sortItems(items, "longest"), "date", "longest", now).map((g) => g.label)).toEqual(["Today", "Yesterday", "Earlier"]);
  });

  it("puts the catch-all group last and the rest A–Z", () => {
    expect(groupBy(items, "project", "newest", now).map((g) => g.label)).toEqual(["Acme", "Beta", "No project"]);
    expect(groupBy(items, "language", "newest", now).map((g) => g.label)).toEqual(["EN", "UR", "Automatic"]);
  });

  it("groups by app: the server's name, an app without one in words, voice notes together, none in Recordings, last (REC-02)", () => {
    const apps = [
      makeItem("w", { source_app: "whatsapp", source_app_label: "WhatsApp" }),
      makeItem("s", { source_app: "signal_call", source_app_label: undefined }),
      makeItem("z", { source_app: "zoom", source_app_label: undefined }),
      makeItem("n", { source_app: undefined, source_app_label: undefined }),
      makeItem("v", { source_app: "voice_note", source_app_label: "Voice note" }),
      makeItem("v2", { source_app: "voice_note", source_app_label: undefined }),
    ];
    expect(groupBy(apps, "app", "newest", now).map((g) => [g.label, g.items.map((i) => i.id)])).toEqual([
      ["Signal call", ["s"]], ["Voice notes", ["v", "v2"]], ["WhatsApp", ["w"]], ["Zoom", ["z"]], ["Recordings", ["n"]],
    ]);
  });

  it("REC-02: Record now's recordings in the room (Source other, which the server names Other) group as Recordings", () => {
    const apps = [
      makeItem("r", { source_app: "other", source_app_label: "Other" }),
      makeItem("r2", { source_app: "other", source_app_label: undefined }),
      makeItem("v", { source_app: "voice_note", source_app_label: "Voice note" }),
    ];
    expect(groupBy(apps, "app", "newest", now).map((g) => [g.label, g.items.map((i) => i.id)])).toEqual([["Voice notes", ["v"]], ["Recordings", ["r", "r2"]]]);
  });

  it("REC-02: one recording's Source is singular (the table's App column): a Recording, a Voice note, the app's name", () => {
    expect(sourceOne(makeItem("r", { source_app: "other", source_app_label: "Other" }))).toBe("Recording");
    expect(sourceOne(makeItem("n", { source_app: undefined, source_app_label: undefined }))).toBe("Recording");
    expect(sourceOne(makeItem("v", { source_app: "voice_note", source_app_label: "Voice note" }))).toBe("Voice note");
    expect(sourceOne(makeItem("w", { source_app: "whatsapp", source_app_label: "WhatsApp" }))).toBe("WhatsApp");
    expect(sourceOne(makeItem("s", { source_app: "signal_call", source_app_label: undefined }))).toBe("Signal call");
  });

  it("MX-219: by status, a recording kept as audio only has a group of its own, never Transcribing nor Needs you", () => {
    const none = { final_status: null, final_transcript_id: null, live_available: false, preview: null };
    const each = [
      makeItem("ready"),
      makeItem("kept", { status: "audio_only", transcript: none, facets: { status: "not_transcribed", state: "audio_only" } }),
      makeItem("making", { status: "processing", transcript: { ...none, final_status: "processing" } }),
      makeItem("failed", { status: "failed", transcript: { ...none, final_status: "failed" } }),
      makeItem("silent", { transcript: { ...none, final_status: "failed", final_error_code: "no_audio" } }),
    ];
    expect(groupBy(each, "status", "newest", now).map((g) => [g.label, g.items.map((i) => i.id)])).toEqual([
      ["Needs you", ["failed", "silent"]], ["Transcribing", ["making"]], ["Audio only", ["kept"]], ["Ready", ["ready"]],
    ]);
  });

  it("is one headerless group for None, and nothing for nothing", () => {
    expect(groupBy(items, "none", "newest", now)).toEqual([{ key: "none", label: "", items }]);
    expect(groupBy([], "date", "newest", now)).toEqual([]);
  });

  it("sorts the shortest first with unknown lengths last", () => {
    expect(sortItems(items, "shortest").map((i) => i.id)).toEqual(["a", "b", "c"]);
  });
});

describe("the header's box", () => {
  it("is all, some or none, and ticks the whole group or puts it back", () => {
    expect(groupPick(items, new Set())).toBe("none");
    expect(groupPick(items, new Set(["a"]))).toBe("some");
    expect(groupPick(items, new Set(["a", "b", "c"]))).toBe("all");
    expect([...toggleGroup(items, new Set(["a", "x"]))].sort()).toEqual(["a", "b", "c", "x"]);
    expect([...toggleGroup(items, new Set(["a", "b", "c", "x"]))]).toEqual(["x"]);
  });
});

describe("remembered per view", () => {
  it("keeps each view's choice and falls back to Date and Newest", () => {
    expect(loadChoice("all")).toEqual(DEFAULT_CHOICE);
    saveChoice("all", { group: "project", sort: "longest" });
    saveChoice("inbox", { group: "none", sort: "title" });
    expect(loadChoice("all")).toEqual({ group: "project", sort: "longest" });
    expect(loadChoice("inbox")).toEqual({ group: "none", sort: "title" });
    window.localStorage.setItem("echoledger-library-view", JSON.stringify({ all: { group: "colour", sort: "random" } }));
    expect(loadChoice("all")).toEqual(DEFAULT_CHOICE);
    window.localStorage.setItem("echoledger-library-view", "not json");
    expect(loadChoice("all")).toEqual(DEFAULT_CHOICE);
  });

  it("remembers when recordings were opened, newest kept", () => {
    rememberOpened("a", 1);
    rememberOpened("b", 2);
    expect(loadOpened()).toEqual({ a: 1, b: 2 });
    expect(sortItems(items, "opened", loadOpened()).map((i) => i.id)).toEqual(["b", "a", "c"]);
  });
});
