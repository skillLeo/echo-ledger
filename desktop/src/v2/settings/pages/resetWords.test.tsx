// "Reset … to defaults?" says what goes back and what stays (designer-2 #73): one or two sentences under the title, true
// for what the page really changes, and the person's own lists (call sites, replacements, apps never captured) are never
// part of it. Calls & meetings says that calls are recorded automatically again, also after Don't record calls.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen } from "@testing-library/react";
import type { SettingsPatch } from "../../../lib/ipc";
import { resetLanguageForTests, setLanguage } from "../../../i18n";
import { answerConfirmForTests, type ConfirmQuestion } from "../../../lib/confirm";
import { resetEntitlementsForTests } from "../../../lib/entitlements";
import { makeSettings, makeStatus, sampleEntitlements } from "../../../test/fixtures";
import { sidebarAnswer } from "../../../test/sidebar";
import { callsOf, flushAsync, resetTauriMock, respond, respondWith } from "../../../test/tauri";
import { ConfirmHost } from "../../../views/main/ConfirmHost";
import { activateSidebar, resetSidebarForTests } from "../../shell/sidebarStore";
import { AppearancePageV2 } from "./AppV2";
import { CallsPageV2 } from "./CallsV2";
import { SettingsPagesV2 } from "./SettingsPagesV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../../test/tauri")).eventModule);

const SETTINGS = makeSettings();
const run = <T,>(fn: () => Promise<T>) => fn().catch(() => undefined);
const page = async (id: string, mdWindow = true) => {
  render(<SettingsPagesV2 section={{ id, seq: 1 }} onHome={vi.fn()} run={run} status={makeStatus({ platform: "windows" })} onUnpaired={vi.fn()}
    available={(entry) => mdWindow || !entry.requires?.mdWindow} />);
  await act(flushAsync);
};
/** Presses Reset, answers yes, and says what the question said under its title. */
const reset = async (): Promise<string> => {
  const asked: ConfirmQuestion[] = [];
  answerConfirmForTests((question) => { asked.push(question); return true; });
  fireEvent.click(screen.getByRole("button", { name: "Reset to defaults" }));
  await act(flushAsync);
  expect(asked).toHaveLength(1);
  expect(asked[0].title).toMatch(/^Reset .+ to defaults\?$/);
  const { container, unmount } = render(<>{asked[0].body}</>);
  const said = container.textContent ?? "";
  unmount();
  return said;
};
const patched = () => callsOf("update_settings").map((c) => (c as { patch: SettingsPatch }).patch);

beforeEach(() => {
  resetTauriMock();
  resetSidebarForTests();
  localStorage.clear();
  respond("get_settings", SETTINGS);
  respondWith("update_settings", ({ patch }) => ({ ...SETTINGS, ...(patch as SettingsPatch) }));
  respond("reset_shortcuts", SETTINGS);
  respond("list_clients", { data: [] });
  respond("mic_users", []);
  respond("mic_last_not_recorded", null);
  respond("call_rules_get", null);
  respond("input_devices", []);
  respond("permissions_status", { microphone: "allowed", systemAudio: "allowed", screen: "allowed", browserAutomation: true, platform: "windows" });
  respond("screens_status", { supported: true, platform: "windows", borderless: false, permission: true, inPlan: true, onServer: true });
  respond("lock_status", { enabled: true, locked: false, hasPin: true, osMethod: "windows_hello", retryAfterSeconds: 0 });
  resetEntitlementsForTests(sampleEntitlements("pro"));
});
afterEach(() => {
  answerConfirmForTests(null);
  resetLanguageForTests();
});

/** Each page with a Reset, what its question says, and all that its reset changes. */
const PAGES: readonly [string, string, readonly (keyof SettingsPatch)[]][] = [
  ["calls", "Calls in every listed app are recorded automatically, and you are asked after each call. The other choices go back too. Your call sites stay.",
    ["autoMode", "askUnknownApps", "browserAutomation", "afterCall", "askWhen", "skipCallsShorterThanS", "recordingReminder", "autoRecordApps"]],
  ["mic", "The microphone goes back to Automatic, and the silent caller warning is turned on. Nothing else changes.", ["inputDevice", "farSideWarning"]],
  ["screen", "Screen moments are turned on: the meeting window, during calls. Your list of apps that are never captured stays.", ["screenMoments", "screenTarget", "screensDuring"]],
  ["voice", "Its switches and choices go back. Your replacements, snippets and recent dictations stay.", ["dictationMode", "dictationOutput", "dictationCleanup", "dictationSounds"]],
  ["captions", "Live captions are turned on, and the call window opens for every call. Your caption style stays.", ["captionsOnRecord", "callWindowOpens"]],
  ["captions.style", "The size, the place, the colours and the rest of the style go back. Nothing else changes.", ["captionLines", "overlayCorner", "captionStyle"]],
  ["transcription.language", "New recordings go back to Auto. Transcripts you already have stay as they are.", ["transcriptionLanguage"]],
  ["words", "No project is chosen any more. The project and its words stay. New recordings no longer go into it just because it was chosen.", ["clientId"]],
  ["lock", "“Lock after” goes back to 5 minutes. The lock itself and your PIN stay as they are.", ["lockAfterMinutes"]],
  ["notifications", "All notifications and their sounds are turned on, and quiet hours are turned off. The times of your quiet hours stay.",
    ["activityNotifications", "quietHours", "notificationCategories", "notificationSounds"]],
];

describe("Reset … to defaults? says what goes back and what stays", () => {
  it.each(PAGES)("%s", async (id, says, changes) => {
    await page(id);
    expect(await reset()).toBe(says);
    // What it says is all it does: the person's own lists, the quiet hours' times and the lock are in no reset.
    expect(patched()).toHaveLength(1);
    expect(Object.keys(patched()[0]).sort()).toEqual([...changes].sort());
  });

  it("Captions without the call window doesn't name it", async () => {
    await page("captions", false);
    expect(await reset()).toBe("Live captions are turned on. Your caption style stays.");
  });

  it("Screen moments that the plan doesn't have: it doesn't say that they are turned on", async () => {
    resetEntitlementsForTests(sampleEntitlements("free"));
    await page("screen");
    expect(await reset()).toBe("Its switches and choices go back. Your list of apps that are never captured stays.");
  });

  it("Calls & meetings with the account's rules: also that the other computers and the website change", async () => {
    respond("call_rules_get", { after_call: "dont_record", ask_when: "after_call", short_calls: "keep", short_call_seconds: 30, version: 1, updated_at: null, declined: [], rules: [] });
    render(<CallsPageV2 settings={SETTINGS} patch={vi.fn().mockResolvedValue(true)} platform="windows" onSites={vi.fn()} onConsent={vi.fn()} onRules={vi.fn()} />);
    await act(flushAsync);
    expect(await reset()).toBe("Calls in every listed app are recorded automatically, and you are asked after each call. The other choices go back too. "
      + "Your call sites and call rules stay. The choices for after each call and for short calls change on your other computers and the website too.");
  });

  it("Keyboard shortcuts: also the ones changed or cleared", async () => {
    await page("shortcuts");
    expect(await reset()).toBe("Every global shortcut gets its first keys back, also one you changed or cleared. Nothing else changes.");
    expect(callsOf("reset_shortcuts")).toHaveLength(1);
  });

  it("Appearance names what the page shows, and that the person's own sidebar stays", async () => {
    await page("appearance");
    expect(await reset()).toBe("Theme, Sidebar style, Density and Times go back. Nothing else changes.");
  });

  it("Appearance beside the rail: the compact rail goes back too, but never the person's own sidebar", async () => {
    const view = render(<AppearancePageV2 theme="dark" onTheme={vi.fn()} rail zoom />);
    await act(flushAsync);
    expect(await reset()).toBe("Theme, Density, Compact rail (icons only), Times and Zoom go back. Nothing else changes.");
    view.unmount();
    respond("account_call", { ok: true, status: 200, data: sidebarAnswer(), code: null, message: null, accepts: [], errorCodes: null, errors: null, retryAfter: null, qr: null });
    activateSidebar(true, "ledger.example.test|ayesha@example.test|w1");
    render(<AppearancePageV2 theme="dark" onTheme={vi.fn()} rail zoom />);
    await act(flushAsync);
    expect(await reset()).toBe("Theme, Density, Times and Zoom go back. Your language and your sidebar stay.");
  });

  it("stands in the window itself, in Urdu too", async () => {
    await act(() => setLanguage("ur", { root: false }));
    render(<ConfirmHost />);
    await page("voice");
    fireEvent.click(screen.getByRole("button", { name: "ڈیفالٹ پر واپس لائیں" }));
    expect(await screen.findByRole("alertdialog")).toHaveAccessibleDescription(
      "اس کے سوئچ اور انتخاب ڈیفالٹ پر واپس آ جائیں گے۔ آپ کے متبادلات، اسنیپٹس اور حالیہ ڈکٹیشنز ویسے ہی رہیں گے۔");
  });
});
