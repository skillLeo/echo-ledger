// Error reports from the windows (lib/errorReports.ts, src-tauri/src/error_reports.rs): the core hears an error's kind,
// its name and its stack's frame lines, never its text, and only for a real Error.
import { createElement } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen } from "@testing-library/react";
import { callsOf, resetTauriMock, respond } from "../test/tauri";
import { frameLines, installErrorReports, reportError } from "./errorReports";
import { WindowErrorBoundary } from "../components/WindowErrorBoundary";
import { PrivacyPageV2 } from "../v2/settings/pages/PrivacyV2";
import { makeSettings } from "../test/fixtures";
import ur from "../i18n/ur.json";

vi.mock("@tauri-apps/api/core", async () => (await import("../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../test/tauri")).eventModule);

/** A WebView2 stack whose message holds a transcript line and an email address. */
const V8_STACK = [
  "TypeError: Cannot read properties of undefined (reading 'Hello Ali, your results are ready')",
  "    sent to ali.khan@example.com",
  "    at renderLine (https://tauri.localhost/assets/index-Bf3k.js:12:3456)",
  "    at Array.map (<anonymous>)",
].join("\n");

/** A Mac's stack: frames only. */
const WEBKIT_STACK = "renderLine@tauri://localhost/assets/index-Bf3k.js:12:3456\nmap@[native code]\nglobal code@tauri://localhost/assets/main.js:1:1";

function errorWith(name: string, stack: string): Error {
  const error = new Error("Hello Ali, your results are ready");
  error.name = name;
  error.stack = stack;
  return error;
}

beforeEach(() => {
  resetTauriMock();
  respond("error_report", null);
});

afterEach(() => vi.restoreAllMocks());

describe("error reports from the windows", () => {
  it("keeps only the stack's frame lines: the message, a transcript line and an email never leave the window", () => {
    expect(frameLines(V8_STACK)).toBe("at renderLine (https://tauri.localhost/assets/index-Bf3k.js:12:3456)\nat Array.map (<anonymous>)");
    expect(frameLines(WEBKIT_STACK)).toBe(WEBKIT_STACK);
    expect(frameLines(undefined)).toBe("");
    expect(frameLines(Array.from({ length: 80 }, (_, n) => `at f${n} (https://tauri.localhost/a.js:${n}:1)`).join("\n")).split("\n")).toHaveLength(50);
  });

  it("sends an Error's kind, name and frame lines to the core, and nothing of its text", () => {
    reportError("error", errorWith("TypeError", V8_STACK));
    const [sent] = callsOf("error_report");
    expect(sent).toEqual({ kind: "error", name: "TypeError", stack: frameLines(V8_STACK) });
    expect(JSON.stringify(callsOf("error_report"))).not.toMatch(/Hello Ali|ali\.khan|Cannot read/);
  });

  it("leaves out a promise that failed with a plain value: a core command's refusal is a string, not the window's error", () => {
    reportError("rejection", "The server did not answer.");
    reportError("rejection", { message: "Hello Ali" });
    reportError("rejection", undefined);
    expect(callsOf("error_report")).toEqual([]);
  });

  it("hears the window's uncaught errors and unhandled rejections, once however often it is installed", () => {
    const target = new EventTarget() as unknown as Window;
    installErrorReports(target);
    installErrorReports(target);
    target.dispatchEvent(Object.assign(new Event("error"), { error: errorWith("RangeError", WEBKIT_STACK) }));
    target.dispatchEvent(Object.assign(new Event("unhandledrejection"), { reason: errorWith("Error", WEBKIT_STACK) }));
    // An image that failed to load is an error event with no Error: nothing.
    target.dispatchEvent(new Event("error"));
    expect(callsOf("error_report").map((call) => [call.kind, call.name])).toEqual([["error", "RangeError"], ["rejection", "Error"]]);
  });

  it("a window that could not draw reports it, by name and places only", () => {
    vi.spyOn(console, "error").mockImplementation(() => undefined);
    const Broken = (): never => { throw errorWith("TypeError", V8_STACK); };
    render(createElement(WindowErrorBoundary, { label: "pill" }, createElement(Broken)));
    expect(callsOf("error_report")).toContainEqual({ kind: "render", name: "TypeError", stack: frameLines(V8_STACK) });
  });

  it("a core that refuses (an older one, or none outside the app) changes nothing in the window", async () => {
    resetTauriMock();
    expect(() => reportError("error", errorWith("TypeError", V8_STACK))).not.toThrow();
    await new Promise((resolve) => setTimeout(resolve, 0));
  });
});

describe("Settings › Privacy › Send error reports", () => {
  it("is a switch, on by default, that saves at once; it says what is sent and never, in English and Urdu", () => {
    const patch = vi.fn(async () => true);
    render(createElement(PrivacyPageV2, { account: null, settings: makeSettings(), patch, onAccount: vi.fn(), onConsent: vi.fn() }));
    const reports = screen.getByRole("switch", { name: "Send error reports" });
    expect(reports).toBeChecked();
    expect(screen.getByText(/Never your recordings, transcripts, names or files\./)).toBeInTheDocument();
    fireEvent.click(reports);
    expect(patch).toHaveBeenCalledWith({ errorReports: false });
    const urdu = ur as Record<string, string>;
    expect(urdu["Send error reports"]).toBeTruthy();
    expect(urdu["When something in EchoLedger fails, it sends the kind of error and where in the app it happened. Never your recordings, transcripts, names or files."]).toBeTruthy();
  });
});
