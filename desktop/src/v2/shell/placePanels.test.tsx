// The panels of Live, Ask, Activity and Settings (PLAN_NAV_3_LEVELS §3, §4), and Settings in three levels: the groups
// and the search are the panel's (never on the page too), a group's page has its sections in an inner list beside it.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, within } from "@testing-library/react";
import { resetTauriMock, respond } from "../../test/tauri";
import { oldNameNow } from "../../test/caFlags";
import { makeSettings } from "../../test/fixtures";
import { ActivityPanel, AskPanel, LivePanel, SettingsPanel } from "./PlacePanels";
import { GOAL_GROUPS, SettingsV2 } from "../settings/SettingsV2";
import type { SettingEntry } from "../../lib/settingsRegistry";
import { PanelShownContext } from "./NavRail";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const everything = () => true;

describe("the places' panels", () => {
  beforeEach(() => {
    resetTauriMock();
    respond("get_settings", makeSettings());
    respond("storage_info", null);
  });

  it("Live: its overview and each tool's page (Live Assist is Coach's), and no second Auto-record (UX-10: the Live page's one line has it, with one name)", () => {
    const onPart = vi.fn();
    render(<LivePanel onPart={onPart} />);
    expect(screen.queryByRole("button", { name: /Call recording|Auto-record/ })).toBeNull();
    expect(document.body.textContent).not.toMatch(/Call recording|Auto-record/);
    for (const [name, part] of [["Overview", "overview"], ["Live Translate", "translate"], ["Dictation", "dictation"], ["Captions", "captions"]] as const) {
      fireEvent.click(screen.getByRole("button", { name }));
      expect(onPart).toHaveBeenLastCalledWith(part);
    }
  });

  it("Ask: a new question, or one about a project", () => {
    const onAsk = vi.fn();
    render(<AskPanel projects={[{ id: "p1", name: "Acme" }]} current={null} onAsk={onAsk} />);
    expect(screen.getByRole("button", { name: "New question" })).toHaveAttribute("aria-current", "page");
    fireEvent.click(screen.getByRole("button", { name: "Acme" }));
    expect(onAsk).toHaveBeenLastCalledWith("p1");
  });

  it("Activity: All, Needs you (its count bold), Done", () => {
    const onShow = vi.fn();
    render(<ActivityPanel show="needs" needs={3} onShow={onShow} />);
    expect(screen.getByRole("button", { name: /Needs you/ })).toHaveAttribute("aria-current", "page");
    expect(screen.getByRole("button", { name: /Needs you/ }).querySelector(".el-nav-item__count--strong")).toHaveTextContent("3");
    fireEvent.click(screen.getByRole("button", { name: "Done" }));
    expect(onShow).toHaveBeenLastCalledWith("done");
  });

  it("Settings: its groups (a group opens its first page) and a search over every setting", () => {
    const onOpen = vi.fn();
    render(<SettingsPanel current="mic" onOpen={onOpen} available={everything} />);
    const groups = screen.getAllByRole("button").map((b) => b.textContent);
    expect(groups.slice(0, 4)).toEqual(["Recording", "Transcription & language", oldNameNow("Live & overlays"), "Privacy & data"]);
    expect(screen.getByRole("button", { name: "Recording" })).toHaveAttribute("aria-current", "page");
    fireEvent.click(screen.getByRole("button", { name: "Appearance" }));
    expect(onOpen).toHaveBeenLastCalledWith("appearance");
    fireEvent.change(screen.getByRole("searchbox", { name: "Search settings" }), { target: { value: "storage" } });
    expect(screen.getByRole("list", { name: "Matches" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Recording" })).toBeNull();
  });

  it("a search's matches each say where they are under their name (BA-05), as the row's description: two Microphones told apart, the name the setting's own", () => {
    render(<SettingsPanel current={null} onOpen={() => undefined} available={everything} />);
    fireEvent.change(screen.getByRole("searchbox", { name: "Search settings" }), { target: { value: "micro" } });
    const rows = within(screen.getByRole("list", { name: "Matches" })).getAllByRole("button");
    for (const row of rows) {
      const line = row.querySelector(".el-nav-item__line")?.getAttribute("data-line");
      expect(line, row.getAttribute("aria-label") ?? "").toBeTruthy();
      expect(row).toHaveAccessibleDescription(line!);
    }
    const mics = within(screen.getByRole("list", { name: "Matches" })).getAllByRole("button", { name: "Microphone" });
    expect(mics.map((row) => row.querySelector(".el-nav-item__line")?.getAttribute("data-line"))).toEqual([
      "Recording › Microphone & audio",
      "Recording › Microphone & audio › Permissions",
    ]);
    expect(screen.getByRole("button", { name: "Microphone & audio" })).toHaveAccessibleDescription("Recording");
  });

  it("Settings' panel has Setup & health when its page is on, with the dot when something needs setting up (DES-07)", () => {
    const { unmount } = render(<SettingsPanel current={null} onOpen={() => undefined} available={everything} />);
    expect(screen.queryByRole("button", { name: /^Setup & health/ })).toBeNull();
    unmount();
    const onOpen = vi.fn();
    const { rerender, unmount: done } = render(<SettingsPanel current={null} onOpen={onOpen} available={everything} setup={{ attention: true }} />);
    const row = screen.getByRole("button", { name: "Setup & health, needs setup" });
    expect(row.querySelector(".el-nav-item__mark")).not.toBeNull();
    fireEvent.click(row);
    expect(onOpen).toHaveBeenLastCalledWith("setup_health");
    rerender(<SettingsPanel current={null} onOpen={onOpen} available={everything} setup={{ attention: false }} />);
    expect(screen.getByRole("button", { name: "Setup & health" }).querySelector(".el-nav-item__mark")).toBeNull();
    done();
  });

  it("without a panel beside it (a narrow window) Settings' home has the panel's groups on the page, each one press away; beside the panel it has not", () => {
    const names = (box: HTMLElement) => within(box).getAllByRole("button").map((b) => b.getAttribute("aria-label") ?? document.getElementById(b.getAttribute("aria-labelledby") ?? "")?.textContent ?? b.textContent);
    const some = (entry: SettingEntry) => entry.id !== "labels";
    const { unmount } = render(<SettingsPanel current={null} onOpen={() => undefined} available={some} setup={{ attention: false }} />);
    const inPanel = screen.getAllByRole("button").map((b) => b.textContent);
    unmount();
    const onOpen = vi.fn();
    const { rerender } = render(<SettingsV2 available={some} renderPage={() => null} inPanel setupHealth onOpen={onOpen} />);
    const onPage = names(screen.getByRole("list", { name: "Settings" }));
    expect(onPage).toHaveLength(GOAL_GROUPS.length - 1);
    expect(onPage).not.toContain("Labels");
    for (const name of onPage) expect(inPanel.some((label) => label?.startsWith(name!)), name!).toBe(true);
    fireEvent.click(screen.getByRole("button", { name: "Recording" }));
    expect(onOpen).toHaveBeenLastCalledWith("calls");
    fireEvent.click(screen.getByRole("button", { name: "Setup & health" }));
    expect(onOpen).toHaveBeenLastCalledWith("setup_health");
    expect(screen.queryByText(/Choose a group in the panel/)).toBeNull();
    // The panel over the page: nothing behind it changes its look, but its list is the only one to hear, reach and press.
    rerender(<PanelShownContext.Provider value="over"><SettingsV2 available={some} renderPage={() => null} inPanel setupHealth onOpen={onOpen} /></PanelShownContext.Provider>);
    expect(screen.getByText("Recording")).toBeInTheDocument();
    expect(screen.queryByText(/Choose a group in the panel/)).toBeNull();
    expect(screen.queryByRole("button", { name: "Recording" })).toBeNull();
    expect(screen.getByText("Recording").closest("[inert]")).not.toBeNull();
    rerender(<PanelShownContext.Provider value><SettingsV2 available={some} renderPage={() => null} inPanel setupHealth onOpen={onOpen} /></PanelShownContext.Provider>);
    expect(screen.queryByRole("list", { name: "Settings" })).toBeNull();
    expect(screen.getByText(/Choose a group in the panel/)).toBeInTheDocument();
  });

  // The Projects panel and All projects: projectsPanel.test.tsx (UX-09).

  it("Settings' page in two levels (UX-11): the home has no groups (they are the panel's); a page is drawn whole, with no inner list", () => {
    // The rule changed with UX-11: a page used to have its group's sections in an inner list beside it (a third level).
    const renderPage = vi.fn((section: { id: string }) => <p>Page {section.id}</p>);
    const { rerender } = render(<SettingsV2 available={everything} renderPage={renderPage} inPanel />);
    expect(screen.queryByRole("region", { name: "Recording" })).toBeNull();
    expect(screen.queryByRole("searchbox")).toBeNull();
    rerender(<SettingsV2 available={everything} renderPage={renderPage} inPanel section={{ id: "calls", seq: 1 }} />);
    expect(screen.queryByRole("navigation", { name: "Recording sections" })).toBeNull();
    expect(document.querySelector(".el-settings-split__list")).toBeNull();
    expect(screen.getByText("Page calls")).toBeInTheDocument();
  });

  it("Settings' panel: a group opens its page from the top (About & help at About, never straight into Help)", () => {
    const onOpen = vi.fn();
    render(<SettingsPanel current="help" onOpen={onOpen} available={everything} />);
    // Help is in About & help: the group is the current one.
    expect(screen.getByRole("button", { name: "About & help" })).toHaveAttribute("aria-current", "page");
    fireEvent.click(screen.getByRole("button", { name: "About & help" }));
    expect(onOpen).toHaveBeenLastCalledWith("about");
    fireEvent.click(screen.getByRole("button", { name: "Shortcuts & start-up" }));
    expect(onOpen).toHaveBeenLastCalledWith("shortcuts");
    fireEvent.click(screen.getByRole("button", { name: "Recording" }));
    expect(onOpen).toHaveBeenLastCalledWith("calls");
    // A search result opens its group's page scrolled to it: the start-up switch has no page of its own.
    fireEvent.change(screen.getByRole("searchbox", { name: "Search settings" }), { target: { value: "start when I sign in" } });
    fireEvent.click(within(screen.getByRole("list", { name: "Matches" })).getByRole("button", { name: "Start when I sign in" }));
    expect(onOpen).toHaveBeenLastCalledWith("app.autostart#app.autostart");
  });
});
