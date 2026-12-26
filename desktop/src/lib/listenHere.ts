// What the core sends to this window alone, or to all of them.
//
// `listenTo` names no window, and Tauri then hands over what is sent to any window, also with `emit_to` to another one alone
// (event/listener.rs, `match_any_or_filter`). So a name that is sent to more than one window, each with its own answer, needs
// this: the call window drew nothing for a whole call, because it took the small bar's "not shown" for its own.
import { getCurrentWebviewWindow } from "@tauri-apps/api/webviewWindow";
import { listen, type UnlistenFn } from "@tauri-apps/api/event";
import type { AppEvent, EventPayloads } from "./ipc";

export function listenHere<E extends AppEvent>(event: E, cb: (payload: EventPayloads[E]) => void): Promise<UnlistenFn> {
  return listen<EventPayloads[E]>(event, (e) => cb(e.payload), { target: getCurrentWebviewWindow().label });
}
