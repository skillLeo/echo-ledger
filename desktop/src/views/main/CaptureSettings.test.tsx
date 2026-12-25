// Settings › Recording (v1.7 rows): Calls & meetings, Microphone & audio and Captions › Style.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { CallsPage, CaptionStylePage, MicrophonePage, appRecords, callAppsValue, CAPTIONS_SHARE_LINE, previewLines, testVerdict } from "./CaptureSettings";
import { visibleLines } from "../overlay/OverlayApp";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondAll, respondWith } from "../../test/tauri";
import { makeMicUser, makeSettings } from "../../test/fixtures";
import { answerConfirm, confirmAsked } from "../../test/confirm";
import { SETTINGS } from "../../lib/settingsRegistry";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const switchFor = (name: string) => screen.getByRole("switch", { name });

describe("Captions and screen share", () => {
  it("says the captions are hidden from screen shares unless the person shows them from their badge", () => {
    expect(CAPTIONS_SHARE_LINE).toBe("Captions are hidden from screen shares unless you show them from their badge, until they close.");
  });
});

describe("Calls & meetings", () => {
  it("offers After each call: Ask me (the default), Transcribe every call, Save audio only, Don't record calls, each with its help line", () => {
    const entry = SETTINGS.find((e) => e.id === "calls.after")!;
    expect(entry.title).toBe("After each call");
    expect(entry.options!.map((o) => [o.value, o.label, !!o.default])).toEqual([
      ["ask", "Ask me", true], ["always_transcribe", "Transcribe every call", false], ["always_audio", "Save audio only", false], ["off", "Don't record calls", false],
    ]);
    const when = SETTINGS.find((e) => e.id === "calls.ask_when")!;
    expect(when.options!.map((o) => [o.value, o.label, !!o.default])).toEqual([["after", "After the call (recommended)", true], ["start", "At the start of the call", false]]);
    render(<CallsPage settings={makeSettings({ autoMode: true, afterCall: "ask" })} patch={vi.fn(async () => true)} platform="windows" onSites={vi.fn()} consentRead onConsent={vi.fn()} />);
    const group = screen.getByRole("group", { name: "After each call" });
    expect(within(group).getAllByRole("radio").map((r) => r.closest("label")!.textContent)).toEqual([
      "Ask meA small card after each call.",
      "Transcribe every callNo question.",
      "Save audio onlyNo question. Transcribe later from the Library if you want.",
      "Don't record callsCalls are not recorded. You can still record one from the pill or Record.",
    ]);
    expect(within(group).getByRole("radio", { name: "Ask me" })).toBeChecked();
    expect(document.body.textContent).not.toMatch(/\b(Keep|Discard)\b/);
  });

  it.each([
    ["ask", { autoMode: true, afterCall: "ask" }],
    ["always_transcribe", { autoMode: true, afterCall: "always_transcribe" }],
    ["always_audio", { autoMode: true, afterCall: "always_audio" }],
    ["off", { autoMode: false }],
  ] as const)("choosing %s saves what it means (Don't record calls is auto-record off)", (_value, patchFor) => {
    const patch = vi.fn(async () => true);
    const start = _value === "ask" ? makeSettings({ autoMode: false, afterCall: "always_audio" }) : makeSettings({ autoMode: true, afterCall: "ask" });
    render(<CallsPage settings={start} patch={patch} platform="windows" onSites={vi.fn()} consentRead onConsent={vi.fn()} />);
    const label = { ask: "Ask me", always_transcribe: "Transcribe every call", always_audio: "Save audio only", off: "Don't record calls" }[_value];
    fireEvent.click(within(screen.getByRole("group", { name: "After each call" })).getByRole("radio", { name: label }));
    expect(patch).toHaveBeenCalledWith(patchFor);
  });

  it("an earlier choice shows as it was: auto-record off reads Don't record calls, and When to ask shows only under Ask me", () => {
    const { rerender } = render(<CallsPage settings={makeSettings({ autoMode: false, afterCall: "always_transcribe" })} patch={vi.fn(async () => true)} platform="windows" onSites={vi.fn()} consentRead onConsent={vi.fn()} />);
    expect(screen.getByRole("radio", { name: "Don't record calls" })).toBeChecked();
    expect(screen.queryByRole("group", { name: "When to ask" })).not.toBeInTheDocument();
    rerender(<CallsPage settings={makeSettings({ autoMode: true, afterCall: "always_transcribe" })} patch={vi.fn(async () => true)} platform="windows" onSites={vi.fn()} consentRead onConsent={vi.fn()} />);
    expect(screen.getByRole("radio", { name: "Transcribe every call" })).toBeChecked();
    expect(screen.queryByRole("group", { name: "When to ask" })).not.toBeInTheDocument();
    const patch = vi.fn(async () => true);
    rerender(<CallsPage settings={makeSettings({ autoMode: true, afterCall: "ask", askWhen: "after" })} patch={patch} platform="windows" onSites={vi.fn()} consentRead onConsent={vi.fn()} />);
    const when = screen.getByRole("group", { name: "When to ask" });
    expect(within(when).getByRole("radio", { name: "After the call (recommended)" })).toBeChecked();
    fireEvent.click(within(when).getByRole("radio", { name: "At the start of the call" }));
    expect(patch).toHaveBeenCalledWith({ askWhen: "start" });
  });

  it("treats apps without a stored switch as on, and says which record by themselves", () => {
    expect(appRecords({}, "zoom")).toBe(true);
    expect(appRecords({ zoom: false }, "zoom")).toBe(false);
    expect(callAppsValue(makeSettings({ autoMode: true, autoRecordApps: {} }))).toBe("WhatsApp, WhatsApp Business +4");
    expect(callAppsValue(makeSettings({ autoMode: true, autoRecordApps: { whatsapp_business: false, whatsapp_web: false, google_meet: false, microsoft_teams: false } }))).toBe("WhatsApp, Zoom");
    expect(callAppsValue(makeSettings({ autoMode: false }))).toBe("Off");
  });

  it("shows one switch per call app and saves only the app that changed", () => {
    const patch = vi.fn(async () => true);
    render(<CallsPage settings={makeSettings({ autoRecordApps: { whatsapp: false } })} patch={patch} platform="windows" onSites={vi.fn()} consentRead onConsent={vi.fn()} />);
    expect(switchFor("Auto-record WhatsApp")).toHaveAttribute("aria-checked", "false");
    fireEvent.click(switchFor("Auto-record Zoom"));
    expect(patch).toHaveBeenCalledWith({ autoRecordApps: { zoom: false } });
    expect(screen.queryByRole("switch", { name: "Read browser tab addresses" })).not.toBeInTheDocument();
  });

  it("disables the app switches while auto-record is off, and offers the consent notice until it is read", () => {
    const onConsent = vi.fn();
    render(<CallsPage settings={makeSettings({ autoMode: false })} patch={vi.fn(async () => true)} platform="macos" onSites={vi.fn()} consentRead={false} onConsent={onConsent} />);
    expect(switchFor("Auto-record Google Meet")).toBeDisabled();
    expect(switchFor("Read browser tab addresses")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Read the recording consent notice" }));
    expect(onConsent).toHaveBeenCalled();
  });

  it("sends the seconds to skip as a number and resets only this page", async () => {
    const patch = vi.fn(async () => true);
    render(<CallsPage settings={makeSettings()} patch={patch} platform="windows" onSites={vi.fn()} consentRead onConsent={vi.fn()} />);
    fireEvent.change(screen.getByLabelText("Skip calls shorter than"), { target: { value: "30" } });
    expect(patch).toHaveBeenLastCalledWith({ skipCallsShorterThanS: 30 });
    answerConfirm().mockReturnValue(true);
    fireEvent.click(screen.getByRole("button", { name: "Reset to defaults" }));
    expect(confirmAsked).toHaveBeenCalledWith("Reset Calls & meetings to defaults?");
    await waitFor(() => expect(patch).toHaveBeenLastCalledWith(expect.objectContaining({ autoMode: true, afterCall: "ask", skipCallsShorterThanS: 10 })));
  });
});

describe("Captions › Style", () => {
  const style = makeSettings().captionStyle;

  it("D-242: the preview keeps the overlay's lines (2, 3 or 5), newest at the bottom, as the setting says", () => {
    for (const lines of [2, 3, 5]) {
      const { container, unmount } = render(<CaptionStylePage settings={makeSettings({ captionLines: lines })} patch={vi.fn(async () => true)} />);
      const sample = container.querySelector(".caption-sample") as HTMLElement;
      expect(sample.style.getPropertyValue("--caption-lines")).toBe(String(lines));
      // The newest turn is the last one, at the bottom.
      const turns = [...container.querySelectorAll(".caption-sample-lines > div")].map((d) => d.textContent);
      expect(turns.at(-1)).toMatch(/Great, thanks\.$/);
      unmount();
    }
    // The overlay's own rule for the setting, so the preview and the overlay never differ.
    for (const value of [1, 2, 3, 4, 5, 6, "2", null, undefined]) expect(previewLines(value)).toBe(visibleLines(value));
    // The box is that many lines high and shows its newest ones: lines x the line height, bottom-aligned, the rest hidden.
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "../../styles.css"), "utf8");
    const rule = css.match(/\.caption-sample-lines\s*\{([^}]*)\}/)?.[1] ?? "";
    expect(rule).toMatch(/max-height: calc\(var\(--caption-lines, 3\) \* var\(--caption-line\) \* 1em\)/);
    // One number for the lines and for the box: 1.4, and more in Urdu, whose first line lost its high letters at 1.4.
    expect(css).toMatch(/\n\.caption-sample\s*\{ --caption-line: 1\.4;[^}]*line-height: var\(--caption-line\)/);
    expect(css).toMatch(/:lang\(ur\) \.caption-sample\s*\{ --caption-line: 2\.2; \}/);
    expect(rule).toMatch(/justify-content: flex-end/);
    expect(rule).toMatch(/overflow: hidden/);
    expect(css).toMatch(/\.caption-sample-lines > div\s*\{[^}]*flex: none/);
    // In Urdu the card sits on the right, as the overlay's.
    expect(css).toMatch(/\[dir="rtl"\] \.caption-sample\s*\{[^}]*justify-self: right/);
  });

  it("saves the whole style with the changed value, from segments, selects, the slider and a switch", () => {
    const patch = vi.fn(async () => true);
    render(<CaptionStylePage settings={makeSettings()} patch={patch} />);
    fireEvent.click(within(screen.getByRole("radiogroup", { name: "Text size" })).getByRole("radio", { name: "Large" }));
    expect(patch).toHaveBeenLastCalledWith({ captionStyle: { ...style, size: "large" } });
    fireEvent.click(within(screen.getByRole("radiogroup", { name: "Width" })).getByRole("radio", { name: "Wide" }));
    expect(patch).toHaveBeenLastCalledWith({ captionStyle: { ...style, width: "wide" } });
    fireEvent.change(screen.getByLabelText("Background opacity"), { target: { value: "60" } });
    expect(patch).toHaveBeenLastCalledWith({ captionStyle: { ...style, opacity: 60 } });
    fireEvent.change(screen.getByLabelText("Hide when nobody speaks"), { target: { value: "10" } });
    expect(patch).toHaveBeenLastCalledWith({ captionStyle: { ...style, autoHideSeconds: 10 } });
    fireEvent.click(switchFor("Compact captions"));
    expect(patch).toHaveBeenLastCalledWith({ captionStyle: { ...style, compact: true } });
    fireEvent.click(within(screen.getByRole("radiogroup", { name: "Lines" })).getByRole("radio", { name: "5" }));
    expect(patch).toHaveBeenLastCalledWith({ captionLines: 5 });
    fireEvent.change(screen.getByLabelText("Position"), { target: { value: "top_left" } });
    expect(patch).toHaveBeenLastCalledWith({ overlayCorner: "top_left" });
  });

  it("picks a speaker colour from the swatches, keeps an earlier one as a seventh, and goes back to Automatic", () => {
    const patch = vi.fn(async () => true);
    render(<CaptionStylePage settings={makeSettings({ captionStyle: { ...style, clientColor: "#f59e0b" } })} patch={patch} />);
    const me = screen.getByRole("radiogroup", { name: "Colour for Me" });
    expect(within(me).getByRole("radio", { name: "Automatic" })).toHaveAttribute("aria-checked", "true");
    fireEvent.click(within(me).getByRole("radio", { name: "#34d399" }));
    expect(patch).toHaveBeenLastCalledWith({ captionStyle: { ...style, clientColor: "#f59e0b", meColor: "#34d399" } });
    const client = screen.getByRole("radiogroup", { name: "Colour for Client" });
    expect(within(client).getByRole("radio", { name: "#f59e0b" })).toHaveAttribute("aria-checked", "true");
    fireEvent.click(within(client).getByRole("radio", { name: "Automatic" }));
    expect(patch).toHaveBeenLastCalledWith({ captionStyle: { ...style, clientColor: null } });
  });
});

describe("Microphone & audio", () => {
  const devices = [
    { id: "mic-default", name: "Laptop microphone", isDefault: true, bluetooth: false },
    { id: "mic-usb", name: "USB headset", isDefault: false, bluetooth: false },
  ];
  const result = { seconds: 10, micPeak: 0.2, systemPeak: 0, micHeard: true, systemHeard: false, wavBase64: "UklGRiQAAABXQVZF" };

  beforeEach(() => {
    resetTauriMock();
    respondAll({ input_devices: devices, permissions_status: { microphone: "allowed", browserAutomation: false, platform: "windows" }, test_capture: result, open_privacy_settings: undefined });
  });

  async function renderPage(settings = makeSettings(), disabled = false) {
    const patch = vi.fn(async () => true);
    render(<MicrophonePage settings={settings} patch={patch} disabled={disabled} />);
    await waitFor(() => expect(screen.getByRole("option", { name: "USB headset" })).toBeInTheDocument());
    return patch;
  }

  it("lists the inputs with the default marked, saves the choice and goes back to Automatic with null", async () => {
    const patch = await renderPage(makeSettings({ inputDevice: "mic-usb" }));
    expect(screen.getByRole("option", { name: "Laptop microphone (default)" })).toBeInTheDocument();
    expect(screen.getByLabelText("Microphone")).toHaveValue("mic-usb");
    fireEvent.change(screen.getByLabelText("Microphone"), { target: { value: "" } });
    expect(patch).toHaveBeenCalledWith({ inputDevice: null });
  });

  it("says accuracy is lower with a Bluetooth microphone in use, and nothing for a wired one", async () => {
    respond("input_devices", [...devices, { id: "mic-bt", name: "AirPods Pro", isDefault: false, bluetooth: true }]);
    await renderPage(makeSettings({ inputDevice: "mic-bt" }));
    expect(screen.getByTestId("bluetooth-note")).toHaveTextContent("Accuracy is lower with Bluetooth mics. A wired or built-in microphone hears calls better.");
    expect(screen.getByTestId("bluetooth-note")).toHaveAttribute("title", "AirPods Pro");
  });

  it("says when the chosen microphone isn't connected", async () => {
    await renderPage(makeSettings({ inputDevice: "mic-gone" }));
    expect(screen.getByLabelText("Microphone")).toHaveValue("");
    expect(screen.getByText(/isn't connected, so the system default is used/)).toBeInTheDocument();
  });

  it("runs the 10-second test, moves the meters and plays the result back", async () => {
    let finish: (v: unknown) => void = () => undefined;
    respondWith("test_capture", () => new Promise((resolve) => (finish = resolve)));
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Test 10 s" }));
    expect(await screen.findByRole("button", { name: "Recording…" })).toBeDisabled();
    await emitEvent("capture:test_level", [0.25, 0.05]);
    expect(screen.getByRole("meter", { name: "Microphone level" })).toHaveAttribute("aria-valuenow", "100");
    expect(screen.getByRole("meter", { name: "Computer sound level" })).toHaveAttribute("aria-valuenow", "20");
    finish(result);
    expect(await screen.findByText("Your microphone is working.")).toBeInTheDocument();
    expect(screen.getByLabelText("Play back the test recording")).toHaveAttribute("src", `data:audio/wav;base64,${result.wavBase64}`);
  });

  it("shows why the test couldn't run, and disables it while a recording runs", async () => {
    fail("test_capture", "Finish the current recording before testing the microphone.");
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Test 10 s" }));
    expect(await screen.findByText("Finish the current recording before testing the microphone.")).toBeInTheDocument();
  });

  it("disables the test while recording and says so in the footer", async () => {
    await renderPage(makeSettings(), true);
    expect(screen.getByRole("button", { name: "Test 10 s" })).toBeDisabled();
    expect(screen.getByText("Finish the current recording to run a test.")).toBeInTheDocument();
  });

  it("shows a permission that isn't allowed with Fix, which opens the system settings", async () => {
    respond("permissions_status", { microphone: "denied", browserAutomation: false, platform: "windows" });
    await renderPage();
    await flushAsync();
    expect(document.getElementById("setting-mic.perm.microphone")).toHaveTextContent("Not allowed");
    fireEvent.click(screen.getByRole("button", { name: "Fix" }));
    expect(callsOf("open_privacy_settings")).toEqual([{ kind: "microphone" }]);
  });

  it("switches the silent caller warning", async () => {
    const patch = await renderPage();
    fireEvent.click(switchFor("Silent caller warning"));
    expect(patch).toHaveBeenCalledWith({ farSideWarning: false });
  });

  it("explains both sides of a test in plain words", () => {
    expect(testVerdict({ micHeard: false, systemHeard: true })).toEqual([
      "We didn't hear your microphone. Check the microphone above and its permission.",
      "Sound from this computer was captured.",
    ]);
  });
});

describe("an app's icon on a Settings row (D-001)", () => {
  it("never wears the bare app class, which is the main window's grid", () => {
    const { container } = render(<CallsPage settings={makeSettings()} patch={vi.fn(async () => true)} platform="windows" onSites={vi.fn()} consentRead onConsent={vi.fn()} />);
    const icons = container.querySelectorAll(".set-icon.app-glyph");
    expect(icons.length).toBeGreaterThan(0);
    expect(container.querySelector(".set-icon.app")).toBeNull();
  });

  it("keeps the bare app class for the main window alone, everywhere in the source", async () => {
    const { readFileSync, readdirSync, statSync } = await import("node:fs");
    const { dirname, join } = await import("node:path");
    const { fileURLToPath } = await import("node:url");
    const src = join(dirname(fileURLToPath(import.meta.url)), "../..");
    const found: string[] = [];
    const walk = (dir: string) => {
      for (const name of readdirSync(dir)) {
        const path = join(dir, name);
        if (statSync(path).isDirectory()) walk(path);
        else if (/\.tsx$/.test(name) && !/\.test\.tsx$/.test(name)) {
          for (const m of readFileSync(path, "utf8").matchAll(/className=(?:"([^"]*)"|\{`([^`]*)`\})/g)) {
            const tokens = (m[1] ?? m[2] ?? "").replace(/\$\{[^}]*\}/g, " ").split(/\s+/);
            if (tokens.includes("app")) found.push(`${name}: ${m[0]}`);
          }
        }
      }
    };
    walk(src);
    expect(found).toEqual(["MainApp.tsx: className={`app ${collapsed ? \"collapsed\" : \"\"} ${pageWidth < NARROW_CONTENT ? \"narrow\" : \"\"} ${pageWidth < COLUMN_CONTENT ? \"no-column\" : \"\"}`}"]);
  });
});

describe("Calls & meetings says why a call wasn't recorded (D-014)", () => {
  const callsPage = () => render(<CallsPage settings={makeSettings()} patch={vi.fn(async () => true)} platform="windows" onSites={vi.fn()} consentRead onConsent={vi.fn()} />);
  const slack = makeMicUser({ name: "slack.exe", app: null, site: null, decision: "ignored", reason: "unknown_app" });
  const today = (hours: number, minutes: number) => { const d = new Date(); d.setHours(hours, minutes, 0, 0); return d.toISOString(); };

  it("lists the apps using the microphone in plain words", async () => {
    respond("mic_users", [makeMicUser({ name: "chrome.exe", app: null, site: "meet.example.com", decision: "ignored", reason: "unknown_site" }), makeMicUser({ decision: "recording" })]);
    respond("mic_last_not_recorded", null);
    callsPage();
    const why = await screen.findByTestId("why-not-recorded");
    await waitFor(() => expect(why).toHaveTextContent("meet.example.com: Not recorded: this website isn't one of your call sites"));
    expect(why).toHaveTextContent("Google Meet: Recorded now");
    expect(why).not.toHaveTextContent(/holds mic|playing audio|loopback|✓|✗/i);
    expect(screen.queryByTestId("last-not-recorded")).not.toBeInTheDocument();
  });

  it("explains a call from before the page was opened, with its reason and time, from what the core kept", async () => {
    respond("mic_users", []);
    respond("mic_last_not_recorded", { user: slack, at: today(0, 5) });
    callsPage();
    await waitFor(() => expect(screen.getByTestId("why-not-recorded")).toHaveTextContent("No app is using the microphone now."));
    expect(await screen.findByTestId("last-not-recorded")).toHaveTextContent(/^Last not recorded: Slack at 12:05 AM, because it isn't a call app EchoLedger knows\.$/);
  });

  it("explains the missed call while another app is listed, and leaves it out while that app is listed (D-014)", async () => {
    // A noise filter holds the microphone all the time; the core chose the Zoom call that was missed.
    const krisp = makeMicUser({ name: "Krisp", app: null, site: null, playsAudio: false, decision: "ignored", reason: "unknown_app" });
    const zoom = makeMicUser({ name: "zoom.us", app: "zoom", site: null, decision: "ignored", reason: "app_off" });
    respond("mic_users", [krisp]);
    respond("mic_last_not_recorded", { user: zoom, at: today(0, 5) });
    const { unmount } = callsPage();
    expect(await screen.findByTestId("last-not-recorded")).toHaveTextContent("Last not recorded: Zoom at 12:05 AM, because auto-record is off for this app.");
    unmount();
    // Zoom is listed again (being recorded now): the list says what happens with it, so the line is left out.
    respond("mic_users", [krisp, { ...zoom, decision: "recording", reason: null }]);
    callsPage();
    await waitFor(() => expect(screen.getByTestId("why-not-recorded")).toHaveTextContent("Zoom: Recorded now"));
    expect(screen.queryByTestId("last-not-recorded")).not.toBeInTheDocument();
  });

  it("says the last app not recorded once it stops using the microphone, not while it is listed", async () => {
    vi.useFakeTimers({ toFake: ["setInterval", "clearInterval"] });
    try {
      respond("mic_users", [slack]);
      respond("mic_last_not_recorded", { user: slack, at: today(0, 5) });
      callsPage();
      await waitFor(() => expect(screen.getByTestId("why-not-recorded")).toHaveTextContent("Slack: Not recorded"));
      expect(screen.queryByTestId("last-not-recorded")).not.toBeInTheDocument();
      respond("mic_users", []);
      await act(async () => { vi.advanceTimersByTime(2_000); });
      await waitFor(() => expect(screen.getByTestId("why-not-recorded")).toHaveTextContent("No app is using the microphone now."));
      expect(screen.getByTestId("last-not-recorded")).toHaveTextContent("Last not recorded: Slack at 12:05 AM, because it isn't a call app EchoLedger knows.");
    } finally {
      vi.useRealTimers();
    }
  });
});
