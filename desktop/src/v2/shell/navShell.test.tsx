// The three levels (PLAN_NAV_3_LEVELS §2, §3, §6): the rail's places with their badges, dots and ⌘1…⌘6; the selected
// place pressed again starts it over; the panel hidden by ⊟ or ⌘\ and remembered per place; under 1100 px a flyout
// over the page, opened by its button and closed once something is chosen; Record's menu with call recording (REC-01:
// Home is not in it).
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { afterEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { useState } from "react";
import { FLYOUT_BELOW, NavShell, RAIL_FULL_FROM } from "./NavShell";
import { accountTip, railFit, type Place } from "./NavRail";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const setWidth = (width: number) => {
  Object.defineProperty(window, "innerWidth", { value: width, configurable: true, writable: true });
  window.dispatchEvent(new Event("resize"));
};

function App({ onPlace = vi.fn(), onHome = vi.fn(), toggleCalls = vi.fn(), avatar = true, tone, start = "library", coach = false, recording = false }: { onPlace?: ReturnType<typeof vi.fn>; onHome?: ReturnType<typeof vi.fn>; toggleCalls?: ReturnType<typeof vi.fn>;
  /** Coach is in the rail (Live Assist is on). */
  coach?: boolean;
  /** Something is recorded. */
  recording?: boolean;
  /** The place shown first (null: Home). */
  start?: Place | null;
  /** Without it, the account isn't read yet (no avatar). */
  avatar?: boolean;
  /** Activity's badge colour (UX-08): red when something failed. */
  tone?: "accent" | "danger"; }) {
  const [place, setPlace] = useState<Place | null>(start);
  const panel = (name: string) => <ul aria-label={`${name} views`}><li><button type="button">First {name} view</button></li><li><button type="button" aria-expanded={false}>A group</button></li></ul>;
  return (
    <NavShell place={place} onPlace={(p, again) => { onPlace(p, again); setPlace(p); }} onHome={() => { onHome(); setPlace(null); }} coach={coach} recording={recording}
      status={{ kind: "ready", text: "Ready to record" }} libraryCount={4} activityCount={2} activityTone={tone} liveDot liveDotWords="recording" setupAttention onSetupHealth={() => undefined}
      onHelp={() => undefined} onRecord={() => undefined} onUpload={() => undefined} callRecording={{ on: true, toggle: toggleCalls }} onSearch={() => undefined} searchKeys="⌘K"
      me={avatar ? { name: "Ayesha Khan", email: "ayesha@example.test", plan: null } : null} account={avatar ? [{ label: "Sign out", onPick: () => undefined }] : undefined}
      panels={{ library: panel("Library"), projects: panel("Projects"), live: panel("Live"), ask: panel("Ask"), activity: panel("Activity"), settings: panel("Settings") }}
      feet={{ library: <p>Synced just now</p> }} layoutFor="ledger.example.test|ayesha@example.test|w1">
      <p>The page</p>
    </NavShell>
  );
}
const rail = () => within(screen.getByRole("navigation", { name: "Main" }));
const panel = () => screen.queryByTestId("nav-panel");
/** ⊟ in the title row: what opens the panel in a small window. */
const panelButton = () => document.querySelector<HTMLElement>(".el-titlerow__toggle")!;

describe("the three levels", () => {
  afterEach(() => {
    setWidth(1024);
    window.localStorage.clear();
  });

  it("the rail: Record, the places with their badges and dots, and at its foot Help, Settings (with Setup's dot, DES-07) and the avatar (DES-01: no logo, no Search)", () => {
    setWidth(1440);
    render(<App />);
    const names = rail().getAllByRole("button").map((b) => b.getAttribute("aria-label") ?? b.textContent);
    expect(names).toEqual([
      "Record",
      "Library", "Projects", "Live, recording", "Ask", "Activity, 2",
      "Help", "Settings, needs setup", "Account, Ayesha Khan",
    ]);
    // ⌘1…⌘6 said on the places.
    expect(rail().getByRole("button", { name: "Library" })).toHaveAttribute("aria-keyshortcuts", "Meta+1 Control+1");
    expect(rail().getByRole("button", { name: "Settings, needs setup" })).toHaveAttribute("aria-keyshortcuts", "Meta+6 Control+6");
    expect(rail().getByRole("button", { name: "Settings, needs setup" }).querySelector(".el-rail__dot")).not.toBeNull();
    expect(rail().getByRole("button", { name: "Library" })).toHaveAttribute("aria-current", "page");
    // The panel beside the page: the place's name and its views.
    expect(within(panel()!).getByRole("heading", { name: "Library" })).toBeInTheDocument();
    expect(within(panel()!).getByText("Synced just now")).toBeInTheDocument();
  });

  it("a place goes back as it was left; the selected place pressed again starts it over; on Home no place is marked", () => {
    setWidth(1440);
    const onPlace = vi.fn();
    const { unmount } = render(<App onPlace={onPlace} />);
    fireEvent.click(rail().getByRole("button", { name: "Projects" }));
    expect(onPlace).toHaveBeenLastCalledWith("projects", false);
    fireEvent.click(rail().getByRole("button", { name: "Projects" }));
    expect(onPlace).toHaveBeenLastCalledWith("projects", true);
    unmount();
    render(<App start={null} />);
    expect(rail().queryAllByRole("button").filter((b) => b.getAttribute("aria-current") === "page")).toEqual([]);
    // Home has no panel.
    expect(panel()).toBeNull();
  });

  it("⌘1…⌘6 go to the places; ⌘ with the backslash key hides and shows the panel, remembered per place", () => {
    setWidth(1440);
    const onPlace = vi.fn();
    render(<App onPlace={onPlace} />);
    fireEvent.keyDown(window, { key: "4", metaKey: true });
    expect(onPlace).toHaveBeenLastCalledWith("ask", false);
    fireEvent.keyDown(window, { key: "1", ctrlKey: true });
    expect(onPlace).toHaveBeenLastCalledWith("library", false);
    fireEvent.keyDown(window, { key: "\\", metaKey: true });
    expect(panel()).toBeNull();
    expect(JSON.parse(window.localStorage.getItem("echoledger-nav-panels:ledger.example.test|ayesha@example.test|w1")!)).toEqual(["library"]);
    // Another place keeps its own: shown.
    fireEvent.click(rail().getByRole("button", { name: "Projects" }));
    expect(panel()).not.toBeNull();
    fireEvent.click(rail().getByRole("button", { name: "Library" }));
    expect(panel()).toBeNull();
    // Shown again from its button, or ⊟ hides it.
    fireEvent.click(screen.getByRole("button", { name: "Show the Library panel" }));
    expect(panel()).not.toBeNull();
    fireEvent.click(within(panel()!).getByRole("button", { name: "Hide panel" }));
    expect(panel()).toBeNull();
    // Never while typing.
    fireEvent.click(screen.getByRole("button", { name: "Show the Library panel" }));
    const field = document.createElement("input");
    document.body.appendChild(field);
    fireEvent.keyDown(field, { key: "\\", metaKey: true });
    fireEvent.keyDown(field, { key: "2", metaKey: true });
    expect(panel()).not.toBeNull();
    field.remove();
  });

  it("on an Urdu keyboard layout ⌘1…⌘6 and ⌘ with the backslash key answer by the key's place (D-221)", () => {
    setWidth(1440);
    const onPlace = vi.fn();
    render(<App onPlace={onPlace} />);
    fireEvent.keyDown(window, { key: "۴", code: "Digit4", metaKey: true });
    expect(onPlace).toHaveBeenLastCalledWith("ask", false);
    fireEvent.keyDown(window, { key: "۱", code: "Digit1", ctrlKey: true });
    expect(onPlace).toHaveBeenLastCalledWith("library", false);
    expect(panel()).not.toBeNull();
    fireEvent.keyDown(window, { key: "ژ", code: "Backslash", metaKey: true });
    expect(panel()).toBeNull();
  });

  it("under 1100 px a place pressed shows its page alone; the panel is a flyout from its button that closes once something is chosen, or on Esc", async () => {
    // The width is the token's: tokens.css --el-breakpoint-flyout.
    const tokens = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "..", "tokens.css"), "utf8");
    expect(tokens).toContain(`--el-breakpoint-flyout: ${FLYOUT_BELOW}px;`);
    setWidth(1024);
    const onPlace = vi.fn();
    render(<App onPlace={onPlace} />);
    expect(panel()).toBeNull();
    const library = rail().getByRole("button", { name: "Library" });
    // The selected place's icon starts it over (the way back); nothing lies over the page that was asked for.
    fireEvent.click(library);
    expect(onPlace).toHaveBeenLastCalledWith("library", true);
    expect(panel()).toBeNull();
    expect(library).not.toHaveAttribute("aria-expanded");
    // The panel's own button opens it; the place pressed while it is open shows the page again.
    expect(panelButton()).toHaveAttribute("aria-expanded", "false");
    fireEvent.click(panelButton());
    expect(panel()).toHaveClass("el-panel--flyout");
    expect(panelButton()).toHaveAttribute("aria-expanded", "true");
    fireEvent.click(library);
    expect(onPlace).toHaveBeenCalledTimes(2);
    expect(panel()).toBeNull();
    fireEvent.click(panelButton());
    // A fold stays open; a view chosen closes it.
    fireEvent.click(within(panel()!).getByRole("button", { name: "A group" }));
    expect(panel()).not.toBeNull();
    fireEvent.click(within(panel()!).getByRole("button", { name: "First Library view" }));
    await act(() => new Promise((r) => setTimeout(r, 10)));
    expect(panel()).toBeNull();
    // Another place: it goes there, and the flyout that was open is gone.
    fireEvent.click(panelButton());
    fireEvent.click(rail().getByRole("button", { name: "Projects" }));
    expect(onPlace).toHaveBeenLastCalledWith("projects", false);
    expect(panel()).toBeNull();
    fireEvent.click(panelButton());
    expect(panel()).toHaveClass("el-panel--flyout");
    fireEvent.keyDown(document.body, { key: "Escape" });
    expect(panel()).toBeNull();
  });

  it("in a narrow window Library shows the recordings, not its panel over their names; the title row's own button opens it", () => {
    setWidth(1024);
    const onPlace = vi.fn();
    render(<App onPlace={onPlace} />);
    const library = () => rail().getByRole("button", { name: "Library" });
    // From another place, and pressed again on it: the list alone.
    fireEvent.click(rail().getByRole("button", { name: "Projects" }));
    expect(panel()).toBeNull();
    fireEvent.click(library());
    expect(onPlace).toHaveBeenLastCalledWith("library", false);
    expect(panel()).toBeNull();
    fireEvent.click(library());
    expect(onPlace).toHaveBeenLastCalledWith("library", true);
    expect(panel()).toBeNull();
    // The panel's own button opens it, and one more press on Library takes it away again.
    fireEvent.click(screen.getByRole("button", { name: "Show the Library panel" }));
    expect(panel()).toHaveClass("el-panel--flyout");
    expect(panelButton()).toHaveAttribute("aria-expanded", "true");
    fireEvent.click(library());
    expect(panel()).toBeNull();
    // With room for both, the panel stands beside the list as before.
    act(() => setWidth(1280));
    expect(panel()).not.toBeNull();
    fireEvent.click(library());
    expect(panel()).not.toBeNull();
  });

  it("the flyout's focus: back to the button that opened it on Esc, a press outside or ⊟; to the page after a choice", async () => {
    setWidth(1024);
    render(<App />);
    const open = () => {
      panelButton().focus();
      fireEvent.click(panelButton());
      expect(panel()).not.toBeNull();
      // Focus moves into it.
      expect(panel()!.contains(document.activeElement)).toBe(true);
    };
    open();
    fireEvent.keyDown(document.body, { key: "Escape" });
    expect(panelButton()).toHaveFocus();
    open();
    fireEvent.pointerDown(screen.getByText("The page"));
    expect(panel()).toBeNull();
    expect(panelButton()).toHaveFocus();
    open();
    fireEvent.click(within(panel()!).getByRole("button", { name: "Close panel" }));
    expect(panelButton()).toHaveFocus();
    open();
    fireEvent.click(within(panel()!).getByRole("button", { name: "First Library view" }));
    await act(() => new Promise((r) => setTimeout(r, 20)));
    expect(document.activeElement).toBe(screen.getByRole("main"));
  });

  it("in a narrow window ⌘ with the backslash key opens the flyout from where focus is and Esc gives it back there", () => {
    setWidth(1024);
    render(<App />);
    // From the page.
    const page = document.createElement("button");
    page.textContent = "On the page";
    screen.getByRole("main").appendChild(page);
    page.focus();
    fireEvent.keyDown(page, { key: "\\", metaKey: true });
    expect(panel()).toHaveClass("el-panel--flyout");
    fireEvent.keyDown(document.body, { key: "Escape" });
    expect(panel()).toBeNull();
    expect(page).toHaveFocus();
    // From nowhere: the place's rail item takes it back; the key again closes it there.
    page.blur();
    fireEvent.keyDown(document.body, { key: "\\", metaKey: true });
    expect(panel()).not.toBeNull();
    fireEvent.keyDown(document.body, { key: "\\", metaKey: true });
    expect(panel()).toBeNull();
    expect(rail().getByRole("button", { name: "Library" })).toHaveFocus();
  });

  it("in a short window Help moves into the avatar's menu, Setup's dot stays on Settings; every place keeps its name under its icon (DES-01)", () => {
    setWidth(1440);
    Object.defineProperty(window, "innerHeight", { value: 600, configurable: true, writable: true });
    window.dispatchEvent(new Event("resize"));
    render(<App />);
    expect(600).toBeLessThan(RAIL_FULL_FROM);
    expect(document.querySelector(".el-shell")).toHaveClass("el-shell--short");
    // Setup's dot stays on Settings (DES-07: Setup & health is in Settings).
    for (const name of ["Library", "Activity, 2", "Settings, needs setup", "Account, Ayesha Khan"]) {
      expect(rail().getByRole("button", { name })).toBeInTheDocument();
    }
    expect(rail().queryByRole("button", { name: "Help" })).toBeNull();
    expect(rail().queryByRole("button", { name: /^Setup/ })).toBeNull();
    // Every label stays under its icon (no icons-only rail any more).
    for (const [name, label] of [["Library", "Library"], ["Projects", "Projects"], ["Live, recording", "Live"], ["Ask", "Ask"], ["Activity, 2", "Activity"], ["Settings, needs setup", "Settings"], ["Account, Ayesha Khan", "Account"]]) {
      expect(rail().getByRole("button", { name }).querySelector(".el-rail__label")!.textContent).toBe(label);
    }
    fireEvent.click(rail().getByRole("button", { name: "Account, Ayesha Khan" }));
    expect(within(screen.getByRole("menu", { name: "Account, Ayesha Khan" })).queryByRole("menuitem", { name: "Setup & health" })).toBeNull();
    expect(within(screen.getByRole("menu", { name: "Account, Ayesha Khan" })).getByRole("menuitem", { name: "Help" })).toBeInTheDocument();
    fireEvent.keyDown(screen.getByRole("menu", { name: "Account, Ayesha Khan" }), { key: "Escape" });
    // The panel's foot (the Library's Trash and sync line, the status) is the panel's, under its scrolling list.
    expect(within(panel()!).getByText("Synced just now").closest(".el-panel__foot")).not.toBeNull();
    Object.defineProperty(window, "innerHeight", { value: 900, configurable: true, writable: true });
    act(() => { window.dispatchEvent(new Event("resize")); });
    expect(document.querySelector(".el-shell")).not.toHaveClass("el-shell--short");
  });

  it("a high zoom (UX-07): only whole places in the rail, the rest in ⋯ More with Activity's badge and Live's dot; Settings and Account stay", () => {
    expect(railFit(5, 0, 56)).toEqual({ keep: 5, more: false });
    expect(railFit(5, 280, 56)).toEqual({ keep: 5, more: false });
    expect(railFit(5, 279.6, 56)).toEqual({ keep: 5, more: false });
    expect(railFit(5, 279, 56)).toEqual({ keep: 3, more: true });
    expect(railFit(5, 150, 56)).toEqual({ keep: 1, more: true });
    expect(railFit(5, 56, 56)).toEqual({ keep: 0, more: true });
    // Not even More fits whole: no More (never a cut one); the places go into the avatar's menu.
    expect(railFit(5, 40, 56)).toEqual({ keep: 0, more: false });
    setWidth(1440);
    Object.defineProperty(window, "innerHeight", { value: 370, configurable: true, writable: true });
    window.dispatchEvent(new Event("resize"));
    // The places' box has 150 px left above the foot; an item is 56 px: one place whole, then More.
    const box = vi.spyOn(Element.prototype, "getBoundingClientRect").mockImplementation(function (this: Element) {
      const height = this.classList.contains("el-rail__places") ? 150 : this.classList.contains("el-rail__item") ? 56 : 0;
      return { x: 0, y: 0, top: 0, left: 0, right: 72, bottom: height, width: 72, height, toJSON: () => ({}) } as DOMRect;
    });
    const onPlace = vi.fn();
    try {
      render(<App onPlace={onPlace} />);
      const names = rail().getAllByRole("button").map((b) => b.getAttribute("aria-label") ?? b.textContent);
      expect(names).toEqual(["Record", "Library", "More, Activity 2, Live recording", "Settings, needs setup", "Account, Ayesha Khan"]);
      const more = rail().getByRole("button", { name: /^More, / });
      expect(more.querySelector(".el-rail__label")!.textContent).toBe("More");
      expect(more.querySelector(".el-rail__count")).toHaveAttribute("data-count", "2");
      expect(more).not.toHaveAttribute("aria-current");
      fireEvent.click(more);
      const menu = screen.getByRole("menu", { name: "More places" });
      expect([...menu.querySelectorAll('[role^="menuitem"] .el-menu__label')].map((m) => m.textContent)).toEqual(["Projects", "Live", "Ask", "Activity"]);
      fireEvent.click(within(menu).getByRole("menuitem", { name: /^Activity/ }));
      expect(onPlace).toHaveBeenLastCalledWith("activity", false);
      // The page is one of More's places: More is the selected item, and its menu ticks it.
      expect(rail().getByRole("button", { name: /^More, / })).toHaveAttribute("aria-current", "page");
      // FIX-06: still one Tab stop (More, holding the page), and ↓ moves on from it without opening its menu.
      const stops = rail().getAllByRole("button").filter((b) => b.tabIndex === 0);
      expect(stops.map((b) => b.getAttribute("aria-label"))).toEqual(["More, Activity 2, Live recording"]);
      stops[0].focus();
      fireEvent.keyDown(stops[0], { key: "ArrowDown" });
      expect(rail().getByRole("button", { name: "Settings, needs setup" })).toHaveFocus();
      expect(screen.queryByRole("menu")).toBeNull();
      fireEvent.keyDown(document.activeElement!, { key: "ArrowUp" });
      expect(rail().getByRole("button", { name: /^More, / })).toHaveFocus();
      expect(screen.queryByRole("menu")).toBeNull();
      fireEvent.click(rail().getByRole("button", { name: /^More, / }));
      expect(within(screen.getByRole("menu", { name: "More places" })).getByRole("menuitemradio", { name: /^Activity/ })).toHaveAttribute("aria-checked", "true");
    } finally {
      box.mockRestore();
      Object.defineProperty(window, "innerHeight", { value: 900, configurable: true, writable: true });
      act(() => { window.dispatchEvent(new Event("resize")); });
    }
  });

  it("a high zoom: More's and the avatar's menus, with no whole room over or under their buttons, open beside the rail whole, clear of the Mac window buttons", () => {
    setWidth(1440);
    Object.defineProperty(window, "innerHeight", { value: 370, configurable: true, writable: true });
    window.dispatchEvent(new Event("resize"));
    const rect = (left: number, top: number, right: number, bottom: number) => ({ x: left, y: top, left, top, right, bottom, width: right - left, height: bottom - top, toJSON: () => ({}) }) as DOMRect;
    // One place and More in the rail (150 px for 56 px items); More at 160 and the avatar at 306, each as wide as the
    // rail; the window buttons' spot at the top left (a Mac window at 200%); More's menu 168 tall, the avatar's 300.
    const box = vi.spyOn(Element.prototype, "getBoundingClientRect").mockImplementation(function (this: Element) {
      if (this.classList.contains("el-rail__places")) return rect(0, 0, 72, 150);
      if (this.classList.contains("el-rail__item")) return rect(0, 0, 72, 56);
      if (this.classList.contains("el-rail__lights")) return rect(3, 8, 33, 18);
      if (this.classList.contains("el-menu-anchor")) return this.closest(".el-rail__me") ? rect(0, 306, 71, 362) : rect(0, 160, 71, 216);
      if (this.getAttribute("role") === "menu") {
        const [left, top] = [parseFloat((this as HTMLElement).style.left) || 0, parseFloat((this as HTMLElement).style.top) || 0];
        return rect(left, top, left + 224, top + (this.getAttribute("aria-label") === "More places" ? 168 : 300));
      }
      return rect(0, 0, 0, 0);
    });
    try {
      render(<App />);
      fireEvent.click(rail().getByRole("button", { name: /^More, / }));
      // 142 px under More and 130 over it below the spot: beside the rail, level with More, whole (no scrolling).
      const more = screen.getByRole("menu", { name: "More places" });
      expect([more.style.left, more.style.top, more.style.overflowY]).toEqual(["75px", "160px", ""]);
      fireEvent.keyDown(more, { key: "Escape" });
      fireEvent.click(rail().getByRole("button", { name: "Account, Ayesha Khan" }));
      // Its foot level with the avatar's (362 − 300), whole.
      const account = screen.getByRole("menu", { name: "Account, Ayesha Khan" });
      expect([account.style.left, account.style.top, account.style.overflowY]).toEqual(["75px", "62px", ""]);
    } finally {
      box.mockRestore();
      Object.defineProperty(window, "innerHeight", { value: 900, configurable: true, writable: true });
      act(() => { window.dispatchEvent(new Event("resize")); });
    }
  });

  it("a high zoom in the least window (UX-07): when not even More fits whole, the places go into the avatar's menu with Activity's badge on the avatar", () => {
    setWidth(1440);
    Object.defineProperty(window, "innerHeight", { value: 280, configurable: true, writable: true });
    window.dispatchEvent(new Event("resize"));
    // 40 px left above the foot; an item is 56 px: not one place, not More.
    const box = vi.spyOn(Element.prototype, "getBoundingClientRect").mockImplementation(function (this: Element) {
      const height = this.classList.contains("el-rail__places") ? 40 : this.classList.contains("el-rail__item") ? 56 : 0;
      return { x: 0, y: 0, top: 0, left: 0, right: 72, bottom: height, width: 72, height, toJSON: () => ({}) } as DOMRect;
    });
    const onPlace = vi.fn();
    try {
      render(<App onPlace={onPlace} />);
      const names = rail().getAllByRole("button").map((b) => b.getAttribute("aria-label") ?? b.textContent);
      // Its name says the places it holds (changed in review: it used to name only the account).
      expect(names).toEqual(["Record", "Settings, needs setup",
        "Account, Ayesha Khan, with Library, Projects, Live, Ask and Activity, Activity 2, Live recording"]);
      expect(screen.queryByTestId("rail-more")).toBeNull();
      const me = rail().getByRole("button", { name: /^Account, / });
      // And so does its tooltip.
      expect(accountTip(["library", "projects", "live", "ask", "activity"])).toBe("Library, Projects, Live, Ask and Activity; account, theme and settings");
      expect(accountTip([])).toBe("Account, theme and settings");
      expect(me.querySelector(".el-rail__count")).toHaveAttribute("data-count", "2");
      // The page (the Library) is one of them: the avatar is the selected item.
      expect(me).toHaveAttribute("aria-current", "page");
      // FIX-06: one Tab stop (the avatar, holding the page); ↑ moves on from it without opening its menu.
      expect(rail().getAllByRole("button").filter((b) => b.tabIndex === 0)).toEqual([me]);
      me.focus();
      fireEvent.keyDown(me, { key: "ArrowUp" });
      expect(rail().getByRole("button", { name: "Settings, needs setup" })).toHaveFocus();
      expect(screen.queryByRole("menu")).toBeNull();
      me.focus();
      fireEvent.click(me);
      const menu = screen.getByRole("menu", { name: "Account, Ayesha Khan" });
      // The places first, then (a hairline) Help (a short window), then the account's own.
      expect([...menu.querySelectorAll('[role^="menuitem"] .el-menu__label')].map((m) => m.textContent))
        .toEqual(["Library", "Projects", "Live", "Ask", "Activity", "Help", "Sign out"]);
      expect(within(menu).getByRole("menuitemradio", { name: /^Library/ })).toHaveAttribute("aria-checked", "true");
      fireEvent.click(within(menu).getByRole("menuitemradio", { name: /^Activity/ }));
      expect(onPlace).toHaveBeenLastCalledWith("activity", false);
    } finally {
      box.mockRestore();
      Object.defineProperty(window, "innerHeight", { value: 900, configurable: true, writable: true });
      act(() => { window.dispatchEvent(new Event("resize")); });
    }
  });

  it("Activity's red goes with its badge into More and onto the avatar: the red tone, and \"something failed\" in its name", () => {
    setWidth(1440);
    const rects = (places: number) => vi.spyOn(Element.prototype, "getBoundingClientRect").mockImplementation(function (this: Element) {
      const height = this.classList.contains("el-rail__places") ? places : this.classList.contains("el-rail__item") ? 56 : 0;
      return { x: 0, y: 0, top: 0, left: 0, right: 72, bottom: height, width: 72, height, toJSON: () => ({}) } as DOMRect;
    });
    // More holds Activity (one place whole, then More).
    Object.defineProperty(window, "innerHeight", { value: 370, configurable: true, writable: true });
    window.dispatchEvent(new Event("resize"));
    let box = rects(150);
    try {
      const { unmount } = render(<App tone="danger" />);
      const more = rail().getByRole("button", { name: /^More, / });
      expect(more).toHaveAccessibleName("More, Activity 2, something failed, Live recording");
      expect(more.querySelector(".el-rail__count")).toHaveClass("el-rail__count--danger");
      unmount();
      // Not red when nothing failed.
      const { unmount: again } = render(<App tone="accent" />);
      expect(rail().getByRole("button", { name: /^More, / })).toHaveAccessibleName("More, Activity 2, Live recording");
      expect(rail().getByRole("button", { name: /^More, / }).querySelector(".el-rail__count")).not.toHaveClass("el-rail__count--danger");
      again();
    } finally {
      box.mockRestore();
    }
    // Not even More fits: the avatar holds Activity.
    Object.defineProperty(window, "innerHeight", { value: 280, configurable: true, writable: true });
    window.dispatchEvent(new Event("resize"));
    box = rects(40);
    try {
      render(<App tone="danger" />);
      const me = rail().getByRole("button", { name: /^Account, / });
      expect(me).toHaveAccessibleName("Account, Ayesha Khan, with Library, Projects, Live, Ask and Activity, Activity 2, something failed, Live recording");
      expect(me.querySelector(".el-rail__count")).toHaveClass("el-rail__count--danger");
      expect(accountTip(["activity"], true)).toBe("Activity; account, theme and settings, something failed");
    } finally {
      box.mockRestore();
      Object.defineProperty(window, "innerHeight", { value: 900, configurable: true, writable: true });
      act(() => { window.dispatchEvent(new Event("resize")); });
    }
  });

  it("a high zoom in the least window before the account is read (no avatar yet): no cut More; the places wait for the avatar", () => {
    setWidth(1440);
    Object.defineProperty(window, "innerHeight", { value: 280, configurable: true, writable: true });
    window.dispatchEvent(new Event("resize"));
    const box = vi.spyOn(Element.prototype, "getBoundingClientRect").mockImplementation(function (this: Element) {
      const height = this.classList.contains("el-rail__places") ? 40 : this.classList.contains("el-rail__item") ? 56 : 0;
      return { x: 0, y: 0, top: 0, left: 0, right: 72, bottom: height, width: 72, height, toJSON: () => ({}) } as DOMRect;
    });
    try {
      render(<App avatar={false} />);
      expect(screen.queryByTestId("rail-more")).toBeNull();
      const names = rail().getAllByRole("button").map((b) => b.getAttribute("aria-label") ?? b.textContent);
      expect(names).toEqual(["Record", "Settings, needs setup"]);
    } finally {
      box.mockRestore();
      Object.defineProperty(window, "innerHeight", { value: 900, configurable: true, writable: true });
      act(() => { window.dispatchEvent(new Event("resize")); });
    }
  });

  it("FIX-06: the rail is one Tab stop (the page's own item); ↑ ↓ Home End go through it, and never open a menu there", () => {
    setWidth(1440);
    render(<App />);
    const buttons = () => rail().getAllByRole("button");
    const stops = () => buttons().filter((b) => b.tabIndex === 0).map((b) => b.getAttribute("aria-label") ?? b.textContent);
    // One stop: the page's own (the Library).
    expect(stops()).toEqual(["Library"]);
    const library = rail().getByRole("button", { name: "Library" });
    library.focus();
    fireEvent.keyDown(library, { key: "ArrowDown" });
    expect(rail().getByRole("button", { name: "Projects" })).toHaveFocus();
    expect(stops()).toEqual(["Projects"]);
    fireEvent.keyDown(document.activeElement!, { key: "End" });
    const account = rail().getByRole("button", { name: /^Account, / });
    expect(account).toHaveFocus();
    // Past the end: it stays, and the avatar's menu (a menu's button opens on ↓ or ↑) stays shut.
    fireEvent.keyDown(account, { key: "ArrowDown" });
    expect(account).toHaveFocus();
    expect(screen.queryByRole("menu")).toBeNull();
    fireEvent.keyDown(account, { key: "ArrowUp" });
    expect(rail().getByRole("button", { name: "Settings, needs setup" })).toHaveFocus();
    expect(screen.queryByRole("menu")).toBeNull();
    fireEvent.keyDown(document.activeElement!, { key: "Home" });
    expect(rail().getByRole("button", { name: "Record" })).toHaveFocus();
    // Record opens a menu: ↓ goes on to the Library, its menu stays shut (Enter or Space opens it).
    const record = rail().getByRole("button", { name: "Record" });
    fireEvent.keyDown(record, { key: "ArrowDown" });
    expect(screen.queryByRole("menu")).toBeNull();
    expect(rail().getByRole("button", { name: "Library" })).toHaveFocus();
    fireEvent.keyDown(document.activeElement!, { key: "ArrowUp" });
    expect(record).toHaveFocus();
    expect(stops()).toEqual(["Record"]);
    // A key with a modifier is the window's (⌘↓ and the like), not the rail's.
    fireEvent.keyDown(record, { key: "ArrowDown", metaKey: true });
    expect(record).toHaveFocus();
    // The page changes while the keyboard is elsewhere (⌘2, or a click that doesn't focus, as on a Mac): the stop is the
    // page's own item again, not the one last gone to.
    act(() => (document.activeElement as HTMLElement).blur());
    fireEvent.keyDown(window, { key: "2", metaKey: true });
    fireEvent.click(rail().getByRole("button", { name: "Projects" }));
    act(() => (document.activeElement as HTMLElement).blur());
    expect(stops()).toEqual(["Projects"]);
  });

  it("Record's menu (REC-01): Record now, Import audio files, the Auto-record tick on or off; no Home", () => {
    setWidth(1440);
    const toggleCalls = vi.fn();
    render(<App toggleCalls={toggleCalls} />);
    fireEvent.click(rail().getByRole("button", { name: "Record" }));
    const menu = within(screen.getByRole("menu", { name: "Record" }));
    expect([...screen.getByRole("menu", { name: "Record" }).querySelectorAll('[role^="menuitem"] .el-menu__label')].map((m) => m.textContent)).toEqual(
      ["Record Now", "Import Audio Files…", "Auto-record Calls & Meetings"]);
    expect(menu.getByRole("menuitemcheckbox", { name: "Auto-record Calls & Meetings" })).toHaveAttribute("aria-checked", "true");
    fireEvent.click(menu.getByRole("menuitemcheckbox", { name: "Auto-record Calls & Meetings" }));
    expect(toggleCalls).toHaveBeenCalled();
  });

  it("PR-H01: with Coach in the rail, Record's menu has Start with Live Assist, which opens Coach; not while recording", () => {
    setWidth(1440);
    const onPlace = vi.fn();
    const { unmount } = render(<App coach onPlace={onPlace} />);
    fireEvent.click(rail().getByRole("button", { name: "Record" }));
    const menu = screen.getByRole("menu", { name: "Record" });
    expect([...menu.querySelectorAll('[role^="menuitem"] .el-menu__label')].map((m) => m.textContent)).toEqual(
      ["Record Now", "Start with Live Assist", "Import Audio Files…", "Auto-record Calls & Meetings"]);
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Start with Live Assist" }));
    expect(onPlace).toHaveBeenCalledWith("coach", false);
    unmount();
    // Without Live Assist: not offered.
    const without = render(<App />);
    fireEvent.click(rail().getByRole("button", { name: "Record" }));
    expect(within(screen.getByRole("menu", { name: "Record" })).queryByRole("menuitem", { name: "Start with Live Assist" })).toBeNull();
    without.unmount();
    // While something records: Record's menu is the recording's.
    render(<App coach recording />);
    fireEvent.click(rail().getByRole("button", { name: /^Recording/ }));
    expect(screen.getByRole("menu")).toBeInTheDocument();
    expect(screen.queryByRole("menuitem", { name: "Start with Live Assist" })).toBeNull();
  });
});
