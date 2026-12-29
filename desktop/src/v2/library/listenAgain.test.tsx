// What stays unclear in a saved recording: only the words carry the sign, a whole line says it in small words, and "Listen again"
// plays that line once more, slower and with the same voice, and stops at its end. All words are invented.
import { readFileSync } from "node:fs";
import { beforeEach, describe, expect, it, onTestFinished, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { LibraryItem, TranscriptDetail } from "../../lib/ipc";
import { flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeItem, makeTranscript } from "../../test/fixtures";
import { applyLanguage } from "../../i18n";
import urdu from "../../i18n/ur.json";
import { LibraryV2 } from "./LibraryV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const ITEM: LibraryItem = makeItem("bilal", {
  title: "Bilal Usmani", source_app: "whatsapp", started_at: "2026-11-17T06:42:00Z", duration_ms: 60_000,
  transcript: { final_status: "completed", final_transcript_id: "tr-1", live_available: false, preview: "Hello" },
});
const word = (text: string, at: number, confidence: number) => ({ text, start_ms: at, end_ms: at + 400, confidence });
const SEGMENTS: TranscriptDetail["segments"] = [
  { channel: 1, speaker: "Me", start_ms: 1000, end_ms: 4000, text: "Send the proforma today",
    words: [word("Send", 1000, 0.98), word("the", 1400, 0.97), word("proforma", 1800, 0.41), word("today", 2600, 0.96)] },
  { channel: 2, speaker: "Client", start_ms: 5000, end_ms: 9000, text: "We will pay forty percent", uncertain: true },
  { channel: 1, speaker: "Me", start_ms: 10_000, end_ms: 12_000, text: "Good",
    words: [word("Good", 10_000, 0.99)] },
];
const play = vi.fn(() => Promise.resolve());

async function open(url: string | null = "https://ledger.example.com/a.m4a", segments = SEGMENTS) {
  respond("library_list", [ITEM]);
  respond("library_refresh", [ITEM]);
  respond("bin_list", { data: [] });
  respond("unsure_markers", null);
  respond("session_detail", { playback_url: url });
  respond("transcript_detail", makeTranscript({ id: "tr-1", segments }));
  render(<LibraryV2 />);
  await act(flushAsync);
  fireEvent.click(screen.getByRole("button", { name: /^Bilal Usmani/ }));
  await act(flushAsync);
  const audio = document.querySelector("audio");
  if (audio) {
    Object.defineProperty(audio, "play", { configurable: true, value: play });
    Object.defineProperty(audio, "pause", { configurable: true, value: vi.fn(() => fireEvent.pause(audio)) });
  }
  return audio!;
}
const line = (n: number) => within(screen.getByRole("list", { name: "Transcript" })).getAllByRole("listitem")[n];
const again = (n: number) => within(line(n)).queryByRole("button", { name: "Listen again" });
const at = (audio: HTMLAudioElement, seconds: number) => {
  audio.currentTime = seconds;
  fireEvent.timeUpdate(audio);
};

describe("the look of it", () => {
  const css = readFileSync("src/v2/library/unsure.css", "utf8");
  const rules = (selector: string) => [...css.matchAll(/^(\S.*?) \{(.*)\}$/gm)].filter(([, names]) => names.split(", ").includes(selector)).map(([, , all]) => all).join(" ");

  it("does not go along when the words are copied", () => {
    for (const small of [".el-segment__again", ".el-segment__unclear", ".el-segment .el-visually-hidden:not(.el-segment__speaker)"]) expect(rules(small)).toMatch(/-webkit-user-select: none; user-select: none/);
  });

  it("leaves an unclear word its ground while it is played", () => {
    expect(rules(".el-segment__text .el-word--unsure")).toMatch(/background-image: /);
    expect(rules(".el-segment__text .el-word--unsure")).not.toMatch(/background: |background-color/);
  });
});

describe("what stays unclear in a saved recording", () => {
  beforeEach(() => {
    resetTauriMock();
    play.mockClear();
    applyLanguage("en", {});
    onTestFinished(() => applyLanguage("en", {}));
  });

  it("marks the word and never a whole line, which says it in small words", async () => {
    await open();
    expect([...line(0).querySelectorAll(".el-word--unsure")].map((w) => w.textContent)).toEqual(["proforma"]);
    expect(line(1).querySelector(".el-segment__text--unsure, .el-word--unsure")).toBeNull();
    expect(within(line(1)).getByText("Not heard clearly")).toBeVisible();
    expect(within(line(0)).queryByText("Not heard clearly")).toBeNull();
    expect(within(line(2)).queryByText("Not heard clearly")).toBeNull();
  });

  it("offers Listen again only where something is unclear and there is a sound", async () => {
    await open();
    expect([0, 1, 2].map((n) => !!again(n))).toEqual([true, true, false]);
  });

  it("offers no Listen again without the sound", async () => {
    await open(null);
    expect([0, 1, 2].map((n) => !!again(n))).toEqual([false, false, false]);
    expect(within(line(1)).getByText("Not heard clearly")).toBeVisible();
  });

  it("plays the line slower with the same voice, stops at its end and gives the speed back", async () => {
    const audio = await open();
    fireEvent.change(screen.getByLabelText("Playback speed"), { target: { value: "1.5" } });
    const before = audio.playbackRate;
    fireEvent.click(again(1)!);
    expect(audio.currentTime).toBeCloseTo(5);
    expect(audio.playbackRate).toBe(0.8);
    expect(audio.preservesPitch).toBe(true);
    expect(play).toHaveBeenCalledTimes(1);
    at(audio, 8.9);
    expect(audio.pause).not.toHaveBeenCalled();
    at(audio, 9.1);
    expect(audio.pause).toHaveBeenCalledTimes(1);
    expect(audio.playbackRate).toBe(before);
    // Played on from there, it does not stop again.
    at(audio, 9.6);
    expect(audio.pause).toHaveBeenCalledTimes(1);
  });

  it("does not stop what our user plays after it, nor slow it down", async () => {
    const audio = await open();
    fireEvent.click(again(0)!);
    fireEvent.click(within(line(2)).getByRole("button", { name: /^Play from/ }));
    expect(audio.playbackRate).toBe(1);
    at(audio, 10.5);
    expect(audio.pause).not.toHaveBeenCalled();
  });

  it("starts the line anew at a second press, still slower, and stops once", async () => {
    const audio = await open();
    fireEvent.click(again(0)!);
    at(audio, 2);
    fireEvent.click(again(0)!);
    expect(audio.currentTime).toBeCloseTo(1);
    expect(audio.playbackRate).toBe(0.8);
    at(audio, 4.2);
    expect(audio.pause).toHaveBeenCalledTimes(1);
    expect(audio.playbackRate).toBe(1);
  });

  it("a pause of our user gives the speed back too", async () => {
    const audio = await open();
    fireEvent.click(again(0)!);
    fireEvent.pause(audio);
    expect(audio.playbackRate).toBe(1);
    at(audio, 4.2);
    expect(audio.pause).not.toHaveBeenCalled();
  });

  it("speaks Urdu", async () => {
    applyLanguage("ur", urdu);
    await open();
    const words = document.querySelectorAll(".el-segment__again");
    expect([...words].map((w) => w.textContent)).toEqual(["دوبارہ سنیں", "دوبارہ سنیں"]);
    expect(document.body.textContent).toContain("صاف سنائی نہیں دیا");
  });
});
