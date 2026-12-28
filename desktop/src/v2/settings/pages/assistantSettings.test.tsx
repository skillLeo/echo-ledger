// V23-18: Settings › Call Assistant › Screen help: a switch (off by default, this computer only), Looks at and Apps never
// captured; the first time it is turned on, the sheet's three lines with Turn on or Not now. Only with ca_screen_help.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { SettingsPagesV2 } from "./SettingsPagesV2";
import { makeSettings, makeStatus } from "../../../test/fixtures";
import { callsOf, flushAsync, resetTauriMock, respond, respondWith } from "../../../test/tauri";
import { SETTINGS, findSetting } from "../../../lib/settingsRegistry";
import { settingsAvailability } from "../../../views/main/SettingsView";
import { GOAL_GROUPS } from "../groups";
import { SHEET_LINES } from "../../assist/screenHelp/screenHelp";
import { INTRO_KEY } from "../../assist/screenHelp/ScreenHelpSheet";
import type { Settings } from "../../../lib/ipc";

vi.mock("@tauri-apps/api/core", async () => (await import("../../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../../test/tauri")).eventModule);

const run = (async <T,>(fn: () => Promise<T>) => fn().catch(() => undefined)) as never;

const show = async (over: Partial<Settings> = {}) => {
  respond("get_settings", makeSettings(over));
  respondWith("update_settings", ({ patch }) => makeSettings({ ...over, ...(patch as Partial<Settings>) }));
  render(<div className="el-root"><SettingsPagesV2 section={{ id: "assistant", seq: 1 }} onHome={vi.fn()} run={run} status={makeStatus()} onUnpaired={vi.fn()} /></div>);
  await act(flushAsync);
};

describe("Settings › Call Assistant (V23-18)", () => {
  beforeEach(() => {
    localStorage.clear();
    resetTauriMock();
    respondWith("screen_help_default_set", ({ on }) => on);
  });
  afterEach(() => cleanup());

  it("is listed only with ca_screen_help, in Live & overlays, its rows on this computer only", () => {
    const ctx = { platform: "macos" as const, account: null, entitlements: null, role: "owner" as const };
    expect(settingsAvailability(ctx)(findSetting("assistant")!)).toBe(false);
    expect(settingsAvailability({ ...ctx, screenHelp: true })(findSetting("assistant")!)).toBe(true);
    expect(SETTINGS.filter((e) => e.page === "assistant").map((e) => [e.id, e.title])).toEqual([
      ["assistant.screen_help", "Screen help"], ["assistant.screen_target", "Looks at"], ["assistant.excluded", "Apps never captured"],
      ["assistant.phone_actions", "Let my phone press Help me now"],
    ]);
    expect(findSetting("assistant.screen_target")!.options!.map((o) => [o.value, o.label, !!o.default])).toEqual([
      ["auto", "Automatic", true], ["meeting", "The meeting window", false], ["mine", "My screen", false], ["ask", "Ask me each call", false],
    ]);
    expect(GOAL_GROUPS.find((g) => g.title === "Live & overlays")!.ids).toContain("assistant");
  });

  it("off by default: the switch and its one line, nothing else", async () => {
    await show();
    const toggle = screen.getByRole("switch", { name: "Screen help" });
    expect(toggle).toHaveAttribute("aria-checked", "false");
    expect(screen.getByText("Call Assistant sends a picture of a window only when you press Look at screen, Look closer, Help me now or a button under its answer. It is saved only if you press Keep.")).toBeInTheDocument();
    expect(screen.getByText("Only on this computer. Another computer starts with screen help off.")).toBeInTheDocument();
    expect(screen.queryByText("Looks at")).toBeNull();
    expect(screen.queryByText("Apps never captured")).toBeNull();
  });

  it("the first time: the sheet's three lines; Not now leaves it off, Turn on turns it on and the sheet never shows again", async () => {
    await show();
    fireEvent.click(screen.getByRole("switch", { name: "Screen help" }));
    let dialog = screen.getByRole("dialog", { name: "Turn on screen help?" });
    expect(within(dialog).getAllByRole("listitem").map((l) => l.textContent)).toEqual([...SHEET_LINES]);
    fireEvent.click(within(dialog).getByRole("button", { name: "Not now" }));
    await act(flushAsync);
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(callsOf("screen_help_default_set")).toEqual([]);
    expect(screen.getByRole("switch", { name: "Screen help" })).toHaveAttribute("aria-checked", "false");
    fireEvent.click(screen.getByRole("switch", { name: "Screen help" }));
    dialog = screen.getByRole("dialog", { name: "Turn on screen help?" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Turn on" }));
    await act(flushAsync);
    expect(callsOf("screen_help_default_set")).toEqual([{ on: true }]);
    expect(screen.getByRole("switch", { name: "Screen help" })).toHaveAttribute("aria-checked", "true");
    expect(localStorage.getItem(INTRO_KEY)).toBe("1");
    // Off and on again: no sheet.
    fireEvent.click(screen.getByRole("switch", { name: "Screen help" }));
    await act(flushAsync);
    fireEvent.click(screen.getByRole("switch", { name: "Screen help" }));
    await act(flushAsync);
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(callsOf("screen_help_default_set")).toEqual([{ on: true }, { on: false }, { on: true }]);
  });

  it("on: Looks at saves its choice, Apps never captured opens screen moments' list", async () => {
    await show({ assistScreenHelp: true, screenHelpTarget: "auto", screenExcludedApps: ["1Password", "Bitwarden"] });
    const select = screen.getByRole("combobox", { name: /^Looks at/ });
    fireEvent.click(select);
    expect(screen.getAllByRole("option").map((o) => o.textContent)).toEqual(["Automatic", "The meeting window", "My screen", "Ask me each call"]);
    fireEvent.click(screen.getByRole("option", { name: "My screen" }));
    await act(flushAsync);
    expect(callsOf("update_settings").at(-1)).toEqual({ patch: { screenHelpTarget: "mine" } });
    expect(document.querySelector("[data-setting='assistant.excluded'], #setting-assistant\\.excluded")).toHaveTextContent("2 apps");
    fireEvent.click(screen.getByRole("button", { name: "Apps never captured" }));
    await act(flushAsync);
    expect(await screen.findByRole("heading", { name: "Never capture these apps", level: 1 })).toBeInTheDocument();
  });
});

describe("Settings › Call Assistant › Show on my phone (V23-33)", () => {
  const page = async (over: Partial<Settings>, flags: { screenHelp?: boolean; phoneView?: boolean }) => {
    respond("get_settings", makeSettings(over));
    respondWith("update_settings", ({ patch }) => makeSettings({ ...over, ...(patch as Partial<Settings>) }));
    const available = settingsAvailability({ platform: "macos", account: null, entitlements: null, role: "owner", ...flags });
    render(<div className="el-root"><SettingsPagesV2 section={{ id: "assistant", seq: 1 }} onHome={vi.fn()} run={run} status={makeStatus()} onUnpaired={vi.fn()} available={available} /></div>);
    await act(flushAsync);
  };
  beforeEach(() => {
    localStorage.clear();
    resetTauriMock();
  });
  afterEach(() => cleanup());

  it("the page is there with ca_phone_view alone, its switch with it only", () => {
    const ctx = { platform: "windows" as const, account: null, entitlements: null, role: "owner" as const };
    expect(settingsAvailability({ ...ctx, phoneView: true })(findSetting("assistant")!)).toBe(true);
    expect(settingsAvailability({ ...ctx, phoneView: true })(findSetting("assistant.phone_actions")!)).toBe(true);
    expect(settingsAvailability({ ...ctx, phoneView: true })(findSetting("assistant.screen_help")!)).toBe(false);
    expect(settingsAvailability({ ...ctx, screenHelp: true })(findSetting("assistant.phone_actions")!)).toBe(false);
    expect(findSetting("assistant.phone_actions")!.kind).toBe("switch");
  });

  it("on by default; turned off, it is saved (the core tells a phone that follows the call)", async () => {
    await page({}, { phoneView: true });
    expect(screen.queryByRole("switch", { name: "Screen help" }), "screen help's group only with ca_screen_help").toBeNull();
    const toggle = screen.getByRole("switch", { name: "Let my phone press Help me now" });
    expect(toggle).toHaveAttribute("aria-checked", "true");
    expect(screen.getByText("While your phone shows Call Assistant, it can press Help me now and the answer's buttons.")).toBeInTheDocument();
    expect(screen.getByText("During a call, choose Show on my phone in the card's More menu.")).toBeInTheDocument();
    fireEvent.click(toggle);
    await act(flushAsync);
    expect(callsOf("update_settings").at(-1)).toEqual({ patch: { assistPhoneActions: false } });
    expect(screen.getByRole("switch", { name: "Let my phone press Help me now" })).toHaveAttribute("aria-checked", "false");
  });

  it("with both flags, screen help first and then the phone; without ca_phone_view, no phone", async () => {
    await page({ assistPhoneActions: false }, { screenHelp: true, phoneView: true });
    const help = screen.getByRole("switch", { name: "Screen help" });
    const phone = screen.getByRole("switch", { name: "Let my phone press Help me now" });
    expect(screen.getAllByRole("switch")).toEqual([help, phone]);
    expect(phone).toHaveAttribute("aria-checked", "false");
    cleanup();
    await page({}, { screenHelp: true });
    expect(screen.queryByRole("switch", { name: "Let my phone press Help me now" })).toBeNull();
  });
});
