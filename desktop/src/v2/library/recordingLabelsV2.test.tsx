// A recording page's label chips with labels_v2 (LABELS.md 2): each in its label's own colour and with its icon, as its
// row shows it, not the colour the recording last carried. Without the flag the chips keep the recording's colours.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { LibraryItem, ListItem } from "../../lib/ipc";
import { flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeItem, makeTranscript } from "../../test/fixtures";
import { labelIcon } from "../labels/labelIcons";
import { LibraryV2 } from "./LibraryV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const done = { final_status: "completed", final_transcript_id: "tr-1", live_available: false, preview: "Scope" };
const ITEM: LibraryItem = makeItem("kick", {
  title: "Kick-off: Contoso website", started_at: new Date(2026, 11, 22, 15, 30).toISOString(), transcript: done,
  // The recording still carries the colour the label had when it was put on: grey.
  labels: ["Kick-off"], label_colors: { "Kick-off": "#8e8a80" },
});
const LISTS: ListItem[] = [{ key: "kick-off", name: "Kick-off", color: "#26978f", icon: "users", position: 0, count: 1 }];

async function open(labelsV2: boolean) {
  respond("library_list", [ITEM]);
  respond("library_refresh", [ITEM]);
  respond("bin_list", { data: [] });
  respond("lists_get", LISTS);
  respond("session_detail", { playback_url: "https://ledger.example.com/a.m4a", recordings: [] });
  respond("transcript_detail", makeTranscript({ id: "tr-1" }));
  render(<LibraryV2 labelsV2={labelsV2} />);
  await act(flushAsync);
  fireEvent.click(screen.getByRole("button", { name: /^Kick-off: Contoso website/ }));
  await act(flushAsync);
  return within(screen.getByRole("list", { name: "Labels" })).getByText("Kick-off").closest(".el-label-chip")!;
}

describe("a recording page's label chips", () => {
  beforeEach(() => {
    resetTauriMock();
    respond("unsure_markers", null);
    respond("transcript_views", { status: "none", available: [], model: null, made_at: null, error: null });
  });

  it("with labels_v2 take the label's own colour and icon, as its row does", async () => {
    const chip = await open(true);
    expect(chip).toHaveClass("el-label--teal");
    expect(chip).not.toHaveClass("el-label--grey");
    // Its icon in place of the dot where the app draws it (the Tabler set is drawn in a later step); the dot otherwise.
    expect(chip.querySelector(".el-label-chip__icon") !== null).toBe(labelIcon("users") !== null);
    expect(chip.querySelector(".el-label-dot") !== null).toBe(labelIcon("users") === null);
  });

  it("without the flag keep the colour the recording carries, as before", async () => {
    const chip = await open(false);
    expect(chip).toHaveClass("el-label--grey");
    expect(chip.querySelector(".el-label-chip__icon")).toBeNull();
  });
});
