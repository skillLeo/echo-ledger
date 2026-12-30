// One press of Esc closes one thing, the uppermost. A window, a menu or the Find bar over an open recording closes and
// the recording stays, wherever the keyboard stands (in the window, or on nothing: the page's body has the key then);
// the next press goes back to the list. Behind an open window no key of the page acts.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { LibraryItem } from "../../lib/ipc";
import { flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeItem, makeTranscript } from "../../test/fixtures";
import { LibraryV2 } from "./LibraryV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const done = { final_status: "completed", final_transcript_id: "tr-1", live_available: false, preview: "Payment terms" };
const items: LibraryItem[] = ["Bilal Usmani", "Site visit", "Team call"].map((title, n) => makeItem(`r${n}`, { title, transcript: done, started_at: new Date(2026, 10, 17, 12 - n).toISOString() }));

/** The key as a browser sends it: from what it is pressed on up to the window, so the page hears it before the window. */
const press = async (on: Element, key: string, over: KeyboardEventInit = {}) => {
  const event = new KeyboardEvent("keydown", { key, bubbles: true, cancelable: true, ...over });
  await act(async () => {
    on.dispatchEvent(event);
    await flushAsync();
  });
  return event;
};
/** The keyboard on nothing: what had it went away. */
const onNothing = () => {
  (document.activeElement as HTMLElement | null)?.blur?.();
  expect(document.activeElement).toBe(document.body);
  return document.body;
};
const recordingOpen = () => !!document.querySelector(".el-page__meta");
const click = async (el: HTMLElement) => {
  fireEvent.click(el);
  await act(flushAsync);
};
const button = (name: string | RegExp) => screen.getByRole("button", { name });

async function list() {
  respond("library_list", items);
  respond("library_refresh", items);
  respond("bin_list", { data: [] });
  respond("session_detail", { playback_url: "https://ledger.example.com/a.m4a", recordings: [{ id: "r1", role: "primary", size_bytes: 4_404_019 }] });
  respond("transcript_detail", makeTranscript({ id: "tr-1" }));
  respond("transcript_revisions", []);
  render(<LibraryV2 />);
  await act(flushAsync);
}

async function recording() {
  await list();
  await click(button(/^Bilal Usmani/));
  expect(recordingOpen()).toBe(true);
}

beforeEach(() => {
  resetTauriMock();
  respond("unsure_markers", null);
  respond("transcript_views", { status: "none", available: [], model: null, made_at: null, error: null });
});

describe("Esc over an open recording", () => {
  const OVER: [string, () => Promise<void>, () => HTMLElement | null][] = [
    ["Share", () => click(button("Share")), () => screen.queryByRole("dialog", { name: /^Share/ })],
    ["Export's menu", () => click(within(screen.getByRole("toolbar", { name: "Share, copy and export" })).getByRole("button", { name: /^Export/ })), () => screen.queryByRole("menu")],
    ["Speakers", () => click(button("Speakers")), () => screen.queryByRole("dialog")],
    ["Rename", () => click(document.querySelector<HTMLElement>(".el-page__title button, button.el-page__title, h1 button")!), () => screen.queryByRole("dialog")],
  ];
  it.each(OVER)("%s closes alone, also with the keyboard on nothing; the next press goes back to the list", async (_name, open, shown) => {
    await recording();
    for (const inside of [true, false]) {
      await open();
      const box = shown()!;
      expect(box).not.toBeNull();
      const on = !inside ? onNothing() : box.contains(document.activeElement) ? document.activeElement! : box;
      await press(on, "Escape");
      expect(shown()).toBeNull();
      expect(recordingOpen()).toBe(true);
    }
    await press(onNothing(), "Escape");
    expect(recordingOpen()).toBe(false);
  });

  it("the Find bar closes first, from its buttons and with the keyboard on nothing", async () => {
    await recording();
    const bar = () => screen.queryByRole("search", { name: "Find in this transcript" });
    for (const where of [() => button("Close find"), onNothing]) {
      await click(button("Find"));
      expect(document.querySelector(".el-findbar")).not.toBeNull();
      await press(where(), "Escape");
      expect(document.querySelector(".el-findbar")).toBeNull();
      expect(recordingOpen()).toBe(true);
    }
    expect(bar()).toBeNull();
    await press(onNothing(), "Escape");
    expect(recordingOpen()).toBe(false);
  });

  it("nothing plays or opens behind a window: Space, the arrows and Find wait", async () => {
    await recording();
    const play = vi.spyOn(HTMLMediaElement.prototype, "play").mockResolvedValue(undefined);
    await click(button("Share"));
    const body = onNothing();
    for (const [key, over] of [[" ", {}], ["ArrowRight", {}], ["ArrowLeft", { shiftKey: true }], ["f", { metaKey: true }]] as const) {
      expect((await press(body, key, over)).defaultPrevented).toBe(false);
    }
    expect(play).not.toHaveBeenCalled();
    expect(document.querySelector(".el-findbar")).toBeNull();
    play.mockRestore();
  });
});

describe("the list behind an open window", () => {
  /** A window of another part of the app (the search, a question), drawn over the list. */
  const windowOver = () => {
    const el = document.createElement("div");
    el.innerHTML = '<div role="dialog" aria-modal="true"><button type="button">OK</button></div>';
    document.body.append(el);
    return el;
  };
  const row = () => document.querySelector<HTMLElement>("[data-row-id]")!;

  it("none of the list's keys act, from the row and with the keyboard on nothing", async () => {
    await list();
    const over = windowOver();
    const KEYS: [string, KeyboardEventInit][] = [["j", {}], ["k", {}], ["x", {}], ["f", {}], ["/", {}], [" ", {}], ["ArrowDown", {}], ["Delete", {}], ["a", { metaKey: true }], ["[", { metaKey: true }], ["f", { metaKey: true }], ["F2", {}]];
    for (const from of [() => { row().focus(); return row(); }, onNothing]) {
      for (const [key, init] of KEYS) {
        const at = from();
        expect((await press(at, key, init)).defaultPrevented, `${key} behind a window`).toBe(false);
        expect(document.activeElement).toBe(at);
      }
    }
    expect(screen.queryByTestId("filter-panel")).toBeNull();
    expect(screen.queryByText(/selected/)).toBeNull();
    over.remove();
    // The window gone, the same key acts again.
    row().focus();
    expect((await press(row(), "x")).defaultPrevented).toBe(true);
    expect(screen.getAllByText(/1 selected/).length).toBeGreaterThan(0);
  });

  it("Esc over picked recordings closes the window or the menu alone; they stay picked until the next press", async () => {
    await list();
    row().focus();
    await press(row(), "x");
    const picked = () => screen.queryAllByText(/1 selected/).length > 0;
    expect(picked()).toBe(true);
    const over = windowOver();
    await press(onNothing(), "Escape");
    expect(picked()).toBe(true);
    over.remove();
    await press(onNothing(), "Escape");
    expect(picked()).toBe(false);
  });
});
