// The panel and the page side by side when the window has room for both (v21_panel_flyout). From 900 to 1199 px the
// panel is hidden at first, and once opened it pushes the page as a pinned one does, never lying over it: at 945 pt the
// Settings list covered the page's start and cut its words. Below 900 px it is a real overlay, raised above a page that
// is dimmed, in dark too.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { afterEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { useState } from "react";
import { DOCK_FROM, NavShell, PUSH_FROM } from "./NavShell";
import { PanelToggle, type Place } from "./NavRail";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const here = dirname(fileURLToPath(import.meta.url));
const css = readFileSync(join(here, "..", "styles", "v2.css"), "utf8");

const setWidth = (width: number) => {
  Object.defineProperty(window, "innerWidth", { value: width, configurable: true, writable: true });
  window.dispatchEvent(new Event("resize"));
};

function App() {
  const [place, setPlace] = useState<Place | null>("settings");
  const panel = (name: string) => <ul aria-label={`${name} groups`}><li><button type="button">First {name} group</button></li><li><button type="button">Second {name} group</button></li></ul>;
  return (
    <NavShell place={place} onPlace={(p) => setPlace(p)} onHome={() => setPlace(null)} panelFlyout layoutFor="server|me@x.com|w1"
      status={{ kind: "ready", text: "Ready to record" }} onSetupHealth={() => undefined}
      panels={{ library: panel("Library"), projects: panel("Projects"), live: panel("Live"), ask: panel("Ask"), activity: panel("Activity"), settings: panel("Settings") }}>
      <header className="el-page__head"><PanelToggle /><h1 className="el-title-l">Privacy &amp; data</h1></header>
      <p>One ZIP with every recording&apos;s audio</p>
    </NavShell>
  );
}
const panel = () => screen.queryByTestId("nav-panel");
const toggle = () => screen.queryByRole("button", { name: /^Show the .* panel$/ });
const rail = (name: string) => within(screen.getByRole("navigation", { name: "Main" })).getByRole("button", { name });
/** Beside the page: in the shell's grid, the page pushed over, nothing dimmed or inert. */
const besideThePage = () => {
  expect(panel()).not.toBeNull();
  expect(panel()).not.toHaveClass("el-panel--flyout");
  expect(screen.queryByTestId("panel-scrim")).toBeNull();
  expect(screen.getByRole("main")).not.toHaveAttribute("inert");
};
/** The block of v2.css for exactly this selector list. */
const rule = (selector: string) => {
  const at = css.indexOf(`\n${selector} {`);
  expect(at, `${selector} in v2.css`).toBeGreaterThan(-1);
  return css.slice(at, css.indexOf("}", at));
};

describe("the panel beside the page when the window has room for both", () => {
  afterEach(() => {
    window.localStorage.clear();
  });

  it("from 900 px, opened, it pushes the page as a pinned one does, and stays there while you choose", async () => {
    expect(PUSH_FROM).toBe(900);
    expect(PUSH_FROM).toBeLessThan(DOCK_FROM);
    setWidth(945);
    render(<App />);
    // Hidden at first, as in any window under 1200 px.
    expect(panel()).toBeNull();
    fireEvent.click(toggle()!);
    besideThePage();
    expect(panel()!.contains(document.activeElement)).toBe(true);
    // A choice, a press on the page and Esc all leave it where it is, as a pinned one.
    fireEvent.click(within(panel()!).getByRole("button", { name: "Second Settings group" }));
    fireEvent.pointerDown(screen.getByText("One ZIP with every recording's audio"));
    fireEvent.keyDown(document.body, { key: "Escape" });
    await act(() => new Promise((r) => setTimeout(r, 10)));
    besideThePage();
    // Its ⊟ hides it (no column left), focus on the title row's toggle; that brings it back, focus in it.
    fireEvent.click(within(panel()!).getByRole("button", { name: "Hide panel" }));
    expect(panel()).toBeNull();
    expect(document.activeElement).toBe(toggle());
    fireEvent.click(toggle()!);
    besideThePage();
    expect(panel()!.contains(document.activeElement)).toBe(true);
  });

  it("a place in the rail opens its own panel beside the page; ⌘\\ hides and shows it", () => {
    setWidth(1024);
    render(<App />);
    fireEvent.click(rail("Projects"));
    besideThePage();
    expect(within(panel()!).getByRole("list", { name: "Projects groups" })).toBeInTheDocument();
    expect(rail("Projects")).toHaveAttribute("aria-expanded", "true");
    fireEvent.keyDown(window, { key: "\\", metaKey: true });
    expect(panel()).toBeNull();
    expect(rail("Projects")).toHaveAttribute("aria-expanded", "false");
    fireEvent.keyDown(window, { key: "\\", metaKey: true });
    besideThePage();
  });

  it("pinned it is beside the page from the start; unpinned it is hidden again until opened", () => {
    setWidth(945);
    const { unmount } = render(<App />);
    fireEvent.click(toggle()!);
    fireEvent.click(within(panel()!).getByRole("button", { name: "Pin the panel" }));
    besideThePage();
    unmount();
    render(<App />);
    besideThePage();
    fireEvent.click(within(panel()!).getByRole("button", { name: "Unpin the panel" }));
    expect(panel()).toBeNull();
    expect(document.activeElement).toBe(toggle());
  });

  it("narrowed below 900 px while open it becomes the overlay; widened again it is beside the page", () => {
    setWidth(1024);
    render(<App />);
    fireEvent.click(toggle()!);
    besideThePage();
    act(() => setWidth(899));
    expect(panel()).toHaveClass("el-panel--flyout");
    expect(screen.getByTestId("panel-scrim")).toBeInTheDocument();
    act(() => setWidth(945));
    besideThePage();
  });

  it("below 900 px it opens over the page: dimmed, inert, closed by a press on the dim or Esc", () => {
    setWidth(899);
    render(<App />);
    fireEvent.click(toggle()!);
    expect(panel()).toHaveClass("el-panel--flyout");
    expect(screen.getByRole("main")).toHaveAttribute("inert");
    fireEvent.pointerDown(screen.getByTestId("panel-scrim"));
    expect(panel()).toBeNull();
    fireEvent.click(toggle()!);
    fireEvent.keyDown(document.activeElement!, { key: "Escape" });
    expect(panel()).toBeNull();
  });

  it("the overlay is raised as a menu is (the overlay surface, the deep shadow) over a dim that shows in dark too", () => {
    const flyout = rule(".el-panel--flyout");
    expect(flyout).toMatch(/background: var\(--el-role-bg-overlay\);/);
    expect(flyout).toMatch(/box-shadow: var\(--el-shadow-3\);/);
    // Light: a light dim. Dark: the same scrim at twice the strength, or a near-black page under it shows none.
    expect(rule(".el-panel-scrim")).toMatch(/background: color-mix\(in srgb, var\(--el-role-scrim-default\) var\(--el-panel-dim, 30%\), transparent\);/);
    expect(css).toMatch(/@media \(prefers-color-scheme: dark\) \{ :root:not\(\[data-theme="light"\]\) \{ --el-panel-dim: 60%; \} \}/);
    expect(css).toMatch(/\n:root\[data-theme="dark"\] \{ --el-panel-dim: 60%; \}/);
  });
});
