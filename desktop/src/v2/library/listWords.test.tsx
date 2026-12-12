// LIST-07, the desktop list: the screens mark is a camera with "1 screen moment" / "3 screen moments" as its tooltip
// and its words, and an imported file's name is in the recording's Details (its title is the automatic one).
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { LibraryItem } from "../../lib/ipc";
import { flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeItem, makeTranscript } from "../../test/fixtures";
import { FSI, PDI, resetLanguageForTests, setLanguage } from "../../i18n";
import { ScreensMark } from "./screens";
import { LibraryV2 } from "./LibraryV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

/** The camera's body, so the mark is told from the monitor it was. */
const CAMERA = 'path[d^="M14.5 4h-5L7 7H4"]';

describe("the screens mark", () => {
  afterEach(() => resetLanguageForTests());

  it.each([[1, "1 screen moment"], [3, "3 screen moments"]])("%i: a camera, the count and \"%s\" as its tooltip and words", (count, words) => {
    const { container } = render(<ScreensMark count={count} />);
    const mark = container.querySelector(".el-screens-mark") as HTMLElement;
    expect(mark).toHaveAttribute("title", words);
    expect(mark.querySelector(CAMERA)).not.toBeNull();
    expect(mark.querySelector("rect")).toBeNull();
    expect(within(mark).getByText(String(count))).toHaveAttribute("aria-hidden", "true");
    expect(within(mark).getByText(words)).toHaveClass("el-visually-hidden");
  });

  it("says it in Urdu", async () => {
    await setLanguage("ur", { root: false });
    const { container } = render(<ScreensMark count={1} />);
    expect(container.querySelector(".el-screens-mark")).toHaveAttribute("title", `${FSI}1${PDI} اسکرین کا لمحہ`);
    render(<ScreensMark count={3} />);
    expect(screen.getByText(`${FSI}3${PDI} اسکرین کے لمحات`)).toHaveClass("el-visually-hidden");
  });

  it("is not drawn without screens", () => {
    const { container } = render(<ScreensMark count={0} />);
    expect(container.querySelector(".el-screens-mark")).toBeNull();
  });
});

describe("an imported file's Details", () => {
  const imported: LibraryItem = makeItem("s1", {
    title: "Report for tomorrow's meeting", title_auto: true, title_source: "auto", file_name: "WhatsApp Video 2026-12-02 at 12.07.41 (1)",
    transcript: { final_status: "completed", final_transcript_id: "tr-1", live_available: false, preview: "Kal subah das baje meeting hai" },
  });

  beforeEach(() => {
    resetTauriMock();
    respond("library_list", [imported, makeItem("s2", { title: "Groceries" })]);
    respond("library_refresh", [imported, makeItem("s2", { title: "Groceries" })]);
    respond("session_detail", { playback_url: "https://ledger.example.com/a.m4a", speaker_names: {}, markers: [] });
    respond("transcript_detail", makeTranscript({ id: "tr-1" }));
    respond("shares_of", { data: [] });
    Object.assign(HTMLMediaElement.prototype, { play: vi.fn(() => Promise.resolve()), pause: vi.fn() });
  });

  const details = async (id: string) => {
    render(<LibraryV2 openRequest={{ id, seq: 1 }} />);
    await act(flushAsync);
    await act(flushAsync);
    fireEvent.click(screen.getByRole("tab", { name: "Details" }));
    return document.querySelector(".el-details") as HTMLElement;
  };

  it("shows the file's name, with the automatic title on the page", async () => {
    const dl = await details("s1");
    expect(within(dl).getByText("File name").nextElementSibling?.textContent).toBe("WhatsApp Video 2026-12-02 at 12.07.41 (1)");
    expect(screen.getByRole("heading", { name: "Report for tomorrow's meeting" })).toBeInTheDocument();
  });

  it("has no file name row for a recording that was not imported", async () => {
    const dl = await details("s2");
    expect(within(dl).queryByText("File name")).toBeNull();
  });
});
