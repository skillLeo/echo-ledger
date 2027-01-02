// The first-run wizard in the new design (docs/v2/audit/parity.csv DT-HLP-008) against classic's: the same steps (a
// Mac's welcome and one step per permission, a PC's one page), sign in, the 10-second test, the consent tick and the
// share check, Skip setup on every step; the commands and what is saved are classic's.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import MainApp, { WIZARD_FLAGS_WAIT_MS } from "../../views/main/MainApp";
import type { PermissionsStatus } from "../../lib/ipc";
import { callsOf, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeEntitlements, makeItem, makeSettings, makeStatus } from "../../test/fixtures";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import { asksAboutLogin } from "../home/firstDay";
import { OnboardingV2 } from "./OnboardingV2";
import { READ_RETRY_MS } from "../flags";
import { resetLanguageForTests, setLanguage } from "../../i18n";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const perms = (over: Partial<PermissionsStatus> = {}): PermissionsStatus =>
  ({ microphone: "allowed", systemAudio: "allowed", screen: "allowed", browserAutomation: false, platform: "macos", ...over } as PermissionsStatus);
const next = () => fireEvent.click(screen.getByRole("button", { name: "Continue" }));
const heading = () => screen.getByRole("heading", { level: 1 }).textContent;
const steps = () => within(screen.getByRole("list", { name: "Setup steps" }));

beforeEach(() => {
  resetTauriMock();
  localStorage.clear();
  resetEntitlementsForTests(makeEntitlements());
  respond("update_settings", makeSettings({ onboardingDone: true }));
  respond("privacy_status", null);
});

describe("the first-run wizard in the new design", () => {
  const props = () => ({ onStatus: vi.fn(), onFinished: vi.fn(), notify: vi.fn() });

  it("in an Urdu window (the account's language after signing in) every step is in Urdu; macOS's own names stay", async () => {
    await setLanguage("ur", { root: false });
    try {
      respond("permissions_status", perms({ microphone: "unknown", systemAudio: "denied", screen: "denied" }));
      respond("test_capture", { micHeard: true, systemHeard: false });
      render(<div className="el-root"><OnboardingV2 status={makeStatus({ platform: "macos", paired: true, deviceName: "Work laptop" })} {...props()} /></div>);
      await act(flushAsync);
      const urduSteps = within(screen.getByRole("list", { name: "سیٹ اپ کے مراحل" }));
      expect(urduSteps.getAllByRole("listitem").map((li) => li.textContent)).toEqual(["خوش آمدید", "مائیکروفون", "سسٹم آڈیو", "اسکرین ریکارڈنگ", "سائن اِن", "ٹیسٹ", "ہو گیا"]);
      const seen: string[] = [];
      for (let n = 0; n < 7; n++) {
        seen.push(heading() ?? "");
        const start = screen.queryByRole("button", { name: "ٹیسٹ شروع کریں" });
        if (start) {
          fireEvent.click(start);
          await act(flushAsync);
        }
        // English left on the page but names: EchoLedger, macOS and its System Settings paths, the computer's name.
        const text = (screen.getByRole("main").textContent ?? "")
          .replace(/EchoLedger|macOS|System Settings|Privacy & Security|Screen & System Audio Recording|Microphone|Work laptop|\bMac\b/g, "");
        expect(text, seen[n]).not.toMatch(/[A-Za-z]{3,}/);
        const go = screen.queryAllByRole("button").find((b) => /^(جاری رکھیں|ٹیسٹ چھوڑیں)$/.test(b.textContent ?? ""));
        if (!go) break;
        fireEvent.click(go);
        await act(flushAsync);
      }
      expect(seen).toEqual(["EchoLedger میں خوش آمدید", "مائیکروفون", "سسٹم آڈیو", "اسکرین ریکارڈنگ", "آپ سائن اِن ہیں", "10 سیکنڈ کا ٹیسٹ کریں", "بس تھوڑا باقی ہے"]);
      expect(screen.getByRole("button", { name: "EchoLedger استعمال کرنا شروع کریں" })).toBeInTheDocument();
    } finally {
      resetLanguageForTests();
    }
  });

  it("DT-HLP-008: on a Mac: welcome with the consent notice, then microphone, system audio and screen recording, each with its own buttons", async () => {
    respond("permissions_status", perms({ microphone: "unknown", systemAudio: "denied", screen: "denied" }));
    respond("permission_request", perms({ systemAudio: "denied", screen: "denied" }));
    render(<div className="el-root"><OnboardingV2 status={makeStatus({ platform: "macos", paired: true })} {...props()} /></div>);
    await act(flushAsync);
    expect(steps().getAllByRole("listitem").map((li) => li.textContent)).toEqual(["Welcome", "Microphone", "System audio", "Screen recording", "Sign in", "Test", "Done"]);
    expect(steps().getByText("Welcome").closest("li")).toHaveAttribute("aria-current", "step");
    expect(heading()).toBe("Welcome to EchoLedger");
    expect(screen.getByTestId("consent-notice")).toHaveTextContent("Recording laws differ by country.");
    next();
    expect(heading()).toBe("Microphone");
    // The step before is marked done, for screen readers too.
    expect(steps().getAllByRole("listitem")[0]).toHaveTextContent("Welcome (done)");
    expect(screen.getByRole("heading", { level: 1 })).toHaveFocus();
    fireEvent.click(screen.getByRole("button", { name: "Allow" }));
    await act(flushAsync);
    expect(callsOf("permission_request")).toEqual([{ kind: "microphone" }]);
    next();
    expect(heading()).toBe("System audio");
    fireEvent.click(screen.getByRole("button", { name: "Open System Settings" }));
    expect(callsOf("open_privacy_settings")).toEqual([{ kind: "system_audio" }]);
    next();
    expect(heading()).toBe("Screen recording");
    next();
    // An account, not a server (PR-M10): the server's address isn't said here. Nothing asks for what is done already.
    expect(heading()).toBe("You are signed in");
    expect(screen.getByText(/^You're signed in on/)).toBeInTheDocument();
    expect(screen.queryByText(/server/i)).toBeNull();
  });

  it("DT-HLP-008: on a PC one page for permissions; the test records 10 seconds and says what it heard; Done saves the consent tick", async () => {
    respond("permissions_status", perms({ platform: "windows", microphone: "denied" }));
    respond("test_capture", { seconds: 10, micPeak: 0.4, systemPeak: 0, micHeard: true, systemHeard: false, wavBase64: "" });
    const p = props();
    render(<div className="el-root"><OnboardingV2 status={makeStatus({ platform: "windows", paired: true })} {...p} /></div>);
    await act(flushAsync);
    expect(steps().getAllByRole("listitem").map((li) => li.textContent)).toEqual(["Welcome", "Sign in", "Test", "Done"]);
    expect(screen.getByTestId("microphone-line")).toHaveTextContent("Blocked");
    fireEvent.click(within(screen.getByTestId("microphone-line")).getByRole("button", { name: "Open settings" }));
    expect(callsOf("open_privacy_settings")).toEqual([{ kind: "microphone" }]);
    next();
    next();
    expect(heading()).toBe("Try a 10-second test");
    expect(screen.getByRole("button", { name: "Skip the test" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Start the test" }));
    await act(flushAsync);
    expect(callsOf("test_capture")).toEqual([{ seconds: 10 }]);
    expect(within(screen.getByRole("list", { name: "Test result" })).getAllByRole("listitem").map((li) => li.textContent)).toEqual([
      "Your microphone is working.", "No sound from this computer was captured. Play something during the test to check the other side of calls.",
    ]);
    next();
    // The microphone is blocked and the other side was not heard: not "You are set".
    expect(heading()).toBe("Almost done");
    // The green button waits for the tick, and says so (MX-213).
    const start = screen.getByRole("button", { name: "Start using EchoLedger" });
    expect(start).toBeDisabled();
    expect(start).toHaveAccessibleDescription("I understand and will get consent where required");
    fireEvent.click(screen.getByRole("checkbox", { name: "I understand and will get consent where required" }));
    expect(start).toBeEnabled();
    // FIX-11: asked at the end, recommended (ticked); the menu bar's icon is a Mac's only.
    const atLogin = screen.getByRole("checkbox", { name: "Open EchoLedger at login (recommended, so calls are recorded automatically)" });
    expect(atLogin).toBeChecked();
    expect(screen.queryByRole("checkbox", { name: "Show EchoLedger in the menu bar (recommended; shown while recording)" })).toBeNull();
    fireEvent.click(atLogin);
    fireEvent.click(screen.getByRole("button", { name: "Start using EchoLedger" }));
    await act(flushAsync);
    expect(callsOf("update_settings")).toEqual([{ patch: { onboardingDone: true, consentAcknowledged: true, autostart: false } }]);
    expect(p.onFinished).toHaveBeenCalledTimes(1);
  });

  it("a step is ticked only when what it is for is there; one that was passed without it says so, and the last page leads back to it", async () => {
    respond("permissions_status", perms({ microphone: "unknown", systemAudio: "denied", screen: "denied" }));
    respond("permission_request", perms());
    render(<div className="el-root"><OnboardingV2 status={makeStatus({ platform: "macos", paired: true })} {...props()} /></div>);
    await act(flushAsync);
    const row = () => steps().getAllByRole("listitem").map((li) => li.textContent);
    for (let n = 0; n < 5; n++) next();
    fireEvent.click(screen.getByRole("button", { name: "Skip the test" }));
    expect(row()).toEqual(["Welcome (done)", "Microphone (not done)", "System audio (not done)", "Screen recording (not done)", "Sign in (done)", "Test (not done)", "Done"]);
    expect(heading()).toBe("Almost done");
    expect(screen.getByTestId("setup-open")).toHaveTextContent("Not done yet: Microphone, System audio, Screen recording, Test");
    fireEvent.click(within(screen.getByTestId("setup-open")).getByRole("button", { name: "Set up" }));
    expect(heading()).toBe("Microphone");
    expect(screen.getByRole("heading", { level: 1 })).toHaveFocus();
    // Allowed now (all three, as the computer says): Continue ticks it, and the later ones, seen before, say it at once.
    fireEvent.click(screen.getByRole("button", { name: "Allow" }));
    await act(flushAsync);
    next();
    expect(row()).toEqual(["Welcome (done)", "Microphone (done)", "System audio", "Screen recording (done)", "Sign in (done)", "Test (not done)", "Done"]);
  });

  it("there is a way back: Back on every page but the first, and a press on any step already seen; what was found stays", async () => {
    respond("permissions_status", perms({ microphone: "unknown" }));
    respond("test_capture", { micHeard: true, systemHeard: true });
    render(<div className="el-root"><OnboardingV2 status={makeStatus({ platform: "macos", paired: true })} {...props()} /></div>);
    await act(flushAsync);
    const back = () => screen.queryByRole("button", { name: "Back" });
    const opens = () => steps().queryAllByRole("button").map((b) => b.textContent);
    // Nothing seen yet: no Back, and no step of the list can be pressed.
    expect(back()).toBeNull();
    expect(opens()).toEqual([]);
    next();
    next();
    expect(heading()).toBe("System audio");
    expect(opens()).toEqual(["Welcome (done)", "Microphone (not done)"]);
    fireEvent.click(back()!);
    expect(heading()).toBe("Microphone");
    // The title has the keyboard, as on the way forward; the step gone back from can be opened again.
    expect(screen.getByRole("heading", { level: 1 })).toHaveFocus();
    expect(opens()).toEqual(["Welcome (done)", "System audio (done)"]);
    fireEvent.click(steps().getByRole("button", { name: /^System audio/ }));
    expect(heading()).toBe("System audio");
    for (let n = 0; n < 3; n++) next();
    fireEvent.click(screen.getByRole("button", { name: "Start the test" }));
    await act(flushAsync);
    next();
    expect(heading()).toBe("Almost done");
    fireEvent.click(back()!);
    // The test's answer is still there, and the last step is no tick yet: it was only looked at.
    expect(screen.getByRole("list", { name: "Test result" })).toBeInTheDocument();
    expect(steps().getAllByRole("listitem").at(-1)).toHaveTextContent(/^Done$/);
    expect(steps().getByRole("button", { name: "Done" })).toBeInTheDocument();
  });

  it("not signed in, the sign-in page has a way back too, and still no way past it", async () => {
    respond("permissions_status", perms());
    respond("auth_options", { password: true, google: true, signUp: true, browserSignIn: true, code: true });
    render(<div className="el-root"><OnboardingV2 status={makeStatus({ platform: "windows", paired: false })} {...props()} /></div>);
    await act(flushAsync);
    next();
    expect(heading()).toBe("Sign in or create your account");
    expect(document.querySelector(".el-wizard__actions")).toHaveTextContent(/^Back$/);
    fireEvent.click(screen.getByRole("button", { name: "Back" }));
    expect(heading()).toBe("Welcome to EchoLedger");
    // Not reached: the test and the last page cannot be opened from the list.
    expect(steps().getAllByRole("button").map((b) => b.textContent)).toEqual(["Sign in (not done)"]);
  });

  it("with everything allowed and both sides heard the last page says You are set, with nothing left open", async () => {
    respond("permissions_status", perms());
    respond("test_capture", { micHeard: true, systemHeard: true });
    render(<div className="el-root"><OnboardingV2 status={makeStatus({ platform: "macos", paired: true })} {...props()} /></div>);
    await act(flushAsync);
    for (let n = 0; n < 5; n++) next();
    fireEvent.click(screen.getByRole("button", { name: "Start the test" }));
    await act(flushAsync);
    next();
    expect(heading()).toBe("You are set");
    expect(screen.queryByTestId("setup-open")).toBeNull();
    expect(steps().getAllByRole("listitem").every((li, i, all) => i === all.length - 1 || / \(done\)$/.test(li.textContent ?? ""))).toBe(true);
  });

  it("the way on is always in sight: only what a step says scrolls, with the keyboard too, and its buttons stand outside of that", async () => {
    respond("permissions_status", perms({ platform: "windows" }));
    render(<div className="el-root"><OnboardingV2 status={makeStatus({ platform: "windows", paired: true })} {...props()} /></div>);
    await act(flushAsync);
    const body = () => document.querySelector<HTMLElement>(".el-wizard__body")!;
    for (let n = 0; n < 3; n++) {
      expect(body().querySelector(".el-wizard__actions")).toBeNull();
      expect(body().nextElementSibling).toHaveClass("el-wizard__actions");
      fireEvent.click(within(body().nextElementSibling as HTMLElement).getByRole("button", { name: n === 2 ? "Skip the test" : "Continue" }));
    }
    expect(within(body().nextElementSibling as HTMLElement).getByRole("button", { name: "Start using EchoLedger" })).toBeInTheDocument();
    // In a low window the page is higher than its room.
    expect(body()).not.toHaveAttribute("tabindex");
    Object.defineProperties(body(), { scrollHeight: { value: 700 }, clientHeight: { value: 400 } });
    act(() => void window.dispatchEvent(new Event("resize")));
    expect(body()).toHaveAttribute("tabindex", "0");
    expect(body()).toHaveAttribute("data-more-below");
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "../styles/v2.css"), "utf8");
    expect(css).toMatch(/\.el-wizard \{[^}]*position: fixed; inset: 0;/);
    expect(css).toMatch(/\.el-wizard__card \{[^}]*max-block-size: 100%;/);
    expect(css).toMatch(/\.el-wizard__body \{[^}]*overflow-y: auto;/);
  });

  it("DT-HLP-008: Skip setup on any step saves only that it is done; a refusal is said and the wizard stays", async () => {
    respond("permissions_status", perms());
    const p = props();
    const { unmount } = render(<div className="el-root"><OnboardingV2 status={makeStatus({ platform: "macos", paired: true })} {...p} /></div>);
    await act(flushAsync);
    next();
    fireEvent.click(screen.getByRole("button", { name: "Skip setup" }));
    await act(flushAsync);
    expect(callsOf("update_settings")).toEqual([{ patch: { onboardingDone: true } }]);
    expect(p.onFinished).toHaveBeenCalledTimes(1);
    expect(asksAboutLogin(), "the first day's list asks").toBe(true);
    unmount();
    fail("update_settings", "The settings couldn't be saved.");
    const q = props();
    render(<div className="el-root"><OnboardingV2 status={makeStatus({ platform: "macos", paired: true })} {...q} /></div>);
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Skip setup" }));
    await act(flushAsync);
    expect(q.notify).toHaveBeenCalledWith("The settings couldn't be saved.", true);
    expect(q.onFinished).not.toHaveBeenCalled();
    expect(heading()).toBe("Welcome to EchoLedger");
  });

  it("Skip setup after going back from the last page keeps its start-up choices, as they were left there", async () => {
    respond("permissions_status", perms());
    render(<div className="el-root"><OnboardingV2 status={makeStatus({ platform: "macos", paired: true })} {...props()} /></div>);
    await act(flushAsync);
    for (let n = 0; n < 5; n++) next();
    fireEvent.click(screen.getByRole("button", { name: "Skip the test" }));
    expect(screen.getByRole("checkbox", { name: /^Open EchoLedger at login/ })).toBeChecked();
    fireEvent.click(screen.getByRole("checkbox", { name: /^Show EchoLedger in the menu bar/ }));
    fireEvent.click(screen.getByRole("button", { name: "Back" }));
    fireEvent.click(screen.getByRole("button", { name: "Skip setup" }));
    await act(flushAsync);
    expect(callsOf("update_settings")).toEqual([{ patch: { onboardingDone: true, autostart: true, menuBarIcon: false } }]);
    expect(asksAboutLogin(), "answered on the last page").toBe(false);
  });

  it("DT-HLP-008: the share check runs from the last step and says what it found", async () => {
    respond("permissions_status", perms({ platform: "windows" }));
    respond("share_check_run", { result: "pass", reason: null, methods: [], system: "Windows 11", at: new Date().toISOString(), picture: null, width: 0, height: 0, testArea: null, controlArea: null });
    render(<div className="el-root"><OnboardingV2 status={makeStatus({ platform: "windows", paired: true })} {...props()} /></div>);
    await act(flushAsync);
    next();
    next();
    fireEvent.click(screen.getByRole("button", { name: "Skip the test" }));
    const check = within(screen.getByRole("region", { name: "Screen-share privacy" }));
    expect(check.getByRole("heading", { name: "Screen-share privacy" })).toBeInTheDocument();
    fireEvent.click(check.getByRole("button", { name: "Check screen-share privacy" }));
    await act(flushAsync);
    expect(callsOf("share_check_run")).toEqual([{ why: "onboarding" }]);
    expect(check.getByRole("status")).toHaveTextContent(/Hidden|Private/);
    expect(check.getByRole("button", { name: "Check again" })).toBeInTheDocument();
  });
});

describe("in the app", () => {
  afterEach(() => vi.useRealTimers());

  function app(flags: Record<string, boolean> | null) {
    respond("app_status", makeStatus({ platform: "windows" }));
    respond("get_settings", makeSettings({ onboardingDone: false }));
    respond("permissions_status", perms({ platform: "windows" }));
    respond("library_list", [makeItem("a")]);
    respond("library_refresh", [makeItem("a")]);
    respond("list_clients", { data: [] });
    respond("mic_users", []);
    if (flags) respond("ui_flags", { ui_flags: flags, ui_classic: false });
  }

  it("DT-HLP-008: with the new design on, the first start shows the new wizard (never classic's), and finishing opens the app", async () => {
    app({ "ui_v2.shell": true });
    render(<MainApp />);
    await act(flushAsync);
    await act(flushAsync);
    expect(await screen.findByRole("heading", { level: 1, name: "Welcome to EchoLedger" })).toBeInTheDocument();
    expect(document.querySelector('[data-v2="onboarding"]')).not.toBeNull();
    expect(document.querySelector(".onboarding-card")).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Skip setup" }));
    await act(flushAsync);
    await act(flushAsync);
    expect(await screen.findByRole("navigation", { name: "Main" })).toBeInTheDocument();
  });

  it("before anybody signed in on this computer, the first start is this one at once: its switches come only with an account", async () => {
    app(null);
    respondWith("ui_flags", () => new Promise(() => undefined));
    respond("app_status", makeStatus({ platform: "windows", paired: false, serverUrl: null, deviceName: null }));
    render(<MainApp />);
    await act(flushAsync);
    await act(flushAsync);
    expect(await screen.findByRole("heading", { level: 1, name: "Welcome to EchoLedger" })).toBeInTheDocument();
    expect(document.querySelector('[data-v2="onboarding"]')).not.toBeNull();
    expect(document.querySelector(".onboarding-card")).toBeNull();
    expect(document.documentElement.dataset.design).toBe("v2");
  });

  it("the sign-in form is a part of the setup's card: one brand, one page title, its own title only where it says something new", async () => {
    respond("auth_options", { password: true, google: true, signUp: true, browserSignIn: true, code: true });
    respond("auth_start", { account: "new", methods: ["code"], signUp: true });
    respond("auth_code_send", { resendAfter: 60, expiresIn: 600, sent: true });
    respond("permissions_status", perms({ platform: "windows" }));
    render(<div className="el-root"><OnboardingV2 status={makeStatus({ platform: "windows", paired: false, serverUrl: "https://ledger.example.test" })} {...{ onStatus: vi.fn(), onFinished: vi.fn(), notify: vi.fn() }} /></div>);
    await act(flushAsync);
    while (!document.querySelector("form.sign-in")) next();
    await act(flushAsync);
    const form = within(screen.getByRole("form", { name: "Sign in to EchoLedger" }));
    expect(heading()).toBe("Sign in or create your account");
    // The email can be typed at once, and nothing is offered to skip: the app would only ask for the same sign-in again.
    expect(form.getByLabelText(/^Email/)).toHaveFocus();
    expect(screen.queryByRole("button", { name: "Skip setup" })).toBeNull();
    expect(form.queryByRole("heading")).toBeNull();
    expect(document.querySelector("form.sign-in")).not.toHaveClass("card");
    expect(document.querySelectorAll(".el-wizard .wordmark")).toHaveLength(1);
    fireEvent.change(form.getByLabelText(/^Email/), { target: { value: "new@example.test" } });
    fireEvent.click(form.getByRole("button", { name: "Continue" }));
    await act(flushAsync);
    expect(heading()).toBe("Sign in or create your account");
    expect(screen.getByRole("heading", { level: 2, name: "Check your email" })).toBeInTheDocument();
  });

  it("DT-HLP-008: flags that never come don't leave the window blank: after a moment the wizard is classic's", async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    app(null);
    respondWith("ui_flags", () => new Promise(() => undefined));
    render(<MainApp />);
    await act(flushAsync);
    await act(flushAsync);
    expect(screen.queryByRole("heading", { name: "Welcome to EchoLedger" })).toBeNull();
    await act(async () => void vi.advanceTimersByTime(WIZARD_FLAGS_WAIT_MS));
    expect(await screen.findByRole("heading", { name: "Welcome to EchoLedger" })).toBeInTheDocument();
    expect(document.querySelector(".onboarding-card")).not.toBeNull();
  });

  it("DT-HLP-008: a refused Allow says so on its step", async () => {
    respond("permissions_status", perms({ microphone: "unknown" }));
    fail("permission_request", "The request couldn't be shown.");
    render(<div className="el-root"><OnboardingV2 status={makeStatus({ platform: "macos", paired: true })} {...{ onStatus: vi.fn(), onFinished: vi.fn(), notify: vi.fn() }} /></div>);
    await act(flushAsync);
    next();
    fireEvent.click(screen.getByRole("button", { name: "Allow" }));
    await act(flushAsync);
    expect(screen.getByTestId("allow-failed")).toHaveTextContent("macOS didn't ask: The request couldn't be shown. Use Open System Settings instead.");
    expect(screen.getByTestId("allow-failed")).toHaveAttribute("role", "alert");
  });

  it("DT-HLP-008: without it, classic's wizard as before", async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    app(null);
    render(<MainApp />);
    await act(flushAsync);
    await act(flushAsync);
    // A core that doesn't answer is asked again (READ_RETRY_MS) before the wizard goes without the flags.
    for (const wait of READ_RETRY_MS) {
      await act(async () => void vi.advanceTimersByTime(wait));
      await act(flushAsync);
    }
    expect(await screen.findByRole("heading", { name: "Welcome to EchoLedger" })).toBeInTheDocument();
    expect(document.querySelector(".onboarding-card")).not.toBeNull();
    expect(document.querySelector('[data-v2="onboarding"]')).toBeNull();
  });
});
