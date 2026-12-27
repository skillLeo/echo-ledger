// Test double for the Tauri JS API: `invoke`, `Channel`, `listen` and the current webview window, backed by in-memory
// registries, so views can be rendered in jsdom and driven through the same commands and events the Rust core uses.
import { act } from "@testing-library/react";
import { vi } from "vitest";
import type { PinnedWindow, ShareWindows, WindowShareView } from "../lib/ipc";
import { caFlagsOnInTests } from "../v2/caFlagsSwitch";

type Args = Record<string, unknown>;
type Handler = (args: Args) => unknown;
type Listener = (event: { event: string; id: number; payload: unknown }) => void;

const handlers = new Map<string, Handler>();
const listeners = new Map<string, Set<Listener>>();
/** The window a listener named as its own. One that named none hears what is sent to any window, as in the app. */
const targets = new WeakMap<Listener, string>();

/** Every command is routed here; a command nobody registered fails loudly instead of resolving to undefined. */
export const invoke = vi.fn(async (command: string, args: Args = {}): Promise<unknown> => {
  const handler = handlers.get(command);
  if (!handler) throw new Error(`No mock registered for command "${command}"`);
  return handler(args);
});

export const listen = vi.fn(async (event: string, callback: Listener, options?: { target?: string }): Promise<() => void> => {
  const set = listeners.get(event) ?? new Set<Listener>();
  if (options?.target !== undefined) targets.set(callback, options.target);
  set.add(callback);
  listeners.set(event, set);
  return () => {
    set.delete(callback);
  };
});

/** Stand-in for `@tauri-apps/api/core` Channel: tests push messages through `onmessage`. */
export class Channel<T = unknown> {
  static instances: Channel[] = [];
  id = Channel.instances.length + 1;
  onmessage: (message: T) => void;
  constructor(onmessage?: (message: T) => void) {
    this.onmessage = onmessage ?? (() => undefined);
    Channel.instances.push(this as Channel);
  }
}

/** Stand-in for the current webview window: its label and the drag call the pill and overlay start. */
export const currentWindow = {
  label: "main",
  startDragging: vi.fn(async (): Promise<void> => undefined),
};

export const coreModule = { invoke, Channel };
export const eventModule = { listen };
/** `vi.mock("@tauri-apps/api/webviewWindow", async () => (await import("../test/tauri")).windowModule)` */
export const windowModule = { getCurrentWebviewWindow: () => currentWindow };

/** Sets the label `getCurrentWebviewWindow()` reports (main, overlay, dictation, pill, review). */
export function setWindowLabel(label: string): void {
  currentWindow.label = label;
}

/** Registers a command that resolves to `value`. */
export function respond(command: string, value: unknown): void {
  handlers.set(command, () => value);
}

/** Registers several commands at once: `{ app_status: makeStatus(), recording_state: makeRecordingState() }`. */
export function respondAll(values: Record<string, unknown>): void {
  for (const [command, value] of Object.entries(values)) respond(command, value);
}

/** Registers a command with custom behaviour (inspect arguments, return a pending promise, ...). */
export function respondWith(command: string, handler: Handler): void {
  handlers.set(command, handler);
}

/** Registers a command that rejects the way the Rust side does: with a plain string message. */
export function fail(command: string, message: string): void {
  handlers.set(command, () => Promise.reject(message));
}

/** Arguments of every call made to `command`, in order. */
export function callsOf(command: string): Args[] {
  return invoke.mock.calls.filter(([name]) => name === command).map(([, args]) => (args ?? {}) as Args);
}

export function listenerCount(event: string): number {
  return listeners.get(event)?.size ?? 0;
}

/** Delivers a backend event (`app:status`, `library:updated`, ...) to every subscribed component. */
export async function emitEvent(event: string, payload?: unknown): Promise<void> {
  await act(async () => {
    listeners.get(event)?.forEach((callback) => callback({ event, id: 0, payload }));
  });
}

/** The core's `emit_to`: for one window alone. A listener without a target of its own hears it all the same, whatever window
 *  its page is in (tauri, event/listener.rs `match_any_or_filter`). */
export async function emitEventTo(label: string, event: string, payload?: unknown): Promise<void> {
  await act(async () => {
    listeners.get(event)?.forEach((callback) => {
      if ((targets.get(callback) ?? label) === label) callback({ event, id: 0, payload });
    });
  });
}

/** Lets in-flight command promises settle inside `act`, so late state updates do not leak out of a test. */
export async function flushAsync(): Promise<void> {
  await act(async () => {
    for (let i = 0; i < 25; i++) await Promise.resolve();
  });
}

/** Pushes a message to the most recent Channel passed to the backend. */
export async function pushChannelMessage<T>(message: T): Promise<void> {
  const channel = Channel.instances[Channel.instances.length - 1] as Channel<T> | undefined;
  if (!channel) throw new Error("No Channel has been created yet");
  await act(async () => {
    channel.onmessage(message);
  });
}

/** Which of the four windows with a screen-share switch a window's label is (Rust `share::Pinned`). */
const PINNED: Readonly<Record<string, PinnedWindow>> = { main: "main", pill: "pill", overlay: "captions", assist: "card" };
const PINNED_WORDS: Readonly<Record<PinnedWindow, string>> = { main: "this window", pill: "the controls", captions: "captions", card: "this card" };

/**
 * What the core says of a window's switch with `ca_privacy_v2` on, no call and nothing chosen (Rust
 * `share::Pinned::shown_by_default`): the main window visible, the controls, the captions and the card private.
 */
function shareSwitchAtRest(which: PinnedWindow): WindowShareView {
  const shown = which === "main";
  return {
    which, shown, inCall: false, chosen: false, toggle: true, v2: true, accountPrivate: true, reason: null, reasonWords: null,
    state: shown ? "shown" : "hidden", line: shown ? "visible" : "private",
    lineWords: shown ? "Visible · others can see this in screen shares and recordings" : "Private · only you can see this",
    badge: shown ? "Shown in screen shares" : "Hidden from screen shares",
    switchLabel: shown ? `Hide ${PINNED_WORDS[which]} from screen shares` : `Show ${PINNED_WORDS[which]} in screen shares`,
  };
}

/**
 * The core's answers about the windows' screen-share switches: with `ca_privacy_v2` (`v2`) all four windows have one,
 * without it the card and the captions only (Rust `privacy::toggle_offered`). For a test that means one of the two in
 * every run.
 */
export function respondShareSwitches(v2: boolean): void {
  handlers.set("privacy_window_share", ({ which }) => {
    const asked = (which as PinnedWindow | null) ?? PINNED[currentWindow.label] ?? "main";
    return { ...shareSwitchAtRest(asked), v2, toggle: v2 || asked === "card" || asked === "captions" };
  });
  handlers.set("privacy_share_windows", (): ShareWindows | null => (v2 ? {
    windows: (["main", "pill", "captions", "card"] as const).map((which) => ({ which, shown: which === "main", open: which === "main" || which === "pill", held: true })),
    line: "Unticked windows are private", names: caFlagsOnInTests(["ca_names"]).length > 0,
  } : null));
}

export function resetTauriMock(): void {
  handlers.clear();
  // Every window announces itself and the main window asks for its kept view (C9); a test may override these.
  handlers.set("window_ready", () => undefined);
  handlers.set("main_view_get", () => null);
  handlers.set("main_view_set", () => undefined);
  // Whether a window offers its screen-share switch is the core's answer, not a flag the page reads: with `ca_privacy_v2`
  // on in this run (caFlagsSwitch.ts: the launch's flags, or every one) every window gets it, as in the app then. A test
  // may answer for itself, or keep the flag as it sets it (caFlags.ts keepsFlagsAsSet).
  if (caFlagsOnInTests(["ca_privacy_v2"]).length > 0) respondShareSwitches(true);
  // Every Practice button sets what its practice asks just before the start (V23-23).
  listeners.clear();
  Channel.instances = [];
  invoke.mockClear();
  listen.mockClear();
  currentWindow.label = "main";
  currentWindow.startDragging.mockClear();
}
