// A piece of a transcript in a list (a row's second line, a search hit) carries its recording's own language, so an
// Arabic line stands in the Arabic face and an Urdu one in Nastaliq; what isn't known stays as the window's.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen } from "@testing-library/react";
import type { LibraryItem } from "../../lib/ipc";
import { flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeItem } from "../../test/fixtures";
import { LibraryV2 } from "./LibraryV2";
import { rowModel } from "./model";
import { RowMetaText } from "./RecordingRow";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const ARABIC = "السلام عليكم، نبدأ الاجتماع الآن.";
const URDU = "السلام علیکم، میٹنگ شروع کرتے ہیں۔";
const heard = (preview: string, language: string | null, more: Partial<LibraryItem> = {}) =>
  makeItem("one", { title: "Weekly call", transcript: { final_status: "completed", final_transcript_id: "tr-1", live_available: false, preview, final_language: language }, ...more });

/** The row's second line: its words and the part of it that names a language. */
function line(item: LibraryItem, before = "") {
  const r = rowModel(item);
  const { container } = render(<RowMetaText r={{ ...r, meta: before + r.meta }} />);
  const part = container.querySelector("[lang]");
  return { whole: container.textContent, lang: part?.getAttribute("lang") ?? null, part: part?.textContent ?? null };
}

describe("a row's first words", () => {
  it.each([["Arabic", ARABIC, "ar"], ["Urdu", URDU, "ur"], ["English", "Hello, this is Sam.", "en"]])("%s ones say their language", (_, words, code) => {
    expect(line(heard(words, code))).toEqual({ whole: words, lang: code, part: words });
  });

  it("only the words themselves, not what the app says before them", () => {
    expect(line(heard(ARABIC, "ar"), "Clients · ")).toEqual({ whole: `Clients · ${ARABIC}`, lang: "ar", part: ARABIC });
    expect(line(heard(ARABIC, "ar", { audio_deleted_at: "2026-12-29T10:00:00Z" }))).toEqual({ whole: `Audio in Trash · ${ARABIC}`, lang: "ar", part: ARABIC });
  });

  it("an unknown language, an Urdu call in Roman Urdu and a state stay as the window's", () => {
    expect(line(heard(URDU, null)).lang).toBeNull();
    expect(line(heard("Assalam o alaikum, meeting shuru karte hain.", "ur")).lang).toBeNull();
    expect(line(heard(ARABIC, "ar", { transcript: { final_status: "processing", final_transcript_id: null, live_available: false, preview: null, final_language: "ar" } })).lang).toBeNull();
  });
});

describe("in the Library", () => {
  const item = heard(ARABIC, "ar");
  beforeEach(() => {
    resetTauriMock();
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout", "Date"] });
    respond("library_list", [item]);
    respond("library_refresh", [item]);
    respond("search_library", { data: [{ session: item, hit_count: 1, hits: [{ transcript_id: "tr-1", kind: "final", segment_index: 0, start_ms: 65_000, end_ms: 70_000, speaker: "Sam", snippet: ARABIC, highlights: [] }] }], next_page: null });
  });

  it("the row and a search hit carry it", async () => {
    const { container } = render(<LibraryV2 />);
    await act(flushAsync);
    expect(container.querySelector('.el-rec-state [lang="ar"]')).toHaveTextContent(ARABIC);
    fireEvent.change(screen.getByRole("searchbox", { name: "Search recordings" }), { target: { value: "الاجتماع" } });
    await act(async () => vi.advanceTimersByTime(400));
    await act(flushAsync);
    const hit = screen.getByRole("button", { name: "Play Weekly call from 1:05" });
    expect(hit.querySelector('[lang="ar"]')).toHaveTextContent(ARABIC);
    expect(hit.querySelector("b")!.closest("[lang]")).toBeNull();
  });
});
