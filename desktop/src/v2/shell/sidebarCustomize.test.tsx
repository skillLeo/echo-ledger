// The person's own sidebar (contract 2.0.0-cg, sidebar_custom): the rail in their order, hidden items in More (with
// Activity's count), Customize mode from a right-click (Alt+↑ ↓, Space, a drag, Done, Esc, Undo, Reset), the locked
// items, the New dot, one PUT per change, a change made offline sent when back, and another device's change read.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { useState } from "react";
import { NavShell } from "./NavShell";
import type { Place } from "./NavRail";
import { resetSidebarForTests, sidebarNow, SIDEBAR_KEPT, SIDEBAR_QUEUE } from "./sidebarStore";
import { shiftOf } from "./SidebarCustomize";
import { answerConfirmForTests } from "../../lib/confirm";
import { applyChange, type SidebarChange, type SidebarLayout } from "../../lib/sidebar";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respondWith } from "../../test/tauri";
import { sidebarAnswer } from "../../test/sidebar";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const ACCOUNT = "ledger.example.test|ayesha@example.test|w1";

/** The server: GET answers `layout`; each PUT changes it (version + 1) and answers it, unless `offline`. */
function server(start: SidebarLayout) {
  const s = { layout: start, offline: false, puts: [] as SidebarChange[] };
  respondWith("account_call", (args) => {
    if (s.offline) return Promise.reject("The server can't be reached.");
    if (args.action === "sidebar_save") {
      const change = args.body as SidebarChange;
      s.puts.push(change);
      s.layout = { ...applyChange(s.layout, change), version: s.layout.version + 1 };
    }
    return { ok: true, status: 200, data: s.layout, code: null, message: null, accepts: [], errorCodes: null, errors: null, retryAfter: null, qr: null };
  });
  return s;
}

function App({ on = true, start = "library" as Place | null, panel = false }: { on?: boolean; start?: Place | null;
  /** The Library has its panel (a flyout from the rail in a narrow window). */
  panel?: boolean; }) {
  const [place, setPlace] = useState<Place | null>(start);
  return (
    <NavShell place={place} onPlace={(p) => setPlace(p)} onHome={() => setPlace(null)} status={{ kind: "ready", text: "Ready to record" }} activityCount={3}
      onHelp={() => undefined} onRecord={() => undefined} onSearch={() => undefined} searchKeys="⌘K" sidebarCustom={on}
      me={{ name: "Ayesha Khan", email: "ayesha@example.test", plan: null }} account={[{ label: "Sign out", onPick: () => undefined }]}
      panels={panel ? { library: <ul aria-label="Library views"><li><button type="button">All recordings</button></li></ul> } : {}} layoutFor={ACCOUNT}>
      <p>The page</p>
    </NavShell>
  );
}
const rail = () => within(screen.getByRole("navigation", { name: "Main" }));
const names = () => rail().getAllByRole("button").map((b) => b.getAttribute("aria-label") ?? b.textContent);
async function shown(app = <App />) {
  render(app);
  await act(flushAsync);
}
async function customize() {
  fireEvent.contextMenu(rail().getByRole("button", { name: "Library" }), { clientX: 30, clientY: 200 });
  fireEvent.click(await screen.findByRole("menuitem", { name: "Customize sidebar…" }));
  await act(flushAsync);
}

beforeEach(() => {
  resetTauriMock();
  resetSidebarForTests();
  window.localStorage.clear();
  Object.defineProperty(window, "innerWidth", { value: 1440, configurable: true, writable: true });
});
afterEach(() => answerConfirmForTests(null));

describe("the person's own sidebar", () => {
  it("leaves the rail as it was while the flag is off, and asks the server nothing", async () => {
    server(sidebarAnswer({ order: ["record", "ask", "library", "settings", "account"] }));
    await shown(<App on={false} />);
    expect(names()).toEqual(["Record", "Library", "Projects", "Live", "Ask", "Activity, 3", "Help", "Settings", "Account, Ayesha Khan"]);
    expect(callsOf("account_call")).toEqual([]);
  });

  it("draws the person's order, Help among the items, and the hidden ones in More, which carries Activity's count", async () => {
    server(sidebarAnswer({ order: ["record", "ask", "library", "projects", "live", "activity", "help", "settings", "account"], hidden: ["activity", "projects"], is_default: false }));
    await shown();
    expect(names()).toEqual(["Record", "Ask", "Library", "Live", "Help", "More, Activity 3", "Settings", "Account, Ayesha Khan"]);
    fireEvent.click(rail().getByRole("button", { name: "More, Activity 3" }));
    const more = await screen.findByRole("menu", { name: "More places" });
    expect(within(more).getAllByRole("menuitem").map((i) => i.textContent)).toEqual([expect.stringContaining("Projects"), expect.stringContaining("Activity")]);
    // Hidden, never lost: its page still opens from More.
    fireEvent.click(within(more).getByRole("menuitem", { name: /Activity/ }));
    expect(rail().getByRole("button", { name: "More, Activity 3" })).toHaveAttribute("aria-current", "page");
  });

  it("shows icons only when the person turned names off, and View › Compact rail turns them back on with one PUT", async () => {
    const s = server(sidebarAnswer({ names: false, is_default: false }));
    await shown();
    expect(screen.getByRole("navigation", { name: "Main" })).toHaveClass("el-rail--compact");
    const { runAction } = await import("../actions/registry");
    await act(async () => { runAction("view.compactRail", { platform: "macos" }); await flushAsync(); });
    expect(s.puts).toEqual([{ names: true }]);
    expect(screen.getByRole("navigation", { name: "Main" })).not.toHaveClass("el-rail--compact");
  });
});

describe("Customize mode", () => {
  it("opens from a right-click on the rail, says each item's state and place, and locks Record, Settings and the account", async () => {
    server(sidebarAnswer({ hidden: ["help"], is_default: false }));
    await shown();
    await customize();
    const edit = within(screen.getByTestId("sidebar-edit"));
    expect(edit.getAllByRole("button").map((b) => b.getAttribute("aria-label"))).toEqual([
      "Library, shown, 1 of 6", "Projects, shown, 2 of 6", "Live, shown, 3 of 6", "Ask, shown, 4 of 6", "Activity, shown, 5 of 6", "Help, hidden, 6 of 6",
    ]);
    expect(rail().getByRole("button", { name: /^Record, always first$/ })).toBeInTheDocument();
    expect(rail().getByRole("button", { name: "Settings, always at the bottom" })).toBeInTheDocument();
    expect(rail().getByRole("button", { name: /Account, Ayesha Khan, always at the bottom/ })).toBeInTheDocument();
    expect(screen.getByRole("toolbar", { name: "Customize sidebar" })).toBeInTheDocument();
  });

  it("opens from the rail's menu while the Library's flyout is open in a narrow window", async () => {
    server(sidebarAnswer());
    Object.defineProperty(window, "innerWidth", { value: 1024, configurable: true, writable: true });
    await shown(<App panel />);
    // Its own button: a press on Library shows the list of recordings alone.
    fireEvent.click(screen.getByRole("button", { name: "Show the Library panel" }));
    expect(screen.getByRole("list", { name: "Library views" })).toBeInTheDocument();
    fireEvent.contextMenu(rail().getByRole("button", { name: "Library" }), { clientX: 30, clientY: 200 });
    const item = await screen.findByRole("menuitem", { name: "Customize sidebar…" });
    // A press in the menu is not a press outside the flyout: the menu stays until its item is chosen.
    fireEvent.pointerDown(item);
    await act(flushAsync);
    fireEvent.click(screen.getByRole("menuitem", { name: "Customize sidebar…" }));
    await act(flushAsync);
    expect(screen.getByRole("toolbar", { name: "Customize sidebar" })).toBeInTheDocument();
  });

  it("moves with Alt+↑ ↓, hides with Space, and saves once at Done; Undo puts the layout from before back with one PUT", async () => {
    const s = server(sidebarAnswer());
    await shown();
    await customize();
    const edit = () => within(screen.getByTestId("sidebar-edit"));
    const ask = edit().getByRole("button", { name: /^Ask, shown/ });
    ask.focus();
    fireEvent.keyDown(ask, { key: "ArrowUp", altKey: true });
    fireEvent.keyDown(edit().getByRole("button", { name: /^Ask, shown/ }), { key: "ArrowUp", altKey: true });
    expect(edit().getByRole("button", { name: "Ask, shown, 2 of 6" })).toHaveFocus();
    fireEvent.keyDown(edit().getByRole("button", { name: /^Live, shown/ }), { key: " " });
    expect(edit().getByRole("button", { name: "Live, hidden, 4 of 6" })).toBeInTheDocument();
    expect(s.puts).toEqual([]);
    fireEvent.click(screen.getByRole("button", { name: "Done" }));
    await act(flushAsync);
    // Coach, which this computer doesn't draw (no Live Assist), keeps its slot in the whole order.
    expect(s.puts).toEqual([{ order: ["record", "library", "ask", "projects", "coach", "live", "activity", "help", "settings", "account"], hidden: ["live"] }]);
    expect(screen.queryByTestId("sidebar-edit")).toBeNull();
    expect(names()).toEqual(["Record", "Library", "Ask", "Projects", "Activity, 3", "Help", "More", "Settings", "Account, Ayesha Khan"]);
    // Undo, for 6 seconds.
    fireEvent.click(screen.getByRole("button", { name: "Undo" }));
    await act(flushAsync);
    expect(s.puts[1]).toEqual({ order: sidebarAnswer().order, hidden: [] });
    expect(names()).toEqual(["Record", "Library", "Projects", "Live", "Ask", "Activity, 3", "Help", "Settings", "Account, Ayesha Khan"]);
  });

  it("uses Move up and Move down on the selected item, and saves when Esc is pressed or the page is pressed", async () => {
    const s = server(sidebarAnswer());
    await shown();
    await customize();
    expect(screen.getByRole("button", { name: "Move up" })).toBeDisabled();
    fireEvent.click(within(screen.getByTestId("sidebar-edit")).getByRole("button", { name: /^Library, shown/ }));
    expect(screen.getByRole("button", { name: "Move Library up" })).toBeDisabled();
    fireEvent.click(screen.getByRole("button", { name: "Move Library down" }));
    fireEvent.keyDown(document, { key: "Escape" });
    await act(flushAsync);
    expect(s.puts).toEqual([{ order: ["record", "projects", "library", "live", "coach", "ask", "activity", "help", "settings", "account"], hidden: [] }]);
    // Nothing changed: Done sends nothing.
    await customize();
    fireEvent.pointerDown(screen.getByText("The page"));
    await act(flushAsync);
    expect(screen.queryByTestId("sidebar-edit")).toBeNull();
    expect(s.puts).toHaveLength(1);
  });

  it("drags an item to where the line shows, the others making room", async () => {
    const s = server(sidebarAnswer());
    await shown();
    await customize();
    // jsdom lays nothing out: each item 56 px tall, one under the other.
    const rect = vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(function (this: HTMLElement) {
      const items = [...document.querySelectorAll("[data-entry]")];
      const at = Math.max(0, items.indexOf(this));
      return { top: at * 56, height: 56, bottom: at * 56 + 56, left: 0, right: 72, width: 72, x: 0, y: at * 56, toJSON: () => ({}) } as DOMRect;
    });
    const library = within(screen.getByTestId("sidebar-edit")).getByRole("button", { name: /^Library, shown/ });
    fireEvent.pointerDown(library, { button: 0, pointerId: 1, clientY: 28 });
    fireEvent.pointerMove(library, { pointerId: 1, clientY: 158 });
    expect(screen.getByTestId("sidebar-drop")).toHaveStyle({ insetBlockStart: "112px" });
    fireEvent.pointerUp(library, { pointerId: 1, clientY: 158 });
    rect.mockRestore();
    fireEvent.click(screen.getByRole("button", { name: "Done" }));
    await act(flushAsync);
    expect(s.puts[0].order).toEqual(["record", "projects", "live", "library", "coach", "ask", "activity", "help", "settings", "account"]);
    // While dragging from 0 to 2, the next two items move up one place and the rest stay.
    expect([0, 1, 2, 3].map((j) => shiftOf(j, 0, 2, 56))).toEqual([-56, -56, 0, 0]);
  });

  it("asks before Reset, then sends reset and shows the original order", async () => {
    const s = server(sidebarAnswer({ order: ["record", "ask", "library", "projects", "live", "coach", "activity", "help", "settings", "account"], hidden: ["help"], is_default: false }));
    await shown();
    await customize();
    const asked: string[] = [];
    answerConfirmForTests((q) => { asked.push(q.title); return false; });
    fireEvent.click(screen.getByRole("button", { name: "Reset" }));
    await act(flushAsync);
    expect(asked).toEqual(["Put the sidebar back to the original order and show all items?"]);
    expect(s.puts).toEqual([]);
    answerConfirmForTests(() => true);
    fireEvent.click(screen.getByRole("button", { name: "Reset" }));
    await act(flushAsync);
    expect(s.puts).toEqual([{ reset: true }]);
    expect(within(screen.getByTestId("sidebar-edit")).getAllByRole("button").map((b) => b.getAttribute("aria-label"))[0]).toBe("Library, shown, 1 of 6");
  });
});

describe("keeping it", () => {
  it("marks a new item with a dot once and tells the server when it is opened", async () => {
    const s = server(sidebarAnswer({ new: ["ask"], seen: ["record", "library"] }));
    await shown();
    expect(rail().getByRole("button", { name: "Ask, new" }).querySelector("[data-testid='rail-new']")).not.toBeNull();
    fireEvent.click(rail().getByRole("button", { name: "Ask, new" }));
    await act(flushAsync);
    expect(s.puts).toEqual([{ seen: ["ask"] }]);
    expect(rail().getByRole("button", { name: "Ask" })).toBeInTheDocument();
  });

  it("keeps a change made offline, shows it at once, and sends it when the server can be reached", async () => {
    const s = server(sidebarAnswer());
    await shown();
    s.offline = true;
    await customize();
    fireEvent.keyDown(within(screen.getByTestId("sidebar-edit")).getByRole("button", { name: /^Help, shown/ }), { key: " " });
    fireEvent.click(screen.getByRole("button", { name: "Done" }));
    await act(flushAsync);
    expect(names()).toContain("More");
    expect(sidebarNow().queued).toBe(1);
    expect(JSON.parse(localStorage.getItem(`${SIDEBAR_QUEUE}:${ACCOUNT}`)!)).toEqual([{ order: sidebarAnswer().order, hidden: ["help"] }]);
    s.offline = false;
    await act(async () => { window.dispatchEvent(new Event("online")); await flushAsync(); });
    expect(s.puts).toEqual([{ order: sidebarAnswer().order, hidden: ["help"] }]);
    expect(sidebarNow().queued).toBe(0);
    expect(JSON.parse(localStorage.getItem(`${SIDEBAR_KEPT}:${ACCOUNT}`)!)).toMatchObject({ hidden: ["help"], version: 1 });
  });

  it("reads the layout again when another device changed it, and draws the rail as before once the flag goes off", async () => {
    const s = server(sidebarAnswer());
    await shown();
    s.layout = sidebarAnswer({ order: ["record", "activity", "library", "projects", "live", "coach", "ask", "help", "settings", "account"], version: 4, is_default: false });
    await act(async () => { await emitEvent("sidebar:changed", { version: 4 }); await flushAsync(); });
    expect(names().slice(0, 3)).toEqual(["Record", "Activity, 3", "Library"]);
    await act(async () => { await emitEvent("sidebar:changed", null); await flushAsync(); });
    expect(names().slice(0, 3)).toEqual(["Record", "Library", "Projects"]);
  });

  it("starts from the layout kept on this computer, before the server answers", async () => {
    localStorage.setItem(`${SIDEBAR_KEPT}:${ACCOUNT}`, JSON.stringify(sidebarAnswer({ order: ["record", "ask", "library", "projects", "live", "coach", "activity", "help", "settings", "account"], version: 2 })));
    respondWith("account_call", () => new Promise(() => undefined));
    render(<App />);
    await act(flushAsync);
    expect(names().slice(0, 3)).toEqual(["Record", "Ask", "Library"]);
  });
});
