// The Arabic view of an English or Urdu call: offered last where the server lists it, named in its own letters, its
// lines set as Arabic (Naskh, right to left), copied as Arabic; and never there when the server does not list it.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { SharedItem, TranscriptViewsState } from "../../lib/ipc";
import { flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeItem, makeTranscript } from "../../test/fixtures";
import { SharedReader } from "../shared/SharedReader";
import { LibraryV2 } from "./LibraryV2";
import { aiHeader } from "./organise";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const ARABIC = ["مرحبا، أنا سام.", "شكرا على اتصالك يا سام.", "لنراجع الفاتورة.", "هذا مناسب."];
const READY: TranscriptViewsState = {
  status: "ready", available: ["urdu", "arabic"], default: "original", progress: {}, model: "m", made_at: null, error: null,
  roman: null, english: null, urdu: [null, null, null, null], arabic: ARABIC, kept: { arabic: [3] },
};
const item = makeItem("omar", {
  title: "Omar Saleh", language: "en",
  transcript: { final_status: "completed", final_transcript_id: "tr-omar", live_available: false, preview: "Hello", views: { status: "ready", default: "original", progress: {} } },
});
const transcript = (available: TranscriptViewsState["available"]) => makeTranscript({ id: "tr-omar", language: "en", views: { available, status: "ready", default: "original", progress: {} } });
const names = () => within(screen.getByRole("radiogroup", { name: "Show as" })).getAllByRole("radio").map((r) => r.textContent);

async function openPage(available: TranscriptViewsState["available"]) {
  respond("library_list", [item]);
  respond("library_refresh", [item]);
  respond("session_detail", { playback_url: "https://ledger.example.com/a.m4a", speaker_names: { Client: "Omar" } });
  respond("transcript_detail", transcript(available));
  respond("transcript_views", { ...READY, available });
  render(<LibraryV2 />);
  await act(flushAsync);
  fireEvent.click(screen.getByRole("button", { name: "Omar Saleh" }));
  await act(flushAsync);
}

beforeEach(() => resetTauriMock());
afterEach(() => vi.useRealTimers());

describe("the Arabic view", () => {
  it("is offered last on the recording page, and shows its lines as Arabic", async () => {
    await openPage(["urdu", "arabic"]);
    expect(names()).toEqual(["اردو", "العربية", "Original"]);
    fireEvent.click(screen.getByRole("radio", { name: "العربية" }));
    await act(flushAsync);
    expect(screen.getByText(ARABIC[2]).closest("[lang]")).toHaveAttribute("lang", "ar");
    expect(screen.getByText("العربية view. The transcript itself is unchanged.")).toBeInTheDocument();
    expect(screen.getByText("· original words")).toBeInTheDocument();
  });

  it("is not there when the server does not offer it", async () => {
    await openPage(["urdu"]);
    expect(names()).toEqual(["اردو", "Original"]);
  });

  it("names itself Arabic in Copy for AI's header", () => {
    expect(aiHeader(item, ["Me"], "arabic")).toMatch(/\nLanguage: Arabic$/);
  });

  it("is read in a recording somebody shared", async () => {
    respond("session_detail", { playback_url: "https://audio.test/a.m4a", speaker_names: {} });
    respond("transcript_detail", transcript(["urdu", "arabic"]));
    respond("transcript_views", READY);
    const shared = { id: "a", kind: "session", from: { name: "Imran", email: "imran@acme.pk" }, note: null, title: null, sent_at: new Date().toISOString(), saved_at: null, session: item, client: null } as SharedItem;
    render(<SharedReader item={shared} busy={false} notify={vi.fn()} onBack={vi.fn()} onSave={vi.fn()} onRemove={vi.fn()} />);
    await act(flushAsync);
    expect(names()).toEqual(["اردو", "العربية", "Original"]);
    fireEvent.click(screen.getByRole("radio", { name: "العربية" }));
    await act(flushAsync);
    expect(screen.getByText(ARABIC[0]).closest("[lang]")).toHaveAttribute("lang", "ar");
  });
});
