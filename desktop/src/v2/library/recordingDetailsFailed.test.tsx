// A recording's page when its details (the audio, the speakers' names, the bookmarks) didn't load: the words stay, one
// line in the player's place says so, and Try again asks for the details alone.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { TranscriptDetail } from "../../lib/ipc";
import { callsOf, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeItem, makeTranscript } from "../../test/fixtures";
import { LibraryV2 } from "./LibraryV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const ITEM = makeItem("s1", {
  title: "Payment terms", duration_ms: 3_730_000,
  transcript: { final_status: "completed", final_transcript_id: "tr-1", live_available: false, preview: "Hello", final_language: "en" },
});
const DETAIL = { playback_url: "https://ledger.example.com/a.m4a", speaker_names: { Client: "Bilal" }, markers: [{ id: "m1", at_ms: 12_400, tag: "Price", note: null }] };
const FIRST_WORDS = "Hello, this is Sam.";

const line = () => screen.queryByTestId("audio-error");
const tryAgain = () => within(screen.getByTestId("audio-error")).getByRole("button", { name: "Try again" });
const play = () => screen.queryByRole("button", { name: "Play" });
const audio = () => document.querySelector("audio") as HTMLAudioElement;
async function open(ms?: number) {
  render(<LibraryV2 openRequest={{ id: "s1", seq: 1, ms }} />);
  await act(flushAsync);
  await act(flushAsync);
}

describe("a recording whose details didn't load", () => {
  beforeEach(() => {
    resetTauriMock();
    respond("library_list", [ITEM]);
    respond("library_refresh", [ITEM]);
    respond("transcript_detail", makeTranscript({ id: "tr-1" }));
    fail("session_detail", "The server is unreachable.");
    Object.assign(HTMLMediaElement.prototype, { play: vi.fn(() => Promise.resolve()), pause: vi.fn() });
  });

  it("keeps the words and says in the player's place that the audio didn't load; the second Try again brings all of it", async () => {
    await open();
    expect(screen.getByText(FIRST_WORDS)).toBeInTheDocument();
    expect(line()).toHaveTextContent(/^The audio didn't load\.\s*Try again$/);
    // No player that does nothing when it is pressed.
    expect(play()).toBeNull();
    expect(screen.queryByRole("slider", { name: "Position" })).toBeNull();
    expect(screen.queryByRole("switch", { name: "Skip silence" })).toBeNull();

    fireEvent.click(tryAgain());
    // The words never go away while the audio is asked for.
    expect(screen.getByText(FIRST_WORDS)).toBeInTheDocument();
    await act(flushAsync);
    expect(line()).toBeInTheDocument();

    respond("session_detail", DETAIL);
    fireEvent.click(tryAgain());
    await act(flushAsync);
    expect(line()).toBeNull();
    expect(play()).toBeInTheDocument();
    expect(audio()).toHaveAttribute("src", DETAIL.playback_url);
    expect(within(screen.getByRole("list", { name: "Bookmarks" })).getByRole("button", { name: "0:12 Price" })).toBeEnabled();
    expect(screen.getAllByText("Bilal").length).toBeGreaterThan(0);
    expect(callsOf("transcript_detail")).toHaveLength(1);
  });

  it("the Speakers window says that the names didn't load, and its Try again brings the player too", async () => {
    await open();
    fireEvent.click(screen.getByRole("button", { name: "Speakers" }));
    const speakers = screen.getByRole("dialog", { name: "Speakers" });
    expect(speakers).toHaveTextContent("Couldn't load the names.");
    expect(within(speakers).queryByRole("textbox")).toBeNull();
    respond("session_detail", DETAIL);
    fireEvent.click(within(speakers).getByRole("button", { name: "Try again" }));
    await act(flushAsync);
    expect(within(speakers).getByRole("textbox", { name: "Client" })).toHaveValue("Bilal");
    expect(line()).toBeNull();
  });

  it("while the words are still on their way, the page doesn't say that the recording didn't open", async () => {
    let arrive: (t: TranscriptDetail) => void = () => undefined;
    respondWith("transcript_detail", () => new Promise((resolve) => { arrive = resolve as typeof arrive; }));
    await open();
    expect(screen.queryByText("This recording didn't open")).toBeNull();
    expect(screen.getByRole("heading", { level: 1, name: /Payment terms/ })).toBeInTheDocument();
    expect(line()).toBeInTheDocument();
    await act(async () => arrive(makeTranscript({ id: "tr-1" })));
    expect(screen.getByText(FIRST_WORDS)).toBeInTheDocument();
  });

  it("neither the details nor the words: the whole page says so, and Try again asks for both", async () => {
    fail("transcript_detail", "The server is unreachable.");
    await open();
    expect(screen.getByText("This recording didn't open")).toBeInTheDocument();
    expect(line()).toBeNull();
    respond("session_detail", DETAIL);
    respond("transcript_detail", makeTranscript({ id: "tr-1" }));
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await act(flushAsync);
    expect(screen.getByText(FIRST_WORDS)).toBeInTheDocument();
    expect(play()).toBeInTheDocument();
  });

  it("opened at a moment, or with a line pressed since: the audio that comes later starts there", async () => {
    await open(65_000);
    expect(document.querySelector(".el-segment--active")).toHaveTextContent("Let us go over the invoice.");
    respond("session_detail", DETAIL);
    fireEvent.click(tryAgain());
    await act(flushAsync);
    expect(screen.getByRole("slider", { name: "Position" })).toHaveValue("65");
    expect(audio().currentTime).toBe(65);
  });

  it("a link that ran out in the middle: the fresh one goes on from the same place", async () => {
    respond("session_detail", DETAIL);
    await open();
    fireEvent.change(screen.getByRole("slider", { name: "Position" }), { target: { value: "65" } });
    respond("session_detail", { ...DETAIL, playback_url: "https://ledger.example.com/fresh.m4a" });
    fireEvent.error(audio());
    // As a browser does with a new address: it starts again from nothing.
    audio().currentTime = 0;
    await act(flushAsync);
    expect(audio()).toHaveAttribute("src", "https://ledger.example.com/fresh.m4a");
    expect(audio().currentTime).toBe(65);
  });

  it("the keyboard keeps its place: on the button after another failure, on Play once the audio is there", async () => {
    await open();
    tryAgain().focus();
    fireEvent.click(tryAgain());
    await act(flushAsync);
    expect(tryAgain()).toHaveFocus();
    respond("session_detail", DETAIL);
    fireEvent.click(tryAgain());
    await act(flushAsync);
    expect(play()).toHaveFocus();
  });
});
