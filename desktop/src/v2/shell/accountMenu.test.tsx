// UX-18 (DES-08): the avatar's menu on the desktop rail. Its header (a 40 px avatar, the name, the email, the plan with
// the month's minutes), its items in the plan's order (Add photo or Edit profile · Theme · Zoom | Plan & usage ·
// Settings ⌘, · Keyboard shortcuts ⌘/ · Help | Sign out), what each does, and its words in Urdu; the rail's avatar
// labelled Account, named "Account, <name>", with no chevron, its menu opening upward.
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import MainApp from "../../views/main/MainApp";
import { accountMenuItems, planMinutes, type AccountActions } from "./accountMenu";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeEntitlements, makeItem, makeSettings, makeStatus, makeUploadItem } from "../../test/fixtures";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import { resetSyncClock } from "../library/syncClock";
import { setZoom } from "../../lib/zoom";
import { resetLanguageForTests, setLanguage } from "../../i18n";
import { placeMenu, type MenuItem } from "../components/Menu";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);
vi.mock("@tauri-apps/api/webview", () => ({ getCurrentWebview: () => ({ setZoom: async () => undefined }) }));

const UR = JSON.parse(readFileSync(join(__dirname, "../../i18n/ur.json"), "utf8")) as Record<string, string>;

const actions = (): AccountActions => ({
  addPhoto: vi.fn(), editProfile: vi.fn(), theme: vi.fn(), plan: vi.fn(), settings: vi.fn(), shortcuts: vi.fn(), help: vi.fn(), signOut: vi.fn(),
});
const ZOOM = { value: "100%", down: { label: "Zoom out", onPick: () => undefined }, up: { label: "Zoom in", onPick: () => undefined } };
const labels = (items: readonly MenuItem[]) => items.map((i) => i.label);

describe("the avatar's menu (UX-18)", () => {
  afterEach(async () => {
    await act(async () => void (await setLanguage("en", { root: false })));
    resetLanguageForTests();
  });

  it("in the plan's order: Add photo while there is no photo, Theme, Zoom | Plan & usage, Settings ⌘, Keyboard shortcuts ⌘/, Help | Sign out", () => {
    const items = accountMenuItems({ platform: "windows", photo: false, theme: "system", zoom: ZOOM, on: actions() });
    expect(labels(items)).toEqual(["Add photo", "Theme", "Zoom", "Plan & usage", "Settings", "Keyboard shortcuts", "Help", "Sign out"]);
    expect(items.map((i) => i.shortcut ?? null)).toEqual([null, null, null, null, "Ctrl+,", "Ctrl+/", null, null]);
    // Two hairlines: before Plan & usage and before Sign out.
    expect(items.filter((i) => i.separator).map((i) => i.label)).toEqual(["Plan & usage", "Sign out"]);
    // Theme: Light, Dark and System, one of three, the one in use ticked.
    const theme = items[1].items!;
    expect(labels(theme)).toEqual(["Light", "Dark", "System"]);
    expect(theme.map((i) => [i.radio, i.checked])).toEqual([[true, false], [true, false], [true, true]]);
    expect(items[2].stepper).toBe(ZOOM);
    // Each is actions.json's command (its words, icon and keys).
    expect(items.map((i) => i.action)).toEqual(["account.photo", "account.theme", "account.zoom", "account.plan", "app.settings", "help.shortcuts", "help.help", "account.signOut"]);
  });

  it("with a photo, Edit profile instead of Add photo; no Zoom row without v21_zoom; on a Mac ⌘, and ⌘/ in the Mac's Title Case", () => {
    const items = accountMenuItems({ platform: "macos", photo: true, theme: "dark", on: actions() });
    expect(labels(items)).toEqual(["Edit Profile", "Theme", "Plan & Usage", "Settings", "Keyboard Shortcuts", "Help", "Sign Out"]);
    expect(items.find((i) => i.label === "Settings")!.shortcut).toBe("⌘,");
    expect(items.find((i) => i.label === "Keyboard Shortcuts")!.shortcut).toBe("⌘/");
    expect(items[1].items!.find((i) => i.checked)!.label).toBe("Dark");
  });

  it("each item does its own: the profile (its picture), the theme, the plan, Settings, the shortcuts, Help, sign out", () => {
    const on = actions();
    const pick = (items: readonly MenuItem[], label: string) => items.find((i) => i.label === label)!.onPick!();
    const none = accountMenuItems({ platform: "windows", photo: false, theme: "light", on });
    for (const label of ["Add photo", "Plan & usage", "Settings", "Keyboard shortcuts", "Help", "Sign out"]) pick(none, label);
    pick(none[1].items!, "Dark");
    pick(accountMenuItems({ platform: "windows", photo: true, theme: "light", on }), "Edit profile");
    for (const fn of Object.values(on)) expect(fn).toHaveBeenCalledTimes(1);
    expect(on.theme).toHaveBeenCalledWith("dark");
  });

  it("the account's own items (the admin panel, the workspace) come before Sign out, set apart", () => {
    const more = [{ label: "Admin panel", onPick: () => undefined }, { label: "Acme team · Owner", group: "Workspace", disabled: true }];
    const items = accountMenuItems({ platform: "windows", photo: false, theme: "system", more, on: actions() });
    expect(labels(items).slice(-4)).toEqual(["Help", "Admin panel", "Acme team · Owner", "Sign out"]);
    expect(items.find((i) => i.label === "Admin panel")!.separator).toBe(true);
  });

  it("the plan's line: \"12 of 30 min used this month\" (as the web's menu); the month's minutes alone without a limit", () => {
    expect(planMinutes(12.4, 30)).toBe("12 of 30 min used this month");
    expect(planMinutes(12, null)).toBe("12 minutes used this month");
    expect(planMinutes(null, 30)).toBeNull();
  });

  it("in Urdu: every item, the theme's choices and the plan's line from the catalogue; the keys stay Latin", async () => {
    await act(async () => void (await setLanguage("ur", { root: false })));
    const items = accountMenuItems({ platform: "windows", photo: false, theme: "system", zoom: ZOOM, on: actions() });
    expect(labels(items)).toEqual([UR["Add photo"], UR["Theme"], "زوم", UR["Plan & usage"], UR["Settings"], UR["Keyboard shortcuts"], UR["Help"], UR["Sign out"]]);
    expect(labels(items[1].items!)).toEqual([UR["Light"], UR["Dark"], UR["System"]]);
    expect(labels(accountMenuItems({ platform: "macos", photo: true, theme: "system", on: actions() }))[0]).toBe(UR["Edit profile"]);
    expect(items.find((i) => i.label === UR["Settings"])!.shortcut).toBe("Ctrl+,");
    // The numbers isolated in the right-to-left line, as every Urdu line with a number.
    expect(planMinutes(12, 30)).toBe("اس مہینے \u206830\u2069 میں سے \u206812\u2069 منٹ استعمال ہوئے");
    for (const words of labels(items)) expect(words, words).not.toMatch(/[A-Za-z]/);
  });

  it("the menu opens over the rail's avatar whenever it fits there, even with as much room below", () => {
    const anchor = { left: 8, top: 400, right: 64, bottom: 440 };
    const at = (up: boolean) => placeMenu({ anchor, size: { width: 280, height: 300 }, region: { left: 0, top: 0, right: 1280, bottom: 840 }, view: { width: 1280, height: 840 }, align: "start", rtl: false, up });
    expect(at(false).up).toBe(false);
    expect(at(true)).toMatchObject({ up: true, top: 400 - 4 - 300 });
  });
});

const unlocked = { enabled: false, locked: false, hasPin: false, osMethod: null, retryAfterSeconds: 0 };
/** Free with 12 of its 30 minutes used this month. */
const free = () => makeEntitlements({ limits: { ...makeEntitlements().limits, monthly_minutes: { limit: 30, used: 12 } } });
const settle = async () => {
  await screen.findByTestId("title-row", undefined, { timeout: 30_000 });
  for (let i = 0; i < 3; i++) await act(flushAsync);
};
function app(account: Record<string, unknown> = {}) {
  respond("app_status", makeStatus({ platform: "windows" }));
  respond("get_settings", makeSettings());
  respond("lock_status", unlocked);
  respond("library_list", [makeItem("a", { title: "Bilal Usmani" })]);
  respond("library_refresh", [makeItem("a", { title: "Bilal Usmani" })]);
  respond("list_clients", { data: [] });
  respond("mic_users", []);
  respond("bin_list", { data: [] });
  respond("app_menu_set", null);
  respond("entitlements_get", free());
  respond("account_get", { name: "Sara Ahmed", email: "sara@example.test", email_verified: true, two_factor: false, google: false, created_at: null,
    workspace: { id: 1, name: "Acme team", role: "owner" }, deletes_at: null, ...account });
  // The new design as the app ships it (the screens' flags, v2/gallery/cases.mjs), with the zoom (UX-07).
  const flags = ["ui_v2.ask", "ui_v2.shell", "ui_v2.library", "ui_v2.settings", "ui_v2.setup_health", "ui_v2.home", "ui_v2.live", "live_assist", "ui_v2.recording_controls", "ui_v2.after_call", "v21_zoom"];
  respond("ui_flags", { ui_flags: Object.fromEntries(flags.map((f) => [f, true])), ui_classic: false });
  render(<MainApp />);
}
/** The Settings part last scrolled into view, by its title. */
let scrolled: Element[] = [];
const partShown = () => scrolled.at(-1)?.querySelector(".el-settings-part__title")?.textContent ?? null;
const openMenu = async () => {
  fireEvent.click(await screen.findByRole("button", { name: /^Account, Sara Ahmed/ }));
  return screen.getByRole("menu", { name: "Account, Sara Ahmed" });
};
const menuLabels = (menu: HTMLElement) => [...menu.querySelectorAll(':scope > li [role^="menuitem"] .el-menu__label, :scope > li > [role="group"] [role^="menuitem"] .el-menu__label')].map((m) => m.textContent);

describe("the avatar's menu in the window (UX-18)", () => {
  beforeEach(() => {
    localStorage.clear();
    resetTauriMock();
    resetSyncClock();
    resetEntitlementsForTests(free());
    setZoom(100, false, async () => undefined);
    scrolled = [];
    Element.prototype.scrollIntoView = function (this: Element) {
      scrolled.push(this);
    };
  });
  afterEach(() => {
    cleanup();
    delete (Element.prototype as { scrollIntoView?: unknown }).scrollIntoView;
  });

  it("the rail's avatar: Account under it, named \"Account, <name>\", its tooltip, no chevron; the menu's header and its items in order", async () => {
    app();
    await settle();
    const me = await screen.findByRole("button", { name: /^Account, Sara Ahmed/ });
    expect(me.closest(".el-rail__me")!.querySelector(".el-rail__label")!.textContent).toBe("Account");
    expect(me.querySelector('[data-icon*="chevron" i], .el-icon--chevron, svg')).toBeNull();
    fireEvent.pointerEnter(me);
    await waitFor(() => expect(screen.getByRole("tooltip").textContent).toBe("Account, theme and settings"));
    const menu = await openMenu();
    const head = menu.querySelector(".el-menu__header")!;
    expect(head.querySelector(".el-avatar")).toHaveClass("el-avatar--menu");
    expect(head.querySelector(".el-account-head__who")!.textContent).toBe("Sara Ahmed sara@example.test Free · 12 of 30 min used this month");
    expect(menuLabels(menu)).toEqual(["Add photo", "Theme", "Zoom", "Plan & usage", "Settings", "Keyboard shortcuts", "Help",
      "Acme team · Owner", "Invite people (in Business)", "Switch or manage in the browser", "Sign out"]);
    expect(within(menu).getByRole("menuitem", { name: /^Settings/ })).toHaveTextContent("Ctrl+,");
    expect(within(menu).getByRole("menuitem", { name: /^Keyboard shortcuts/ })).toHaveTextContent("Ctrl+/");
  });

  it("with a photo, Edit profile; the items go where they say: Profile, Plan & usage, Settings, Help's keys and guides, Sign out's question", async () => {
    app({ avatar_url: "https://ledger.example.test/a.png", avatar_version: 3 });
    await settle();
    let menu = await openMenu();
    expect(menuLabels(menu)[0]).toBe("Edit profile");
    expect(within(menu).queryByRole("menuitem", { name: "Add photo" })).toBeNull();
    // Settings, as ⌘, and the rail open it: its list the first time.
    fireEvent.click(within(menu).getByRole("menuitem", { name: /^Settings/ }));
    expect(await screen.findByRole("heading", { name: "Settings", level: 1 })).toBeInTheDocument();
    menu = await openMenu();
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Edit profile" }));
    // Settings › Account & plan at its top, Profile.
    expect(await screen.findByRole("heading", { name: "Account & plan", level: 1 })).toBeInTheDocument();
    expect(screen.getByRole("heading", { name: "Profile", level: 2 })).toBeInTheDocument();
    expect(partShown()).toBeNull();
    menu = await openMenu();
    // The same page at Plan & usage (PlanV2).
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Plan & usage" }));
    await waitFor(() => expect(partShown()).toBe("Plan & usage"));
    expect(screen.getByRole("heading", { name: "Account & plan", level: 1 })).toBeInTheDocument();
    menu = await openMenu();
    fireEvent.click(within(menu).getByRole("menuitem", { name: /^Keyboard shortcuts/ }));
    expect(await screen.findByRole("tab", { name: "Shortcuts", selected: true })).toBeInTheDocument();
    menu = await openMenu();
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Help" }));
    expect(await screen.findByRole("tab", { name: "Guides", selected: true })).toBeInTheDocument();

    menu = await openMenu();
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Sign out" }));
    expect(await screen.findByRole("alertdialog", { name: "Sign out of this computer?" })).toBeInTheDocument();
    expect(callsOf("unpair")).toEqual([]);
  });

  it("Sign out's question counts this account's recordings that are not uploaded: failed and kept for space too, never another account's", async () => {
    app();
    respond("upload_list", [
      makeUploadItem("u1", { state: "failed" }), makeUploadItem("u2", { state: "storage_full" }), makeUploadItem("u3", { state: "failed", heldFor: "bina@example.test" }),
    ]);
    await settle();
    await act(() => emitEvent("app:status", makeStatus({ platform: "windows", pendingUploads: 0, failedUploads: 2 })));
    fireEvent.click(within(await openMenu()).getByRole("menuitem", { name: "Sign out" }));
    expect(await screen.findByRole("alertdialog", { name: "Sign out of this computer?" })).toHaveTextContent("2 recordings haven't uploaded yet.");
  });

  it("Sign out's question says that the app lock goes with it, where one is on", async () => {
    app();
    respond("lock_status", { enabled: true, locked: false, has_pin: true, os_method: null, retry_after_seconds: 0 });
    await settle();
    fireEvent.click(within(await openMenu()).getByRole("menuitem", { name: "Sign out" }));
    expect(await screen.findByRole("alertdialog", { name: "Sign out of this computer?" })).toHaveTextContent("App lock turns off when you sign out.");
  });

  it("with the list of uploads unread, Sign out's question still names those the window knows of", async () => {
    app();
    fail("upload_list", "The list can't be read.");
    await settle();
    await act(() => emitEvent("app:status", makeStatus({ platform: "windows", pendingUploads: 1, failedUploads: 2 })));
    fireEvent.click(within(await openMenu()).getByRole("menuitem", { name: "Sign out" }));
    expect(await screen.findByRole("alertdialog", { name: "Sign out of this computer?" })).toHaveTextContent("3 recordings haven't uploaded yet.");
  });

  it("Add photo opens Settings › Profile at its picture; Theme › Dark changes the window's theme", async () => {
    // A server where the app changes the profile itself (has_password said): the picture's row is on the page.
    app({ has_password: true });
    await settle();
    let menu = await openMenu();
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Add photo" }));
    expect(await screen.findByRole("heading", { name: "Account & plan", level: 1 })).toBeInTheDocument();
    expect(screen.getByRole("heading", { name: "Profile", level: 2 })).toBeInTheDocument();
    // It lands on the picture's row: scrolled to, marked and focused, so the next press is the photo.
    const row = await waitFor(() => {
      const found = document.getElementById("setting-profile.picture");
      expect(found).toHaveClass("is-highlighted");
      return found!;
    });
    expect(scrolled).toContain(row);
    expect(document.activeElement).toBe(row);
    menu = await openMenu();
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Theme" }));
    fireEvent.click(await screen.findByRole("menuitemradio", { name: "Dark" }));
    expect(document.documentElement.dataset.theme).toBe("dark");
  });
});
