// Error reports from the windows (src-tauri/src/error_reports.rs): an uncaught error, a promise that failed with an Error
// and nothing caught it, or a window that could not draw goes to the core with its kind, the error's name and its stack's
// frame lines. Never the error's text: it can quote a transcript, a name or a path. The core sends a report only while
// Settings › Privacy › Send error reports is on, in a build with a DSN, and drops anything outside the app's own scripts.
// A promise that failed with a plain value (a core command's refusal is a string) is no error of the window's: left out.
import { api } from "./ipc";

export type ErrorKind = "error" | "rejection" | "render";

/** The most frame lines sent; the core reads no more either. */
export const FRAME_LINES = 50;

/** The stack's frame lines only (WebView2's "at name (url:line:column)", a Mac's "name@url:line:column"): the message
 * and any other text are left out here already. */
export function frameLines(stack: string | undefined): string {
  if (!stack) return "";
  return stack.split("\n").map((line) => line.trim())
    .filter((line) => /^at\s/.test(line) || /@\S*:\d+:\d+$/.test(line) || /@\[native code\]$/.test(line))
    .slice(0, FRAME_LINES).join("\n");
}

/** Sends one error to the core, if it is an Error; quietly, whatever the core answers. */
export function reportError(kind: ErrorKind, error: unknown): void {
  if (!(error instanceof Error)) return;
  try {
    void api.errorReport(kind, error.name, frameLines(error.stack)).catch(() => undefined);
  } catch {
    // Outside the app (a plain browser) there is no core to tell.
  }
}

const listening = new WeakSet<Window>();

/** Listens for the window's uncaught errors and unhandled rejections, once per window (main.tsx). */
export function installErrorReports(target: Window = window): void {
  if (listening.has(target)) return;
  listening.add(target);
  target.addEventListener("error", (event) => reportError("error", (event as ErrorEvent).error));
  target.addEventListener("unhandledrejection", (event) => reportError("rejection", (event as PromiseRejectionEvent).reason));
}
