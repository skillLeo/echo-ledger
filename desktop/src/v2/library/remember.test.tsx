// "Remember this for Khalid?" after a corrected name (md_people, card MA-10d): the question says what a Yes does, the server
// says whether the name is among the person's own words now, and a word with a number is never offered.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { LibraryItem, TranscriptDetail } from "../../lib/ipc";
import { newTerms } from "../../lib/player";
import { setPeopleNames } from "../../lib/placeNames";
import { setLanguage } from "../../i18n";
import ur from "../../i18n/ur.json";
import { makeItem, makeTranscript } from "../../test/fixtures";
import { callsOf, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { LibraryV2 } from "./LibraryV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const NOW = new Date(2026, 10, 17, 15, 0);
const KHALID = { id: "p1", name: "Khalid" } as LibraryItem["client"];
const LINE = "Hello, this is Sam.";
const toast = () => screen.getByRole("status", { name: "Notifications" });
const isolates = /[\u2066-\u2069]/g;
const words = (element: HTMLElement) => (element.textContent ?? "").replace(isolates, "");

/** The recording is open, and its first line is corrected to [after]. The server names [learn] as worth a rule. */
async function correct(after: string, learn: { from: string; to: string }[] = [], client: LibraryItem["client"] | null = KHALID) {
  const item = makeItem("call", {
    title: "A call", started_at: new Date(2026, 10, 17, 11, 42).toISOString(), duration_ms: 60_000, language: "en", screen_count: 0, client: client ?? undefined,
    transcript: { final_status: "completed", final_transcript_id: "tr-1", live_available: false, preview: "Hello" },
  });
  const detail = makeTranscript({ id: "tr-1" });
  respond("library_list", [item]);
  respond("library_refresh", [item]);
  respond("session_detail", { playback_url: "https://ledger.example.com/a.m4a", speaker_names: {} });
  respond("transcript_detail", detail);
  respondWith("transcript_edit", () => ({ ...detail, learn: learn.map((rule) => ({ ...rule, client_id: "p1", client_name: "Khalid" })) }) as TranscriptDetail);
  render(<LibraryV2 />);
  await act(flushAsync);
  fireEvent.click(screen.getByRole("button", { name: "A call" }));
  await act(flushAsync);
  fireEvent.click(screen.getByRole("button", { name: "Edit text" }));
  fireEvent.click(screen.getByRole("button", { name: `Edit line 1: ${LINE}` }));
  const box = screen.getByRole("textbox", { name: "Edit line" });
  fireEvent.change(box, { target: { value: after } });
  fireEvent.keyDown(box, { key: "Enter", metaKey: true });
  await act(flushAsync);
}

beforeEach(() => {
  resetTauriMock();
  vi.useFakeTimers({ toFake: ["Date"] });
  vi.setSystemTime(NOW);
  Object.assign(HTMLMediaElement.prototype, { play: vi.fn(() => Promise.resolve()), pause: vi.fn() });
  setPeopleNames(true);
});
afterEach(() => {
  setPeopleNames(false);
  setLanguage("en");
});

describe("remember this for Khalid", () => {
  it("asks for a replaced word and says what a Yes does; the name is remembered", async () => {
    respond("vocabulary_replace_add", { replacements: [], remembered: "listed" });
    await correct("Hello, this is Saam.", [{ from: "Sam", to: "Saam" }]);
    const offer = screen.getByRole("group", { name: "Remember this" });
    expect(words(offer)).toContain("Remember this for Khalid? From now on “Sam” is written “Saam”.");
    fireEvent.click(within(offer).getByRole("button", { name: "Yes" }));
    await act(flushAsync);
    expect(callsOf("vocabulary_replace_add")).toEqual([{ from: "Sam", to: "Saam", clientId: "p1" }]);
    expect(words(toast())).toContain("“Saam” is remembered for Khalid");
    expect(screen.queryByRole("group", { name: "Remember this" })).toBeNull();
  });

  it("says so when Khalid's words are full: the correction stands, a live call may still get it wrong", async () => {
    respond("vocabulary_replace_add", { replacements: [], remembered: "full" });
    await correct("Hello, this is Saam.", [{ from: "Sam", to: "Saam" }]);
    fireEvent.click(within(screen.getByRole("group", { name: "Remember this" })).getByRole("button", { name: "Yes" }));
    await act(flushAsync);
    expect(words(toast())).toContain("“Saam” is written from now on. The word list of Khalid is full, so a live call may still get it wrong.");
  });

  it("No asks nothing of the server", async () => {
    await correct("Hello, this is Saam.", [{ from: "Sam", to: "Saam" }]);
    fireEvent.click(within(screen.getByRole("group", { name: "Remember this" })).getByRole("button", { name: "No" }));
    await act(flushAsync);
    expect(callsOf("vocabulary_replace_add")).toEqual([]);
  });

  it("offers the new names of a line for Khalid, and never a word with a number", async () => {
    respond("vocabulary_add", { keyterms: ["Qureshi"] });
    await correct("Hello, this is Sam Qureshi about PO-4471 and Q3.");
    const offer = screen.getByRole("group", { name: "Remember for next time" });
    expect(words(offer)).toContain("Remember for Khalid:");
    expect(within(offer).getAllByRole("button").map((b) => (b.getAttribute("aria-label") ?? b.textContent ?? "").replace(isolates, ""))).toEqual(["Remember “Qureshi” for Khalid", "Not now"]);
    fireEvent.click(within(offer).getAllByRole("button")[0]);
    await act(flushAsync);
    expect(callsOf("vocabulary_add")).toEqual([{ term: "Qureshi", clientId: "p1" }]);
    expect(words(toast())).toContain("“Qureshi” is remembered for Khalid");
  });

  it("without a person it is remembered for next time", async () => {
    respond("vocabulary_add", { keyterms: ["Qureshi"] });
    await correct("Hello, this is Sam Qureshi.", [], null);
    const offer = screen.getByRole("group", { name: "Remember for next time" });
    expect(words(offer)).toContain("Remember for next time:");
    fireEvent.click(within(offer).getByRole("button", { name: "Remember “Qureshi”" }));
    await act(flushAsync);
    expect(words(toast())).toContain("“Qureshi” is remembered");
  });

  it("numbers are kept out by the offer itself, whatever the server's switch says", () => {
    expect(newTerms("hello", "hello Farah at Q3")).toEqual(["Farah", "Q3"]);
    expect(newTerms("hello", "hello Farah at Q3", true)).toEqual(["Farah"]);
  });

  it("has every word of it in Urdu", () => {
    for (const key of ["Remember this", "Remember this for :project? From now on “:from” is written “:to”.", "Remember for next time", "Remember for :project:", "Remember for next time:",
      "Remember “:term” for :project", "Remember “:term”", "“:term” is remembered for :project", "“:term” is remembered",
      "“:to” is written from now on. The word list of :project is full, so a live call may still get it wrong."]) expect(ur, key).toHaveProperty([key]);
  });
});
