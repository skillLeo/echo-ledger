// The person's sidebar while their `sidebar_custom` flag is on (contract 2.0.0-cg): one copy for the window, read by the
// rail (NavShell) and by Settings › Appearance › Sidebar, so a change in one shows at once in the other. The shell says
// the flag and whose layout it is (activateSidebar); the layout is read through the core (account_call "sidebar"),
// kept on this computer for that account, and read again when the core says another device changed it
// (`sidebar:changed`, crate::sidebar). A change shows at once and goes to the server as one PUT; while the server can't
// be reached the changes wait here, in order, and go when it can ("Offline, an app keeps its last answer and sends the
// change when it is back"). The flag off (or `404 not_found`): no layout, and the rail is as before.
import { useSyncExternalStore } from "react";
import { call, type AccountReply } from "../../lib/account";
import { listenTo } from "../../lib/ipc";
import { applyChange, parseLayout, type SidebarChange, type SidebarLayout } from "../../lib/sidebar";
import { t } from "../../i18n";
import { readKept, writeKept } from "./kept";

/** The kept answer and the changes waiting, per account (kept.ts). */
export const SIDEBAR_KEPT = "echoledger-sidebar";
export const SIDEBAR_QUEUE = "echoledger-sidebar-queue";
/** At most this many changes wait; the oldest go first (the last PUT wins anyway). */
export const QUEUE_MAX = 20;
/** While changes wait: how often to try again, besides the system's "online" and the core's events. */
export const RETRY_MS = 60_000;

export type SidebarState = {
  /** The person's flag, and whose layout it is (the shell's layoutFor); null until known. */
  on: boolean;
  account: string | null;
  /** The layout to draw; null: the rail as before (the flag off, or nothing read or kept yet). */
  layout: SidebarLayout | null;
  /** Changes made while the server couldn't be reached, waiting to be sent. */
  queued: number;
  /** Customize mode on the rail (right-click, View › Customize sidebar…, Settings). */
  customizing: boolean;
  /** A refusal to say, in the window's words; null once something else happens. */
  error: string | null;
  /** The items this app draws between Record and Settings (the rail's places and Help), for Settings' list. */
  items: string[];
};

const OFF: SidebarState = { on: false, account: null, layout: null, queued: 0, customizing: false, error: null, items: [] };
let state: SidebarState = OFF;
const subscribers = new Set<() => void>();
function set(next: Partial<SidebarState>) {
  state = { ...state, ...next };
  subscribers.forEach((f) => f());
}
function subscribe(f: () => void) {
  subscribers.add(f);
  return () => { subscribers.delete(f); };
}

/** The state now (outside React). */
export const sidebarNow = () => state;
/** The state, followed as it changes. */
export function useSidebar(): SidebarState {
  return useSyncExternalStore(subscribe, sidebarNow, sidebarNow);
}

const parse = (raw: string | null): unknown => {
  try { return raw ? JSON.parse(raw) : null; } catch { return null; }
};
function readQueue(account: string | null): SidebarChange[] {
  const raw = parse(readKept(SIDEBAR_QUEUE, account));
  return Array.isArray(raw) ? raw.filter((c): c is SidebarChange => !!c && typeof c === "object") : [];
}
function writeQueue(account: string | null, queue: SidebarChange[]) {
  writeKept(SIDEBAR_QUEUE, account, JSON.stringify(queue.slice(-QUEUE_MAX)));
}

/** A layout the server answered: drawn, and kept for this account (the next start, or offline). */
function keep(layout: SidebarLayout) {
  set({ layout });
  writeKept(SIDEBAR_KEPT, state.account, JSON.stringify(layout));
}

/** The server is busy or can't be reached: try again later. A refusal (422) or an answer is final. */
const later = (reply: AccountReply) => reply.status === 0 || reply.status === 429 || reply.status >= 500;

let listening = false;
let retry: ReturnType<typeof setInterval> | null = null;
let busy: Promise<void> | null = null;

function listen() {
  if (listening || typeof window === "undefined") return;
  listening = true;
  // Another device changed it (a newer version), or the flag went off (null: the shell hears the flags too).
  void listenTo("sidebar:changed", (said) => {
    if (!state.on || !state.account) return;
    if (said === null) return set({ layout: null, customizing: false });
    if (!state.layout || said.version !== state.layout.version) void sync();
  }).catch(() => undefined);
  window.addEventListener("online", () => { if (state.on) void sync(); });
}

function retryWhileQueued() {
  if (state.queued > 0 && !retry) retry = setInterval(() => void sync(), RETRY_MS);
  if (state.queued === 0 && retry) {
    clearInterval(retry);
    retry = null;
  }
}

/**
 * The shell says the flag and the account at each render; nothing happens while they stay the same. On: the kept
 * layout at once, then the waiting changes are sent and the layout read. Off: no layout.
 */
export function activateSidebar(on: boolean, account: string | null) {
  if (on === state.on && account === state.account) return;
  if (!on || !account) {
    set({ ...OFF, on, account, items: state.items });
    retryWhileQueued();
    return;
  }
  const kept = parseLayout(parse(readKept(SIDEBAR_KEPT, account)));
  set({ on, account, layout: kept, queued: readQueue(account).length, customizing: false, error: null });
  listen();
  retryWhileQueued();
  void sync();
}

/** Sends what waits, in order, then reads the layout when nothing was sent. One at a time. */
export function sync(): Promise<void> {
  if (busy) return busy;
  busy = (async () => {
    const answered = await sendQueued();
    if (!answered) await read();
  })().finally(() => { busy = null; });
  return busy;
}

async function read() {
  const account = state.account;
  if (!state.on || !account) return;
  try {
    const reply = await call("sidebar");
    if (account !== state.account) return;
    if (reply.ok) {
      const layout = parseLayout(reply.data);
      if (layout) keep(layout);
    } else if (reply.status === 404) {
      set({ layout: null, customizing: false });
    }
  } catch {
    // Offline: the kept layout stays.
  }
}

/** The waiting changes, sent in order: true once the server answered the last of them (its answer is drawn). */
async function sendQueued(): Promise<boolean> {
  const account = state.account;
  let queue = readQueue(account);
  let answered = false;
  while (queue.length && account === state.account && state.on) {
    let reply: AccountReply;
    try {
      reply = await call("sidebar_save", queue[0] as Record<string, unknown>);
    } catch {
      break;
    }
    if (later(reply)) break;
    queue = queue.slice(1);
    if (reply.status === 404) queue = [];
    writeQueue(account, queue);
    const layout = reply.ok ? parseLayout(reply.data) : null;
    if (layout) keep(layout);
    answered = !!layout;
  }
  if (account === state.account) set({ queued: queue.length });
  retryWhileQueued();
  return answered && queue.length === 0;
}

function enqueue(change: SidebarChange) {
  const queue = [...readQueue(state.account), change];
  writeQueue(state.account, queue);
  set({ queued: Math.min(queue.length, QUEUE_MAX) });
  retryWhileQueued();
}

/**
 * One change the person made (Done, Undo, Reset, a switch in Settings): drawn at once, then sent as one PUT. Offline it
 * waits and is sent when the server can be reached (true: kept); a refusal puts back what was there and says so
 * (false).
 */
export async function saveSidebar(change: SidebarChange): Promise<boolean> {
  const { layout, account } = state;
  if (!state.on || !layout || !account) return false;
  set({ layout: applyChange(layout, change), error: null });
  // Changes already waiting go first: this one waits behind them.
  if (state.queued > 0) {
    enqueue(change);
    return true;
  }
  let reply: AccountReply;
  try {
    reply = await call("sidebar_save", change as Record<string, unknown>);
  } catch {
    enqueue(change);
    return true;
  }
  if (account !== state.account) return false;
  if (reply.ok) {
    const answer = parseLayout(reply.data);
    if (answer) keep(answer);
    return true;
  }
  if (later(reply)) {
    enqueue(change);
    return true;
  }
  if (reply.status === 404) {
    set({ layout: null, customizing: false });
    return false;
  }
  set({ layout, error: t("Couldn't save the sidebar. Try again.") });
  return false;
}

/** The items marked "New" that the person has now seen (opened, or the list shown): one PUT, only for new ones. */
export function markSeen(ids: readonly string[]) {
  const fresh = ids.filter((id) => state.layout?.new.includes(id));
  if (fresh.length) void saveSidebar({ seen: fresh });
}

/** The rail says which items this app draws (Coach only with Live Assist), for Settings › Appearance › Sidebar. */
export function setSidebarItems(items: readonly string[]) {
  if (items.length === state.items.length && items.every((id, i) => id === state.items[i])) return;
  set({ items: [...items] });
}

/** Customize mode on the rail, from anywhere (View › Customize sidebar…, the right-click menu, Settings). */
export function customizeSidebar(on = true) {
  if (!state.on || !state.layout) return;
  set({ customizing: on, error: null });
  if (on) markSeen(state.layout.new);
}

/** Tests only: back to the start. */
export function resetSidebarForTests() {
  if (retry) clearInterval(retry);
  retry = null;
  busy = null;
  listening = false;
  state = OFF;
  subscribers.forEach((f) => f());
}
