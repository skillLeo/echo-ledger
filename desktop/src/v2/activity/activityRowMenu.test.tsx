// Activity's rows with one menu (ROW_MENU.md, flag row_menu_v2): a chevron under the time on rows that have a menu,
// and the chevron, a right-click and Shift+F10 open the same menu of the app's own (on a Mac too), kept in the window.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { callsOf, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeStatus } from "../../test/fixtures";
import { ActivityV2 } from "./ActivityV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const NOW = new Date(2026, 9, 28, 15, 0);
const ITEMS = [
  { id: "n2", kind: "transcript_ready", title: "Transcript ready", body: "Acme kickoff", session_id: "s1", read: false, at: new Date(2026, 9, 28, 9, 0).toISOString() },
  { id: "n1", kind: "device_paired", title: "Pixel 9 paired", body: "It can now record.", session_id: null, read: true, at: new Date(2026, 9, 27, 9, 0).toISOString() },
];
const setPlatform = (platform: string) => Object.defineProperty(navigator, "platform", { value: platform, configurable: true });
const row = (title: string) => screen.getByText(title).closest("li") as HTMLElement;
const words = () => [...screen.getByRole("menu").querySelectorAll('[role^="menuitem"]')].map((m) => m.querySelector(".el-menu__label")?.textContent);

async function show(rowMenu = true) {
  const props = { onOpenRecording: vi.fn(), onReview: vi.fn(), onFailed: vi.fn(), onItems: vi.fn(), say: vi.fn() };
  render(<div className="el-root"><ActivityV2 status={makeStatus()} rowMenu={rowMenu} {...props} /></div>);
  await act(flushAsync);
  return props;
}

describe("Activity's rows with one menu (row_menu_v2)", () => {
  beforeEach(() => {
    resetTauriMock();
    vi.useFakeTimers({ toFake: ["Date"], now: NOW });
    setPlatform("Win32");
    for (const [cmd, value] of [["pending_list", []], ["skipped_list", []], ["upload_list", []], ["library_list", []], ["recovered_sessions", []]] as const) respond(cmd, value);
    respond("activity_list", { data: ITEMS, unread_count: 1 });
    respond("activity_read", { unread_count: 0 });
  });
  afterEach(() => {
    vi.useRealTimers();
    setPlatform("");
  });

  it("a row with a menu has one chevron under its time; one with nothing to do has none", async () => {
    await show();
    const chevron = within(row("Transcript ready")).getByRole("button", { name: "More for Transcript ready" });
    expect(chevron).toHaveAttribute("aria-haspopup", "menu");
    expect(chevron.closest(".el-row__end")).not.toBeNull();
    expect(row("Pixel 9 paired").querySelector(".el-rec__chevron")).toBeNull();
  });

  it("the chevron opens the row's menu; a pick runs it; a second press closes it", async () => {
    const { onOpenRecording } = await show();
    const chevron = within(row("Transcript ready")).getByRole("button", { name: "More for Transcript ready" });
    fireEvent.click(chevron);
    expect(screen.getByRole("menu")).toHaveClass("el-menu--row");
    expect(words()).toEqual(["Open", "Mark as read"]);
    fireEvent.pointerDown(chevron);
    fireEvent.click(chevron);
    expect(screen.queryByRole("menu")).toBeNull();
    fireEvent.click(chevron);
    fireEvent.click(screen.getByRole("menuitem", { name: "Open" }));
    await act(flushAsync);
    expect(onOpenRecording).toHaveBeenCalledWith("s1");
  });

  it("on a Mac a right-click opens the app's own menu, never the system's, in the same words", async () => {
    setPlatform("MacIntel");
    respond("native_menu_popup", null);
    await show();
    fireEvent.contextMenu(row("Transcript ready"), { clientX: 20, clientY: 30 });
    expect(callsOf("native_menu_popup")).toHaveLength(0);
    expect(words()).toEqual(["Open", "Mark as read"]);
    // The row whose menu is open stays lit, and only it.
    expect(row("Transcript ready")).toHaveClass("el-row--menu-open");
    expect(document.querySelectorAll(".el-row--menu-open")).toHaveLength(1);
  });

  it("Shift+F10 on a row opens it under the chevron", async () => {
    await show();
    const hit = row("Transcript ready").querySelector(".el-row__hit") as HTMLElement;
    hit.focus();
    fireEvent.keyDown(hit, { key: "F10", shiftKey: true });
    expect(screen.getByRole("menu")).toHaveClass("el-menu--row");
    expect(within(row("Transcript ready")).getByRole("button", { name: "More for Transcript ready" })).toHaveAttribute("aria-expanded", "true");
  });

  it("without the flag: no chevron, the menu as before", async () => {
    await show(false);
    expect(row("Transcript ready").querySelector(".el-rec__chevron")).toBeNull();
    fireEvent.contextMenu(row("Transcript ready"), { clientX: 20, clientY: 30 });
    expect(screen.getByRole("menu")).not.toHaveClass("el-menu--row");
  });
});
