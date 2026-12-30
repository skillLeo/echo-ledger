// The side panel over the page (a small window) and what its own rows open: a label's menu and the window New label are
// drawn in the panel, so it stays while they are open, and closes once a label is shown. Before, the press that opened
// them closed the panel, and they were gone before anybody saw them.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { useState } from "react";
import type { ListItem } from "../../lib/ipc";
import { flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { LibraryNav } from "../library/LibraryNav";
import type { LibraryScope } from "../library/scope";
import { Dialog } from "../components";
import { NavShell } from "./NavShell";
import type { Place } from "./NavRail";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const LISTS: ListItem[] = [
  { key: "clients", name: "Clients", color: "#26978f", icon: "user", position: 0, count: 2 },
  { key: "home", name: "Home", color: "#9159d6", icon: null, position: 1, count: 1 },
];
const setWidth = (width: number) => {
  Object.defineProperty(window, "innerWidth", { value: width, configurable: true, writable: true });
  window.dispatchEvent(new Event("resize"));
};

const shown = vi.fn<(scope: LibraryScope) => void>();
function App() {
  const [place, setPlace] = useState<Place | null>("library");
  const [asking, setAsking] = useState(false);
  return (
    <NavShell place={place} onPlace={(p) => setPlace(p)} onHome={() => setPlace(null)} panelFlyout layoutFor="server|me@x.com|w1"
      status={{ kind: "ready", text: "Ready to record" }} onSetupHealth={() => undefined}
      panels={{ library: <LibraryNav labelsV2 current="all" counts={null} labelCounts={{ clients: 2, home: 1 }} onScope={shown} onNewView={() => setAsking(true)}
        say={() => undefined} onLibraryChanged={() => undefined} /> }}>
      <p>The page</p>
      <Dialog open={asking} title="New view" onClose={() => setAsking(false)}><label>Name <input /></label></Dialog>
    </NavShell>
  );
}
const panel = () => screen.queryByTestId("nav-panel");
const inPanel = (name: string) => within(panel()!).getByRole("button", { name });
/** The panel's timer after a choice, and what the core answers. */
const settle = async () => {
  await act(() => new Promise((r) => setTimeout(r, 10)));
  await act(flushAsync);
};
const open = async () => {
  render(<App />);
  await settle();
  fireEvent.click(screen.getByRole("button", { name: "Show the Library panel" }));
  await settle();
};

describe("what the panel's rows open in a small window", () => {
  beforeEach(() => {
    resetTauriMock();
    window.localStorage.clear();
    respond("lists_get", LISTS);
    respond("list_create", { key: "vip", name: "VIP", color: "#e15f56", icon: null, position: 2, count: 0 });
    shown.mockClear();
    setWidth(860);
  });
  afterEach(() => {
    setWidth(1024);
    window.localStorage.clear();
  });

  it("New label opens its window and the panel waits under it; the label made is shown and the panel closes", async () => {
    await open();
    fireEvent.click(inPanel("New label"));
    await settle();
    const dialog = within(screen.getByRole("dialog", { name: "New label" }));
    // A press on one of the window's own buttons is not a choice in the panel.
    fireEvent.click(dialog.getByRole("button", { name: "Cancel" }));
    await settle();
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(panel()).not.toBeNull();
    fireEvent.click(inPanel("New label"));
    await settle();
    const again = within(screen.getByRole("dialog", { name: "New label" }));
    fireEvent.change(again.getByLabelText("Name"), { target: { value: "VIP" } });
    fireEvent.click(again.getByRole("button", { name: "Create" }));
    await settle();
    expect(shown).toHaveBeenLastCalledWith({ kind: "label", key: "vip" });
    expect(panel()).toBeNull();
  });

  it("a label's arrow opens its menu; Show recordings shows them and closes the panel", async () => {
    await open();
    const more = inPanel("More for Clients");
    expect(more).toHaveAttribute("aria-haspopup", "menu");
    fireEvent.click(more);
    await settle();
    expect(panel()).not.toBeNull();
    fireEvent.click(within(screen.getByRole("menu", { name: "Clients" })).getByRole("menuitem", { name: "Show recordings" }));
    await settle();
    expect(shown).toHaveBeenLastCalledWith({ kind: "label", key: "clients" });
    expect(panel()).toBeNull();
  });

  it("Esc closes the window or the menu alone, also with the keyboard on nothing; the next press closes the panel", async () => {
    await open();
    const esc = async (on: Element) => {
      act(() => { on.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", bubbles: true, cancelable: true })); });
      await settle();
    };
    const onNothing = () => {
      (document.activeElement as HTMLElement).blur();
      return document.body;
    };
    for (const [name, role] of [["New label", "dialog"], ["More for Clients", "menu"]] as const) {
      for (const where of [() => document.activeElement!, onNothing]) {
        fireEvent.click(inPanel(name));
        await settle();
        expect(screen.queryByRole(role)).not.toBeNull();
        await esc(where());
        expect(screen.queryByRole(role)).toBeNull();
        expect(panel()).not.toBeNull();
      }
    }
    await esc(onNothing());
    expect(panel()).toBeNull();
  });

  it("New view closes the panel, and its window on the page has the keyboard", async () => {
    await open();
    fireEvent.click(within(panel()!).getAllByRole("button", { name: "New view" })[0]);
    await settle();
    expect(panel()).toBeNull();
    const dialog = screen.getByRole("dialog", { name: "New view" });
    expect(document.activeElement).toBe(within(dialog).getByRole("textbox", { name: "Name" }));
  });
});
