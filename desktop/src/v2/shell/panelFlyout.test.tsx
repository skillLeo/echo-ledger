// UX-02 (PLAN_V2_1_POLISH, flag v21_panel_flyout): the panel can always be opened. From 1200 px it is docked; from 760
// to 1199 px it is hidden, and a pin docks it (remembered for small windows). Opened below 900 px it is a flyout over
// the page, with a scrim, closing on Esc, a press outside or a choice (here, at 860 px); from 900 px it opens beside the
// page instead (panelRoom.test.tsx). Collapsed is 0 px wide: the toggle sits at the start of the
// page header. ⌃⌘S and ⌘\ (Ctrl+\) toggle it.
import { afterEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { useContext, useEffect, useState, type ReactNode } from "react";
import { DOCK_FROM, NavShell } from "./NavShell";
import { PanelShownContext, PanelToggle, type Place } from "./NavRail";
import { SelectionBar } from "../components/SelectionBar";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const setWidth = (width: number) => {
  Object.defineProperty(window, "innerWidth", { value: width, configurable: true, writable: true });
  window.dispatchEvent(new Event("resize"));
};

function App({ flag = true, layoutFor = "server|me@x.com|w1", page }: { flag?: boolean; layoutFor?: string | null; page?: ReactNode }) {
  const [place, setPlace] = useState<Place | null>("library");
  const panel = (name: string) => <ul aria-label={`${name} views`}><li><button type="button">First {name} view</button></li><li><button type="button">Second {name} view</button></li></ul>;
  return (
    <NavShell place={place} onPlace={(p) => setPlace(p)} onHome={() => setPlace(null)} panelFlyout={flag} layoutFor={layoutFor}
      status={{ kind: "ready", text: "Ready to record" }} onSetupHealth={() => undefined}
      panels={{ library: panel("Library"), projects: panel("Projects"), live: panel("Live"), ask: panel("Ask"), activity: panel("Activity"), settings: panel("Settings") }}>
      <header className="el-page__head"><PanelToggle /><h1 className="el-title-l">The page</h1></header>
      {page}
    </NavShell>
  );
}
const panel = () => screen.queryByTestId("nav-panel");

/** A recording open on the page, closed by Esc from a document listener added before the flyout's (as LibraryV2's is). */
function OpenRecording() {
  const [open, setOpen] = useState(true);
  useEffect(() => {
    const on = (e: KeyboardEvent) => {
      if (open && e.key === "Escape" && !e.defaultPrevented) {
        e.preventDefault();
        setOpen(false);
      }
    };
    document.addEventListener("keydown", on);
    return () => document.removeEventListener("keydown", on);
  }, [open]);
  return open ? <p>The recording is open</p> : <p>The list</p>;
}
/** A selection on the page: the real selection bar, which leaves selection mode on Esc. */
function Selecting() {
  const [on, setOn] = useState(true);
  return on ? <SelectionBar label="Selected recordings" count={2} allSelected={false} onToggleAll={() => undefined} onExit={() => setOn(false)} actions={[]} main={[]} />
    : <p>No selection</p>;
}
const toggle = () => screen.queryByRole("button", { name: /^Show the .* panel$/ });
/** What a page knows of the panel: whether it stands beside it (Settings shows its groups itself while it does not). */
function Beside() {
  const panel = useContext(PanelShownContext);
  return <p>{panel === "over" ? "The panel lies over me" : panel ? "The panel is beside me" : "I stand alone"}</p>;
}

describe("the panel can always be opened (UX-02)", () => {
  afterEach(() => {
    setWidth(860);
    window.localStorage.clear();
  });

  it("docks from 1200 px; below it is hidden, with the toggle at the start of the title row (UX-20)", () => {
    expect(DOCK_FROM).toBe(1200);
    setWidth(1199);
    render(<App />);
    expect(panel()).toBeNull();
    const row = screen.getByTestId("title-row");
    expect(within(row).getByRole("button", { name: "Show the Library panel" })).toBe(row.querySelector("button"));
    act(() => setWidth(1200));
    expect(panel()).not.toBeNull();
    expect(panel()).not.toHaveClass("el-panel--flyout");
    expect(toggle()).toBeNull();
  });

  const rail = (name: string) => within(screen.getByRole("navigation", { name: "Main" })).getByRole("button", { name });

  it.each([[1024, "beside the page"], [860, "over the page"]])("at %i every panel item is two clicks away (%s): the toggle, then the item", (width) => {
    setWidth(width);
    render(<App />);
    fireEvent.click(toggle()!);
    expect(panel()!.classList.contains("el-panel--flyout")).toBe(width < 900);
    expect(within(panel()!).getByRole("button", { name: "Second Library view" })).toBeVisible();
  });

  it("with room for both, a place pressed in the rail opens its panel beside the page too", () => {
    setWidth(1024);
    render(<App />);
    fireEvent.click(rail("Projects"));
    expect(within(panel()!).getByRole("button", { name: "Second Projects view" })).toBeInTheDocument();
    expect(rail("Projects")).toHaveAttribute("aria-expanded", "true");
  });

  // Over the page it covered half of what was just asked for, after every press.
  it("without that room a place pressed shows its whole page: no panel over it, also when one was open or the place is pressed again", () => {
    setWidth(860);
    render(<App page={<Beside />} />);
    fireEvent.click(rail("Projects"));
    expect(panel()).toBeNull();
    expect(screen.getByText("I stand alone")).toBeInTheDocument();
    fireEvent.click(rail("Projects"));
    expect(panel()).toBeNull();
    // The rail does not open it, so it does not say that it could.
    expect(rail("Projects")).not.toHaveAttribute("aria-expanded");
    fireEvent.click(toggle()!);
    expect(within(panel()!).getByRole("button", { name: "Second Projects view" })).toBeInTheDocument();
    fireEvent.click(rail("Ask"));
    expect(panel()).toBeNull();
    expect(screen.getByRole("main").hasAttribute("inert")).toBe(false);
  });

  it("a page is told whether the panel stands beside it or lies over it", () => {
    setWidth(860);
    render(<App page={<Beside />} />);
    expect(screen.getByText("I stand alone")).toBeInTheDocument();
    fireEvent.click(toggle()!);
    expect(panel()).toHaveClass("el-panel--flyout");
    expect(screen.getByText("The panel lies over me")).toBeInTheDocument();
    act(() => setWidth(1200));
    expect(panel()).not.toHaveClass("el-panel--flyout");
    expect(screen.getByText("The panel is beside me")).toBeInTheDocument();
  });

  it("the flyout has a scrim; a press on it, Esc or a choice closes it", async () => {
    setWidth(860);
    render(<App />);
    fireEvent.click(toggle()!);
    const scrim = screen.getByTestId("panel-scrim");
    fireEvent.pointerDown(scrim);
    expect(panel()).toBeNull();
    expect(screen.queryByTestId("panel-scrim")).toBeNull();
    fireEvent.click(toggle()!);
    fireEvent.keyDown(document, { key: "Escape" });
    expect(panel()).toBeNull();
    fireEvent.click(toggle()!);
    fireEvent.click(within(panel()!).getByRole("button", { name: "First Library view" }));
    await act(() => new Promise((r) => setTimeout(r, 10)));
    expect(panel()).toBeNull();
  });

  it("a pin docks it in a small window, remembered for small windows; unpinned it is a flyout again", () => {
    setWidth(860);
    const { unmount } = render(<App />);
    fireEvent.click(toggle()!);
    // The button says what a press does: the plain pin to pin, the slashed pin to unpin; not a pressed state.
    const pinButton = within(panel()!).getByRole("button", { name: "Pin the panel" });
    expect(pinButton.querySelector('svg path[d="m2 2 20 20"]')).toBeNull();
    expect(pinButton).not.toHaveAttribute("aria-pressed");
    fireEvent.click(pinButton);
    expect(panel()).not.toHaveClass("el-panel--flyout");
    expect(screen.queryByTestId("panel-scrim")).toBeNull();
    unmount();
    render(<App />);
    expect(panel()).not.toBeNull();
    expect(panel()).not.toHaveClass("el-panel--flyout");
    const unpin = within(panel()!).getByRole("button", { name: "Unpin the panel" });
    expect(unpin.querySelector('svg path[d="m2 2 20 20"]')).not.toBeNull();
    expect(unpin).not.toHaveAttribute("aria-pressed");
    fireEvent.click(unpin);
    expect(panel()).toBeNull();
    expect(toggle()).not.toBeNull();
  });

  it("collapsed is 0 px wide: no column is left, and the toggle in the page header brings it back", () => {
    setWidth(1440);
    const { container } = render(<App />);
    fireEvent.click(within(panel()!).getByRole("button", { name: "Hide panel" }));
    expect(panel()).toBeNull();
    expect(container.querySelector(".el-panel-show")).toBeNull();
    fireEvent.click(toggle()!);
    expect(panel()).not.toBeNull();
    expect(panel()).not.toHaveClass("el-panel--flyout");
  });

  it("⌃⌘S and ⌘\\ toggle it", () => {
    setWidth(1440);
    render(<App />);
    fireEvent.keyDown(window, { key: "s", metaKey: true, ctrlKey: true });
    expect(panel()).toBeNull();
    fireEvent.keyDown(window, { key: "s", metaKey: true, ctrlKey: true });
    expect(panel()).not.toBeNull();
    fireEvent.keyDown(window, { key: "\\", metaKey: true });
    expect(panel()).toBeNull();
  });

  it("Esc closes the flyout only: an open recording and a selection behind the scrim stay as they were", () => {
    setWidth(860);
    render(<App page={<><OpenRecording /><Selecting /></>} />);
    fireEvent.click(toggle()!);
    // From inside the flyout (focus moves into it when it opens).
    expect(panel()!.contains(document.activeElement)).toBe(true);
    fireEvent.keyDown(document.activeElement!, { key: "Escape" });
    expect(panel()).toBeNull();
    expect(screen.getByText("The recording is open")).toBeInTheDocument();
    expect(screen.getByRole("toolbar", { name: "Selected recordings" })).toBeInTheDocument();
    // From outside it (the rail): the same.
    fireEvent.click(toggle()!);
    const rail = within(screen.getByRole("navigation", { name: "Main" })).getByRole("button", { name: "Projects" });
    rail.focus();
    fireEvent.keyDown(rail, { key: "Escape" });
    expect(panel()).toBeNull();
    expect(screen.getByText("The recording is open")).toBeInTheDocument();
    expect(screen.getByRole("toolbar", { name: "Selected recordings" })).toBeInTheDocument();
    // With the flyout closed, Esc is the page's again.
    fireEvent.keyDown(document.body, { key: "Escape" });
    expect(screen.getByText("The list")).toBeInTheDocument();
  });

  it("while the flyout is up the page is inert (the rail is not), and focus goes back to the toggle that opened it", () => {
    setWidth(860);
    render(<App />);
    const main = screen.getByRole("main");
    const opener = toggle()!;
    opener.focus();
    fireEvent.click(opener);
    expect(main.hasAttribute("inert")).toBe(true);
    expect(screen.getByRole("navigation", { name: "Main" }).closest("[inert]")).toBeNull();
    // The toggle stays, saying the flyout is open, so focus has somewhere to go back to.
    expect(opener.isConnected).toBe(true);
    expect(opener).toHaveAttribute("aria-expanded", "true");
    fireEvent.keyDown(document.activeElement!, { key: "Escape" });
    expect(main.hasAttribute("inert")).toBe(false);
    expect(opener).toHaveAttribute("aria-expanded", "false");
    expect(document.activeElement).toBe(opener);
    // Closed from its own ⊟ or by a press on the scrim: back to the toggle too.
    fireEvent.click(opener);
    fireEvent.click(within(panel()!).getByRole("button", { name: "Close panel" }));
    expect(document.activeElement).toBe(opener);
    fireEvent.click(opener);
    fireEvent.pointerDown(screen.getByTestId("panel-scrim"));
    expect(document.activeElement).toBe(opener);
  });

  it("focus never falls to the page's body: hiding or unpinning moves it to the header toggle, showing moves it into the panel", () => {
    setWidth(1440);
    render(<App />);
    fireEvent.click(within(panel()!).getByRole("button", { name: "Hide panel" }));
    expect(document.activeElement).toBe(toggle());
    fireEvent.click(toggle()!);
    expect(panel()!.contains(document.activeElement)).toBe(true);
    act(() => setWidth(860));
    fireEvent.click(toggle()!);
    fireEvent.click(within(panel()!).getByRole("button", { name: "Pin the panel" }));
    expect(panel()!.contains(document.activeElement)).toBe(true);
    fireEvent.click(within(panel()!).getByRole("button", { name: "Unpin the panel" }));
    expect(panel()).toBeNull();
    expect(document.activeElement).toBe(toggle());
  });

  it("the panels' layout and the pin are each account's own on this computer", () => {
    setWidth(1440);
    const { unmount } = render(<App layoutFor="server|a@x.com|w1" />);
    fireEvent.click(within(panel()!).getByRole("button", { name: "Hide panel" }));
    unmount();
    const other = render(<App layoutFor="server|b@x.com|w1" />);
    expect(panel()).not.toBeNull();
    other.unmount();
    const again = render(<App layoutFor="server|a@x.com|w1" />);
    expect(panel()).toBeNull();
    again.unmount();
    // The pin too.
    setWidth(860);
    const pinA = render(<App layoutFor="server|a@x.com|w1" />);
    fireEvent.click(toggle()!);
    fireEvent.click(within(panel()!).getByRole("button", { name: "Pin the panel" }));
    pinA.unmount();
    const pinB = render(<App layoutFor="server|b@x.com|w1" />);
    expect(panel()).toBeNull();
    pinB.unmount();
    render(<App layoutFor="server|a@x.com|w1" />);
    expect(panel()).not.toBeNull();
    expect(panel()).not.toHaveClass("el-panel--flyout");
  });

  it("the layout an earlier version kept for the whole computer is removed at the first start, and no account gets it", () => {
    setWidth(1440);
    window.localStorage.setItem("echoledger-nav-panels", JSON.stringify(["library"]));
    window.localStorage.setItem("echoledger-nav-pinned-small", "1");
    window.localStorage.setItem("echoledger-my-views-account", JSON.stringify({ server: "server", signIn: "s1", account: "server|a@x.com|w1", accounts: ["server|a@x.com|w1"] }));
    const a = render(<App layoutFor="server|a@x.com|w1" />);
    // The defaults: the panel shown, not pinned; the old copies gone, none given to the account.
    expect(panel()).not.toBeNull();
    expect(window.localStorage.getItem("echoledger-nav-panels")).toBeNull();
    expect(window.localStorage.getItem("echoledger-nav-pinned-small")).toBeNull();
    expect(window.localStorage.getItem("echoledger-nav-panels:server|a@x.com|w1")).toBeNull();
    expect(window.localStorage.getItem("echoledger-nav-pinned-small:server|a@x.com|w1")).toBeNull();
    a.unmount();
    act(() => setWidth(860));
    render(<App layoutFor="server|a@x.com|w1" />);
    expect(panel()).toBeNull();
  });

  it("two accounts in turn, each starting again: the defaults for both until each sets its own, which then stays", () => {
    setWidth(1440);
    window.localStorage.setItem("echoledger-nav-panels", JSON.stringify(["library"]));
    const start = (who: string) => render(<App layoutFor={`server|${who}@x.com|w1`} />);
    let run = start("a");
    expect(panel()).not.toBeNull();
    run.unmount();
    run = start("b");
    expect(panel()).not.toBeNull();
    run.unmount();
    run = start("a");
    expect(panel()).not.toBeNull();
    // A hides it: A's from now on, B's untouched.
    fireEvent.click(within(panel()!).getByRole("button", { name: "Hide panel" }));
    run.unmount();
    run = start("b");
    expect(panel()).not.toBeNull();
    run.unmount();
    run = start("a");
    expect(panel()).toBeNull();
    run.unmount();
    run = start("b");
    expect(panel()).not.toBeNull();
  });

  it("while the account isn't known the layout changes in memory only: nothing is written, nothing old is read", () => {
    setWidth(1440);
    window.localStorage.setItem("echoledger-nav-panels", JSON.stringify(["projects"]));
    const writes = vi.spyOn(Storage.prototype, "setItem");
    const { rerender } = render(<App layoutFor={null} />);
    fireEvent.click(within(panel()!).getByRole("button", { name: "Hide panel" }));
    expect(panel()).toBeNull();
    act(() => setWidth(860));
    fireEvent.click(toggle()!);
    fireEvent.click(within(panel()!).getByRole("button", { name: "Pin the panel" }));
    expect(writes).not.toHaveBeenCalled();
    writes.mockRestore();
    expect(window.localStorage.getItem("echoledger-nav-panels")).toBe(JSON.stringify(["projects"]));
    // Once known, the account's own (here none yet: the defaults).
    rerender(<App layoutFor="server|a@x.com|w1" />);
    expect(panel()).toBeNull();
    act(() => setWidth(1440));
    expect(panel()).not.toBeNull();
  });

  it("a flyout left open while the window was wide does not open again by itself when it narrows", () => {
    setWidth(860);
    render(<App />);
    fireEvent.click(toggle()!);
    expect(panel()).toHaveClass("el-panel--flyout");
    act(() => setWidth(1300));
    expect(panel()).not.toHaveClass("el-panel--flyout");
    act(() => setWidth(860));
    expect(panel()).toBeNull();
    expect(screen.queryByTestId("panel-scrim")).toBeNull();
  });

  it("the slide-in belongs to the flag: the shell says when it is on", () => {
    setWidth(860);
    const on = render(<App />);
    expect(on.container.querySelector(".el-shell")).toHaveClass("el-shell--flyouts");
    on.unmount();
    const off = render(<App flag={false} />);
    expect(off.container.querySelector(".el-shell")).not.toHaveClass("el-shell--flyouts");
  });

  it("without the flag the window is as before: docked from 1100 px, no toggle in the page header (the title row's ⊟ shows it)", () => {
    setWidth(1150);
    render(<App flag={false} />);
    expect(panel()).not.toBeNull();
    fireEvent.click(within(panel()!).getByRole("button", { name: "Hide panel" }));
    const header = screen.getByRole("heading", { name: "The page" }).parentElement!;
    expect(within(header).queryByRole("button")).toBeNull();
    expect(within(screen.getByTestId("title-row")).getByRole("button", { name: "Show the Library panel" })).toBeInTheDocument();
  });
});
