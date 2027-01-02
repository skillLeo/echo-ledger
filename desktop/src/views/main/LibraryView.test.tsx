import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, renderHook, screen, waitFor, within } from "@testing-library/react";
import { LibraryView, VIEWS_POLL_MS } from "./LibraryView";
import type { LibraryItem, Segment, TranscriptDetail } from "../../lib/ipc";
import { callsOf, emitEvent, fail, flushAsync, listenerCount, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeEntitlements, makeItem, makeTranscript, anyTarget, sampleEntitlements } from "../../test/fixtures";
import { OPEN_SECTION_EVENT, closeUpgradeSheet, resetEntitlementsForTests, useUpgradeSheet } from "../../lib/entitlements";
import { fakeAnimations, prefersReducedMotion } from "../../test/motion";
import { answerConfirm } from "../../test/confirm";
import { forgetUnsavedLines } from "../../v2/library/unsavedLines";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const NOW = new Date(2026, 9, 24, 12, 0, 0); // Saturday 24 Oct 2026, local time
const local = (monthIndex: number, day: number, hour: number, minute = 0) => new Date(2026, monthIndex, day, hour, minute).toISOString();

const ITEMS: LibraryItem[] = [
  makeItem("a", {
    title: "Zoom with Acme",
    source_device: "desktop", source_device_label: "Desktop", source_app: "zoom", source_app_label: "Zoom",
    client: { id: "c1", name: "Acme Holdings" }, started_at: local(9, 24, 9, 30), duration_ms: 125_000,
    transcript: { final_status: "completed", final_transcript_id: "tr-a", live_available: false, preview: "Let us discuss the invoice" },
  }),
  makeItem("b", {
    title: "WhatsApp call", source_device: "phone", source_device_label: "Phone", source_app: "whatsapp", source_app_label: "WhatsApp",
    started_at: local(9, 24, 8, 15), duration_ms: 3_725_000, status: "processing",
    transcript: { final_status: "processing", final_transcript_id: null, live_available: false, preview: null },
  }),
  makeItem("c", {
    title: "Google Meet standup", source_device: "desktop", source_app: "google_meet", source_app_label: "Google Meet",
    started_at: local(9, 23, 16, 0), duration_ms: 900_000, status: "failed",
    transcript: { final_status: "failed", final_transcript_id: "tr-c", live_available: false, preview: null },
  }),
  makeItem("d", {
    title: "Voice note from Sam", source_device: "phone", source_device_label: "Phone", source_app: "voice_note", source_app_label: "Voice note",
    started_at: local(9, 21, 10, 0), duration_ms: 42_000,
    transcript: { final_status: "completed", final_transcript_id: "tr-d", live_available: false, preview: "Remember to call back" },
  }),
  makeItem("e", {
    title: "Client briefing", source_device: "web", source_device_label: "Web", source_app: "other", source_app_label: "Other",
    started_at: local(8, 1, 14, 0), duration_ms: 2_000_000,
    transcript: { final_status: "completed", final_transcript_id: "tr-e", live_available: false, preview: "Quarterly roadmap" },
  }),
  makeItem("gone", { title: "Deleted recording", deleted: true }),
];

// Rebuilt before every test, so a test that adds or overrides a transcript cannot affect the next one.
const baseTranscripts = (): Record<string, TranscriptDetail> => ({
  "tr-a": makeTranscript({ id: "tr-a" }),
  "tr-c": makeTranscript({ id: "tr-c", status: "failed", segments: [], error: "The speech provider rejected the audio (unsupported codec)." }),
  "tr-d": makeTranscript({ id: "tr-d", provider: "assemblyai", segments: [
    { channel: 1, speaker: "Speaker", start_ms: 0, end_ms: 3_000, text: "Remember to call back." },
    { channel: 1, speaker: "Speaker", start_ms: 4_500, end_ms: 6_000, text: "Before Friday." },
  ] }),
  "tr-e": makeTranscript({ id: "tr-e", segments: [] }),
});
let TRANSCRIPTS = baseTranscripts();

let currentTimes = new WeakMap<HTMLMediaElement, number>();
const play = vi.fn(() => Promise.resolve());
const writeText = vi.fn((_text: string) => Promise.resolve());

function installMediaStubs() {
  currentTimes = new WeakMap();
  play.mockClear();
  Object.defineProperty(HTMLMediaElement.prototype, "play", { configurable: true, value: play });
  Object.defineProperty(HTMLMediaElement.prototype, "currentTime", {
    configurable: true,
    get(this: HTMLMediaElement) {
      return currentTimes.get(this) ?? 0;
    },
    set(this: HTMLMediaElement, value: number) {
      currentTimes.set(this, value);
    },
  });
}

function mockBackend(items: LibraryItem[] = ITEMS, extra: { playbackUrl?: unknown } = { playbackUrl: "https://audio.example.test/rec.wav" }) {
  respond("library_list", items);
  respond("library_refresh", items);
  respondWith("transcript_detail", ({ id }) => {
    const found = TRANSCRIPTS[id as string];
    return found ? Promise.resolve(found) : Promise.reject("Server returned 404: Not found");
  });
  respondWith("session_detail", ({ id }) => ({ id, playback_url: extra.playbackUrl }));
  respond("delete_session", undefined);
}

async function renderLibrary(items: LibraryItem[] = ITEMS) {
  mockBackend(items);
  const notify = vi.fn();
  const view = render(<LibraryView notify={notify} />);
  await flushAsync(); // the initial cache read and sync settle inside act
  if (items.length) await within(screen.getByTestId("library-list")).findByText(items[0].title ?? "");
  return { notify, ...view };
}

const list = () => screen.getByTestId("library-list");
const itemButton = (title: string) => within(list()).getByText(title).closest("button") as HTMLElement;
const titlesInList = () => [...list().querySelectorAll(".item-title")].map((n) => n.textContent);

/** Ticks (or unticks) one box of the Filters menu, opening the menu first when it is closed. */
function tick(name: string) {
  if (!screen.queryByRole("dialog", { name: "Filters" })) fireEvent.click(screen.getByRole("button", { name: /^Filters/ }));
  fireEvent.click(screen.getByRole("checkbox", { name }));
}
const detail = () => document.querySelector(".detail") as HTMLElement;
const selectItem = async (title: string, transcriptText?: string) => {
  fireEvent.click(itemButton(title));
  await flushAsync(); // transcript and playback URL requests settle inside act
  if (transcriptText) await within(detail()).findByText(transcriptText);
};

beforeEach(() => {
  resetTauriMock();
  window.localStorage.clear();
  TRANSCRIPTS = baseTranscripts();
  installMediaStubs();
  vi.useFakeTimers({ toFake: ["Date"], now: NOW });
  writeText.mockClear();
  Object.defineProperty(navigator, "clipboard", { configurable: true, value: { writeText } });
});

afterEach(async () => {
  await flushAsync();
  vi.useRealTimers();
  vi.restoreAllMocks();
});

describe("LibraryView list", () => {
  it("D-236: a recording with a project opens with no two parts sharing a key (its bar and its call notes)", async () => {
    const errors = vi.spyOn(console, "error");
    try {
      respond("call_notes_get", null);
      await renderLibrary();
      fireEvent.click(itemButton("Zoom with Acme"));
      await act(flushAsync);
      await act(flushAsync);
      // The recording is open, with the parts keyed by it: its bar and its call notes (it has a project).
      expect(screen.getAllByText("Zoom with Acme").length).toBeGreaterThan(1);
      const sameKey = errors.mock.calls.filter((call) => String(call[0]).includes("same key"));
      expect(sameKey).toEqual([]);
    } finally {
      errors.mockRestore();
    }
  });

  it("shows an empty state with guidance", async () => {
    await renderLibrary([]);
    expect(await screen.findByText("No recordings yet.")).toBeInTheDocument();
    expect(screen.getByText("Recordings from your phone, this computer and the web will appear here.")).toBeInTheDocument();
    expect(screen.getByText("Select a recording to read its transcript.")).toBeInTheDocument();
  });

  it("counts recordings with correct pluralisation and ignores tombstones", async () => {
    await renderLibrary(ITEMS);
    expect(screen.getByText("5 recordings from your phone, this computer and the web.")).toBeInTheDocument();
  });

  it("keeps a Recovered chip on a recovered recording after its transcript renamed it", async () => {
    respond("recovered_sessions", [ITEMS[0].id]);
    await renderLibrary(ITEMS);
    const list = screen.getByTestId("library-list");
    const row = within(list).getByText("Zoom with Acme").closest(".item-line") as HTMLElement;
    expect(within(row).getByText("Recovered")).toHaveClass("recovered-chip");
    expect(within(list).getAllByText("Recovered")).toHaveLength(1);
    // Another one reaches the server: the list reads the marks again.
    respond("recovered_sessions", [ITEMS[0].id, ITEMS[1].id]);
    await emitEvent("recovered:changed", null);
    await flushAsync();
    expect(within(list).getAllByText("Recovered")).toHaveLength(2);
  });

  it("names an untitled recording in the list as the table does, and asks only to Search (D-031, D-029)", async () => {
    const untitled = makeItem("u", { title: null });
    await renderLibrary([...ITEMS, untitled]);
    expect(within(screen.getByTestId("library-list")).getAllByText("Recording")[0].closest(".item-title")).not.toBeNull();
    expect(screen.getByRole("textbox", { name: "Search recordings" })).toHaveAttribute("placeholder", "Search");
  });

  it("calls an untitled recording Recording in its menu, on its page's heading and its rename button too (D-031)", async () => {
    await renderLibrary([...ITEMS, makeItem("u", { title: "  " })]);
    expect(within(list()).getByRole("button", { name: "More for Recording" })).toBeInTheDocument();
    await selectItem("Recording");
    const heading = within(detail()).getByRole("heading", { level: 2 });
    expect(heading).toHaveTextContent(/^Recording/);
    expect(within(heading).getByRole("button", { name: "Recording" })).toHaveAttribute("title", "Click to rename");
  });

  it("starts Rename empty over a title the person didn't choose, with it as the placeholder; empty saves nothing (U19)", async () => {
    await renderLibrary([...ITEMS, makeItem("p", { title: "Call with Omar", title_source: "person" })]);
    await selectItem("Call with Omar");
    fireEvent.click(within(detail()).getByRole("button", { name: "Call with Omar" }));
    const box = within(detail()).getByRole("textbox", { name: "Title" });
    expect(box).toHaveValue("");
    expect(box).toHaveAttribute("placeholder", "Call with Omar");
    expect(box).toHaveAccessibleDescription("Type a title of your own, or leave it empty to keep this one.");

    fireEvent.keyDown(box, { key: "Enter" });
    await flushAsync();
    expect(callsOf("session_organise")).toHaveLength(0);
    expect(within(list()).getByText("Call with Omar")).toBeInTheDocument();
  });

  it("keeps a title the person chose in the Rename box, and saves the change (U19)", async () => {
    respondWith("session_organise", ({ id, patch }) => ({ data: { ...makeItem(id as string), ...(patch as object), title_source: "own" } }));
    await renderLibrary([...ITEMS, makeItem("o", { title: "Acme renewal", title_source: "own" })]);
    await selectItem("Acme renewal");
    fireEvent.click(within(detail()).getByRole("button", { name: "Acme renewal" }));
    const box = within(detail()).getByRole("textbox", { name: "Title" });
    expect(box).toHaveValue("Acme renewal");
    expect(box).toHaveAccessibleDescription("Leave it empty for the title EchoLedger gives it.");

    fireEvent.change(box, { target: { value: "Acme renewal call" } });
    fireEvent.keyDown(box, { key: "Enter" });
    await flushAsync();
    expect(callsOf("session_organise").map((c) => c.patch)).toEqual([{ title: "Acme renewal call" }]);
  });

  it("starts Rename empty over an automatic title from a server that doesn't say where titles come from (U19)", async () => {
    // Its own id: "a" is ITEMS' Zoom with Acme already, and which of two recordings with one id the page shows depended
    // on their start times in the computer's time zone (it failed under UTC, as on CI's Mac runners).
    await renderLibrary([...ITEMS, makeItem("auto", { title: "Payment terms call", title_auto: true })]);
    await selectItem("Payment terms call");
    fireEvent.click(within(detail()).getByRole("button", { name: "Payment terms call" }));
    const box = within(detail()).getByRole("textbox", { name: "Title" });
    expect(box).toHaveValue("");
    expect(box).toHaveAttribute("placeholder", "Payment terms call");
  });

  it("clears the person's own title back to the one EchoLedger gives it (U19)", async () => {
    respondWith("session_organise", ({ id }) => ({ data: { ...makeItem(id as string), title: "Call with Acme", title_source: "person" } }));
    const { notify } = await renderLibrary([...ITEMS, makeItem("o", { title: "Acme renewal", title_source: "own" })]);
    await selectItem("Acme renewal");
    fireEvent.click(within(detail()).getByRole("button", { name: "Acme renewal" }));
    const box = within(detail()).getByRole("textbox", { name: "Title" });
    fireEvent.change(box, { target: { value: "" } });
    fireEvent.keyDown(box, { key: "Enter" });
    await flushAsync();
    expect(callsOf("session_organise").map((c) => c.patch)).toEqual([{ title: null }]);
    expect(notify).toHaveBeenCalledWith("Back to the title EchoLedger gives it", false, anyTarget);
  });

  it("says 'recording' for exactly one", async () => {
    await renderLibrary([ITEMS[0]]);
    expect(screen.getByText("1 recording from your phone, this computer and the web.")).toBeInTheDocument();
  });

  it("renders the title, the local 12-hour time, a second line, and a status only when one needs the person", async () => {
    await renderLibrary();
    const row = itemButton("Zoom with Acme");
    expect(within(row).getByText(/^9:30\s?AM$/)).toHaveClass("item-time");
    expect(within(row).getByText("2:05 · Acme Holdings")).toBeInTheDocument();
    expect(within(row).queryByText("Ready")).not.toBeInTheDocument();
    expect(within(itemButton("WhatsApp call")).getByText("Transcribing…")).toHaveClass("pill", "processing");
    expect(within(itemButton("WhatsApp call")).getByText(/^8:15\s?AM$/)).toBeInTheDocument();
    expect(within(itemButton("Google Meet standup")).getByText("Transcription failed")).toHaveClass("pill", "failed");
    expect(within(itemButton("Google Meet standup")).getByText(/^4:00\s?PM$/)).toBeInTheDocument();
  });

  it("colours the avatar by source device and omits the tombstone", async () => {
    await renderLibrary();
    expect(itemButton("Zoom with Acme").querySelector(".avatar")).toHaveClass("desktop");
    expect(itemButton("WhatsApp call").querySelector(".avatar")).toHaveClass("phone");
    expect(itemButton("Client briefing").querySelector(".avatar")).toHaveClass("web");
    expect(screen.queryByText("Deleted recording")).not.toBeInTheDocument();
  });

  it("groups newest-first rows under Today, Yesterday, This week and Earlier", async () => {
    await renderLibrary();
    const labels = [...list().querySelectorAll(".group-label")].map((n) => n.textContent);
    expect(labels).toEqual(["Today", "Yesterday", "This week", "Earlier"]);
    expect(titlesInList()).toEqual(["Zoom with Acme", "WhatsApp call", "Google Meet standup", "Voice note from Sam", "Client briefing"]);
  });

  /** A section of the View menu (v1.6: Group by, Sort by and Density, the phone's View sheet), opened when it is not. */
  const viewSection = (menu: "Group by" | "Sort by" | "Density") => {
    const button = screen.getByRole("button", { name: /^View:/ });
    if (button.getAttribute("aria-expanded") !== "true") fireEvent.click(button);
    return within(screen.getByRole("group", { name: menu }));
  };
  const choose = (menu: "Group by" | "Sort by" | "Density", option: string) => {
    fireEvent.click(viewSection(menu).getByRole("menuitemradio", { name: new RegExp(`${option}$`) }));
  };

  it("drops the headings when grouped by None", async () => {
    await renderLibrary();
    choose("Group by", "None");
    choose("Sort by", "Name A–Z");
    expect(list().querySelectorAll(".group-head")).toHaveLength(0);
    expect(titlesInList()).toEqual(["Client briefing", "Google Meet standup", "Voice note from Sam", "WhatsApp call", "Zoom with Acme"]);
  });

  it("offers the sort orders as a toolbar menu and applies each", async () => {
    await renderLibrary();
    choose("Group by", "None");
    const sorts = viewSection("Sort by");
    expect(sorts.getAllByRole("menuitemradio").map((o) => o.textContent)).toEqual(["Newest", "Oldest", "Longest", "Shortest", "Name A–Z", "Recently opened"]);
    expect(sorts.getByRole("menuitemradio", { name: /Newest$/ })).toHaveAttribute("aria-checked", "true");
    fireEvent.click(sorts.getByRole("menuitemradio", { name: /Oldest$/ }));
    expect(titlesInList()).toEqual(["Client briefing", "Voice note from Sam", "Google Meet standup", "WhatsApp call", "Zoom with Acme"]);
    choose("Sort by", "Longest");
    expect(titlesInList()).toEqual(["WhatsApp call", "Client briefing", "Google Meet standup", "Zoom with Acme", "Voice note from Sam"]);
    choose("Sort by", "Shortest");
    expect(titlesInList()).toEqual(["Voice note from Sam", "Zoom with Acme", "Google Meet standup", "Client briefing", "WhatsApp call"]);
  });

  it("groups by date by default and by each other choice, headers with name and count", async () => {
    await renderLibrary();
    expect(screen.getByRole("button", { name: /^View: Date · Newest · Comfortable/ })).toBeInTheDocument();
    // The phone's View sheet's names and choices, in the same order.
    const groups = viewSection("Group by");
    expect(groups.getAllByRole("menuitemradio").map((o) => o.textContent)).toEqual(["Date", "App / Type", "Project", "Language", "Status", "Device", "None"]);
    expect(viewSection("Density").getAllByRole("menuitemradio").map((o) => o.textContent)).toEqual(["Comfortable", "Compact"]);
    fireEvent.click(groups.getByRole("menuitemradio", { name: /Status$/ }));
    const heads = () => [...list().querySelectorAll(".group-head")].map((h) => `${h.querySelector(".group-label")?.textContent} ${h.querySelector(".group-count")?.textContent}`);
    expect(heads()).toEqual(["Needs you 1", "Transcribing 1", "Ready 3"]);
    choose("Group by", "Device");
    expect(heads()).toEqual(["Desktop 2", "Phone 2", "Web 1"]);
    choose("Group by", "App / Type");
    expect(heads()).toContain("Voice notes 1");
  });

  it("collapses and expands a group from its header", async () => {
    await renderLibrary();
    choose("Group by", "Status");
    const toggle = screen.getByRole("button", { name: /^Ready/ });
    expect(toggle).toHaveAttribute("aria-expanded", "true");
    fireEvent.click(toggle);
    expect(toggle).toHaveAttribute("aria-expanded", "false");
    expect(titlesInList()).toEqual(["Google Meet standup", "WhatsApp call"]);
    fireEvent.click(toggle);
    expect(titlesInList()).toHaveLength(5);
  });

  it("selects a whole group from its header's box, partly ticked when only some are", async () => {
    await renderLibrary();
    choose("Group by", "Status");
    const box = screen.getByRole("checkbox", { name: "Select all in Ready" }) as HTMLInputElement;
    fireEvent.click(box);
    expect(screen.getByText("3 selected")).toBeInTheDocument();
    expect(box.checked).toBe(true);
    fireEvent.click(itemButton("Zoom with Acme"));
    expect(screen.getByText("2 selected")).toBeInTheDocument();
    expect(box.indeterminate).toBe(true);
    expect(box).toHaveAttribute("aria-checked", "mixed");
    fireEvent.click(box);
    expect(screen.getByText("3 selected")).toBeInTheDocument();
    fireEvent.click(box);
    expect(screen.getByText("Select recordings")).toBeInTheDocument();
  });

  it("ticking a header's box selects its group and never folds it (P5.1)", async () => {
    await renderLibrary();
    choose("Group by", "Status");
    const toggle = screen.getByRole("button", { name: /^Ready/ });
    fireEvent.click(screen.getByRole("checkbox", { name: "Select all in Ready" }));
    expect(screen.getByText("3 selected")).toBeInTheDocument();
    expect(toggle).toHaveAttribute("aria-expanded", "true");
    expect(titlesInList()).toHaveLength(5);
  });

  it("folding a group from its chevron or name never selects it (P5.1)", async () => {
    await renderLibrary();
    choose("Group by", "Status");
    const toggle = screen.getByRole("button", { name: /^Ready/ });
    fireEvent.click(toggle.querySelector(".group-caret")!);
    expect(toggle).toHaveAttribute("aria-expanded", "false");
    fireEvent.click(toggle.querySelector(".group-label")!);
    expect(toggle).toHaveAttribute("aria-expanded", "true");
    expect(screen.queryByText(/selected$/)).not.toBeInTheDocument();
    expect((screen.getByRole("checkbox", { name: "Select all in Ready" }) as HTMLInputElement).checked).toBe(false);
  });

  it("remembers Group by and Sort by per view", async () => {
    const { unmount } = await renderLibrary();
    choose("Group by", "Project");
    choose("Sort by", "Longest");
    unmount();
    await renderLibrary();
    expect(screen.getByRole("button", { name: /^View: Project · Longest/ })).toBeInTheDocument();
  });

  it("makes the rows compact from View → Density, kept with the Preferences", async () => {
    await renderLibrary();
    choose("Density", "Compact");
    expect(document.documentElement.dataset.density).toBe("compact");
    expect(JSON.parse(window.localStorage.getItem("echoledger-preferences") ?? "{}").density).toBe("compact");
    choose("Density", "Comfortable");
    expect(document.documentElement.dataset.density).toBe("comfortable");
  });

  it("moves the focus through the table's rows too, and keeps Table and its columns after a restart (MANUAL_QA 16-P8)", async () => {
    const { unmount } = await renderLibrary();
    fireEvent.click(within(screen.getByRole("group", { name: "Show as" })).getByRole("button", { name: "Table" }));
    fireEvent.click(screen.getByRole("button", { name: "Columns" }));
    fireEvent.click(screen.getByRole("menuitemradio", { name: "Labels" }));
    fireEvent.keyDown(screen.getByRole("button", { name: "Columns" }), { key: "Escape" });
    fireEvent.keyDown(document.body, { key: "j" });
    expect(within(screen.getByRole("table", { name: "Recordings" })).getAllByRole("button", { name: "Zoom with Acme" })[0]).toHaveFocus();
    unmount();
    await renderLibrary();
    const table = screen.getByRole("table", { name: "Recordings" });
    expect([...table.querySelectorAll("thead th")].map((h) => h.textContent)).toContain("Labels");
  });

  it("shows the Library as a table with the chosen columns, and the recording in a drawer that Esc closes", async () => {
    await renderLibrary();
    fireEvent.click(within(screen.getByRole("group", { name: "Show as" })).getByRole("button", { name: "Table" }));
    expect(window.localStorage.getItem("echoledger-library-layout")).toBe("table");
    const table = screen.getByRole("table", { name: "Recordings" });
    const heads = () => [...table.querySelectorAll("thead th")].map((h) => h.textContent);
    expect(heads()).toEqual(["Recording", "Date", "Length", "App", "Project", "Status", "Actions"]);
    fireEvent.click(screen.getByRole("button", { name: "Columns" }));
    fireEvent.click(screen.getByRole("menuitemradio", { name: "Device" }));
    expect(heads()).toContain("Device");
    expect(JSON.parse(window.localStorage.getItem("echoledger-library-columns") ?? "[]")).toContain("device");
    fireEvent.click(within(table).getByRole("button", { name: "Zoom with Acme" }));
    const drawer = await screen.findByRole("dialog", { name: "Zoom with Acme" });
    expect(drawer).toHaveClass("drawer");
    fireEvent.keyDown(document.body, { key: "Escape" });
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Zoom with Acme" })).not.toBeInTheDocument());
  });

  it("moves through the list with J and K, opens with Enter, selects with X and focuses the search with /", async () => {
    await renderLibrary();
    choose("Group by", "None");
    fireEvent.keyDown(screen.getByRole("button", { name: /^View:/ }), { key: "Escape" });
    fireEvent.keyDown(document.body, { key: "j" });
    expect(itemButton("Zoom with Acme")).toHaveClass("cursor");
    // The row takes the focus, so a screen reader reads it (MANUAL_QA 16-P9).
    expect(itemButton("Zoom with Acme")).toHaveFocus();
    fireEvent.keyDown(document.body, { key: "j" });
    expect(itemButton("WhatsApp call")).toHaveClass("cursor");
    expect(itemButton("WhatsApp call")).toHaveFocus();
    fireEvent.keyDown(document.body, { key: "k" });
    expect(itemButton("Zoom with Acme")).toHaveClass("cursor");
    fireEvent.keyDown(document.body, { key: "Enter" });
    expect(await screen.findByRole("heading", { name: "Zoom with Acme" })).toBeInTheDocument();
    fireEvent.keyDown(document.body, { key: "Escape" });
    await waitFor(() => expect(screen.queryByRole("heading", { name: "Zoom with Acme" })).not.toBeInTheDocument());
    fireEvent.keyDown(document.body, { key: "x" });
    expect(screen.getByText("1 selected")).toBeInTheDocument();
    fireEvent.keyDown(document.body, { key: "Escape" });
    expect(screen.queryByText("1 selected")).not.toBeInTheDocument();
    fireEvent.keyDown(document.body, { key: "/" });
    expect(screen.getByLabelText("Search recordings")).toHaveFocus();
  });

  it("sorts by recently opened on this computer", async () => {
    await renderLibrary();
    choose("Group by", "None");
    fireEvent.click(itemButton("Client briefing"));
    await flushAsync();
    vi.setSystemTime(NOW.getTime() + 60_000);
    fireEvent.click(itemButton("Voice note from Sam"));
    await flushAsync();
    choose("Sort by", "Recently opened");
    expect(titlesInList().slice(0, 2)).toEqual(["Voice note from Sam", "Client briefing"]);
  });
});

describe("LibraryView search and filters", () => {
  it("filters by title as you type and shows a clear button", async () => {
    await renderLibrary();
    const input = screen.getByLabelText("Search recordings");
    expect(screen.queryByRole("button", { name: "Clear search" })).not.toBeInTheDocument();
    fireEvent.change(input, { target: { value: "meet" } });
    expect(titlesInList()).toEqual(["Google Meet standup"]);
    expect(screen.getByRole("button", { name: "Clear search" })).toBeInTheDocument();
  });

  it("finds recordings by transcript preview and by client name", async () => {
    await renderLibrary();
    const input = screen.getByLabelText("Search recordings");
    fireEvent.change(input, { target: { value: "roadmap" } });
    expect(titlesInList()).toEqual(["Client briefing"]);
    fireEvent.change(input, { target: { value: "acme" } });
    expect(titlesInList()).toEqual(["Zoom with Acme"]);
  });

  it("clears the search with the × button", async () => {
    await renderLibrary();
    const input = screen.getByLabelText("Search recordings") as HTMLInputElement;
    fireEvent.change(input, { target: { value: "zzz" } });
    expect(screen.getByText("Nothing matches. Try a different search or filter.")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Clear search" }));
    expect(input.value).toBe("");
    expect(titlesInList()).toHaveLength(5);
  });

  it("filters by source device from the Filters menu and combines with the search", async () => {
    await renderLibrary();
    tick("Phone");
    expect(titlesInList()).toEqual(["WhatsApp call", "Voice note from Sam"]);
    tick("Desktop");
    expect([...titlesInList()].sort()).toEqual(["Google Meet standup", "Voice note from Sam", "WhatsApp call", "Zoom with Acme"]);
    tick("Phone");
    expect(titlesInList()).toEqual(["Zoom with Acme", "Google Meet standup"]);
    tick("Desktop");
    tick("Web");
    expect(titlesInList()).toEqual(["Client briefing"]);
    tick("Web");
    tick("Desktop");
    fireEvent.change(screen.getByLabelText("Search recordings"), { target: { value: "standup" } });
    expect(titlesInList()).toEqual(["Google Meet standup"]);
    fireEvent.click(screen.getByRole("button", { name: "Clear all" }));
    expect(titlesInList()).toEqual(["Google Meet standup"]);
  });

  // A6.DU7: the filters are checkboxes in a named dialog, not a tablist without tabs.
  it("offers the filters as checkboxes in one dropdown on one line", async () => {
    await renderLibrary();
    expect(screen.queryByRole("tablist")).not.toBeInTheDocument();
    expect(screen.queryByRole("group", { name: "Filter by device" })).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Filters" }));
    const panel = screen.getByRole("dialog", { name: "Filters" });
    const recorded = within(within(panel).getByRole("group", { name: "Recorded on" }));
    expect(recorded.getAllByRole("checkbox").map((c) => [c.getAttribute("aria-label"), (c as HTMLInputElement).checked])).toEqual([
      ["Phone", false], ["Desktop", false], ["Web", false],
    ]);
    fireEvent.click(recorded.getByRole("checkbox", { name: "Web" }));
    expect(recorded.getByRole("checkbox", { name: "Web" })).toBeChecked();
    expect(screen.getByLabelText("1 filters on")).toBeInTheDocument();
  });

  it("closes the menu with Escape, its close button and a click outside", async () => {
    await renderLibrary();
    const open = () => fireEvent.click(screen.getByRole("button", { name: "Filters" }));
    open();
    fireEvent.keyDown(window, { key: "Escape" });
    expect(screen.queryByRole("dialog", { name: "Filters" })).not.toBeInTheDocument();
    open();
    fireEvent.click(screen.getByRole("button", { name: "Close filters" }));
    expect(screen.queryByRole("dialog", { name: "Filters" })).not.toBeInTheDocument();
    open();
    fireEvent.mouseDown(within(screen.getByRole("dialog", { name: "Filters" })).getByText("Show"));
    expect(screen.getByRole("dialog", { name: "Filters" })).toBeInTheDocument();
    fireEvent.mouseDown(screen.getByLabelText("Search recordings"));
    expect(screen.queryByRole("dialog", { name: "Filters" })).not.toBeInTheDocument();
  });

  it("marks the button when a filter is on and explains an empty filter", async () => {
    await renderLibrary([ITEMS[0]]);
    expect(screen.queryByLabelText(/filters on/)).not.toBeInTheDocument();
    tick("Phone");
    expect(screen.getByLabelText("1 filters on")).toBeInTheDocument();
    expect(screen.getByText("Nothing matches. Try a different search or filter.")).toBeInTheDocument();
  });
});
describe("LibraryView syncing", () => {
  it("shows cached rows immediately and a disabled 'Syncing…' button until the refresh finishes", async () => {
    let finish: (v: LibraryItem[]) => void = () => undefined;
    respond("library_list", [ITEMS[0]]);
    respondWith("library_refresh", () => new Promise<LibraryItem[]>((resolve) => (finish = resolve)));
    render(<LibraryView notify={vi.fn()} />);
    expect(await within(list()).findByText("Zoom with Acme")).toBeInTheDocument();
    const sync = screen.getByRole("button", { name: "Syncing…" });
    expect(sync).toBeDisabled();

    await act(async () => finish([ITEMS[0], ITEMS[1]]));
    expect(await screen.findByRole("button", { name: "Sync" })).toBeEnabled();
    expect(titlesInList()).toEqual(["Zoom with Acme", "WhatsApp call"]);
  });

  it("syncs again when Sync is pressed", async () => {
    await renderLibrary();
    expect(callsOf("library_refresh")).toHaveLength(1);
    fireEvent.click(screen.getByRole("button", { name: "Sync" }));
    await waitFor(() => expect(callsOf("library_refresh")).toHaveLength(2));
  });

  it("reports a failed sync and falls back to the cached library", async () => {
    respond("library_list", [ITEMS[0]]);
    fail("library_refresh", "Network error: connection refused");
    const notify = vi.fn();
    render(<LibraryView notify={notify} />);
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Network error: connection refused", true));
    expect(await within(list()).findByText("Zoom with Acme")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Sync" })).toBeEnabled();
  });

  it("re-reads the cache when the backend announces library:updated", async () => {
    await renderLibrary([ITEMS[0]]);
    expect(callsOf("library_list")).toHaveLength(1);
    respond("library_list", [ITEMS[0], ITEMS[1]]);
    await emitEvent("library:updated", 1);
    expect(await within(list()).findByText("WhatsApp call")).toBeInTheDocument();
  });

  it("stops listening for library:updated on unmount", async () => {
    const { unmount } = await renderLibrary([ITEMS[0]]);
    await waitFor(() => expect(listenerCount("library:updated")).toBe(1));
    unmount();
    await waitFor(() => expect(listenerCount("library:updated")).toBe(0));
  });
});

describe("LibraryView transcript", () => {
  it("selecting a recording shows its badges, title, metadata, header and every segment with a timestamp", async () => {
    await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    const panel = within(detail());
    expect(panel.getByTestId("source-device")).toHaveTextContent("Desktop");
    expect(panel.getByTestId("source-app")).toHaveTextContent("Zoom");
    expect(panel.getByRole("heading", { name: "Zoom with Acme" })).toBeInTheDocument();
    expect(panel.getByText(/Today · 9:30\s?AM · 2:05 · Acme Holdings/)).toBeInTheDocument();
    expect(panel.getByText("Final transcript")).toBeInTheDocument();
    // D-041: no provider or model anywhere on the page.
    expect(detail()).not.toHaveTextContent(/AssemblyAI|universal|whisper|Groq Whisper/i);
    // The speaker block's avatar letter is decorative (aria-hidden), so it is left out of the row's cells.
    const rows = [...detail().querySelectorAll(".segment")].map((n) => [...n.children].filter((c) => !c.classList.contains("seg-avatar")).map((c) => c.textContent));
    expect(rows).toEqual([
      ["0:00", "Me", "Hello, this is Sam."],
      ["0:12", "Client", "Hi Sam, thanks for calling back."],
      ["1:05", "Me", "Let us go over the invoice."],
      ["1:02:05", "Client", "That works for us."],
    ]);
    expect(callsOf("transcript_detail")).toEqual([{ id: "tr-a" }]);
    expect(callsOf("session_detail")).toEqual([{ id: "a" }]);
  });

  it("marks the selected row and colours speakers by channel", async () => {
    await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    expect(itemButton("Zoom with Acme")).toHaveClass("selected");
    expect(itemButton("WhatsApp call")).not.toHaveClass("selected");
    const speakers = [...detail().querySelectorAll(".seg-spk")];
    expect(speakers.map((s) => s.className)).toEqual(["seg-spk spk-1", "seg-spk spk-2", "seg-spk spk-1", "seg-spk spk-2"]);
  });

  it("falls back to the live transcript while the final one is pending", async () => {
    TRANSCRIPTS["tr-live"] = makeTranscript({ id: "tr-live", kind: "live", segments: [{ channel: 1, speaker: "Me", start_ms: 0, end_ms: 900, text: "Live words." }] });
    const live = makeItem("l", { title: "Live only", transcript: { final_status: "processing", final_transcript_id: null, live_available: true, live_transcript_id: "tr-live", preview: null } });
    await renderLibrary([live]);
    await selectItem("Live only", "Live words.");
    expect(callsOf("transcript_detail")).toEqual([{ id: "tr-live" }]);
    expect(within(detail()).getByText("Live captions (final transcript pending)")).toBeInTheDocument();
  });

  it("says a finished recording's transcript is loading while it is read, never that it is empty (D-052)", async () => {
    await renderLibrary();
    let answer: (value: unknown) => void = () => undefined;
    respondWith("transcript_detail", () => new Promise((resolve) => { answer = resolve; }));
    fireEvent.click(itemButton("Zoom with Acme"));
    await flushAsync();
    expect(within(detail()).getByTestId("transcript-loading")).toHaveTextContent("Loading the transcript…");
    expect(detail()).not.toHaveTextContent(/No words were found|transcript is empty|not transcribed/i);
    await act(async () => answer(TRANSCRIPTS["tr-a"]));
    expect(await within(detail()).findByText("Hello, this is Sam.")).toBeInTheDocument();
    expect(within(detail()).queryByTestId("transcript-loading")).not.toBeInTheDocument();
  });

  // pending / submitted / processing read "Transcribing…" everywhere (phase 1 contract, section 1 item 11).
  // A session being processed has its text on the way before its transcript has a place (MX-219, docs/API.md `facets.status`).
  it.each([
    [null, "Audio only. No transcript yet.", "completed"],
    [null, "Transcribing…", "processing"],
    ["processing", "Transcribing…", "processing"],
    ["pending", "Transcribing…", "processing"],
    ["submitted", "Transcribing…", "processing"],
    ["awaiting_device", "Waiting for the recording to finish uploading from the device that made it.", "processing"],
    ["not_started", "Audio only. No transcript yet.", "processing"],
  ])("explains a recording without a transcript (final status %s: %s, session %s)", async (finalStatus, message, status) => {
    const pending = makeItem("p", { title: "Pending", status, transcript: { final_status: finalStatus, final_transcript_id: null, live_available: false, preview: null } });
    await renderLibrary([pending]);
    await selectItem("Pending");
    expect(await within(detail()).findByText(message)).toBeInTheDocument();
    expect(callsOf("transcript_detail")).toHaveLength(0);
  });

  it("sends the recording to WhatsApp from its page and from its row's menu, the text as Copy text copies it (v1.6, P5.5)", async () => {
    respond("whatsapp_open", false);
    const { notify } = await renderLibrary();
    await selectItem("Zoom with Acme", TRANSCRIPTS["tr-a"].segments[0].text);
    fireEvent.click(within(detail()).getByRole("button", { name: "Send to WhatsApp" }));
    const sheet = await screen.findByRole("dialog", { name: "Send to WhatsApp" });
    expect(within(sheet).getByRole("button", { name: "Text and voice" })).toBeEnabled();
    fireEvent.click(within(sheet).getByRole("button", { name: "Text only" }));
    await waitFor(() => expect(callsOf("whatsapp_open")).toHaveLength(1));
    const sent = String(callsOf("whatsapp_open")[0].text);
    expect(sent).toContain(TRANSCRIPTS["tr-a"].segments[0].text);
    expect(writeText).toHaveBeenCalledWith(sent);
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Send to WhatsApp" })).not.toBeInTheDocument());
    expect(notify).toHaveBeenCalledWith("Opening WhatsApp with the text", false, anyTarget);

    // From another recording's row menu: it opens, and so does the sheet.
    fireEvent.click(within(list()).getByRole("button", { name: "More for Client briefing" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Send to WhatsApp…" }));
    expect(await screen.findByRole("dialog", { name: "Send to WhatsApp" })).toBeInTheDocument();
    expect(within(detail()).getByRole("heading", { name: "Client briefing" })).toBeInTheDocument();
  });

  it("says why a transcript failed in plain words, without copy buttons", async () => {
    await renderLibrary();
    await selectItem("Google Meet standup");
    const notice = await within(detail()).findByText(/Transcription failed\./);
    expect(notice.closest(".notice")).toHaveClass("error");
    // D-130: the server's message ("The speech provider rejected the audio…") is never shown.
    expect(notice.closest(".notice")).not.toHaveTextContent("The speech provider rejected the audio (unsupported codec).");
    expect(within(detail()).queryByRole("button", { name: /Copy/ })).not.toBeInTheDocument();
    // v1.6 (P6): one click tries again, in the same language.
    respond("session_retranscribe", {});
    fireEvent.click(within(notice.closest(".notice") as HTMLElement).getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(callsOf("session_retranscribe")).toHaveLength(1));
  });

  it("uses one generic plain sentence for an unknown failure (D-130)", async () => {
    TRANSCRIPTS["tr-c"] = makeTranscript({ id: "tr-c", status: "failed", segments: [], error: "Gemini could not read the audio.", error_code: "something_new" });
    await renderLibrary();
    await selectItem("Google Meet standup");
    expect(await within(detail()).findByText(/Something went wrong while transcribing this recording\./)).toBeInTheDocument();
    expect(detail()).not.toHaveTextContent(/Gemini/);
  });

  it.each([
    ["provider_rejected", "AssemblyAI returned no transcript id.", "The transcription service couldn't transcribe this recording.", true],
    ["provider_not_configured", "AssemblyAI is not configured. Add its API key on API Credentials.", "Transcription isn't set up on the server yet. Ask the person who runs the console.", false],
    ["budget_exceeded", "Monthly transcription limit reached", "This month's transcription limit was reached.", false],
  ])("says a %s failure in the app's own words, never the server's, with Try again only if it can help (D-130)", async (code, error, said, tryAgain) => {
    TRANSCRIPTS["tr-c"] = makeTranscript({ id: "tr-c", status: "failed", segments: [], error, error_code: code });
    await renderLibrary();
    await selectItem("Google Meet standup");
    const notice = (await within(detail()).findByText(/Transcription failed\./)).closest(".notice") as HTMLElement;
    expect(notice).toHaveTextContent(said);
    expect(notice).not.toHaveTextContent(/AssemblyAI|API Credentials|Gemini/);
    expect(within(notice).queryAllByRole("button", { name: "Try again" })).toHaveLength(tryAgain ? 1 : 0);
  });

  // DR18 client (contract 5.3 item 5): the server says no audio was captured; the desktop says what to check.
  it("adds the microphone hint to a failure with error_code no_audio", async () => {
    TRANSCRIPTS["tr-c"] = makeTranscript({ id: "tr-c", status: "failed", segments: [], error: "No audio was captured in this recording.", error_code: "no_audio" });
    await renderLibrary();
    await selectItem("Google Meet standup");
    const notice = (await within(detail()).findByText(/Transcription failed\./)).closest(".notice") as HTMLElement;
    expect(notice).toHaveTextContent("No audio was captured in this recording.");
    expect(within(notice).getByText("Check your microphone and the audio device, then try again.")).toBeInTheDocument();
  });

  // v1.6: the Free plan transcribes with the person's own Groq key; without one the transcript fails and says where to add it.
  it("says a recording needs the person's own key and opens Account → Transcription key", async () => {
    TRANSCRIPTS["tr-c"] = makeTranscript({ id: "tr-c", status: "failed", segments: [], error: "Add your free Groq key in Account → Transcription key", error_code: "needs_transcription_key" });
    const opened = vi.fn();
    const listener = (e: Event) => opened((e as CustomEvent<string>).detail);
    window.addEventListener(OPEN_SECTION_EVENT, listener);
    try {
      await renderLibrary();
      await selectItem("Google Meet standup");
      const hint = await within(detail()).findByTestId("needs-key");
      expect(hint).toHaveTextContent("Add your Groq key in Settings › Transcription key.");
      fireEvent.click(within(hint).getByRole("button", { name: "Add my Groq key" }));
      expect(opened).toHaveBeenCalledWith("transcription-key");
      expect(within(detail()).queryByText(/Check your microphone/)).not.toBeInTheDocument();
    } finally {
      window.removeEventListener(OPEN_SECTION_EVENT, listener);
    }
  });

  it("says the own key was refused, opens the key's page and offers no Try again (contract 1.8.1-b)", async () => {
    TRANSCRIPTS["tr-c"] = makeTranscript({ id: "tr-c", status: "failed", segments: [], error: "Groq did not accept your key.", error_code: "own_key_rejected" });
    const opened = vi.fn();
    const listener = (e: Event) => opened((e as CustomEvent<string>).detail);
    window.addEventListener(OPEN_SECTION_EVENT, listener);
    try {
      await renderLibrary();
      await selectItem("Google Meet standup");
      const notice = (await within(detail()).findByText(/Transcription failed\./)).closest(".notice") as HTMLElement;
      expect(notice).toHaveTextContent("Groq did not accept your key. Check it in Account → Transcription key, then try again.");
      expect(within(notice).queryByRole("button", { name: "Try again" })).not.toBeInTheDocument();
      fireEvent.click(within(within(notice).getByTestId("needs-key")).getByRole("button", { name: "Check my Groq key" }));
      expect(opened).toHaveBeenCalledWith("transcription-key");
    } finally {
      window.removeEventListener(OPEN_SECTION_EVENT, listener);
    }
  });

  it("offers no Try again once the audio is not on the server (contract 1.8.1-b)", async () => {
    TRANSCRIPTS["tr-c"] = makeTranscript({ id: "tr-c", status: "failed", segments: [], error: "The audio is no longer stored.", error_code: "recording_missing" });
    await renderLibrary();
    await selectItem("Google Meet standup");
    const notice = (await within(detail()).findByText(/Transcription failed\./)).closest(".notice") as HTMLElement;
    expect(notice).toHaveTextContent("The audio did not fully reach the server, or it is no longer stored.");
    expect(within(notice).queryByRole("button", { name: "Try again" })).not.toBeInTheDocument();
  });

  it("puts the views' badge where Show as would be when the plan leaves the views out (v1.6)", async () => {
    resetEntitlementsForTests(makeEntitlements());
    try {
      await renderLibrary();
      await selectItem("Zoom with Acme");
      const chip = await within(detail()).findByTestId("locked-views");
      expect(chip).toHaveTextContent("Roman Urdu · English · اردو");
      expect(within(chip).getByRole("button", { name: /, in Pro$/ })).toHaveTextContent("Pro");
    } finally {
      act(() => resetEntitlementsForTests());
    }
    expect(within(detail()).queryByTestId("locked-views")).not.toBeInTheDocument();
  });

  it("keeps a recording's paid parts in view with their badges on a Free plan, named by what they do, never a vendor (v1.6.2, D-044)", async () => {
    // A server that may use a premium engine: it lists that feature too (docs/API.md).
    const withPremium = (plan: "free" | "business") => {
      const e = sampleEntitlements(plan);
      return { ...e, features: { ...e.features, premium_engines: { enabled: plan === "business", name: "Premium engines",
        description: "Extra transcription engines for the hardest calls and languages.", cost: "paid", lowest_plan: "business" } } };
    };
    resetEntitlementsForTests(withPremium("free"));
    const sheet = renderHook(() => useUpgradeSheet());
    try {
      await renderLibrary();
      await selectItem("Zoom with Acme");
      await within(detail()).findByTestId("locked-views");
      const chips: [string, string, string][] = [
        ["double_check", "Double-check", "Pro"],
        ["screen_moments", "Screens", "Pro"],
        ["connector", "Ask an AI assistant", "Pro"],
        ["premium_engines", "Premium engines", "Business"],
      ];
      expect(detail()).not.toHaveTextContent(/Claude|ChatGPT|ElevenLabs|Gemini/);
      for (const [feature, label, badge] of chips) {
        const chip = within(detail()).getByTestId(`locked-${feature}`);
        expect(chip).toHaveTextContent(`${label}${badge}`);
        // The badge's tooltip and name too, although the server still sends vendor names for two of them (D-129).
        const button = within(chip).getByRole("button");
        expect(`${button.getAttribute("title")} ${button.getAttribute("aria-label")}`).not.toMatch(/Claude|ChatGPT|ElevenLabs|Gemini/);
        if (feature === "connector") expect(button).toHaveAttribute("title", "Ask an AI assistant is in Pro");
        if (feature === "premium_engines") expect(button).toHaveAccessibleName("Premium engines, in Business");
        fireEvent.click(within(chip).getByRole("button"));
        expect(sheet.result.current?.feature).toBe(feature);
      }
    } finally {
      act(() => {
        resetEntitlementsForTests(withPremium("business"));
        closeUpgradeSheet();
      });
    }
    for (const feature of ["views", "double_check", "screen_moments", "connector", "premium_engines"]) {
      expect(within(detail()).queryByTestId(`locked-${feature}`)).not.toBeInTheDocument();
    }
    act(() => resetEntitlementsForTests());
    sheet.unmount();
  });

  it("offers no premium engines while the server lists none, not even as locked", async () => {
    resetEntitlementsForTests(sampleEntitlements("free"));
    try {
      await renderLibrary();
      await selectItem("Zoom with Acme");
      await within(detail()).findByTestId("locked-double_check");
      expect(within(detail()).queryByTestId("locked-premium_engines")).not.toBeInTheDocument();
    } finally {
      act(() => resetEntitlementsForTests());
    }
  });

  it.each([null, undefined, "budget_exceeded", "provider_error"])("adds no hint for error_code %s", async (code) => {
    TRANSCRIPTS["tr-c"] = makeTranscript({ id: "tr-c", status: "failed", segments: [], error: "Monthly transcription limit reached", error_code: code });
    await renderLibrary();
    await selectItem("Google Meet standup");
    expect(await within(detail()).findByText(/Transcription failed\./)).toBeInTheDocument();
    expect(within(detail()).queryByText(/Check your microphone/)).not.toBeInTheDocument();
  });

  it("says so when a finished transcript has no speech and disables both copy buttons", async () => {
    await renderLibrary();
    await selectItem("Client briefing");
    expect(await within(detail()).findByText("The transcript is empty: no speech was detected.")).toBeInTheDocument();
    expect(within(detail()).getByRole("button", { name: "Copy text" })).toBeDisabled();
    expect(within(detail()).getByRole("button", { name: "Copy with timestamps" })).toBeDisabled();
  });

  it("says the transcript could not be loaded and retries it (C6; it used to read 'Transcript completed')", async () => {
    await renderLibrary();
    fail("transcript_detail", "Server returned 404: Not found");
    await selectItem("Zoom with Acme");
    await waitFor(() => expect(callsOf("transcript_detail")).toHaveLength(1));
    expect(await within(detail()).findByText(/Couldn't load the transcript/)).toBeInTheDocument();
    expect(within(detail()).queryByText("Transcript completed")).not.toBeInTheDocument();

    respond("transcript_detail", makeTranscript());
    fireEvent.click(within(detail()).getByRole("button", { name: "Try again" }));
    expect(await within(detail()).findByText("Hello, this is Sam.")).toBeInTheDocument();
    expect(callsOf("transcript_detail")).toHaveLength(2);
  });

  it("returns to the placeholder when the selected row is filtered out", async () => {
    await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    fireEvent.change(screen.getByLabelText("Search recordings"), { target: { value: "briefing" } });
    expect(await within(detail()).findByText("Select a recording to read its transcript.")).toBeInTheDocument();
    expect(within(detail()).queryByText("Hello, this is Sam.")).not.toBeInTheDocument();
  });

  // A6.DU3: the final transcript row exists (status submitted / processing, no segments) while the provider works.
  it.each(["pending", "submitted", "processing"])("shows a %s transcript as Transcribing…, never as empty speech", async (status) => {
    TRANSCRIPTS["tr-wip"] = makeTranscript({ id: "tr-wip", status, segments: [] });
    const wip = makeItem("w", { title: "Still working", status: "processing", transcript: { final_status: status, final_transcript_id: "tr-wip", live_available: false, preview: null } });
    await renderLibrary([wip]);
    await selectItem("Still working");
    expect(await within(detail()).findByText("Transcribing…")).toBeInTheDocument();
    expect(within(detail()).queryByText(/no speech was detected/i)).not.toBeInTheDocument();
    expect(within(detail()).queryByRole("button", { name: /Copy/ })).not.toBeInTheDocument();
    expect(callsOf("transcript_detail")).toEqual([{ id: "tr-wip" }]);
  });

  // A6.DU3: while the final transcript is being made, the live captions are the better thing to show.
  it("shows the live captions while the final transcript is still being made", async () => {
    TRANSCRIPTS["tr-wip"] = makeTranscript({ id: "tr-wip", status: "submitted", segments: [] });
    TRANSCRIPTS["tr-live"] = makeTranscript({ id: "tr-live", kind: "live", segments: [{ channel: 1, speaker: "Me", start_ms: 0, end_ms: 900, text: "Live words." }] });
    const both = makeItem("b2", { title: "Both", status: "processing", transcript: { final_status: "submitted", final_transcript_id: "tr-wip", live_available: true, live_transcript_id: "tr-live", preview: null } });
    await renderLibrary([both]);
    await selectItem("Both", "Live words.");
    // The live captions are shown; the final one is read too, for "Waiting to transcribe — retrying at …" (v1.5).
    expect(callsOf("transcript_detail")).toEqual([{ id: "tr-live" }, { id: "tr-wip" }]);
    expect(within(detail()).getByText("Live captions (final transcript pending)")).toBeInTheDocument();
    expect(within(detail()).queryByTestId("retry-line")).not.toBeInTheDocument();
  });

  it("loads the finished transcript once a sync reports it completed", async () => {
    TRANSCRIPTS["tr-wip"] = makeTranscript({ id: "tr-wip", status: "processing", segments: [] });
    const wip = makeItem("w", { title: "Still working", status: "processing", transcript: { final_status: "processing", final_transcript_id: "tr-wip", live_available: false, preview: null } });
    await renderLibrary([wip]);
    await selectItem("Still working");
    expect(await within(detail()).findByText("Transcribing…")).toBeInTheDocument();

    TRANSCRIPTS["tr-wip"] = makeTranscript({ id: "tr-wip" });
    respond("library_list", [{ ...wip, status: "completed", transcript: { ...wip.transcript!, final_status: "completed" } }]);
    await emitEvent("library:updated", 1);
    expect(await within(detail()).findByText("Hello, this is Sam.")).toBeInTheDocument();
    expect(within(detail()).queryByText("Transcribing…")).not.toBeInTheDocument();
  });

  // A6.DU2: a late transcript response for the previous selection replaces the transcript of the current one.
  it("never shows one recording's transcript under another when responses arrive out of order", async () => {
    let releaseFirst: (t: TranscriptDetail) => void = () => undefined;
    mockBackend();
    respondWith("transcript_detail", ({ id }) => (id === "tr-a" ? new Promise<TranscriptDetail>((resolve) => (releaseFirst = resolve)) : Promise.resolve(TRANSCRIPTS[id as string])));
    render(<LibraryView notify={vi.fn()} />);
    await within(list()).findByText("Zoom with Acme");

    fireEvent.click(itemButton("Zoom with Acme")); // slow response
    fireEvent.click(itemButton("Voice note from Sam")); // fast response
    await within(detail()).findByText("Remember to call back.");
    await act(async () => releaseFirst(TRANSCRIPTS["tr-a"]));

    expect(within(detail()).getByRole("heading", { name: "Voice note from Sam" })).toBeInTheDocument();
    expect(within(detail()).queryByText("Hello, this is Sam.")).not.toBeInTheDocument();
    expect(within(detail()).getByText("Remember to call back.")).toBeInTheDocument();
  });

  // A6.DU2: the same holds for the playback URL and for a failed transcript request.
  it("ignores a late playback URL or a late failure that belongs to the previous selection", async () => {
    let releaseSession: (d: unknown) => void = () => undefined;
    let failTranscript: (reason: string) => void = () => undefined;
    mockBackend();
    respondWith("session_detail", ({ id }) =>
      id === "a" ? new Promise((resolve) => (releaseSession = resolve)) : Promise.resolve({ id, playback_url: "https://audio.example.test/d.wav" }),
    );
    respondWith("transcript_detail", ({ id }) =>
      id === "tr-a" ? new Promise((_, reject) => (failTranscript = reject)) : Promise.resolve(TRANSCRIPTS[id as string]),
    );
    render(<LibraryView notify={vi.fn()} />);
    await within(list()).findByText("Zoom with Acme");

    fireEvent.click(itemButton("Zoom with Acme"));
    fireEvent.click(itemButton("Voice note from Sam"));
    await within(detail()).findByText("Remember to call back.");
    await waitFor(() => expect(document.querySelector("audio")).toHaveAttribute("src", "https://audio.example.test/d.wav"));
    await act(async () => {
      releaseSession({ id: "a", playback_url: "https://audio.example.test/a.wav" });
      failTranscript("Server returned 404: Not found");
    });
    await flushAsync();

    expect(document.querySelector("audio")).toHaveAttribute("src", "https://audio.example.test/d.wav");
    expect(within(detail()).getByText("Remember to call back.")).toBeInTheDocument();
  });
});

describe("LibraryView audio playback", () => {
  const audio = () => document.querySelector("audio") as HTMLAudioElement;

  it("embeds a player with the signed playback URL", async () => {
    await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    await waitFor(() => expect(audio()).not.toBeNull());
    expect(audio()).toHaveAttribute("src", "https://audio.example.test/rec.wav");
    // The docked player draws its own controls (play, ±10 s, the waveform) instead of the browser's.
    const player = within(detail()).getByRole("region", { name: "Player" });
    expect(within(player).getByRole("button", { name: "Play" })).toBeInTheDocument();
    expect(within(player).getByRole("button", { name: "Back 10 seconds" })).toBeInTheDocument();
    expect(within(player).getByRole("slider", { name: "Position in the recording" })).toBeInTheDocument();
  });

  it("has no player (and segments are not clickable) when the server gives no playback URL", async () => {
    mockBackend(ITEMS, { playbackUrl: undefined });
    render(<LibraryView notify={vi.fn()} />);
    await within(list()).findByText("Zoom with Acme");
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    await waitFor(() => expect(callsOf("session_detail")).toHaveLength(1));
    expect(audio()).toBeNull();
    expect(detail().querySelector(".segment")).not.toHaveClass("seekable");
    expect(within(detail()).queryByRole("button", { name: /Hello, this is Sam/ })).not.toBeInTheDocument();
    fireEvent.click(within(detail()).getByText("Hello, this is Sam."));
    expect(play).not.toHaveBeenCalled();
  });

  it("ignores a playback URL that is not a string", async () => {
    mockBackend(ITEMS, { playbackUrl: 42 });
    render(<LibraryView notify={vi.fn()} />);
    await within(list()).findByText("Zoom with Acme");
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    await waitFor(() => expect(callsOf("session_detail")).toHaveLength(1));
    expect(audio()).toBeNull();
  });

  it("clicking a timestamp row seeks the audio to that second and starts playback", async () => {
    await renderLibrary();
    await selectItem("Zoom with Acme", "Hi Sam, thanks for calling back.");
    await waitFor(() => expect(audio()).not.toBeNull());
    fireEvent.click(within(detail()).getByText("Hi Sam, thanks for calling back."));
    expect(audio().currentTime).toBe(12.4);
    expect(play).toHaveBeenCalledTimes(1);
    fireEvent.click(within(detail()).getByText("That works for us."));
    expect(audio().currentTime).toBe(3725);
    expect(play).toHaveBeenCalledTimes(2);
  });

  it("clicking the timestamp itself also seeks", async () => {
    await renderLibrary();
    await selectItem("Zoom with Acme", "Let us go over the invoice.");
    await waitFor(() => expect(audio()).not.toBeNull());
    fireEvent.click(within(detail()).getByText("1:05"));
    expect(audio().currentTime).toBe(65);
  });

  it("still seeks when the browser refuses to autoplay", async () => {
    play.mockImplementationOnce(() => Promise.reject(new DOMException("blocked", "NotAllowedError")));
    await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    await waitFor(() => expect(audio()).not.toBeNull());
    fireEvent.click(within(detail()).getByText("Let us go over the invoice."));
    await Promise.resolve();
    expect(audio().currentTime).toBe(65);
  });

  it("highlights the segment being played and follows time updates and seeks", async () => {
    await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    await waitFor(() => expect(audio()).not.toBeNull());
    const active = () => [...detail().querySelectorAll(".segment.active")].map((n) => [...n.children].filter((c) => !c.classList.contains("seg-avatar")).map((c) => c.textContent).join(""));

    expect(active()).toEqual([]);
    audio().currentTime = 0.5;
    fireEvent.timeUpdate(audio());
    expect(active()).toEqual(["0:00MeHello, this is Sam."]);
    audio().currentTime = 13;
    fireEvent.timeUpdate(audio());
    expect(active()).toEqual(["0:12ClientHi Sam, thanks for calling back."]);
    audio().currentTime = 3_800;
    fireEvent.seeked(audio());
    expect(active()).toEqual(["1:02:05ClientThat works for us."]);
  });

  it("resets playback state when another recording is selected", async () => {
    await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    await waitFor(() => expect(audio()).not.toBeNull());
    audio().currentTime = 13;
    fireEvent.timeUpdate(audio());
    await selectItem("Voice note from Sam", "Remember to call back.");
    expect(detail().querySelectorAll(".segment.active")).toHaveLength(0);
  });

  // A6.DU8: a signed playback URL expires after 30 minutes; the player used to fail silently.
  it("asks for a fresh playback URL once when the audio fails to load", async () => {
    let served = 0;
    await renderLibrary();
    respondWith("session_detail", ({ id }) => ({ id, playback_url: `https://audio.example.test/rec.wav?v=${++served}` }));
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    await waitFor(() => expect(audio()).toHaveAttribute("src", "https://audio.example.test/rec.wav?v=1"));
    fireEvent.error(audio());
    await waitFor(() => expect(audio()).toHaveAttribute("src", "https://audio.example.test/rec.wav?v=2"));
    expect(callsOf("session_detail")).toEqual([{ id: "a" }, { id: "a" }]);
    expect(within(detail()).queryByText("Playback link expired. Open the recording again.")).not.toBeInTheDocument();
  });

  it("says the playback link expired when the fresh URL fails as well", async () => {
    let served = 0;
    await renderLibrary();
    respondWith("session_detail", ({ id }) => ({ id, playback_url: `https://audio.example.test/rec.wav?v=${++served}` }));
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    await waitFor(() => expect(audio()).not.toBeNull());
    fireEvent.error(audio());
    await waitFor(() => expect(audio()).toHaveAttribute("src", "https://audio.example.test/rec.wav?v=2"));
    fireEvent.error(audio());
    expect(await within(detail()).findByText("Playback link expired. Open the recording again.")).toBeInTheDocument();
    expect(audio()).toBeNull();
    expect(callsOf("session_detail")).toHaveLength(2);
    expect(within(detail()).getByText("Hello, this is Sam.")).toBeInTheDocument();
  });

  it.each([
    ["the refresh fails", () => Promise.reject("Network error: offline")],
    ["the server returns the same URL", () => ({ playback_url: "https://audio.example.test/rec.wav" })],
    ["the server has no URL any more", () => ({ playback_url: null })],
  ])("says the playback link expired when %s", async (_case, answer) => {
    await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    await waitFor(() => expect(audio()).not.toBeNull());
    respondWith("session_detail", answer);
    fireEvent.error(audio());
    expect(await within(detail()).findByText("Playback link expired. Open the recording again.")).toBeInTheDocument();
    expect(audio()).toBeNull();
  });

  it("starts with a working player again after another recording is opened", async () => {
    await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    await waitFor(() => expect(audio()).not.toBeNull());
    respondWith("session_detail", () => Promise.reject("Network error: offline"));
    fireEvent.error(audio());
    await within(detail()).findByText("Playback link expired. Open the recording again.");
    respondWith("session_detail", ({ id }) => ({ id, playback_url: "https://audio.example.test/d.wav" }));
    await selectItem("Voice note from Sam", "Remember to call back.");
    await waitFor(() => expect(audio()).toHaveAttribute("src", "https://audio.example.test/d.wav"));
    expect(within(detail()).queryByText("Playback link expired. Open the recording again.")).not.toBeInTheDocument();
  });

  // A6.DU7: seekable transcript rows have role=button but cannot take focus and ignore Enter and Space.
  it("makes transcript rows reachable and operable from the keyboard when they act as buttons", async () => {
    await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    await waitFor(() => expect(audio()).not.toBeNull());
    const rows = within(detail()).getAllByRole("button").filter((el) => el.classList.contains("segment"));
    expect(rows.length).toBeGreaterThan(0);
    for (const row of rows) {
      act(() => row.focus());
      expect(row, "a transcript row that acts as a button must take keyboard focus").toHaveFocus();
    }
    // The browser turns Enter and Space on a native <button> into a click (jsdom does not simulate that); any other
    // element that acts as a button has to handle the key itself.
    if (rows[1] instanceof HTMLButtonElement) fireEvent.click(rows[1]);
    else fireEvent.keyDown(rows[1], { key: "Enter", code: "Enter" });
    expect(audio().currentTime, "Enter on a transcript row should seek").toBe(12.4);
  });
});

describe("LibraryView copy", () => {
  const EXPECTED_PLAIN =
    "Me: Hello, this is Sam.\nClient: Hi Sam, thanks for calling back.\nMe: Let us go over the invoice.\nClient: That works for us.";
  const EXPECTED_TIMED =
    "[0:00] Me: Hello, this is Sam.\n[0:12] Client: Hi Sam, thanks for calling back.\n[1:05] Me: Let us go over the invoice.\n[1:02:05] Client: That works for us.";

  it("'Copy text' puts the speaker-labelled transcript on the clipboard", async () => {
    const { notify } = await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    fireEvent.click(within(detail()).getByRole("button", { name: "Copy text" }));
    await waitFor(() => expect(writeText).toHaveBeenCalledTimes(1));
    expect(writeText).toHaveBeenCalledWith(EXPECTED_PLAIN);
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Copied", false, anyTarget));
  });

  it("'Copy with timestamps' prefixes every line with [m:ss] / [h:mm:ss]", async () => {
    const { notify } = await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    fireEvent.click(within(detail()).getByRole("button", { name: "Copy with timestamps" }));
    await waitFor(() => expect(writeText).toHaveBeenCalledWith(EXPECTED_TIMED));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Copied with timestamps", false, anyTarget));
  });

  it("'Copy for AI' starts with the note on unsure words", async () => {
    const { notify } = await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    fireEvent.click(within(detail()).getByRole("button", { name: "Copy for AI" }));
    await waitFor(() => expect(writeText).toHaveBeenCalledWith(`Note: [?word] = the transcription is unsure about this word; [unclear] = inaudible audio.\n\n${EXPECTED_PLAIN}`));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Copied for AI, with the note on unsure words", false, anyTarget));
  });

  it("omits the speaker label for a single-speaker voice note", async () => {
    await renderLibrary();
    await selectItem("Voice note from Sam", "Remember to call back.");
    fireEvent.click(within(detail()).getByRole("button", { name: "Copy text" }));
    await waitFor(() => expect(writeText).toHaveBeenCalledWith("Remember to call back.\nBefore Friday."));
    fireEvent.click(within(detail()).getByRole("button", { name: "Copy with timestamps" }));
    await waitFor(() => expect(writeText).toHaveBeenLastCalledWith("[0:00] Remember to call back.\n[0:04] Before Friday."));
  });

  it("tells the user when the clipboard is refused", async () => {
    writeText.mockImplementationOnce(() => Promise.reject(new DOMException("denied", "NotAllowedError")));
    const { notify } = await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    fireEvent.click(within(detail()).getByRole("button", { name: "Copy text" }));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Could not access the clipboard", true));
  });

  it("tells the user when the clipboard API does not exist", async () => {
    Object.defineProperty(navigator, "clipboard", { configurable: true, value: undefined });
    const { notify } = await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    fireEvent.click(within(detail()).getByRole("button", { name: "Copy with timestamps" }));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Could not access the clipboard", true));
  });
});

describe("LibraryView delete", () => {
  it("asks for confirmation and does nothing when declined", async () => {
    const confirm = answerConfirm().mockReturnValue(false);
    await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    fireEvent.click(within(detail()).getByRole("button", { name: "Delete" }));
    expect(confirm).toHaveBeenCalledWith("Delete this recording? It's deleted with its transcript on every device. You can restore it from Trash for 7 days.");
    expect(callsOf("delete_session")).toHaveLength(0);
    expect(within(detail()).getByText("Hello, this is Sam.")).toBeInTheDocument();
  });

  it("deletes the session, reloads the library, clears the selection and confirms", async () => {
    answerConfirm().mockReturnValue(true);
    const { notify } = await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    respond("library_list", ITEMS.filter((i) => i.id !== "a"));
    fireEvent.click(within(detail()).getByRole("button", { name: "Delete" }));
    await waitFor(() => expect(callsOf("delete_session")).toEqual([{ id: "a" }]));
    // The toast goes to Trash, where it can be restored (DESIGN_SYSTEM.md "Notices").
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Moved to Trash · kept there for 7 days", false, expect.objectContaining({ kind: "action" })));
    expect(screen.queryByText("Zoom with Acme")).not.toBeInTheDocument();
    expect(within(detail()).getByText("Select a recording to read its transcript.")).toBeInTheDocument();
  });

  it("reports a failed delete and keeps the recording", async () => {
    answerConfirm().mockReturnValue(true);
    const { notify } = await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    fail("delete_session", "Server returned 403: This device may not delete sessions.");
    fireEvent.click(within(detail()).getByRole("button", { name: "Delete" }));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Server returned 403: This device may not delete sessions.", true));
    expect(within(list()).getByText("Zoom with Acme")).toBeInTheDocument();
    expect(within(detail()).getByText("Hello, this is Sam.")).toBeInTheDocument();
  });
});

describe("LibraryView with a realistic library", () => {
  it("renders 120 recordings and filters them quickly", async () => {
    const many: LibraryItem[] = Array.from({ length: 120 }, (_, i) =>
      makeItem(`m${i}`, {
        title: `Call ${String(i).padStart(3, "0")}`,
        source_device: (["phone", "desktop", "web"] as const)[i % 3],
        started_at: new Date(2026, 9, 24 - (i % 40), 8 + (i % 10)).toISOString(),
        duration_ms: 60_000 + i * 1_000,
      }),
    );
    await renderLibrary(many);
    expect(titlesInList()).toHaveLength(120);
    fireEvent.change(screen.getByLabelText("Search recordings"), { target: { value: "Call 07" } });
    expect(titlesInList()).toHaveLength(10);
    tick("Phone");
    expect([...titlesInList()].sort()).toEqual(["Call 072", "Call 075", "Call 078"]);
    expect(titlesInList().every((t) => t?.startsWith("Call 07"))).toBe(true);
  });

  it("handles a very long transcript without dropping segments", async () => {
    const segments: Segment[] = Array.from({ length: 600 }, (_, i) => ({
      channel: i % 2 === 0 ? 1 : 2,
      speaker: i % 2 === 0 ? "Me" : "Client",
      start_ms: i * 5_000,
      end_ms: i * 5_000 + 4_000,
      text: `Sentence number ${i}.`,
    }));
    TRANSCRIPTS["tr-long"] = makeTranscript({ id: "tr-long", segments });
    await renderLibrary([makeItem("long", { title: "Long call", transcript: { final_status: "completed", final_transcript_id: "tr-long", live_available: false, preview: null } })]);
    // 600 rows take a while to render in jsdom on a busy machine (up to a minute while other test runs share the CPU):
    // wait longer than the 1 s default.
    await selectItem("Long call");
    await within(detail()).findByText("Sentence number 599.", undefined, { timeout: 60_000 });
    expect(detail().querySelectorAll(".segment")).toHaveLength(600);
    fireEvent.click(within(detail()).getByRole("button", { name: "Copy with timestamps" }));
    await waitFor(() => expect(writeText).toHaveBeenCalledTimes(1));
    const copied = writeText.mock.calls[0][0] as string;
    expect(copied.split("\n")).toHaveLength(600);
    expect(copied.split("\n")[599]).toBe("[49:55] Client: Sentence number 599.");
  }, 90_000);
});

describe("bookmarks in the library (B3)", () => {
  const tagged: LibraryItem[] = [
    { ...ITEMS[0], marker_count: 2, tags: ["Budget"] },
    { ...ITEMS[3], marker_count: 1, tags: [] },
    ITEMS[4],
  ];

  it("shows the bookmark count and filters by bookmark and by tag", async () => {
    await renderLibrary(tagged);
    expect(within(itemButton("Zoom with Acme")).getByText(/2 bookmarks/)).toBeInTheDocument();
    tick("Bookmarked");
    expect(titlesInList()).toEqual(["Zoom with Acme", "Voice note from Sam"]);
    tick("Tag Budget");
    expect(titlesInList()).toEqual(["Zoom with Acme"]);
    expect(screen.getByRole("checkbox", { name: "Tag Budget" })).toBeChecked();
    fireEvent.click(screen.getByRole("button", { name: "Clear all" }));
    expect(titlesInList()).toHaveLength(3);
  });

  it("has no bookmark filter while nothing is bookmarked", async () => {
    await renderLibrary();
    fireEvent.click(screen.getByRole("button", { name: "Filters" }));
    expect(screen.queryByRole("group", { name: "Bookmark tags" })).not.toBeInTheDocument();
  });

  it("lists the recording's bookmarks and seeks the player to one", async () => {
    await renderLibrary(tagged);
    respondWith("session_detail", ({ id }) => ({
      id,
      playback_url: "https://audio.example.test/rec.wav",
      markers: [{ id: "m1", at_ms: 65_000, tag: "Budget", note: "max 5k", source: "device" }],
    }));
    await selectItem("Zoom with Acme");
    const bookmarks = await screen.findByRole("list", { name: "Bookmarks" });
    const chip = within(bookmarks).getByRole("button", { name: /1:05\s*Budget$/ });
    expect(chip).toHaveAttribute("title", "max 5k");
    fireEvent.click(chip);
    expect(play).toHaveBeenCalled();
  });
});

describe("transcript tools in the library (B6-B12)", () => {
  const media = () => document.querySelector("audio") as HTMLAudioElement;
  const withSession = (extra: Record<string, unknown>) =>
    respondWith("session_detail", ({ id }) => ({ id, playback_url: "https://audio.example.test/rec.wav", ...extra }));

  it("shows renamed speakers and groups a speaker's lines into one turn", async () => {
    TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", segments: [
      { channel: 1, speaker: "Me", start_ms: 0, end_ms: 1_000, text: "One." },
      { channel: 1, speaker: "Me", start_ms: 1_000, end_ms: 2_000, text: "Two." },
      { channel: 2, speaker: "Client", start_ms: 2_000, end_ms: 3_000, text: "Three." },
    ] });
    await renderLibrary();
    withSession({ speaker_names: { Client: "Jane" } });
    await selectItem("Zoom with Acme", "Three.");
    const rows = [...detail().querySelectorAll(".segment")];
    expect(rows.map((r) => r.classList.contains("cont"))).toEqual([false, true, false]);
    expect(rows[2].querySelector(".seg-spk")).toHaveTextContent("Jane");
  });

  it("a speaker block's avatar follows the one initials rule: punctuation skipped, any script, the person icon for no name", async () => {
    TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", segments: [
      { channel: 2, speaker: "", start_ms: 0, end_ms: 1_000, text: "Hello?" },
      { channel: 1, speaker: "Me", start_ms: 1_000, end_ms: 2_000, text: "Hi there." },
      { channel: 2, speaker: "Client", start_ms: 2_000, end_ms: 3_000, text: "Yes, loud and clear." },
      { channel: 2, speaker: "Guest", start_ms: 3_000, end_ms: 4_000, text: "جی، بالکل۔" },
    ] });
    await renderLibrary();
    withSession({ speaker_names: { Me: "ali", Client: "[Acme] Sara", Guest: "«سارہ» (ایکمی)" } });
    await selectItem("Zoom with Acme", "Yes, loud and clear.");
    const avatars = [...detail().querySelectorAll(".segment .seg-avatar")];
    expect(avatars).toHaveLength(4);
    // No name: the person icon, never a "?".
    expect(avatars[0].querySelector("svg")).not.toBeNull();
    expect(avatars[0].textContent).toBe("");
    expect(avatars.slice(1).map((a) => a.textContent)).toEqual(["A", "A", "س"]);
    expect(avatars.every((a) => a.getAttribute("aria-hidden") === "true")).toBe(true);
    // The block with no name has no empty name column: its time follows the person icon (styles.css .nameless).
    expect([...detail().querySelectorAll(".segment")].map((r) => r.classList.contains("nameless"))).toEqual([true, false, false, false]);
    // An Urdu name keeps its own direction, so its quotes and brackets stay around its words in the English window.
    expect(detail().querySelector(".segment:nth-child(4) .seg-spk")).toHaveTextContent("«سارہ» (ایکمی)");
    expect([...detail().querySelectorAll(".seg-spk")].every((n) => n.getAttribute("dir") === "auto")).toBe(true);
    // Editing the lines keeps the same avatars.
    fireEvent.click(within(detail()).getByRole("button", { name: "Edit text" }));
    const editing = [...detail().querySelectorAll(".segment.editing .seg-avatar")];
    expect(editing[0].querySelector("svg")).not.toBeNull();
    expect(editing.slice(1).map((a) => a.textContent)).toEqual(["A", "A", "س"]);
  });

  it("a line saved on one recording, answered after another opened, never replaces the open one's transcript (D-157)", async () => {
    await renderLibrary();
    let answer: (v: unknown) => void = () => undefined;
    respondWith("transcript_edit", () => new Promise((r) => { answer = r; }));
    TRANSCRIPTS["tr-d"] = makeTranscript({ id: "tr-d", segments: [{ channel: 1, speaker: "Me", start_ms: 0, end_ms: 1_000, text: "Remember to call back." }] });
    await selectItem("Zoom with Acme", TRANSCRIPTS["tr-a"].segments[0].text);
    fireEvent.click(within(detail()).getByRole("button", { name: "Edit text" }));
    const line = within(detail()).getAllByRole("textbox")[0];
    fireEvent.change(line, { target: { value: "Hello, this is Farah." } });
    fireEvent.blur(line);
    await flushAsync();
    expect(callsOf("transcript_edit")).toHaveLength(1);
    await selectItem("Voice note from Sam", "Remember to call back.");
    const t = TRANSCRIPTS["tr-a"];
    await act(async () => answer({ ...t, segments: t.segments.map((seg, i) => (i === 0 ? { ...seg, text: "Hello, this is Farah." } : seg)) }));
    await flushAsync();
    expect(within(detail()).getByText("Remember to call back.")).toBeInTheDocument();
    expect(within(detail()).queryByText("Hello, this is Farah.")).toBeNull();
  });

  describe("a line that another device has changed, or whose transcript was replaced, meanwhile", () => {
    const NEWER = "This line has a newer text now. What you typed wasn't saved:";
    const box = (name = NEWER) => within(detail()).queryByRole("group", { name });
    const row = (i: number) => detail().querySelectorAll<HTMLElement>(".segment")[i];
    const field = (i: number) => within(detail()).getAllByRole<HTMLTextAreaElement>("textbox")[i];
    const type = async (i: number, words: string) => {
      act(() => field(i).focus());
      fireEvent.change(field(i), { target: { value: words } });
      act(() => field(i).blur());
      await flushAsync();
    };
    /** The server: its transcript by now, and what it answers an edit made over other words or in another version. */
    const serve = (now: () => TranscriptDetail) => respondWith("transcript_edit", ({ id, index, text, was }) => {
      const t = now();
      if (id !== t.id) return Promise.reject({ code: "transcript_replaced", message: "replaced", transcript: t });
      if (t.segments[index as number].text !== was) return Promise.reject({ code: "line_changed", message: "changed", transcript: t });
      return { ...t, segments: t.segments.map((s, i) => (i === index ? { ...s, text: text as string } : s)) };
    });
    const withLine = (t: TranscriptDetail, i: number, text: string) => ({ ...t, segments: t.segments.map((s, k) => (k === i ? { ...s, text } : s)) });
    /** A better version, with one line more at the start; the Library names it from now on, or only once it is read again. */
    const betterVersion = () => {
      const t = TRANSCRIPTS["tr-a"];
      return TRANSCRIPTS["tr-b"] = makeTranscript({ id: "tr-b", segments: [
        { ...t.segments[0], start_ms: 0, end_ms: 20, text: "Good morning." }, { ...t.segments[0], start_ms: 30, text: "Hello, this is Samuel." }, ...t.segments.slice(1),
      ] });
    };
    const naming = (id: string) => ITEMS.map((i) => (i.id === "a" ? { ...i, transcript: { ...i.transcript!, final_transcript_id: id } } : i));
    beforeEach(() => forgetUnsavedLines());

    it("the newer words stand in the line, the typed ones wait under it: Try again puts them there, Discard drops them", async () => {
      const { notify } = await renderLibrary();
      await selectItem("Zoom with Acme", TRANSCRIPTS["tr-a"].segments[0].text);
      let now = withLine(TRANSCRIPTS["tr-a"], 0, "Hello, this is Tom.");
      serve(() => now);
      fireEvent.click(within(detail()).getByRole("button", { name: "Edit text" }));
      await type(0, "Hello, this is Farah.");
      expect(field(0)).toHaveValue("Hello, this is Tom.");
      expect(box()).toHaveTextContent("Hello, this is Farah.");
      expect(notify).not.toHaveBeenCalled();
      // Once more changed in between: found again.
      now = withLine(now, 0, "Hello, this is Tim.");
      fireEvent.click(within(box()!).getByRole("button", { name: "Try again" }));
      await flushAsync();
      expect([field(0).value, box()?.textContent?.includes("Farah")]).toEqual(["Hello, this is Tim.", true]);
      // Also after Done editing, and when the recording was left: nothing typed goes by itself.
      fireEvent.click(within(detail()).getByRole("button", { name: "Done editing" }));
      expect(box()).toHaveTextContent("Hello, this is Farah.");
      TRANSCRIPTS["tr-a"] = now;
      await selectItem("Voice note from Sam", "Remember to call back.");
      expect(box()).toBeNull();
      await selectItem("Zoom with Acme", "Hello, this is Tim.");
      expect(box()).toHaveTextContent("Hello, this is Farah.");
      fireEvent.click(within(box()!).getByRole("button", { name: "Try again" }));
      await flushAsync();
      expect(callsOf("transcript_edit").map((c) => [c.text, c.was])).toEqual([
        ["Hello, this is Farah.", "Hello, this is Sam."], ["Hello, this is Farah.", "Hello, this is Tom."], ["Hello, this is Farah.", "Hello, this is Tim."],
      ]);
      expect(row(0)).toHaveTextContent("Hello, this is Farah.");
      expect(box()).toBeNull();
      // And dropped for good. (Done editing while the line still has the keyboard sends its words too.)
      now = withLine(now, 1, "Another text.");
      fireEvent.click(within(detail()).getByRole("button", { name: "Edit text" }));
      fireEvent.change(field(1), { target: { value: "Mine." } });
      fireEvent.click(within(detail()).getByRole("button", { name: "Done editing" }));
      await flushAsync();
      fireEvent.click(within(detail()).getByRole("button", { name: "Edit text" }));
      expect(box()).toHaveTextContent("Mine.");
      fireEvent.click(within(box()!).getByRole("button", { name: "Discard" }));
      expect(box()).toBeNull();
      expect(field(1)).toHaveValue("Another text.");
    });

    it.each(["line_changed", "transcript_replaced", "saved"])("the answer to one line comes (%s) while the next one is typed in: that one keeps its words and the keyboard", async (answer) => {
      await renderLibrary();
      const t = TRANSCRIPTS["tr-a"];
      await selectItem("Zoom with Acme", t.segments[0].text);
      fireEvent.click(within(detail()).getByRole("button", { name: "Edit text" }));
      let done: () => void = () => undefined;
      // Meanwhile the next line has another text on the server too.
      const now = answer === "transcript_replaced" ? betterVersion() : withLine(withLine(t, 0, answer === "saved" ? "Hello, this is Farah." : "Hello, this is Tom."), 1, "Another text.");
      respondWith("transcript_edit", () => new Promise((yes, no) => { done = () => (answer === "saved" ? yes(now) : no({ code: answer, message: "x", transcript: now })); }));
      await type(0, "Hello, this is Farah.");
      const next = field(1);
      act(() => next.focus());
      fireEvent.change(next, { target: { value: "Hi Sam, thanks" } });
      done();
      await flushAsync();
      expect(field(1)).toBe(next);
      expect([next.value, document.activeElement === next]).toEqual(["Hi Sam, thanks", true]);
      fireEvent.change(next, { target: { value: "Hi Sam, thanks a lot." } });
      // It is sent with the words it was typed over, so the other text there is found.
      serve(() => now);
      act(() => next.blur());
      await flushAsync();
      await flushAsync();
      expect(callsOf("transcript_edit").at(-1)).toEqual({ id: "tr-a", index: 1, text: "Hi Sam, thanks a lot.", was: t.segments[1].text });
      const boxes = [...detail().querySelectorAll(".seg-waiting-words")].map((b) => b.textContent);
      expect(boxes).toEqual(answer === "saved" ? ["Hi Sam, thanks a lot."] : ["Hello, this is Farah.", "Hi Sam, thanks a lot."]);
    });

    it("no connection: the words wait under their line, also when the recording is left, and on their way the old ones never show", async () => {
      const NOT_SAVED = "What you typed wasn't saved:";
      const offline = "You're offline. Check your internet connection and try again.";
      const { notify } = await renderLibrary();
      const t = TRANSCRIPTS["tr-a"];
      await selectItem("Zoom with Acme", t.segments[0].text);
      fireEvent.click(within(detail()).getByRole("button", { name: "Edit text" }));
      let refuse: () => void = () => undefined;
      respondWith("transcript_edit", () => new Promise((_, no) => { refuse = () => no(offline); }));
      await type(0, "Hello, this is Farah.");
      expect(field(0)).toHaveValue("Hello, this is Farah.");
      refuse();
      await flushAsync();
      expect(notify).toHaveBeenCalledWith(offline, true);
      expect(field(0)).toHaveValue(t.segments[0].text);
      expect(box(NOT_SAVED)).toHaveTextContent("Hello, this is Farah.");
      expect(box(NOT_SAVED)).toHaveTextContent(offline);
      await selectItem("Voice note from Sam", "Remember to call back.");
      await selectItem("Zoom with Acme", t.segments[0].text);
      expect(box(NOT_SAVED)).toHaveTextContent("Hello, this is Farah.");
      serve(() => t);
      fireEvent.click(within(box(NOT_SAVED)!).getByRole("button", { name: "Try again" }));
      await flushAsync();
      expect(row(0)).toHaveTextContent("Hello, this is Farah.");
      expect(box(NOT_SAVED)).toBeNull();
    });

    it("another recording opens by itself while a line is open: its words stay the first recording's", async () => {
      const { notify, rerender } = await renderLibrary();
      await selectItem("Zoom with Acme", TRANSCRIPTS["tr-a"].segments[0].text);
      fireEvent.click(within(detail()).getByRole("button", { name: "Edit text" }));
      const line = field(0);
      act(() => line.focus());
      fireEvent.change(line, { target: { value: "Hello, this is Farah." } });
      fail("transcript_edit", "You're offline. Check your internet connection and try again.");
      // A notice, say: nobody pressed into the page, so the line still has the keyboard.
      rerender(<LibraryView notify={notify} openRequest={{ id: "d", ms: 0, seq: 5 }} />);
      await flushAsync();
      await flushAsync();
      expect(callsOf("transcript_edit").map((c) => [c.id, c.text])).toEqual([["tr-a", "Hello, this is Farah."]]);
      expect(row(0)).toHaveTextContent("Remember to call back.");
      expect(detail().querySelector(".seg-waiting-words")).toBeNull();
      await selectItem("Zoom with Acme", TRANSCRIPTS["tr-a"].segments[0].text);
      expect(row(0).nextElementSibling).toHaveTextContent("Hello, this is Farah.");
    });

    it("typed back before the answer comes: the old words are sent after the first ones; an emptied line gets them back unsent", async () => {
      await renderLibrary();
      const t = TRANSCRIPTS["tr-a"];
      await selectItem("Zoom with Acme", t.segments[0].text);
      fireEvent.click(within(detail()).getByRole("button", { name: "Edit text" }));
      let now = t;
      const answers: (() => void)[] = [];
      respondWith("transcript_edit", ({ index, text }) => new Promise((yes) => answers.push(() => {
        now = withLine(now, index as number, text as string);
        yes(now);
      })));
      await type(0, "Hello, this is Farah.");
      await type(0, t.segments[0].text);
      expect(field(0), "the last words typed, while both are on their way").toHaveValue(t.segments[0].text);
      // One after the other: two at once could reach the server the wrong way round.
      expect(callsOf("transcript_edit").map((c) => c.text)).toEqual(["Hello, this is Farah."]);
      await act(async () => answers[0]());
      await flushAsync();
      expect(callsOf("transcript_edit").map((c) => [c.text, c.was])).toEqual([["Hello, this is Farah.", t.segments[0].text], [t.segments[0].text, "Hello, this is Farah."]]);
      await act(async () => answers[1]());
      await flushAsync();
      expect(field(0)).toHaveValue(t.segments[0].text);
      await type(0, "  ");
      expect(callsOf("transcript_edit")).toHaveLength(2);
      expect(field(0)).toHaveValue(t.segments[0].text);
      expect(detail().querySelector(".seg-waiting-words")).toBeNull();
    });

    it.each([
      ["line_changed", "Your changes to Zoom with Acme weren't saved: What you typed stays in its line until you close this window."],
      ["You're offline. Check your internet connection and try again.", "Your changes to Zoom with Acme weren't saved: You're offline. Check your internet connection and try again. What you typed stays in its line until you close this window."],
      ["The server took too long to answer. Try again in a moment.", "Your changes to Zoom with Acme may not be saved: The server took too long to answer. Try again in a moment. What you typed stays in its line until you close this window."],
    ])("the page was left before the answer (%s): the window says where the words are", async (why, said) => {
      const { notify, unmount } = await renderLibrary();
      const t = TRANSCRIPTS["tr-a"];
      await selectItem("Zoom with Acme", t.segments[0].text);
      fireEvent.click(within(detail()).getByRole("button", { name: "Edit text" }));
      let refuse: () => void = () => undefined;
      respondWith("transcript_edit", () => new Promise((_, no) => { refuse = () => no(why === "line_changed" ? { code: why, message: "changed", transcript: withLine(t, 0, "Hello, this is Tom.") } : why); }));
      await type(0, "Hello, this is Farah.");
      unmount();
      refuse();
      await flushAsync();
      expect(notify.mock.calls).toEqual([[said, true, { kind: "recording", id: "a" }]]);
    });

    it("another sign-in before the answer comes: nothing of the words is kept, said or read again", async () => {
      const { notify } = await renderLibrary();
      const t = TRANSCRIPTS["tr-a"];
      await selectItem("Zoom with Acme", t.segments[0].text);
      fireEvent.click(within(detail()).getByRole("button", { name: "Edit text" }));
      for (const answer of [{ code: "line_changed", message: "changed", transcript: withLine(t, 0, "Hello, this is Tom.") }, { code: "transcript_replaced", message: "replaced", transcript: betterVersion() }, "You're offline."]) {
        let refuse: (e: unknown) => void = () => undefined;
        respondWith("transcript_edit", () => new Promise((_, no) => { refuse = no; }));
        await type(0, `Mine ${typeof answer}`);
        // And words that wait for that answer before they are sent: they never go out with the next person's sign-in.
        await type(0, "Mine too");
        const sent = callsOf("transcript_edit").length;
        // The window does this when the sign-in changes.
        act(() => forgetUnsavedLines());
        const read = callsOf("library_refresh").length;
        refuse(answer);
        await flushAsync();
        expect([box(), notify.mock.calls.length, callsOf("library_refresh").length, callsOf("transcript_edit").length]).toEqual([null, 0, read, sent]);
        expect(field(0)).toHaveValue(t.segments[0].text);
      }
    });

    it("no connection at Try again: the words wait on, with the reason", async () => {
      await renderLibrary();
      await selectItem("Zoom with Acme", TRANSCRIPTS["tr-a"].segments[0].text);
      const now = withLine(TRANSCRIPTS["tr-a"], 0, "Hello, this is Tom.");
      serve(() => now);
      fireEvent.click(within(detail()).getByRole("button", { name: "Edit text" }));
      await type(0, "Hello, this is Farah.");
      for (const [why, name] of [
        ["You're offline. Check your internet connection and try again.", NEWER],
        // No answer came: the server may have it.
        ["The server took too long to answer. Try again in a moment.", "This line has a newer text now. What you typed may not be saved:"],
      ]) {
        fail("transcript_edit", why);
        fireEvent.click(within(detail()).getByRole("button", { name: "Try again" }));
        await flushAsync();
        expect(box(name)).toHaveTextContent("Hello, this is Farah.");
        expect(within(box(name)!).getByRole("alert")).toHaveTextContent(why);
      }
    });

    it("another version is there by now: a refused line brings it and the Library is read again; words that wait go along with it", async () => {
      await renderLibrary();
      await selectItem("Zoom with Acme", TRANSCRIPTS["tr-a"].segments[0].text);
      let now = withLine(TRANSCRIPTS["tr-a"], 0, "Hello, this is Tom.");
      serve(() => now);
      fireEvent.click(within(detail()).getByRole("button", { name: "Edit text" }));
      await type(0, "Hello, this is Farah.");
      expect(row(0).nextElementSibling).toBe(box());
      // It comes by itself first, with nobody typing.
      now = betterVersion();
      respond("library_list", naming("tr-b"));
      await emitEvent("library:updated", 1);
      await flushAsync();
      expect(row(1)).toHaveTextContent("Hello, this is Samuel.");
      expect(row(1).nextElementSibling).toBe(box());
      expect(box()).toHaveTextContent("Hello, this is Farah.");
      // And once more another one, which this computer hears of only by the refusal.
      const third = TRANSCRIPTS["tr-c2"] = { ...now, id: "tr-c2", segments: now.segments.slice(1) };
      serve(() => third);
      respond("library_refresh", naming("tr-c2"));
      const read = callsOf("library_refresh").length;
      fireEvent.click(within(box()!).getByRole("button", { name: "Try again" }));
      await flushAsync();
      expect(row(0)).toHaveTextContent("Hello, this is Samuel.");
      expect(row(0).nextElementSibling).toBe(box());
      expect(callsOf("library_refresh").length).toBe(read + 1);
    });

    it("the version that a refused line brings has none of the names of the one before at its voices", async () => {
      const t = TRANSCRIPTS["tr-a"];
      const counted = (of: TranscriptDetail, voice: string) => ({ ...of, segments: of.segments.map((s) => (s.channel === 1 ? { ...s, speaker: voice } : s)) });
      TRANSCRIPTS["tr-a"] = counted(t, "Speaker 1");
      await renderLibrary();
      respond("session_detail", { playback_url: null, speaker_names: { "Speaker 1": "Ahmed", "Speaker 2": "Sara", Client: "Jane" }, transcript: { final_transcript_id: "tr-a" } });
      await selectItem("Zoom with Acme", t.segments[0].text);
      await flushAsync();
      const who = () => [...new Set([...detail().querySelectorAll(".seg-spk")].map((s) => s.textContent))];
      expect(who()).toEqual(["Ahmed", "Jane"]);
      const better = counted(betterVersion(), "Speaker 2");
      serve(() => better);
      // The Library doesn't name it yet.
      respond("library_refresh", ITEMS);
      fireEvent.click(within(detail()).getByRole("button", { name: "Edit text" }));
      await type(0, "Hello, this is Farah.");
      expect(row(1)).toHaveTextContent("Hello, this is Samuel.");
      expect(who()).toEqual(["Speaker 2", "Jane"]);
    });

    it("a better version comes while a line has the keyboard: it waits until the line is left, and the words wait under the same moment", async () => {
      await renderLibrary();
      await selectItem("Zoom with Acme", TRANSCRIPTS["tr-a"].segments[0].text);
      const better = betterVersion();
      serve(() => better);
      fireEvent.click(within(detail()).getByRole("button", { name: "Edit text" }));
      const line = field(0);
      act(() => line.focus());
      fireEvent.change(line, { target: { value: "Hello, this is" } });
      respond("library_list", naming("tr-b"));
      respond("library_refresh", naming("tr-b"));
      await emitEvent("library:updated", 1);
      await flushAsync();
      expect(field(0)).toBe(line);
      fireEvent.change(line, { target: { value: "Hello, this is Farah." } });
      act(() => line.blur());
      await flushAsync();
      await flushAsync();
      expect(callsOf("transcript_edit").map((c) => [c.id, c.text])).toEqual([["tr-a", "Hello, this is Farah."]]);
      expect(row(1)).toHaveTextContent("Hello, this is Samuel.");
      expect(box()).toHaveTextContent("Hello, this is Farah.");
      expect(row(1).nextElementSibling).toBe(box());
      fireEvent.click(within(box()!).getByRole("button", { name: "Try again" }));
      await flushAsync();
      expect(callsOf("transcript_edit").at(-1)).toEqual({ id: "tr-b", index: 1, text: "Hello, this is Farah.", was: "Hello, this is Samuel." });
      expect(box()).toBeNull();
    });
  });

  it("edits a line, then offers its new name for the client's vocabulary", async () => {
    await renderLibrary();
    respondWith("transcript_edit", ({ index, text }) => {
      const t = TRANSCRIPTS["tr-a"];
      return { ...t, edited_at: "2026-10-25T10:00:00Z", segments: t.segments.map((s, i) => (i === index ? { ...s, text: text as string } : s)) };
    });
    respond("vocabulary_add", { keyterms: ["Farah"] });
    await selectItem("Zoom with Acme", TRANSCRIPTS["tr-a"].segments[0].text);
    fireEvent.click(within(detail()).getByRole("button", { name: "Edit text" }));
    const line = within(detail()).getAllByRole("textbox")[0];
    fireEvent.change(line, { target: { value: "Hello, this is Farah." } });
    fireEvent.blur(line);
    await flushAsync();
    expect(callsOf("transcript_edit")[0]).toEqual({ id: "tr-a", index: 0, text: "Hello, this is Farah.", was: "Hello, this is Sam." });
    fireEvent.click(within(detail()).getByRole("button", { name: "Farah" }));
    await flushAsync();
    expect(callsOf("vocabulary_add")[0]).toEqual({ term: "Farah", clientId: "c1" });
  });

  it("replaces words across the transcript and exports it", async () => {
    respond("transcript_replace", { replaced: 1, transcript: { ...TRANSCRIPTS["tr-a"], segments: [{ ...TRANSCRIPTS["tr-a"].segments[0], text: "Hello, this is Samuel." }, ...TRANSCRIPTS["tr-a"].segments.slice(1)] } });
    respond("export_transcript", "C:/Users/me/Downloads/Zoom with Acme 2026-10-24.docx");
    const { notify } = await renderLibrary();
    await selectItem("Zoom with Acme", TRANSCRIPTS["tr-a"].segments[0].text);
    fireEvent.click(within(detail()).getByRole("button", { name: "Find and replace" }));
    fireEvent.change(within(detail()).getByLabelText("Find"), { target: { value: "Sam" } });
    fireEvent.change(within(detail()).getByLabelText("Replace with"), { target: { value: "Samuel" } });
    fireEvent.click(within(detail()).getByRole("button", { name: "Replace all" }));
    expect(await within(detail()).findByText("Hello, this is Samuel.")).toBeInTheDocument();
    fireEvent.change(within(detail()).getByLabelText("Export"), { target: { value: "docx" } });
    await flushAsync();
    expect(callsOf("export_transcript")[0]).toEqual({ id: "tr-a", format: "docx", timestamps: true, speakers: true, view: null });
    expect(notify).toHaveBeenCalledWith(expect.stringContaining("Saved to"), false, undefined);
  });

  describe("a change answered after another recording opened", () => {
    const D = () => makeTranscript({ id: "tr-d", segments: [{ channel: 1, speaker: "Me", start_ms: 0, end_ms: 1_000, text: "Remember to call back." }] });
    const restoreOn = async () => {
      TRANSCRIPTS["tr-a"] = { ...TRANSCRIPTS["tr-a"], edited_at: "2026-10-25T10:00:00Z" };
      TRANSCRIPTS["tr-d"] = D();
      respond("transcript_revisions", { data: [] });
      answerConfirm().mockReturnValue(true);
      const view = await renderLibrary();
      await selectItem("Zoom with Acme", TRANSCRIPTS["tr-a"].segments[0].text);
      fireEvent.click(within(detail()).getByRole("button", { name: "History" }));
      await flushAsync();
      fireEvent.click(within(detail()).getByRole("button", { name: "Restore original" }));
      await flushAsync();
      return view;
    };

    it("Restore names the recording it was for and leads back to it; while it is open, today's words", async () => {
      let answer: (v: unknown) => void = () => undefined;
      respondWith("transcript_restore", () => new Promise((r) => { answer = r; }));
      const { notify } = await restoreOn();
      await selectItem("Voice note from Sam", "Remember to call back.");
      await act(async () => answer(TRANSCRIPTS["tr-a"]));
      await flushAsync();
      expect(notify).toHaveBeenCalledWith("The original transcript of “Zoom with Acme” is back", false, { kind: "recording", id: "a" });
      expect(within(detail()).getByText("Remember to call back.")).toBeInTheDocument();
    });

    it("Restore while its recording is still open says what it always said", async () => {
      respond("transcript_restore", TRANSCRIPTS["tr-a"]);
      const { notify } = await restoreOn();
      expect(notify).toHaveBeenCalledWith("The original transcript is back", false, undefined);
    });

    it("Replace all gives no count for a transcript no longer open, and leaves the open one as it is", async () => {
      TRANSCRIPTS["tr-d"] = D();
      let answer: (v: unknown) => void = () => undefined;
      respondWith("transcript_replace", () => new Promise((r) => { answer = r; }));
      await renderLibrary();
      await selectItem("Zoom with Acme", TRANSCRIPTS["tr-a"].segments[0].text);
      fireEvent.click(within(detail()).getByRole("button", { name: "Find and replace" }));
      fireEvent.change(within(detail()).getByLabelText("Find"), { target: { value: "Sam" } });
      fireEvent.change(within(detail()).getByLabelText("Replace with"), { target: { value: "Samuel" } });
      fireEvent.click(within(detail()).getByRole("button", { name: "Replace all" }));
      await flushAsync();
      await selectItem("Voice note from Sam", "Remember to call back.");
      const t = TRANSCRIPTS["tr-a"];
      await act(async () => answer({ replaced: 1, transcript: { ...t, segments: [{ ...t.segments[0], text: "Hello, this is Samuel." }, ...t.segments.slice(1)] } }));
      await flushAsync();
      expect(screen.queryByText(/^Replaced 1 time\.$/)).toBeNull();
      expect(within(detail()).getByText("Remember to call back.")).toBeInTheDocument();
      expect(within(detail()).queryByText("Hello, this is Samuel.")).toBeNull();
    });
  });

  describe("a version that was replaced while its page was open (Improve, an earlier version)", () => {
    const CLOSED = "That suggestion is no longer open.";
    const NEWER = "This recording has a newer version of its text now. Nothing was changed.";
    const line = (text: string) => [{ channel: 1, speaker: "Me", start_ms: 0, end_ms: 4_000, text }];
    const fix = (from: string, to: string) => [{ id: 0, index: 0, from, to, reason: null, status: "open" }];
    const better = makeTranscript({ id: "tr-b", segments: line("The price is 14,000 in all, Aly."), suggestions: fix("Aly", "Ali") });
    const moved = ITEMS.map((i) => (i.id === "a" ? { ...i, transcript: { ...i.transcript!, final_transcript_id: "tr-b" } } : i));
    /** What the core hands on for a version that the recording does not show any more, once; after that the press is for the one of now. */
    const refuses = (command: string, message: string, then: (args: Record<string, unknown>) => unknown) => respondWith(command, (args) => {
      // As the core does: the Library is read again, and names the version of now.
      respond("library_refresh", moved);
      return args.id === "tr-b" ? then(args) : Promise.reject({ code: "transcript_replaced", message, text: message, transcript: better });
    });
    const shown = () => detail().querySelector<HTMLElement>(".segment")!;
    const openOld = async () => {
      TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", edited_at: "2027-01-01T08:00:00Z", segments: line("The price is 4,000, Ahmd."), suggestions: fix("Ahmd", "Ahmad") });
      TRANSCRIPTS["tr-b"] = better;
      respond("transcript_revisions", { data: [] });
      const { notify } = await renderLibrary();
      await selectItem("Zoom with Acme");
      expect(shown()).toHaveTextContent("The price is 4,000, Ahmd.");
      return notify;
    };

    it.each(["Accept", "Dismiss"])("%s: the one of now takes its place with its own fixes, none of them open, and it says why", async (button) => {
      refuses("transcript_suggestion", CLOSED, () => ({ ...better, segments: line("The price is 14,000 in all, Ali."), suggestions: [] }));
      const notify = await openOld();
      const synced = callsOf("library_refresh").length;
      fireEvent.click(within(detail()).getByText("Ahmd"));
      fireEvent.click(within(detail()).getByRole("button", { name: button }));
      await flushAsync();
      await flushAsync();
      expect(callsOf("library_refresh").length, "the list hears of it").toBeGreaterThan(synced);
      expect(callsOf("transcript_suggestion")).toEqual([{ id: "tr-a", suggestion: 0, accept: button === "Accept" }]);
      expect(shown()).toHaveTextContent("The price is 14,000 in all, Aly.");
      expect(notify.mock.calls.map((c) => c.slice(0, 2))).toEqual([[CLOSED, true]]);
      expect(within(detail()).queryByRole("group", { name: "Suggested fix" })).toBeNull();
      fireEvent.click(within(detail()).getByText("Aly"));
      fireEvent.click(within(detail()).getByRole("button", { name: "Accept" }));
      await flushAsync();
      expect(callsOf("transcript_suggestion").at(-1)).toEqual({ id: "tr-b", suggestion: 0, accept: true });
      expect(shown()).toHaveTextContent("The price is 14,000 in all, Ali.");
    });

    // An engine counts the voices of a recording with one track, and another one can count them the other way round: the server
    // has no name for them in the next version until somebody says who is who.
    it("no name of the version before stands at a voice of the one of now, neither at once nor later; the two tracks keep theirs", async () => {
      const voices = (first: string, second: string) => [{ ...line("The price is 4,000, Ahmd.")[0], speaker: first }, { ...line("That is too much.")[0], speaker: second }, { ...line("Good.")[0], channel: 2, speaker: "Client" }];
      const who = () => [...detail().querySelectorAll(".seg-spk")].map((s) => s.textContent);
      let [final, names]: [string, Record<string, string>] = ["tr-a", { "Speaker 1": "Ahmed", "Speaker 2": "Sara", Client: "Jane" }];
      let answers: () => void = () => undefined;
      await openOld();
      TRANSCRIPTS["tr-a"] = { ...TRANSCRIPTS["tr-a"], segments: voices("Speaker 1", "Speaker 2") };
      const counted = { ...better, segments: voices("Speaker 2", "Speaker 1"), suggestions: [] };
      respondWith("session_detail", () => ({ playback_url: null, speaker_names: names, transcript: { final_transcript_id: final } }));
      await selectItem("WhatsApp call");
      await selectItem("Zoom with Acme");
      expect(who()).toEqual(["Ahmed", "Sara", "Jane"]);
      respondWith("transcript_suggestion", () => {
        [final, names] = ["tr-b", { "Speaker 2": "Ahmed", Client: "Jane" }];
        // The names take their time, and the Library doesn't name that version yet.
        respondWith("session_detail", () => new Promise((yes) => { answers = () => yes({ playback_url: null, speaker_names: names, transcript: { final_transcript_id: final } }); }));
        return Promise.reject({ code: "transcript_replaced", message: CLOSED, text: CLOSED, transcript: counted });
      });
      respond("library_refresh", ITEMS);
      fireEvent.click(within(detail()).getByText("Ahmd"));
      fireEvent.click(within(detail()).getByRole("button", { name: "Accept" }));
      await flushAsync();
      expect(who(), "before its names are read").toEqual(["Speaker 2", "Speaker 1", "Jane"]);
      answers();
      await flushAsync();
      expect(who(), "what was named in it meanwhile").toEqual(["Ahmed", "Speaker 1", "Jane"]);
      // And once the Library names it, they are still there.
      respond("library_list", moved);
      respond("library_refresh", moved);
      await emitEvent("library:updated", 1);
      answers();
      await flushAsync();
      expect(who()).toEqual(["Ahmed", "Speaker 1", "Jane"]);
    });

    describe("the names of the voices", () => {
      const counted = (first: string, second: string) => [{ ...line("The price is 4,000.")[0], speaker: first }, { ...line("That is too much.")[0], speaker: second }, { ...line("Good.")[0], channel: 2, speaker: "Client" }];
      const who = () => [...detail().querySelectorAll(".seg-spk")].map((s) => s.textContent);
      const now = { ...better, segments: counted("Speaker 2", "Speaker 1"), suggestions: [] };
      /** The server: the version it shows and the names there; each answer with the names says which version that is. */
      let server: { final: string; names: Record<string, string> };
      /** What somebody has named in the version of now already. */
      let inNow: Record<string, string> = { Client: "Jane" };
      beforeEach(() => { inNow = { Client: "Jane" }; });
      const openWith = async (shown: { final: string; names: Record<string, string> }) => {
        server = shown;
        TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", kind: shown.final === "tr-a" ? "final" : "previous", segments: counted("Speaker 1", "Speaker 2") });
        TRANSCRIPTS["tr-b"] = now;
        const { notify } = await renderLibrary();
        respondWith("session_detail", () => ({ playback_url: null, speaker_names: server.names, transcript: { final_transcript_id: server.final } }));
        respondWith("speakers_rename", (a) => {
          const { transcriptId, names } = a as { transcriptId: string; names: Record<string, string> };
          if (transcriptId !== "tr-b") {
            server = { final: "tr-b", names: inNow };
            return Promise.reject({ code: "transcript_replaced", message: NEWER, text: NEWER, transcript: now });
          }
          server.names = Object.fromEntries(Object.entries({ ...server.names, ...names }).filter(([, name]) => name));
          return { speaker_names: server.names };
        });
        await selectItem("Zoom with Acme");
        await flushAsync();
        return notify;
      };

      it("of the version of now are not put on the one that this Library still names, when somebody has named them elsewhere", async () => {
        await openWith({ final: "tr-b", names: { "Speaker 1": "Sara", "Speaker 2": "Ahmed", Client: "Jane" } });
        expect(who()).toEqual(["Speaker 1", "Speaker 2", "Jane"]);
        respond("library_list", moved);
        respond("library_refresh", moved);
        await emitEvent("library:updated", 1);
        await flushAsync();
        expect(who()).toEqual(["Ahmed", "Sara", "Jane"]);
      });

      it("given there are not saved: the one of now takes its place, what was typed stays beside what its voice says, and Enter saves nothing unread", async () => {
        const notify = await openWith({ final: "tr-a", names: { "Speaker 1": "Ahmed", "Speaker 2": "Sara", Client: "Jane" } });
        respond("library_refresh", ITEMS);
        fireEvent.click(within(detail()).getByRole("button", { name: "Speakers" }));
        const panel = () => within(detail()).getByRole("form", { name: "Rename speakers" });
        const field = (voice: string) => within(panel()).getByLabelText(`Name for ${voice}`);
        const sent = () => callsOf("speakers_rename").map((c) => [c.transcriptId, c.names]);
        /** Enter in a field, as a browser takes it: it presses the form's button, unless the page says no. */
        const enter = async (voice: string) => {
          if (fireEvent.keyDown(field(voice), { key: "Enter" })) fireEvent.submit(panel());
          await flushAsync();
          await flushAsync();
        };
        expect(panel()).not.toHaveTextContent("That is too much.");
        fireEvent.change(field("Speaker 1"), { target: { value: "Ahmed Khan" } });
        await enter("Speaker 1");

        expect(sent()).toEqual([["tr-a", { "Speaker 1": "Ahmed Khan" }]]);
        expect(notify.mock.calls.map((c) => c.slice(0, 2))).toEqual([[NEWER, true]]);
        expect(who()).toEqual(["Speaker 2", "Speaker 1", "Jane"]);
        expect(field("Speaker 1")).toHaveValue("Ahmed Khan");
        expect(field("Speaker 1")).toHaveAccessibleDescription("“That is too much.”");
        expect(field("Speaker 2")).toHaveAccessibleDescription("“The price is 4,000.”");
        expect(field("Speaker 2")).toHaveFocus();
        await enter("Speaker 2");
        await enter("Speaker 1");
        expect(sent()).toHaveLength(1);

        fireEvent.change(field("Speaker 1"), { target: { value: "" } });
        fireEvent.change(field("Speaker 2"), { target: { value: "Ahmed Khan" } });
        await enter("Speaker 2");
        expect(sent().at(-1)).toEqual(["tr-b", { "Speaker 2": "Ahmed Khan" }]);
        expect(who()).toEqual(["Ahmed Khan", "Speaker 1", "Jane"]);
        expect(within(detail()).queryByRole("form", { name: "Rename speakers" })).toBeNull();
      });

      it("typed for the one before stay open, also once the Library names the one of now, with its names in the other fields", async () => {
        await openWith({ final: "tr-a", names: { "Speaker 1": "Ahmed", "Speaker 2": "Sara", Client: "Jane" } });
        inNow = { "Speaker 2": "Ahmed", Client: "Jane" };
        respond("library_refresh", moved);
        fireEvent.click(within(detail()).getByRole("button", { name: "Speakers" }));
        const field = (voice: string) => within(detail()).getByLabelText(`Name for ${voice}`);
        fireEvent.change(field("Speaker 1"), { target: { value: "Ahmed Khan" } });
        fireEvent.click(within(detail()).getByRole("button", { name: "Save names" }));
        await flushAsync();
        respond("library_list", moved);
        await emitEvent("library:updated", 1);
        await flushAsync();
        await flushAsync();
        expect([field("Speaker 2"), field("Speaker 1"), field("Client")].map((f) => (f as HTMLInputElement).value)).toEqual(["Ahmed", "Ahmed Khan", "Jane"]);
      });
    });

    it("Replace all: what was typed stays in its fields, also once the Library names the one of now, and the next press is for that one", async () => {
      const notify = await openOld();
      const read = callsOf("transcript_detail").length;
      fireEvent.click(within(detail()).getByRole("button", { name: "Find and replace" }));
      respond("transcript_replace", { replaced: 0, transcript: TRANSCRIPTS["tr-a"] });
      fireEvent.change(within(detail()).getByLabelText("Find"), { target: { value: "zebra" } });
      fireEvent.click(within(detail()).getByRole("button", { name: "Replace all" }));
      await flushAsync();
      expect(screen.getByText("Nothing matched.")).toBeInTheDocument();
      refuses("transcript_replace", NEWER, () => ({ replaced: 1, transcript: { ...better, segments: line("The price is 5,000 in all, Aly.") } }));
      fireEvent.change(within(detail()).getByLabelText("Find"), { target: { value: "4,000" } });
      fireEvent.change(within(detail()).getByLabelText("Replace with"), { target: { value: "5,000" } });
      fireEvent.click(within(detail()).getByRole("button", { name: "Replace all" }));
      await flushAsync();
      await flushAsync();
      expect(shown()).toHaveTextContent("The price is 14,000 in all, Aly.");
      expect(notify.mock.calls.map((c) => c.slice(0, 2))).toEqual([[NEWER, true]]);
      expect(screen.queryByText(/^Replaced|^Nothing matched/), "not the count of the press before").toBeNull();
      expect([within(detail()).getByLabelText("Find"), within(detail()).getByLabelText("Replace with")].map((f) => (f as HTMLInputElement).value)).toEqual(["4,000", "5,000"]);
      expect(callsOf("transcript_detail").length, "it came with the answer").toBe(read);
      fireEvent.change(within(detail()).getByLabelText("Find"), { target: { value: "14,000" } });
      fireEvent.click(within(detail()).getByRole("button", { name: "Replace all" }));
      await flushAsync();
      expect(callsOf("transcript_replace").at(-1)).toMatchObject({ id: "tr-b", find: "14,000", replace: "5,000" });
      expect(shown()).toHaveTextContent("The price is 5,000 in all, Aly.");
      expect(screen.getByText("Replaced 1 time.")).toBeInTheDocument();
    });

    it("Restore original: the one of now stands there, nothing says that the original is back", async () => {
      answerConfirm().mockReturnValue(true);
      refuses("transcript_restore", NEWER, () => better);
      const notify = await openOld();
      fireEvent.click(within(detail()).getByRole("button", { name: "History" }));
      await flushAsync();
      fireEvent.click(within(detail()).getByRole("button", { name: "Restore original" }));
      await flushAsync();
      await flushAsync();
      expect(callsOf("transcript_restore")).toEqual([{ id: "tr-a" }]);
      expect(shown()).toHaveTextContent("The price is 14,000 in all, Aly.");
      expect(notify.mock.calls.map((c) => c.slice(0, 2))).toEqual([[NEWER, true]]);
      expect(within(detail()).queryByRole("region", { name: "Transcript history" })).toBeNull();
    });

    it("the answer comes late: a line that has the keyboard is not touched, nor the page of another recording", async () => {
      let refuse: () => void = () => undefined;
      TRANSCRIPTS["tr-d"] = makeTranscript({ id: "tr-d", segments: line("Remember to call back.") });
      const notify = await openOld();
      respondWith("transcript_suggestion", () => new Promise((_, no) => { refuse = () => no({ code: "transcript_replaced", message: CLOSED, transcript: better }); }));
      fireEvent.click(within(detail()).getByText("Ahmd"));
      fireEvent.click(within(detail()).getByRole("button", { name: "Accept" }));
      fireEvent.click(within(detail()).getByRole("button", { name: "Edit text" }));
      const field = within(detail()).getAllByRole<HTMLTextAreaElement>("textbox")[0];
      act(() => field.focus());
      fireEvent.change(field, { target: { value: "The price is 4,500, Ahmd." } });
      refuse();
      await flushAsync();
      await flushAsync();
      expect([within(detail()).getAllByRole("textbox")[0] === field, field.value]).toEqual([true, "The price is 4,500, Ahmd."]);
      expect(notify).toHaveBeenCalledWith(CLOSED, true);
      fireEvent.change(field, { target: { value: "The price is 4,000, Ahmd." } });
      act(() => field.blur());
      fireEvent.click(within(detail()).getByRole("button", { name: "Done editing" }));

      fireEvent.click(within(detail()).getByRole("button", { name: "Accept" }));
      await selectItem("Voice note from Sam", "Remember to call back.");
      refuse();
      await flushAsync();
      await flushAsync();
      expect(shown()).toHaveTextContent("Remember to call back.");
    });

    /** Accept of the fix in the first line, refused: the better version is on the page. */
    const accept = async () => {
      refuses("transcript_suggestion", CLOSED, () => better);
      fireEvent.click(detail().querySelector(".suggest-mark")!);
      fireEvent.click(within(detail()).getByRole("button", { name: "Accept" }));
      await flushAsync();
      await flushAsync();
      expect(shown()).toHaveTextContent("14,000");
    };

    it("the line of the player's moment is marked in the one of now, also while it is paused; none when nothing was played", async () => {
      const at = (start: number, text: string) => ({ channel: 1, speaker: "Me", start_ms: start, end_ms: start + 1_500, text });
      await openOld();
      TRANSCRIPTS["tr-a"] = { ...TRANSCRIPTS["tr-a"], segments: [...line("The price is 4,000, Ahmd."), at(5_000, "Second."), at(10_000, "Third.")] };
      const other = { ...better, segments: [...line("The price is 14,000 in all, Aly."), at(2_000, "A breath."), at(4_000, "Its second."), at(11_000, "Its third.")] };
      const marked = () => detail().querySelector(".segment.active")?.textContent ?? null;
      for (const played of [false, true]) {
        await selectItem("Voice note from Sam");
        await selectItem("Zoom with Acme");
        if (played) {
          media().currentTime = 6;
          fireEvent.timeUpdate(media());
          expect(marked()).toContain("Second.");
        }
        respondWith("transcript_suggestion", () => Promise.reject({ code: "transcript_replaced", message: CLOSED, transcript: other }));
        fireEvent.click(detail().querySelector(".suggest-mark")!);
        fireEvent.click(within(detail()).getByRole("button", { name: "Accept" }));
        await flushAsync();
        expect(shown()).toHaveTextContent("14,000");
        if (played) expect(marked()).toContain("Its second.");
        else expect(marked()).toBeNull();
      }
    });

    it("what was offered or opened for the words of the one before goes with them", async () => {
      await openOld();
      respondWith("transcript_edit", () => ({ ...TRANSCRIPTS["tr-a"], learn: [{ from: "Ahmd", to: "Ahmed", client_id: "c1", client_name: "Acme" }] }));
      fireEvent.click(within(detail()).getByRole("button", { name: "Edit text" }));
      const field = within(detail()).getAllByRole("textbox")[0];
      fireEvent.change(field, { target: { value: "The price is 4,000, Ahmed." } });
      fireEvent.blur(field);
      await flushAsync();
      fireEvent.click(within(detail()).getByRole("button", { name: "Done editing" }));
      expect(within(detail()).getByRole("group", { name: "Always write it this way" })).toBeInTheDocument();
      fireEvent.click(within(detail()).getByRole("button", { name: "Speakers" }));
      await flushAsync();
      expect(within(detail()).getByRole("form", { name: "Rename speakers" })).toBeInTheDocument();
      await accept();
      expect(within(detail()).queryByRole("group", { name: "Always write it this way" })).toBeNull();
      // Its names are for the speakers of the other one.
      expect(within(detail()).queryByRole("form", { name: "Rename speakers" })).toBeNull();
    });

    const roman = { status: "ready", available: ["roman"], default: "original", progress: {} } as const;
    const state = (words: string | null, status = "ready") => ({ status, available: ["roman"], roman: words === null ? null : [words], english: null, model: null, made_at: null, error: null });
    /** Replace all of 4,000 in the version on the page, done: the same version has other words. */
    const replaceInIt = async () => {
      respond("transcript_replace", { replaced: 1, transcript: { ...TRANSCRIPTS["tr-a"], edited_at: "2027-01-01T09:00:00Z", segments: line("The price is 5,000, Ahmd.") } });
      fireEvent.click(within(detail()).getByRole("button", { name: "Find and replace" }));
      fireEvent.change(within(detail()).getByLabelText("Find"), { target: { value: "4,000" } });
      fireEvent.change(within(detail()).getByLabelText("Replace with"), { target: { value: "5,000" } });
      fireEvent.click(within(detail()).getByRole("button", { name: "Replace all" }));
      await flushAsync();
    };

    it("a view that was asked for the words before a change comes late: it is not theirs; one that failed is not made again by itself", async () => {
      TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", segments: line("The price is 4,000, Ahmd."), views: { ...roman, available: ["roman"] } });
      await renderLibrary();
      let late: () => void = () => undefined;
      respondWith("transcript_views", () => new Promise((yes) => { late = () => yes(state("Qeemat 4,000 hai.")); }));
      await selectItem("Zoom with Acme");
      fireEvent.click(within(detail()).getByRole("button", { name: "Roman Urdu" }));
      await flushAsync();
      const old = late;
      respond("transcript_views", state(null, "failed"));
      await replaceInIt();
      old();
      await flushAsync();
      expect(shown()).toHaveTextContent("The price is 5,000, Ahmd.");
      expect(within(detail()).getByText(/Couldn't convert to Roman Urdu/)).toBeInTheDocument();
      expect(callsOf("transcript_views_make")).toEqual([]);
    });

    it("read in Roman Urdu: never the old words, not after the version has changed and not after Replace all in the same one", async () => {
      TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", segments: line("The price is 4,000, Ahmd."), views: { ...roman, available: ["roman"] } });
      TRANSCRIPTS["tr-b"] = { ...better, views: { ...roman, available: ["roman"] } };
      await renderLibrary();
      respondWith("transcript_views", (a) => state(a.id === "tr-b" ? "Qeemat 14,000 hai." : "Qeemat 4,000 hai."));
      await selectItem("Zoom with Acme");
      fireEvent.click(within(detail()).getByRole("button", { name: "Roman Urdu" }));
      await flushAsync();
      expect(shown()).toHaveTextContent("Qeemat 4,000 hai.");
      // The same version, with other words: its view is read again, and its own words stand there until then.
      let written: () => void = () => undefined;
      respondWith("transcript_views", () => new Promise((yes) => { written = () => yes(state("Qeemat 5,000 hai.")); }));
      await replaceInIt();
      expect(shown()).toHaveTextContent("The price is 5,000, Ahmd.");
      written();
      await flushAsync();
      expect(shown()).toHaveTextContent("Qeemat 5,000 hai.");
      // And another version: refused, its own words.
      respondWith("transcript_views", (a) => state(a.id === "tr-b" ? "Qeemat 14,000 hai." : "Qeemat 5,000 hai."));
      refuses("transcript_replace", NEWER, () => ({ replaced: 0, transcript: TRANSCRIPTS["tr-b"] }));
      fireEvent.change(within(detail()).getByLabelText("Find"), { target: { value: "5,000" } });
      fireEvent.click(within(detail()).getByRole("button", { name: "Replace all" }));
      await flushAsync();
      await flushAsync();
      expect(shown()).toHaveTextContent("The price is 14,000 in all, Aly.");
    });

    it("the version before, when somebody looks at it, offers no fix: nothing can be changed there", async () => {
      TRANSCRIPTS["tr-old"] = makeTranscript({ id: "tr-old", kind: "previous", segments: line("The price is 4,000, Ahmd."), suggestions: fix("Ahmd", "Ahmad") });
      await renderLibrary(ITEMS.map((i) => (i.id === "a" ? { ...i, transcript: { ...i.transcript!, alternate_transcript_id: "tr-old", alternate_status: "completed" } } : i)));
      await selectItem("Zoom with Acme", TRANSCRIPTS["tr-a"].segments[0].text);
      fireEvent.click(within(detail()).getByRole("button", { name: /^Previous/ }));
      await flushAsync();
      expect(shown()).toHaveTextContent("The price is 4,000, Ahmd.");
      expect(within(detail()).queryByText(/suggested fix/)).toBeNull();
      expect(detail().querySelector(".suggest-mark")).toBeNull();
    });
  });

  it("finds a moment in any transcript and opens the recording there", async () => {
    respond("search_library", { data: [{ session: ITEMS[2], hit_count: 1,
      hits: [{ transcript_id: "tr-c", kind: "final", segment_index: 0, start_ms: 65_000, end_ms: 66_000, speaker: "Client", snippet: "the invoice is late", highlights: [[4, 7]] }] }], next_page: null });
    await renderLibrary();
    fireEvent.change(screen.getByLabelText("Search recordings"), { target: { value: "invoice" } });
    await act(async () => { await new Promise((r) => setTimeout(r, 400)); });
    const region = await screen.findByRole("region", { name: "Matches in transcripts" });
    expect(region.querySelector("mark")).toHaveTextContent("invoice");
    fireEvent.click(within(region).getByRole("button", { name: /from 1:05/ }));
    await flushAsync();
    fireEvent.loadedMetadata(media());
    expect(media().currentTime).toBe(65);
  });

  it("answers Space and the arrows while the transcript has focus (J and K move through the list since v1.6)", async () => {
    await renderLibrary();
    await selectItem("Zoom with Acme", TRANSCRIPTS["tr-a"].segments[0].text);
    media().currentTime = 30;
    fireEvent.keyDown(detail(), { key: "ArrowRight", shiftKey: true });
    expect(media().currentTime).toBe(40);
    fireEvent.keyDown(detail(), { key: "ArrowLeft", shiftKey: true });
    fireEvent.keyDown(detail(), { key: "ArrowLeft" });
    expect(media().currentTime).toBe(25);
    fireEvent.keyDown(detail(), { key: " " });
    expect(play).toHaveBeenCalled();
  });

  it("changes the playback speed", async () => {
    await renderLibrary();
    await selectItem("Zoom with Acme", TRANSCRIPTS["tr-a"].segments[0].text);
    fireEvent.change(within(detail()).getByLabelText("Speed"), { target: { value: "1.5" } });
    expect(media().playbackRate).toBe(1.5);
  });
});

describe("library states (C6)", () => {
  it("shows placeholders until the saved library is read, then the empty state", async () => {
    mockBackend([]);
    let release: (items: LibraryItem[]) => void = () => undefined;
    respondWith("library_list", () => new Promise<LibraryItem[]>((resolve) => (release = resolve)));
    render(<LibraryView notify={vi.fn()} />);
    await flushAsync();
    expect(within(list()).getByText("Loading recordings…")).toBeInTheDocument();
    expect(within(list()).queryByText("No recordings yet.")).not.toBeInTheDocument();

    await act(async () => release([]));
    await flushAsync();
    expect(within(list()).queryByText("Loading recordings…")).not.toBeInTheDocument();
    expect(within(list()).getByText("No recordings yet.")).toBeInTheDocument();
  });

  it("keeps the saved recordings when a sync fails and offers Retry", async () => {
    mockBackend(ITEMS);
    fail("library_refresh", "No connection to the server");
    render(<LibraryView notify={vi.fn()} />);
    await flushAsync();
    expect(await within(list()).findByText(/Couldn't sync with the server/)).toBeInTheDocument();
    expect(within(list()).getByText(ITEMS[0].title ?? "")).toBeInTheDocument();

    respond("library_refresh", ITEMS);
    fireEvent.click(within(list()).getByRole("button", { name: "Try again" }));
    await flushAsync();
    expect(within(list()).queryByText(/Couldn't sync with the server/)).not.toBeInTheDocument();
    expect(callsOf("library_refresh")).toHaveLength(2);
  });
});

describe("LibraryView Re-transcribe as", () => {
  const versions = (alternateStatus: string) => [
    makeItem("v", {
      title: "Urdu call", language: "ur",
      transcript: { final_status: "completed", final_transcript_id: "tr-new", live_available: false, preview: null, alternate_transcript_id: "tr-old", alternate_status: alternateStatus, alternate_language: "en" },
    }),
  ];
  const line = (text: string): Segment[] => [{ channel: 1, speaker: "Me", start_ms: 0, end_ms: 1_000, text }];

  it("re-transcribes the selected recording in the chosen language and keeps the current transcript", async () => {
    respond("session_retranscribe", { transcript: { id: "tr-run", kind: "alternate" } });
    const { notify } = await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");

    fireEvent.change(screen.getByRole("combobox", { name: "Language to re-transcribe in" }), { target: { value: "ur" } });
    fireEvent.click(within(detail()).getByRole("button", { name: "Re-transcribe" }));
    await flushAsync();

    expect(callsOf("session_retranscribe")).toEqual([{ id: "a", language: "ur" }]);
    // Classic keeps its message (RTX-01 lead decision: only the new look drops it), as it has no Improve line.
    expect(notify).toHaveBeenCalledWith("Re-transcribing in Urdu. The current transcript stays until the new one is ready.", false, anyTarget);
    expect(within(detail()).getByText("Hello, this is Sam.")).toBeInTheDocument();
  });

  it("offers every language, the More languages too, and Auto sends no language", async () => {
    respond("session_retranscribe", {});
    await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    const select = screen.getByRole("combobox", { name: "Language to re-transcribe in" });
    // The select's name holds the word shown on the chip (WCAG: label in name).
    expect(select).toHaveAccessibleName("Language to re-transcribe in");
    // D-121: the chip's word and its select are one control: the word sits inside the select's own label.
    expect(select.closest(".chip-select")).toContainElement(select.closest(".chip-select")!.querySelector(".chip-key"));
    const project = within(detail()).getByRole("combobox", { name: "Project" });
    expect(project.closest(".chip-select")).not.toBeNull();
    expect(project.closest(".chip-select")).toHaveTextContent(/^Project/);
    expect([...select.querySelectorAll("option")].map((o) => o.textContent)).toEqual(
      ["Auto (English / Urdu / Arabic)", "English only", "Urdu (with English words)", "Arabic (with English words)", "French", "German", "Spanish", "Italian", "Portuguese", "Dutch", "Turkish", "Russian"],
    );

    fireEvent.change(select, { target: { value: "" } });
    fireEvent.click(within(detail()).getByRole("button", { name: "Re-transcribe" }));
    await flushAsync();
    expect(callsOf("session_retranscribe")).toEqual([{ id: "a", language: null }]);
  });

  it("warns once before English only on a recording with Urdu in it, and never on an English one", async () => {
    respond("session_retranscribe", {});
    TRANSCRIPTS["tr-ur"] = makeTranscript({ id: "tr-ur", language: "ur", segments: line("kya kar rahe ho, meeting kab hai") });
    await renderLibrary([
      makeItem("u", { title: "Mixed call", language: null, transcript: { final_status: "completed", final_transcript_id: "tr-ur", live_available: false, preview: "kya kar rahe ho, meeting kab hai", final_language: "ur" } }),
      ...ITEMS,
    ]);
    await selectItem("Mixed call", "kya kar rahe ho, meeting kab hai");
    fireEvent.change(screen.getByRole("combobox", { name: "Language to re-transcribe in" }), { target: { value: "en" } });
    fireEvent.click(within(detail()).getByRole("button", { name: "Re-transcribe" }));
    await flushAsync();
    expect(callsOf("session_retranscribe")).toEqual([]);
    expect(screen.getByTestId("english-only-warning")).toHaveTextContent("English only makes the engine translate the Urdu");
    fireEvent.click(within(detail()).getByRole("button", { name: "Re-transcribe anyway" }));
    await flushAsync();
    expect(callsOf("session_retranscribe")).toEqual([{ id: "u", language: "en" }]);

    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    fireEvent.change(screen.getByRole("combobox", { name: "Language to re-transcribe in" }), { target: { value: "en" } });
    fireEvent.click(within(detail()).getByRole("button", { name: "Re-transcribe" }));
    await flushAsync();
    expect(screen.queryByTestId("english-only-warning")).not.toBeInTheDocument();
    expect(callsOf("session_retranscribe")).toHaveLength(2);
  });

  it("reports a refused re-transcribe", async () => {
    fail("session_retranscribe", "This recording cannot be re-transcribed yet");
    const { notify } = await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    fireEvent.click(within(detail()).getByRole("button", { name: "Re-transcribe" }));
    await flushAsync();
    expect(notify).toHaveBeenCalledWith(expect.stringContaining("cannot be re-transcribed"), true);
  });

  it("switches between the newest version and the previous one", async () => {
    TRANSCRIPTS["tr-new"] = makeTranscript({ id: "tr-new", language: "ur", segments: line("میں invoice بھیج دوں گا") });
    TRANSCRIPTS["tr-old"] = makeTranscript({ id: "tr-old", segments: line("I will send the invoice") });
    await renderLibrary(versions("completed"));
    await selectItem("Urdu call", "میں invoice بھیج دوں گا");
    expect(within(detail()).getByRole("button", { name: "Current" })).toHaveAttribute("aria-pressed", "true");

    fireEvent.click(within(detail()).getByRole("button", { name: "Previous (English)" }));
    await flushAsync();
    expect(await within(detail()).findByText("I will send the invoice")).toBeInTheDocument();
    expect(within(detail()).getByRole("button", { name: "Previous (English)" })).toHaveAttribute("aria-pressed", "true");

    fireEvent.click(within(detail()).getByRole("button", { name: "Current" }));
    await flushAsync();
    expect(await within(detail()).findByText("میں invoice بھیج دوں گا")).toBeInTheDocument();
  });

  it("puts no name of the version of now on a voice of the previous one: each counts its own", async () => {
    const said = (speaker: string, text: string) => ({ ...line(text)[0], speaker });
    TRANSCRIPTS["tr-new"] = makeTranscript({ id: "tr-new", segments: [said("Speaker 2", "I will send the invoice"), said("Client", "Thank you")] });
    TRANSCRIPTS["tr-old"] = makeTranscript({ id: "tr-old", kind: "previous", segments: [said("Speaker 1", "I will send the invoice"), said("Client", "Thank you")] });
    await renderLibrary(versions("completed"));
    respond("session_detail", { playback_url: null, speaker_names: { "Speaker 1": "Sara", "Speaker 2": "Ahmed", Client: "Jane" }, transcript: { final_transcript_id: "tr-new" } });
    await selectItem("Urdu call", "I will send the invoice");
    await flushAsync();
    const who = () => [...detail().querySelectorAll(".seg-spk")].map((s) => s.textContent);
    expect(who()).toEqual(["Ahmed", "Jane"]);
    fireEvent.click(within(detail()).getByRole("button", { name: "Previous (English)" }));
    await flushAsync();
    expect(who()).toEqual(["Speaker 1", "Jane"]);
  });

  it("shows no version switch while the other version is still being made", async () => {
    TRANSCRIPTS["tr-new"] = makeTranscript({ id: "tr-new", segments: line("Still the current text") });
    await renderLibrary(versions("processing"));
    await selectItem("Urdu call", "Still the current text");
    expect(within(detail()).queryByRole("button", { name: /^Previous/ })).not.toBeInTheDocument();
    expect(screen.getByRole("combobox", { name: "Language to re-transcribe in" })).toHaveValue("ur");
  });

  it("offers no Re-transcribe for a recording without audio", async () => {
    TRANSCRIPTS["tr-silent"] = makeTranscript({ id: "tr-silent", status: "failed", segments: [], error: "No audio was captured", error_code: "no_audio" } as Partial<TranscriptDetail>);
    await renderLibrary([makeItem("silent", { title: "Silent call", status: "failed", transcript: { final_status: "failed", final_transcript_id: "tr-silent", live_available: false, preview: null, final_error_code: "no_audio" } })]);
    await selectItem("Silent call");
    expect(within(detail()).queryByRole("button", { name: "Re-transcribe" })).not.toBeInTheDocument();
  });
});

describe("LibraryView uncertain words", () => {
  const audio = () => document.querySelector("audio") as HTMLAudioElement;
  const unsure = (): Segment[] => [
    { channel: 1, speaker: "Me", start_ms: 0, end_ms: 900, text: "Hello Farah", words: [
      { text: "Hello", start_ms: 0, end_ms: 400, confidence: 0.98 },
      { text: "Farah", start_ms: 450, end_ms: 900, confidence: 0.31 },
    ] },
    { channel: 2, speaker: "Client", start_ms: 2_000, end_ms: 3_000, text: "میں کل آؤں گا", uncertain: true },
  ];

  it("underlines the words and the lines the engine was not sure of, and keeps the text as heard", async () => {
    TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", segments: unsure() });
    await renderLibrary();
    await selectItem("Zoom with Acme", "Farah");

    const word = within(detail()).getByTitle("Not sure of this word. Click to hear it.");
    expect(word).toHaveTextContent("Farah");
    expect(word).toHaveClass("word", "uncertain");
    expect(within(detail()).getByText("Hello")).not.toHaveClass("uncertain");
    const line = within(detail()).getByTitle("The engine was not sure of this line. Click to hear it.");
    expect(line).toHaveTextContent("میں کل آؤں گا");
    expect(line).toHaveClass("seg-text", "uncertain");
  });

  it("plays from an uncertain word when it is clicked", async () => {
    TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", segments: unsure() });
    await renderLibrary();
    await selectItem("Zoom with Acme", "Farah");
    await waitFor(() => expect(audio()).not.toBeNull());

    fireEvent.click(within(detail()).getByTitle("Not sure of this word. Click to hear it."));
    expect(audio().currentTime).toBe(0.45);
    expect(play).toHaveBeenCalledTimes(1);

    fireEvent.click(within(detail()).getByTitle("The engine was not sure of this line. Click to hear it."));
    expect(audio().currentTime).toBe(2);
  });

  it("keeps an uncertain word's line beside a suggested fix, in a search and where they stand over each other", async () => {
    const marked = (marks: string) => [...detail().querySelector(".segment .seg-text")!.querySelectorAll(marks)].map((m) => m.textContent);
    TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", segments: unsure(), suggestions: [{ id: 3, index: 0, from: "Hello", to: "Hallo", reason: "", status: "open" }],
      views: { available: ["roman"], status: "ready" } } as Partial<TranscriptDetail>);
    respond("transcript_views", { status: "ready", available: ["roman"], roman: ["Salam [?Farah] ji", "main kal aaun ga"], english: null, urdu: null, model: "m", made_at: null, error: null });
    await renderLibrary();
    await selectItem("Zoom with Acme", "Farah");
    await waitFor(() => expect(audio()).not.toBeNull());
    expect([marked(".suggest-mark"), marked(".word.uncertain")]).toEqual([["Hello"], ["Farah"]]);
    fireEvent.click(within(detail()).getByTitle("Not sure of this word. Click to hear it."));
    expect(audio().currentTime).toBe(0.45);
    // A search beside the fix, and one that ends inside both.
    fireEvent.keyDown(window, { key: "f", ctrlKey: true });
    const find = within(detail()).getByRole("textbox", { name: "Find in transcript" });
    fireEvent.change(find, { target: { value: "lo far" } });
    expect([marked(".suggest-mark"), marked(".word.uncertain"), marked("mark.find-hit")]).toEqual([["Hello"], ["Far", "ah"], ["lo", " Far"]]);
    expect(detail().querySelector(".segment .seg-text")).toHaveTextContent("Hello Farah");
    // A view's line is found as it is read, without the brackets of the mark.
    fireEvent.click(within(detail()).getByRole("button", { name: "Roman Urdu" }));
    await flushAsync();
    fireEvent.change(find, { target: { value: "salam farah" } });
    expect([marked(".word.uncertain"), marked("mark.find-hit")]).toEqual([["Farah"], ["Salam Farah"]]);
    expect(detail().querySelector(".segment .seg-text")).toHaveTextContent("Salam Farah ji");
  });

  it("shows what a second transcription heard under a line it disagreed on, never the engine's name (Double-check, D-132)", async () => {
    const lines = unsure();
    lines[1] = { ...lines[1], check: { provider: "groq", label: "Groq Whisper large-v3", text: "I will come on Monday" } };
    TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", segments: lines });
    await renderLibrary();
    await selectItem("Zoom with Acme", "Farah");

    const note = detail().querySelector(".seg-check") as HTMLElement;
    expect(note).toHaveTextContent("A second transcription heard: I will come on Monday");
    expect(detail()).not.toHaveTextContent(/Groq|Whisper/);
    expect(within(detail()).getByText("میں کل آؤں گا", { exact: false })).toBeInTheDocument();
  });

  it("marks nothing when the engine gave no scores", async () => {
    await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    expect(detail().querySelector(".uncertain")).toBeNull();
  });
});

describe("LibraryView transcription progress", () => {
  it("says which part of a long recording is being transcribed", async () => {
    const items = [makeItem("p", { title: "Long Urdu call", status: "processing",
      transcript: { final_status: "processing", final_transcript_id: null, live_available: false, preview: null, final_progress: { done: 2, total: 5 } } })];
    await renderLibrary(items);
    await selectItem("Long Urdu call");
    expect(within(detail()).getByText("Transcribing… part 3 of 5")).toBeInTheDocument();
    expect(within(list()).getByText("Transcribing… part 3 of 5")).toHaveClass("pill");
  });
});

describe("LibraryView clear progress (Phase 1C)", () => {
  const urdu = (): Segment[] => [
    { channel: 1, speaker: "Me", start_ms: 0, end_ms: 1_000, text: "آپ کیسے ہیں" },
    { channel: 2, speaker: "Client", start_ms: 1_500, end_ms: 3_000, text: "میں ٹھیک ہوں" },
  ];
  const pass = async (ms: number) => {
    await act(async () => {
      await vi.advanceTimersByTimeAsync(ms);
    });
    await flushAsync();
  };
  /** Opens the call on a clock that stands still, so its next read (VIEWS_POLL_MS) comes when a test says so and is never
   *  waited out. Rendered by hand: Testing Library's find* and waitFor wait on a timer themselves. */
  const openOnStoppedClock = async () => {
    vi.useFakeTimers({ now: NOW });
    mockBackend();
    render(<LibraryView notify={vi.fn()} />);
    await flushAsync();
    fireEvent.click(itemButton("Zoom with Acme"));
    await pass(10);
    expect(within(detail()).getByText("آپ کیسے ہیں")).toBeInTheDocument();
  };

  it("shows the steps with parts and time left in the row and on the page, and notifies when ready on request", async () => {
    respond("notify_when_ready", undefined);
    const items = [makeItem("p", { title: "Long Urdu call", status: "processing",
      transcript: { final_status: "processing", final_transcript_id: null, live_available: false, preview: null, final_progress: { done: 2, total: 5, eta_seconds: 20 } } })];
    await renderLibrary(items);
    expect(within(list()).getByText("Transcribing… part 3 of 5 · about 20 s left")).toBeInTheDocument();
    await selectItem("Long Urdu call");
    expect(within(detail()).getByTestId("step-upload")).toHaveTextContent("Uploaded");
    expect(within(detail()).getByTestId("step-transcribe")).toHaveTextContent("Transcribing");
    expect(within(detail()).getByText("Transcribing… part 3 of 5 · about 20 s left")).toBeInTheDocument();
    expect(within(detail()).getByTestId("step-improve")).toHaveTextContent("Improve");
    fireEvent.click(within(detail()).getByRole("button", { name: "Notify me when ready" }));
    await flushAsync();
    expect(callsOf("notify_when_ready")).toEqual([{ sessionId: "p" }]);
    expect(within(detail()).getByText("You will get a notification when it is ready.")).toBeInTheDocument();
  });

  it("shows the transcript at once with a slim Converting bar, and swaps the default view in when it is made", async () => {
    TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", language: "ur", segments: urdu(),
      views: { available: ["roman"], status: "making", default: "roman", progress: { roman: { done: 12, total: 20 } } } });
    const making = { status: "making", available: ["roman"], roman: null, english: null, default: "roman", progress: { roman: { done: 12, total: 20 } }, model: null, made_at: null, error: null };
    const ready = { ...making, status: "ready", progress: {}, roman: ["aap kaise hain", "main theek hoon"], model: "m" };
    let reads = 0;
    respondWith("transcript_views", () => (++reads === 1 ? making : ready));
    await openOnStoppedClock();
    expect(within(detail()).getByTestId("improving-bar")).toHaveTextContent("Converting to Roman Urdu… 60%");
    expect(within(detail()).getByRole("progressbar", { name: "Converting to Roman Urdu… 60%" })).toHaveAttribute("aria-valuenow", "60");
    expect(within(detail()).getByTestId("step-improve")).toHaveTextContent("Improving");
    await pass(VIEWS_POLL_MS);
    expect(within(detail()).getByText("aap kaise hain")).toBeInTheDocument();
    expect(within(detail()).queryByTestId("improving-bar")).not.toBeInTheDocument();
    expect(within(detail()).queryByTestId("recording-steps")).not.toBeInTheDocument();
  });

  it("keeps the original when the person chose it while the views were made", async () => {
    TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", language: "ur", segments: urdu(),
      views: { available: ["roman"], status: "making", default: "roman", progress: { roman: { done: 1, total: 2 } } } });
    const making = { status: "making", available: ["roman"], roman: null, english: null, default: "roman", progress: { roman: { done: 1, total: 2 } }, model: null, made_at: null, error: null };
    let reads = 0;
    respondWith("transcript_views", () => (++reads === 1 ? making : { ...making, status: "ready", progress: {}, roman: ["aap kaise hain", "main theek hoon"] }));
    await openOnStoppedClock();
    fireEvent.click(within(detail()).getByRole("button", { name: "Original" }));
    await pass(VIEWS_POLL_MS);
    expect(reads).toBeGreaterThan(1);
    expect(within(detail()).getByText("آپ کیسے ہیں")).toBeInTheDocument();
  });
});

describe("LibraryView Roman Urdu by default (U19)", () => {
  const urdu = (): Segment[] => [
    { channel: 1, speaker: "Me", start_ms: 0, end_ms: 1_000, text: "آپ کیسے ہیں" },
    { channel: 2, speaker: "Client", start_ms: 1_500, end_ms: 3_000, text: "میں ٹھیک ہوں" },
  ];
  const READY = { status: "ready", available: ["roman"], roman: ["aap kaise hain", "main theek hoon"], english: null, default: "roman", progress: {}, model: "m", made_at: null, error: null };
  const making = (progress: Record<string, { done: number; total: number }> = {}) => ({ ...READY, status: "making", roman: null, progress });
  const urduCall = (views: { status: string; progress?: Record<string, { done: number; total: number }> }) => makeItem("a", {
    title: "Zoom with Acme", source_app: "zoom", source_app_label: "Zoom", started_at: local(9, 24, 9, 30), duration_ms: 125_000,
    transcript: { final_status: "completed", final_transcript_id: "tr-a", live_available: false, preview: "آپ کیسے ہیں",
      views: { status: views.status as "making", default: "roman", progress: views.progress ?? {} } },
  });
  const tick = async (ms: number) => {
    await act(async () => {
      await vi.advanceTimersByTimeAsync(ms);
    });
    await flushAsync();
  };

  it("copies, copies for AI and sends to WhatsApp in the Roman Urdu it opens in; Original copies the words as heard", async () => {
    TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", language: "ur", segments: urdu(), views: { available: ["roman"], status: "ready", default: "roman" } });
    respond("transcript_views", READY);
    respond("whatsapp_open", false);
    await renderLibrary([urduCall({ status: "ready" })]);
    await selectItem("Zoom with Acme", "aap kaise hain");
    fireEvent.click(within(detail()).getByRole("button", { name: "Copy text" }));
    await waitFor(() => expect(writeText).toHaveBeenLastCalledWith("Me: aap kaise hain\nClient: main theek hoon"));
    fireEvent.click(within(detail()).getByRole("button", { name: "Copy with timestamps" }));
    await waitFor(() => expect(writeText).toHaveBeenLastCalledWith("[0:00] Me: aap kaise hain\n[0:01] Client: main theek hoon"));
    fireEvent.click(within(detail()).getByRole("button", { name: "Copy for AI" }));
    await waitFor(() => expect(writeText).toHaveBeenLastCalledWith(expect.stringMatching(/^Note: [\s\S]*\n\nMe: aap kaise hain\nClient: main theek hoon$/)));
    fireEvent.click(within(detail()).getByRole("button", { name: "Send to WhatsApp" }));
    const sheet = await screen.findByRole("dialog", { name: "Send to WhatsApp" });
    fireEvent.click(within(sheet).getByRole("button", { name: "Text only" }));
    await waitFor(() => expect(callsOf("whatsapp_open")).toHaveLength(1));
    expect(callsOf("whatsapp_open")[0].text).toBe("Me: aap kaise hain\nClient: main theek hoon");
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Send to WhatsApp" })).not.toBeInTheDocument());
    fireEvent.click(within(detail()).getByRole("button", { name: "Original" }));
    fireEvent.click(within(detail()).getByRole("button", { name: "Copy text" }));
    await waitFor(() => expect(writeText).toHaveBeenLastCalledWith("Me: آپ کیسے ہیں\nClient: میں ٹھیک ہوں"));
  });

  it("a row says Converting to Roman Urdu… right after the transcript is done, then the percent, and stops once it is ready", async () => {
    vi.useFakeTimers({ now: NOW });
    const answers: unknown[] = [making({ roman: { done: 6, total: 10 } }), READY];
    respondWith("transcript_views", () => answers.shift() ?? READY);
    // Rendered by hand: Testing Library's find* waits on a timer, and the timers are fake here.
    mockBackend([urduCall({ status: "making" })]);
    render(<LibraryView notify={vi.fn()} />);
    await flushAsync();
    expect(within(list()).getByTestId("row-converting")).toHaveTextContent(/^Converting to Roman Urdu…$/);
    expect(within(list()).getByTestId("row-converting").querySelector(".spinner")).not.toBeNull();
    await tick(5_000);
    expect(within(list()).getByTestId("row-converting")).toHaveTextContent("Converting to Roman Urdu… 60%");
    const synced = callsOf("library_refresh").length;
    await tick(5_000);
    expect(within(list()).queryByTestId("row-converting")).toBeNull();
    // Synced once it is ready: the title the server may have written in Roman Urdu meanwhile is the one shown.
    expect(callsOf("library_refresh").length).toBeGreaterThan(synced);
    await tick(20_000);
    expect(callsOf("transcript_views")).toHaveLength(2);
  });

  it("the page keeps asking after a read that failed, so Converting… never spins for ever on one lost answer", async () => {
    TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", language: "ur", segments: urdu(), views: { available: ["roman"], status: "making", default: "roman", progress: {} } });
    vi.useFakeTimers({ now: NOW });
    const answers: unknown[] = [making(), "lost", READY];
    respondWith("transcript_views", () => {
      const next = answers.shift() ?? READY;
      return next === "lost" ? Promise.reject("The server could not be reached.") : next;
    });
    mockBackend([urduCall({ status: "making" })]);
    render(<LibraryView notify={vi.fn()} />);
    await flushAsync();
    fireEvent.click(itemButton("Zoom with Acme"));
    await tick(10);
    expect(within(detail()).getByTestId("improving-bar")).toHaveTextContent("Converting to Roman Urdu…");
    await tick(5_000);
    await tick(5_000);
    expect(answers).toEqual([]);
    expect(within(detail()).queryByTestId("improving-bar")).toBeNull();
    expect(within(detail()).getByText("aap kaise hain")).toBeInTheDocument();
  });

  it("REC-02: the table's App says Recording for Source other (Record now's recordings in the room), as the new look does", async () => {
    window.localStorage.setItem("echoledger-library-layout", "table");
    await renderLibrary([makeItem("room", { title: "Room", source_app: "other", source_app_label: "Other" })]);
    const row = within(screen.getByRole("table", { name: "Recordings" })).getAllByRole("row").find((r) => r.textContent?.includes("Room"))!;
    expect(row.textContent).toContain("Recording");
    expect(row.textContent).not.toMatch(/Other/);
  });

  it("the table's Status says Couldn't convert in the danger colour with the alert icon", async () => {
    window.localStorage.setItem("echoledger-library-layout", "table");
    respondWith("transcript_views", () => new Promise(() => undefined));
    await renderLibrary([urduCall({ status: "failed" })]);
    const pill = within(screen.getByRole("table", { name: "Recordings" })).getByTestId("convert-failed-pill");
    expect(pill).toHaveTextContent("Couldn't convert to Roman Urdu");
    expect(pill).toHaveClass("pill", "failed");
    expect(pill.querySelector("svg")).not.toBeNull();
  });

  it("the page says Converting to Roman Urdu… with no percent until lines are done, from the moment the transcript is done", async () => {
    TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", language: "ur", segments: urdu(), views: { available: ["roman"], status: "making", default: "roman", progress: {} } });
    respondWith("transcript_views", () => new Promise(() => undefined));
    await renderLibrary([urduCall({ status: "making" })]);
    await selectItem("Zoom with Acme", "آپ کیسے ہیں");
    const bar = within(detail()).getByTestId("improving-bar");
    expect(bar).toHaveTextContent(/^Converting to Roman Urdu…$/);
    expect(bar.querySelector(".spinner")).not.toBeNull();
    expect(within(bar).getByRole("progressbar", { name: "Converting to Roman Urdu…" })).not.toHaveAttribute("aria-valuenow");
  });

  it("a view that went quiet: Couldn't convert to Roman Urdu on the page and its row, and Try again starts it again", async () => {
    TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", language: "ur", segments: urdu(), views: { available: ["roman"], status: "failed", default: "roman", progress: {} } });
    respond("transcript_views_make", making());
    respondWith("transcript_views", () => new Promise(() => undefined));
    await renderLibrary([urduCall({ status: "failed" })]);
    expect(within(list()).getByTestId("row-convert-failed")).toHaveTextContent("Couldn't convert to Roman Urdu");
    await selectItem("Zoom with Acme", "آپ کیسے ہیں");
    const failed = within(detail()).getByTestId("convert-failed");
    expect(failed).toHaveTextContent("Couldn't convert to Roman Urdu");
    expect(within(detail()).queryByTestId("improving-bar")).toBeNull();
    fireEvent.click(within(failed).getByRole("button", { name: "Try again" }));
    await flushAsync();
    expect(callsOf("transcript_views_make")).toEqual([{ id: "tr-a" }]);
    expect(within(detail()).getByTestId("improving-bar")).toHaveTextContent("Converting to Roman Urdu…");
    expect(within(detail()).queryByTestId("convert-failed")).toBeNull();
    // Its row hears of it too.
    expect(within(list()).getByTestId("row-converting")).toHaveTextContent("Converting to Roman Urdu…");
  });
});

describe("LibraryView player length (E1)", () => {
  const urdu = (): Segment[] => [
    { channel: 1, speaker: "Me", start_ms: 0, end_ms: 9_000, text: "آپ کیسے ہیں" },
    { channel: 2, speaker: "Client", start_ms: 9_500, end_ms: 18_000, text: "میں ٹھیک ہوں" },
  ];

  it("shows the real length in every view, Roman Urdu as Original", async () => {
    TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", language: "ur", segments: urdu(), views: { available: ["roman", "english"], status: "ready" } });
    respond("transcript_views", { status: "ready", available: ["roman", "english"], roman: ["aap kaise hain", "main theek hoon"], english: ["How are you?", "I am fine."], model: "m", made_at: null, error: null });
    const items = [makeItem("a", { title: "Zoom with Acme", duration_ms: null, transcript: { final_status: "completed", final_transcript_id: "tr-a", live_available: false, preview: null } })];
    await renderLibrary(items);
    await selectItem("Zoom with Acme", "آپ کیسے ہیں");
    const time = () => detail().querySelector(".player-time")?.textContent;
    expect(time()).toBe("0:00 / 0:18");
    for (const view of ["Roman Urdu", "English", "Original"]) {
      fireEvent.click(within(detail()).getByRole("button", { name: view }));
      await flushAsync();
      expect(time()).toBe("0:00 / 0:18");
    }
  });

  it("takes the audio file's own length for a voice note the server has no length for", async () => {
    TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", segments: [] });
    const items = [makeItem("a", { title: "Voice note", source_app: "voice_note", duration_ms: null, transcript: { final_status: "completed", final_transcript_id: "tr-a", live_available: false, preview: null } })];
    await renderLibrary(items);
    await selectItem("Voice note");
    const audio = screen.getByTestId("player") as HTMLAudioElement;
    Object.defineProperty(audio, "duration", { configurable: true, value: 42.4 });
    fireEvent.loadedMetadata(audio);
    expect(detail().querySelector(".player-time")?.textContent).toBe("0:00 / 0:42");
  });
});

describe("LibraryView Show as", () => {
  const urdu = (): Segment[] => [
    { channel: 1, speaker: "Me", start_ms: 0, end_ms: 1_000, text: "آپ کیسے ہیں" },
    { channel: 2, speaker: "Client", start_ms: 1_500, end_ms: 3_000, text: "میں ٹھیک ہوں" },
  ];
  const ready = { status: "ready", available: ["roman", "english"], roman: ["aap kaise hain", "main theek hoon"], english: ["How are you?", "I am fine."], model: "claude-opus-5-5", made_at: null, error: null };

  it("a view that comes back after another recording opened never shows on that recording's lines (D-157)", async () => {
    TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", language: "ur", segments: urdu(), views: { available: ["roman", "english"], status: "ready" } });
    TRANSCRIPTS["tr-d"] = makeTranscript({ id: "tr-d", segments: [{ channel: 1, speaker: "Me", start_ms: 0, end_ms: 1_000, text: "Remember to call back." }],
      views: { available: ["roman"], status: "ready" } });
    let answer: (v: unknown) => void = () => undefined;
    const ROMAN_D = { status: "ready", available: ["roman"], roman: ["Yaad se wapas call karna."], english: null, urdu: null, model: "m", made_at: null, error: null };
    respondWith("transcript_views", ({ id }) => (id === "tr-a" ? new Promise((r) => { answer = r; }) : ROMAN_D));
    await renderLibrary();
    await selectItem("Zoom with Acme", "آپ کیسے ہیں");
    fireEvent.click(within(detail()).getByRole("button", { name: "Roman Urdu" }));
    await flushAsync();
    expect(callsOf("transcript_views")).toEqual([{ id: "tr-a" }]);
    await selectItem("Voice note from Sam", "Remember to call back.");
    await act(async () => answer(ready));
    await flushAsync();
    expect(within(detail()).getByText("Remember to call back.")).toBeInTheDocument();
    expect(within(detail()).queryByText("aap kaise hain")).toBeNull();
    expect(within(detail()).getByRole("button", { name: "Original" })).toHaveAttribute("aria-pressed", "true");
    // Its own view, asked for its own transcript: never the first recording's words.
    fireEvent.click(within(detail()).getByRole("button", { name: "Roman Urdu" }));
    await flushAsync();
    expect(callsOf("transcript_views")).toEqual([{ id: "tr-a" }, { id: "tr-d" }]);
    expect(within(detail()).getByText("Yaad se wapas call karna.")).toBeInTheDocument();
    expect(within(detail()).queryByText("aap kaise hain")).toBeNull();
  });

  it("a poll for views being made that comes back after another recording opened is dropped (D-157)", async () => {
    // A's views are being made, so the page asks about them; its answer arrives once B is open.
    TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", language: "ur", segments: urdu(), views: { available: ["roman", "english"], status: "making", progress: { roman: 40 } } });
    TRANSCRIPTS["tr-d"] = makeTranscript({ id: "tr-d", segments: [{ channel: 1, speaker: "Me", start_ms: 0, end_ms: 1_000, text: "Remember to call back." }],
      views: { available: ["roman"], status: "ready" } });
    let answer: (v: unknown) => void = () => undefined;
    const ROMAN_D = { status: "ready", available: ["roman"], roman: ["Yaad se wapas call karna."], english: null, urdu: null, model: "m", made_at: null, error: null };
    respondWith("transcript_views", ({ id }) => (id === "tr-a" ? new Promise((r) => { answer = r; }) : ROMAN_D));
    await renderLibrary();
    await selectItem("Zoom with Acme", "آپ کیسے ہیں");
    await waitFor(() => expect(callsOf("transcript_views")).toEqual([{ id: "tr-a" }]));
    await selectItem("Voice note from Sam", "Remember to call back.");
    await act(async () => answer(ready));
    await flushAsync();
    // B shows no bar for A's views, and its own Roman Urdu is asked for and shown, never A's words.
    expect(within(detail()).queryByText(/Converting/)).toBeNull();
    fireEvent.click(within(detail()).getByRole("button", { name: "Roman Urdu" }));
    await flushAsync();
    expect(callsOf("transcript_views")).toEqual([{ id: "tr-a" }, { id: "tr-d" }]);
    expect(within(detail()).getByText("Yaad se wapas call karna.")).toBeInTheDocument();
    expect(within(detail()).queryByText("aap kaise hain")).toBeNull();
  });

  it("a view that fails after another was chosen leaves that newer choice (D-157)", async () => {
    TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", language: "ur", segments: urdu(), views: { available: ["roman", "english"], status: "ready" } });
    const answers: { ok: (v: unknown) => void; no: (e: unknown) => void }[] = [];
    respondWith("transcript_views", () => new Promise((ok, no) => { answers.push({ ok, no }); }));
    await renderLibrary();
    await selectItem("Zoom with Acme", "آپ کیسے ہیں");
    fireEvent.click(within(detail()).getByRole("button", { name: "Roman Urdu" }));
    fireEvent.click(within(detail()).getByRole("button", { name: "English" }));
    await flushAsync();
    expect(answers).toHaveLength(2);
    await act(async () => answers[1].ok(ready));
    await act(async () => answers[0].no("The views couldn't be read."));
    await flushAsync();
    expect(within(detail()).getByRole("button", { name: "English" })).toHaveAttribute("aria-pressed", "true");
    expect(within(detail()).getByText("How are you?")).toBeInTheDocument();
  });

  it("switches to the Roman Urdu and English views and back, and says the transcript is unchanged", async () => {
    TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", language: "ur", segments: urdu(), views: { available: ["roman", "english"], status: "ready" } });
    respond("transcript_views", ready);
    await renderLibrary();
    await selectItem("Zoom with Acme", "آپ کیسے ہیں");
    expect(detail().querySelector(".segments")).toHaveAttribute("lang", "ur");

    fireEvent.click(within(detail()).getByRole("button", { name: "Roman Urdu" }));
    await flushAsync();
    expect(within(detail()).getByText("aap kaise hain")).toBeInTheDocument();
    // D-040: never the model that wrote it.
    expect(within(detail()).getByTestId("view-status")).toHaveTextContent(/^Roman Urdu view\. The transcript itself is unchanged\.$/);
    expect(callsOf("transcript_views_make")).toHaveLength(0);

    fireEvent.click(within(detail()).getByRole("button", { name: "English" }));
    await flushAsync();
    expect(within(detail()).getByText("I am fine.")).toBeInTheDocument();
    fireEvent.click(within(detail()).getByRole("button", { name: "Original" }));
    expect(within(detail()).getByText("میں ٹھیک ہوں")).toBeInTheDocument();
  });

  it("asks the server to write the views when they are not made yet", async () => {
    TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", language: "ur", segments: urdu(), views: { available: ["roman", "english"], status: "none" } });
    respond("transcript_views", { ...ready, status: "none", roman: null, english: null, model: null });
    respond("transcript_views_make", { ...ready, status: "making", roman: null, english: null, model: null });
    await renderLibrary();
    await selectItem("Zoom with Acme", "آپ کیسے ہیں");

    fireEvent.click(within(detail()).getByRole("button", { name: "Roman Urdu" }));
    await flushAsync();
    expect(callsOf("transcript_views_make")).toEqual([{ id: "tr-a" }]);
    // U19: the converting line says it, once; the old "Writing the … view…" caption is gone.
    expect(within(detail()).getAllByText(/Converting to Roman Urdu…/)).toHaveLength(1);
    expect(within(detail()).queryByTestId("view-status")).toBeNull();
    expect(within(detail()).queryByText(/Writing the Roman Urdu view/)).toBeNull();
    expect(within(detail()).getByText("آپ کیسے ہیں")).toBeInTheDocument();
  });

  it("exports the view that is shown", async () => {
    TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", language: "ur", segments: urdu(), views: { available: ["roman", "english"], status: "ready" } });
    respond("transcript_views", ready);
    respond("export_transcript", "C:/Downloads/call.docx");
    await renderLibrary();
    await selectItem("Zoom with Acme", "آپ کیسے ہیں");
    fireEvent.click(within(detail()).getByRole("button", { name: "English" }));
    await flushAsync();

    fireEvent.change(within(detail()).getByLabelText("Export"), { target: { value: "docx" } });
    await flushAsync();
    expect(callsOf("export_transcript")[0]).toMatchObject({ id: "tr-a", format: "docx", view: "english" });
  });

  it("offers no switch when the transcript has no views", async () => {
    await renderLibrary();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    expect(within(detail()).queryByRole("group", { name: "Show as" })).not.toBeInTheDocument();
  });

  it("opens an English call in its Urdu view when that is the default, set in Urdu letters", async () => {
    TRANSCRIPTS["tr-a"] = makeTranscript({ id: "tr-a", language: "en", segments: [{ channel: 1, speaker: "Me", start_ms: 0, end_ms: 1_000, text: "I will send the invoice" }],
      views: { available: ["roman", "urdu"], status: "ready", default: "urdu" } });
    respond("transcript_views", { status: "ready", available: ["roman", "urdu"], roman: ["main invoice bhej doon ga"], english: null, urdu: ["میں invoice بھیج دوں گا"], default: "urdu", model: "claude-opus-5-5", made_at: null, error: null });
    await renderLibrary();
    await selectItem("Zoom with Acme");
    await flushAsync();

    expect(within(detail()).getByText("میں invoice بھیج دوں گا")).toBeInTheDocument();
    expect(detail().querySelector(".segments")).toHaveAttribute("lang", "ur");
    expect(within(detail()).getByRole("button", { name: "اردو" })).toHaveAttribute("aria-pressed", "true");
    expect(within(detail()).queryByRole("button", { name: "English" })).not.toBeInTheDocument();
    fireEvent.click(within(detail()).getByRole("button", { name: "Original" }));
    expect(within(detail()).getByText("I will send the invoice")).toBeInTheDocument();
  });
});

describe("LibraryView backup engine and waiting for the engine (v1.5)", () => {
  const segments = (text: string): Segment[] => [{ channel: 1, speaker: "Me", start_ms: 0, end_ms: 1_000, text }];
  const urduCall = (transcript: Partial<NonNullable<LibraryItem["transcript"]>> = {}, language: string | null = "ur") =>
    makeItem("u", { title: "Urdu call", language: language as LibraryItem["language"], transcript: { final_status: "completed", final_transcript_id: "tr-u", live_available: false, preview: null, ...transcript } });

  it("RTX-01: offers a better transcript over a quick one (never \"backup\") and re-transcribes in the same language", async () => {
    respond("session_retranscribe", {});
    TRANSCRIPTS["tr-u"] = makeTranscript({ id: "tr-u", language: "ur", provider: "assemblyai", segments: segments("invoice bhej dein"), backup_engine: true, backup_reason: "waited" });
    const { notify } = await renderLibrary([urduCall(), ...ITEMS]);
    await selectItem("Urdu call", "invoice bhej dein");
    const line = within(detail()).getByTestId("backup-engine");
    // RTX-01: never "backup"; the offer is a better transcript.
    expect(line).toHaveTextContent("This is a quick transcript. Make a better one?");
    expect(line.textContent).not.toMatch(/backup/i);
    fireEvent.click(within(line).getByRole("button", { name: "Improve" }));
    await flushAsync();
    expect(callsOf("session_retranscribe")).toEqual([{ id: "u", language: "ur" }]);
    // Classic says it started (it has no Improve line to show it).
    expect(notify).toHaveBeenCalledWith("Re-transcribing in Urdu. The current transcript stays until the new one is ready.", false, anyTarget);
  });

  it("sends no language for an Auto recording", async () => {
    respond("session_retranscribe", {});
    TRANSCRIPTS["tr-u"] = makeTranscript({ id: "tr-u", segments: segments("salaam"), backup_engine: true, backup_reason: "rejected" });
    await renderLibrary([urduCall({}, null), ...ITEMS]);
    await selectItem("Urdu call", "salaam");
    fireEvent.click(within(within(detail()).getByTestId("backup-engine")).getByRole("button", { name: "Improve" }));
    await flushAsync();
    expect(callsOf("session_retranscribe")).toEqual([{ id: "u", language: null }]);
  });

  it("says nothing for the preferred engine, nor on an older server without the new fields", async () => {
    TRANSCRIPTS["tr-u"] = makeTranscript({ id: "tr-u", segments: segments("salaam"), backup_engine: false });
    await renderLibrary([urduCall(), ...ITEMS]);
    await selectItem("Urdu call", "salaam");
    expect(within(detail()).queryByTestId("backup-engine")).not.toBeInTheDocument();
    await selectItem("Zoom with Acme", "Hello, this is Sam.");
    expect(within(detail()).queryByTestId("backup-engine")).not.toBeInTheDocument();
    expect(within(detail()).queryByTestId("retry-line")).not.toBeInTheDocument();
  });

  it("says when a waiting transcript tries its engine again, also while the live captions show", async () => {
    TRANSCRIPTS["tr-live"] = makeTranscript({ id: "tr-live", kind: "live", segments: segments("Assalam o alaikum") });
    TRANSCRIPTS["tr-w"] = makeTranscript({ id: "tr-w", status: "pending", provider: "groq", segments: [], retry_at: new Date(2026, 9, 24, 14, 5).toISOString(), retry_reason: "rate_limited" });
    await renderLibrary([urduCall({ final_status: "pending", final_transcript_id: "tr-w", live_transcript_id: "tr-live", live_available: true }), ...ITEMS]);
    await selectItem("Urdu call", "Assalam o alaikum");
    const line = await within(detail()).findByTestId("retry-line");
    expect(line).toHaveTextContent("Waiting to transcribe — retrying at 2:05 PM");
    expect(line).toHaveAttribute("title", "The transcription service has reached its limit for now. The transcript waits for it instead of using a less accurate one.");
    expect(line.textContent + (line.getAttribute("title") ?? "")).not.toMatch(/Groq|Gemini|AssemblyAI|ElevenLabs/);
    expect(within(detail()).queryByTestId("backup-engine")).not.toBeInTheDocument();
  });

  it("follows a waiting transcript through a try to the next retry time a sync brings, behind the live captions", async () => {
    TRANSCRIPTS["tr-live"] = makeTranscript({ id: "tr-live", kind: "live", segments: segments("Assalam o alaikum") });
    TRANSCRIPTS["tr-w"] = makeTranscript({ id: "tr-w", status: "pending", provider: "groq", segments: [], retry_at: new Date(2026, 9, 24, 14, 5).toISOString(), retry_reason: "unavailable" });
    const call = urduCall({ final_status: "pending", final_transcript_id: "tr-w", live_transcript_id: "tr-live", live_available: true });
    await renderLibrary([call, ...ITEMS]);
    await selectItem("Urdu call", "Assalam o alaikum");
    expect(await within(detail()).findByTestId("retry-line")).toHaveTextContent("Waiting to transcribe — retrying at 2:05 PM");

    // The try runs: no retry time while it does.
    TRANSCRIPTS["tr-w"] = { ...TRANSCRIPTS["tr-w"], status: "processing", retry_at: null, retry_reason: null };
    respond("library_list", [{ ...call, updated_at: "2026-10-24T13:05:00Z", transcript: { ...call.transcript!, final_status: "processing" } }, ...ITEMS]);
    await emitEvent("library:updated", 1);
    await waitFor(() => expect(within(detail()).queryByTestId("retry-line")).not.toBeInTheDocument());

    // It failed again: the server set the next retry time and touched the recording.
    TRANSCRIPTS["tr-w"] = { ...TRANSCRIPTS["tr-w"], status: "pending", retry_at: new Date(2026, 9, 24, 14, 13).toISOString(), retry_reason: "unavailable" };
    respond("library_list", [{ ...call, updated_at: "2026-10-24T13:07:00Z" }, ...ITEMS]);
    await emitEvent("library:updated", 1);
    expect(await within(detail()).findByTestId("retry-line")).toHaveTextContent("Waiting to transcribe — retrying at 2:13 PM");
    expect(within(detail()).getByText("Assalam o alaikum")).toBeInTheDocument();
  });

  it("reads the transcript on screen again when a sync says the recording changed, though its status did not", async () => {
    TRANSCRIPTS["tr-w"] = makeTranscript({ id: "tr-w", status: "pending", provider: "groq", segments: [], retry_at: new Date(2026, 9, 24, 14, 5).toISOString(), retry_reason: "rate_limited" });
    const call = urduCall({ final_status: "pending", final_transcript_id: "tr-w" });
    await renderLibrary([call, ...ITEMS]);
    await selectItem("Urdu call");
    expect(await within(detail()).findByTestId("retry-line")).toHaveTextContent("Waiting to transcribe — retrying at 2:05 PM");
    expect(callsOf("transcript_detail").filter((c) => c.id === "tr-w")).toHaveLength(1);

    TRANSCRIPTS["tr-w"] = { ...TRANSCRIPTS["tr-w"], retry_at: new Date(2026, 9, 24, 14, 13).toISOString() };
    respond("library_list", [{ ...call, updated_at: "2026-10-24T11:07:00Z" }, ...ITEMS]);
    await emitEvent("library:updated", 1);
    expect(await within(detail()).findByText("Waiting to transcribe — retrying at 2:13 PM")).toBeInTheDocument();
    expect(callsOf("transcript_detail").filter((c) => c.id === "tr-w")).toHaveLength(2);
  });

  it("asks again every minute once the retry time has passed", async () => {
    const timeouts = vi.spyOn(window, "setTimeout");
    TRANSCRIPTS["tr-w"] = makeTranscript({ id: "tr-w", status: "pending", provider: "groq", segments: [], retry_at: new Date(2026, 9, 24, 11, 58).toISOString(), retry_reason: "rate_limited" });
    await renderLibrary([urduCall({ final_status: "pending", final_transcript_id: "tr-w" }), ...ITEMS]);
    await selectItem("Urdu call");
    expect(await within(detail()).findByTestId("retry-line")).toHaveTextContent("Waiting to transcribe — retrying now");
    const minute = timeouts.mock.calls.filter(([, ms]) => ms === 60_000).at(-1)?.[0];
    expect(minute).toBeTypeOf("function");

    TRANSCRIPTS["tr-w"] = { ...TRANSCRIPTS["tr-w"], retry_at: new Date(2026, 9, 24, 12, 4).toISOString() };
    await act(async () => (minute as () => void)());
    await flushAsync();
    expect(within(detail()).getByTestId("retry-line")).toHaveTextContent("Waiting to transcribe — retrying at 12:04 PM");
    expect(callsOf("transcript_detail").filter((c) => c.id === "tr-w")).toHaveLength(2);
  });

  it("shows no waiting line once the transcript is no longer waiting", async () => {
    TRANSCRIPTS["tr-w"] = makeTranscript({ id: "tr-w", status: "processing", provider: "groq", segments: [], retry_at: null, retry_reason: null });
    await renderLibrary([urduCall({ final_status: "processing", final_transcript_id: "tr-w" }), ...ITEMS]);
    fireEvent.click(itemButton("Urdu call"));
    await flushAsync();
    await waitFor(() => expect(callsOf("transcript_detail").filter((c) => c.id === "tr-w").length).toBeGreaterThan(0));
    expect(within(detail()).queryByTestId("retry-line")).not.toBeInTheDocument();
  });
});

describe("LibraryView: a row opens its recording with motion (v1.5)", () => {
  let anim: ReturnType<typeof fakeAnimations>;
  beforeEach(() => {
    anim = fakeAnimations();
    prefersReducedMotion(false);
  });
  afterEach(() => {
    anim.restore();
    vi.unstubAllGlobals();
  });

  it("moves the row's title and app tile into place and fades the rest, 300 ms, transform and opacity only", async () => {
    // jsdom lays nothing out: give every element a box so there is somewhere to move from.
    vi.spyOn(Element.prototype, "getBoundingClientRect").mockReturnValue({ left: 10, top: 20, width: 100, height: 20, right: 110, bottom: 40, x: 10, y: 20, toJSON() {} } as DOMRect);
    await renderLibrary();
    await selectItem("Zoom with Acme");
    const moved = anim.calls.filter((c) => typeof c.keyframes[0].transform === "string" && c.keyframes[0].transform.startsWith("translate("));
    expect(moved.map((c) => c.el.getAttribute("data-motion")).sort()).toEqual(["tile", "title"]);
    expect(moved.every((c) => detail().contains(c.el))).toBe(true);
    const faded = anim.calls.filter((c) => c.keyframes[0].opacity === 0);
    expect(faded.length).toBeGreaterThan(0);
    expect(faded.some((c) => c.el.contains(detail().querySelector("[data-motion=title]")))).toBe(false);
    for (const call of anim.calls) {
      expect(Object.keys(call.keyframes[0]).every((k) => ["transform", "opacity", "transformOrigin"].includes(k))).toBe(true);
      expect(call.options).toMatchObject({ duration: 300, fill: "none" });
    }
  });

  it("ends the last opening at once when another row is clicked during it", async () => {
    await renderLibrary();
    await selectItem("Zoom with Acme");
    const first = [...anim.calls];
    await selectItem("Voice note from Sam");
    expect(first.every((c) => c.cancel.mock.calls.length === 1)).toBe(true);
    expect(anim.calls.length).toBeGreaterThan(first.length);
  });

  it("opens the recording at once with reduced motion, and does not move a recording already open", async () => {
    prefersReducedMotion(true);
    await renderLibrary();
    await selectItem("Zoom with Acme");
    expect(anim.animate).not.toHaveBeenCalled();
    prefersReducedMotion(false);
    await selectItem("Zoom with Acme");
    expect(anim.animate).not.toHaveBeenCalled();
    expect(within(detail()).getByRole("heading", { name: "Zoom with Acme" })).toBeInTheDocument();
  });
});
