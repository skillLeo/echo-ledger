// Settings › Appearance › Sidebar (contract 2.0.0-cg): the items in order with Move up, Move down and a switch each,
// Record, Settings and the account locked, Show names under icons in the compact rail's place, Customize on the
// sidebar and Reset to default (asked first); one PUT per change. Nothing while the person's own sidebar is off.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { AppearancePageV2 } from "./AppV2";
import { activateSidebar, resetSidebarForTests, setSidebarItems, sidebarNow } from "../../shell/sidebarStore";
import { answerConfirmForTests } from "../../../lib/confirm";
import { applyChange, type SidebarChange, type SidebarLayout } from "../../../lib/sidebar";
import { flushAsync, resetTauriMock, respondWith } from "../../../test/tauri";
import { sidebarAnswer } from "../../../test/sidebar";

vi.mock("@tauri-apps/api/core", async () => (await import("../../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../../test/tauri")).eventModule);

function server(start: SidebarLayout) {
  const s = { layout: start, puts: [] as SidebarChange[] };
  respondWith("account_call", (args) => {
    if (args.action === "sidebar_save") {
      s.puts.push(args.body as SidebarChange);
      s.layout = { ...applyChange(s.layout, args.body as SidebarChange), version: s.layout.version + 1 };
    }
    return { ok: true, status: 200, data: s.layout, code: null, message: null, accepts: [], errorCodes: null, errors: null, retryAfter: null, qr: null };
  });
  return s;
}
async function page(on = true) {
  setSidebarItems(["library", "projects", "live", "ask", "activity", "help"]);
  activateSidebar(on, "ledger.example.test|ayesha@example.test|w1");
  render(<AppearancePageV2 theme="system" onTheme={() => undefined} rail />);
  await act(flushAsync);
}
const list = () => within(screen.getByRole("list", { name: "Sidebar items" }));

beforeEach(() => {
  resetTauriMock();
  resetSidebarForTests();
  localStorage.clear();
});
afterEach(() => answerConfirmForTests(null));

describe("Settings › Appearance › Sidebar", () => {
  it("is not there while the person's own sidebar is off, and the compact rail's switch stays", async () => {
    server(sidebarAnswer());
    await page(false);
    expect(screen.queryByRole("list", { name: "Sidebar items" })).toBeNull();
    expect(screen.getByRole("switch", { name: "Compact rail (icons only)" })).toBeInTheDocument();
  });

  it("lists the items in order, Record first and Settings and the account last, locked, and Show names in the compact rail's place", async () => {
    server(sidebarAnswer({ hidden: ["help"], is_default: false }));
    await page();
    expect(list().getAllByRole("listitem").map((row) => row.getAttribute("aria-label"))).toEqual([
      "Library, shown, 1 of 6", "Projects, shown, 2 of 6", "Live, shown, 3 of 6", "Ask, shown, 4 of 6", "Activity, shown, 5 of 6", "Help, hidden, 6 of 6",
    ]);
    expect(screen.getAllByText("Always first")).toHaveLength(1);
    expect(screen.getAllByText("Always at the bottom")).toHaveLength(2);
    expect(screen.queryByRole("switch", { name: "Compact rail (icons only)" })).toBeNull();
    expect(screen.getByRole("switch", { name: "Show names under icons" })).toBeChecked();
  });

  it("sends one PUT for each change: a move, a switch, the names", async () => {
    const s = server(sidebarAnswer());
    await page();
    fireEvent.click(screen.getByRole("button", { name: "Move Ask up" }));
    await act(flushAsync);
    // Coach, not drawn on this computer, keeps its slot in the whole order.
    expect(s.puts).toEqual([{ order: ["record", "library", "projects", "ask", "coach", "live", "activity", "help", "settings", "account"] }]);
    expect(list().getAllByRole("listitem")[2]).toHaveAttribute("aria-label", "Ask, shown, 3 of 6");
    // Focus stays on the button pressed.
    expect(screen.getByRole("button", { name: "Move Ask up" })).toHaveFocus();
    fireEvent.click(screen.getByRole("switch", { name: "Show Help" }));
    await act(flushAsync);
    expect(s.puts[1]).toEqual({ hidden: ["help"] });
    fireEvent.click(screen.getByRole("switch", { name: "Show names under icons" }));
    await act(flushAsync);
    expect(s.puts[2]).toEqual({ names: false });
    expect(sidebarNow().layout).toMatchObject({ hidden: ["help"], names: false, version: 3 });
  });

  it("opens Customize mode on the sidebar, and resets to the default only once asked", async () => {
    const s = server(sidebarAnswer({ hidden: ["live"], is_default: false }));
    await page();
    fireEvent.click(screen.getByRole("button", { name: "Customize" }));
    expect(sidebarNow().customizing).toBe(true);
    answerConfirmForTests(() => false);
    fireEvent.click(screen.getByRole("button", { name: "Reset sidebar to default" }));
    await act(flushAsync);
    expect(s.puts).toEqual([]);
    answerConfirmForTests(() => true);
    fireEvent.click(screen.getByRole("button", { name: "Reset sidebar to default" }));
    await act(flushAsync);
    expect(s.puts).toEqual([{ reset: true }]);
    expect(screen.getByRole("button", { name: "Reset sidebar to default" })).toBeDisabled();
    expect(screen.getByText("The sidebar is as it comes.")).toBeInTheDocument();
  });
});
