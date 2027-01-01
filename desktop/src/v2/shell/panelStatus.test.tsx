// UX-05: the panel's foot is one status line ("✓ Synced · Auto-record on"); on a problem it says the problem and its one
// action ("Calls won't record · Fix"); a press on the line opens its details (what it says, then Sync now). A hidden
// live region says a change of problem or of recording, and the result of a Sync now; the Library's own syncs say
// nothing.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { PanelStatus, panelLine, type PanelLineInput } from "./PanelStatus";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import { resetSyncClock, syncLibrary, syncSaid } from "../library/syncClock";
import { paletteCommands } from "../../views/main/CommandPalette";
import { closeFreeUp, useFreeUpRequest } from "../../lib/storage";
import type { LibraryItem, UploadItem } from "../../lib/ipc";
import { useOpenPage } from "../../lib/uploadsNow";
import { makeItem, makeStatus, makeUploadItem } from "../../test/fixtures";
import { resetReadyIn, useReadyTimes } from "../library/readyIn";
import { callsOf, emitEvent, fail, flushAsync, listenerCount, resetTauriMock, respond, respondWith } from "../../test/tauri";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

/** The live region gets its words a frame after it is emptied (so the same words twice are said twice). */
const frame = () => act(() => new Promise<void>((r) => requestAnimationFrame(() => r())));

/**
 * The window's frames held until the test lets the next one come (`next`): what is seen before a frame is then seen
 * before it on any machine. A real frame can come while a busy runner still settles the sync, and the region was
 * already said by the time the test looked for it emptied.
 */
function holdFrames() {
  let held = new Map<number, FrameRequestCallback>();
  let last = 0;
  vi.stubGlobal("requestAnimationFrame", (callback: FrameRequestCallback) => {
    held.set(++last, callback);
    return last;
  });
  vi.stubGlobal("cancelAnimationFrame", (id: number) => void held.delete(id));
  return {
    next: () => act(() => {
      const due = held;
      held = new Map();
      due.forEach((callback) => callback(performance.now()));
    }),
  };
}

const base: PanelLineInput = {
  status: { kind: "ready", text: "Ready to record" }, auto: true, syncing: false, syncError: null, syncedAt: 1, pending: 0, waiting: null, failed: 0,
};

beforeEach(() => {
  resetTauriMock();
  resetSyncClock();
  resetReadyIn();
});
afterEach(() => {
  cleanup();
  act(() => resetLanguageForTests());
});

describe("the panel's status line (UX-05)", () => {
  it("says one thing: recording first, then a problem with its action, then uploads under way, else synced and auto-record", () => {
    expect(panelLine(base)).toEqual({ tone: "ok", text: "Synced · Auto-record on" });
    expect(panelLine({ ...base, auto: false })).toEqual({ tone: "ok", text: "Synced · Auto-record off" });
    expect(panelLine({ ...base, auto: null })).toEqual({ tone: "ok", text: "Synced" });
    expect(panelLine({ ...base, syncing: true })).toEqual({ tone: "busy", text: "Syncing…" });
    expect(panelLine({ ...base, pending: 2 })).toEqual({ tone: "busy", text: "Uploading 2 recordings…" });
    expect(panelLine({ ...base, syncError: "offline" })).toEqual({ tone: "problem", text: "Couldn't sync", action: "sync" });
    expect(panelLine({ ...base, failed: 2 })).toEqual({ tone: "problem", text: "2 recordings didn't upload", short: "2 not uploaded", action: "retry" });
    expect(panelLine({ ...base, failed: 2, status: { kind: "setup", text: "Needs setup" } })).toEqual({ tone: "problem", text: "Calls won't record", action: "fix" });
    expect(panelLine({ ...base, failed: 2, status: { kind: "recording", text: "Recording · Zoom", time: "1:40" } }))
      .toEqual({ tone: "recording", text: "Recording · Zoom", time: "1:40" });
  });

  it("while something is transcribed it says that, never that all is synced; an upload comes first, and a problem before both (DS-11)", () => {
    expect(panelLine({ ...base, atWork: 1 })).toEqual({ tone: "busy", text: "Transcribing 1 recording…" });
    expect(panelLine({ ...base, atWork: 3, pending: 2 })).toEqual({ tone: "busy", text: "Uploading 2 recordings…" });
    expect(panelLine({ ...base, atWork: 3, failed: 1 })).toMatchObject({ tone: "problem", short: "1 not uploaded" });
    expect(panelLine({ ...base, atWork: 1, syncedAt: null }), "the list saved here may be a day old").toEqual({ tone: "quiet", text: "Not synced yet · Auto-record on" });
    expect(panelLine({ ...base, atWork: 1, syncError: "offline" })).toMatchObject({ tone: "problem", text: "Couldn't sync" });
    // All that goes on is on the open page, which says it: here stands what else there is to say, without a tick.
    expect(panelLine({ ...base, apart: 1 })).toEqual({ tone: "quiet", text: "Auto-record on" });
    expect(panelLine({ ...base, apart: 1, auto: false })).toEqual({ tone: "quiet", text: "Auto-record off" });
    expect(panelLine({ ...base, apart: 1, auto: null })).toEqual({ tone: "busy", text: "Transcribing 1 recording…" });
  });

  it("before the first sync it says so, with no check mark", () => {
    expect(panelLine({ ...base, syncedAt: null })).toEqual({ tone: "quiet", text: "Not synced yet · Auto-record on" });
    expect(panelLine({ ...base, syncedAt: null, auto: false })).toEqual({ tone: "quiet", text: "Not synced yet · Auto-record off" });
    expect(panelLine({ ...base, syncedAt: null, auto: null })).toEqual({ tone: "quiet", text: "Not synced yet" });
    render(<PanelStatus {...props({ syncedAt: null })} />);
    expect(line()).toHaveTextContent("Not synced yet · Auto-record on");
    expect(line().querySelector(".el-panel-status__mark svg")).toBeNull();
  });

  it("uploads the server holds say why, and Retry is only for uploads that failed: maintenance has no action, an update needed has Update", () => {
    // DT-NAV-010: while the server holds them, the line says why.
    expect(panelLine({ ...base, pending: 3, waiting: "maintenance" })).toEqual({ tone: "problem", text: "Server maintenance: 3 waiting" });
    expect(panelLine({ ...base, pending: 3, waiting: "update_required" })).toEqual({ tone: "problem", text: "3 waiting to upload", action: "update" });
    const p = props({ pending: 3, waiting: "maintenance" });
    const { rerender } = render(<PanelStatus {...p} />);
    expect(line()).toHaveTextContent(/^Server maintenance: 3 waiting$/);
    expect(within(line()).queryByRole("button", { name: "Try again" })).toBeNull();
    fireEvent.click(within(line()).getByRole("button", { name: /^Server maintenance/ }));
    let menu = screen.getByRole("menu", { name: "Status and sync" });
    expect(items(menu)).toEqual(["Sync now", "Auto-record calls & meetings"]);
    // Each thing once: the line says why already, so the details don't say it again.
    expect(menu.querySelector(".el-menu__title")).toHaveTextContent(/^Server maintenance: 3 waiting · Not synced yet$/);
    fireEvent.keyDown(menu, { key: "Escape" });
    rerender(<PanelStatus {...p} waiting="update_required" />);
    expect(line()).toHaveTextContent("3 waiting to upload · Update");
    fireEvent.click(within(line()).getByRole("button", { name: "Update" }));
    expect(p.onUpdate).toHaveBeenCalledTimes(1);
    expect(p.onRetry).not.toHaveBeenCalled();
    fireEvent.click(within(line()).getByRole("button", { name: /^3 waiting to upload/ }));
    menu = screen.getByRole("menu", { name: "Status and sync" });
    expect(items(menu)).toEqual(["Update", "Sync now", "Auto-record calls & meetings"]);
    expect(menu.querySelector(".el-menu__title")).toHaveTextContent(/^3 waiting to upload · Not synced yet · 3 recordings wait: update EchoLedger$/);
    fireEvent.keyDown(menu, { key: "Escape" });
    // Held for maintenance behind another problem: the details say why.
    rerender(<PanelStatus {...p} failed={1} />);
    fireEvent.click(within(line()).getByRole("button", { name: /^1 not uploaded/ }));
    expect(screen.getByRole("menu").querySelector(".el-menu__title"))
      .toHaveTextContent(/^1 recording didn't upload · Not synced yet · 3 recordings wait: the server is in maintenance$/);
  });

  const props = (over: Partial<Parameters<typeof PanelStatus>[0]> = {}) => ({
    status: base.status, auto: true, pending: 0, waiting: null, failed: 0, syncedAt: 1 as number | null,
    onSync: vi.fn(), onFix: vi.fn(), onRetry: vi.fn(), onUpdate: vi.fn(), onAutoRecord: vi.fn(), ...over,
  });
  const line = () => screen.getByTestId("panel-status");
  const said = () => screen.getByTestId("panel-status-said");
  const items = (menu: HTMLElement) => [...menu.querySelectorAll('[role^="menuitem"]')].map((m) => m.textContent);

  it("says nothing of the file whose own page is open: that page says how far it is (DS-11)", async () => {
    const file = (id: string, over: Partial<UploadItem>) => makeUploadItem(id, { imported: true, title: id, sessionId: `s-${id}`, ...over });
    respond("upload_list", [file("a", { state: "uploading", progress: 33 })]);
    const Page = () => { useOpenPage("s-a"); return null; };
    const { rerender } = render(<><Page /><PanelStatus {...props({ pending: 1 })} /></>);
    await act(flushAsync);
    expect(line(), "nor that all is synced: it isn't").toHaveTextContent(/^Auto-record on$/);
    expect(line().querySelector(".el-panel-status__mark")).toBeEmptyDOMElement();
    await act(() => emitEvent("uploads:changed", [file("a", { state: "uploading", progress: 40 }), file("b", {})]));
    rerender(<><Page /><PanelStatus {...props({ pending: 2 })} /></>);
    expect(line(), "another one still counts").toHaveTextContent("Uploading 1 recording…");
    rerender(<PanelStatus {...props({ pending: 2 })} />);
    expect(line(), "the page is closed").toHaveTextContent("Uploading 2 recordings…");
  });

  const words = (over: Partial<LibraryItem["transcript"] & object> = {}) => ({ final_status: "processing", final_transcript_id: null, live_available: false, preview: null, ...over });
  const recording = (id: string, over: Partial<LibraryItem> = {}) => makeItem(id, { title: id, started_at: new Date().toISOString(), processing_since: new Date().toISOString(), status: "processing", transcript: words(), ...over });
  const READY = { status: "completed", transcript: words({ final_status: "completed", final_transcript_id: "t1", preview: "Hello." }) };

  it("says on every page what is transcribed for this person, by the list a page shows or, with none, by asking itself (DS-11)", async () => {
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout", "setInterval", "clearInterval", "Date"] });
    vi.spyOn(document, "hasFocus").mockReturnValue(true);
    try {
      respond("library_list", [recording("a"), recording("b", READY)]);
      render(<PanelStatus {...props()} />);
      await act(async () => void (await vi.advanceTimersByTimeAsync(1_500)));
      expect(line()).toHaveTextContent(/^Transcribing 1 recording…$/);
      expect(line().querySelector(".el-ring__arc"), "nobody knows how far they all are").toHaveClass("el-ring__arc--none");
      // The core brought a newer list: a page's, or the upload's own.
      respond("library_list", [recording("a"), recording("c", { status: "completed", transcript: words({ final_status: "completed", final_transcript_id: "t2", preview: "Haan.", views: { status: "making", default: "roman", progress: {} } }) })]);
      await act(() => emitEvent("library:updated", 1));
      await act(async () => void (await vi.advanceTimersByTimeAsync(0)));
      expect(line(), "its Roman Urdu is part of it").toHaveTextContent(/^Transcribing 2 recordings…$/);
      // No list is open, so the line asks the server for the end of it.
      respond("library_refresh", [recording("a", READY), recording("c", READY)]);
      respond("library_list", [recording("a", READY), recording("c", READY)]);
      await act(async () => void (await vi.advanceTimersByTimeAsync(20_000)));
      expect(line()).toHaveTextContent(/^Synced · Auto-record on$/);
      const asked = callsOf("library_refresh").length;
      await act(async () => void (await vi.advanceTimersByTimeAsync(60_000)));
      expect(callsOf("library_refresh"), "nothing is on its way, and nothing is asked").toHaveLength(asked);
    } finally {
      vi.useRealTimers();
      vi.restoreAllMocks();
    }
  });

  it("reads no list of its own while a page shows one, leaves out the open page's recording and one that has been stuck for a day (DS-11)", async () => {
    const list = [recording("a"), recording("old", { processing_since: new Date(Date.now() - 25 * 3_600_000).toISOString() })];
    const List = ({ items }: { items: LibraryItem[] }) => { useReadyTimes(items); return null; };
    const Page = () => { useOpenPage("a"); return null; };
    const { rerender } = render(<><List items={list} /><PanelStatus {...props()} /></>);
    await act(flushAsync);
    expect(line()).toHaveTextContent(/^Transcribing 1 recording…$/);
    await act(() => emitEvent("library:updated", 1));
    expect(callsOf("library_list")).toEqual([]);
    rerender(<><List items={list} /><Page /><PanelStatus {...props()} /></>);
    expect(line()).toHaveTextContent(/^Auto-record on$/);
    const ready = [recording("a", READY), list[1]];
    rerender(<><List items={ready} /><PanelStatus {...props()} /></>);
    expect(line(), "that one is in Needs you").toHaveTextContent(/^Synced · Auto-record on$/);
    // One that is deleted on its way is on it no more.
    rerender(<><List items={list} /><PanelStatus {...props()} /></>);
    expect(line()).toHaveTextContent(/^Transcribing/);
    const none: LibraryItem[] = [];
    rerender(<><List items={none} /><PanelStatus {...props()} /></>);
    expect(line()).toHaveTextContent(/^Synced/);
  });

  it("uploading: the ring of the file that goes up now, as its row has it, following the core in any place; a Sync now keeps its own sign (DS-11)", async () => {
    const file = (id: string, over: Partial<UploadItem>) => makeUploadItem(id, { imported: true, title: id, ...over });
    respond("upload_list", [file("a", { state: "uploading", progress: 33 }), file("b", {})]);
    const { rerender, unmount } = render(<PanelStatus {...props({ pending: 2 })} />);
    await act(flushAsync);
    const arc = () => line().querySelector(".el-ring__arc")!;
    expect(line()).toHaveTextContent("Uploading 2 recordings…");
    expect(arc()).toHaveAttribute("stroke-dashoffset", "67");
    expect(line().querySelector(".el-spinner"), "nothing turns round and round").toBeNull();
    await act(() => emitEvent("uploads:changed", [file("a", { state: "uploading", progress: 80 }), file("b", {})]));
    expect(arc()).toHaveAttribute("stroke-dashoffset", "20");
    // Before the next file's first part is there nobody knows: the circle alone.
    await act(() => emitEvent("uploads:changed", [file("b", { state: "uploading" })]));
    expect(arc()).toHaveClass("el-ring__arc--none");
    // No answer from the server: it says that it is paused, and the ring stands where it stopped, without the accent.
    await act(() => emitEvent("uploads:changed", [file("b", { progress: 40, attempts: 1, lastError: "The server is busy." })]));
    expect(line()).toHaveTextContent(/^Paused$/);
    await act(() => emitEvent("uploads:changed", [file("b", { progress: 40, attempts: 2, lastError: "You're offline. Check your internet connection and try again." })]));
    expect(line(), "the reason, where the app knows it").toHaveTextContent(/^No internet$/);
    expect(arc()).toHaveAttribute("stroke-dashoffset", "60");
    expect(line().querySelector(".el-ring")).toHaveClass("el-ring--still");
    rerender(<PanelStatus {...props({ pending: 0 })} />);
    expect(line().querySelector(".el-ring")).toBeNull();
    await act(flushAsync);
    expect(listenerCount("uploads:changed"), "it listens only while something goes up").toBe(0);
    unmount();
  });

  it("is one line; a press opens its details: what it says, Sync now and Auto-record, each doing its thing", () => {
    const p = props();
    render(<PanelStatus {...p} />);
    expect(line()).toHaveTextContent("Synced · Auto-record on");
    expect(screen.queryByRole("button", { name: /Fix|Try again/ })).toBeNull();
    fireEvent.click(within(line()).getByRole("button", { name: /^Synced · Auto-record on/ }));
    const menu = screen.getByRole("menu", { name: "Status and sync" });
    expect(items(menu)).toEqual(["Sync now", "Auto-record calls & meetings"]);
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Sync now" }));
    expect(p.onSync).toHaveBeenCalledTimes(1);
    fireEvent.click(within(line()).getByRole("button", { name: /^Synced/ }));
    fireEvent.click(within(screen.getByRole("menu")).getByRole("menuitemcheckbox", { name: "Auto-record calls & meetings" }));
    expect(p.onAutoRecord).toHaveBeenCalledTimes(1);
  });

  it("its details say when it last synced, or why it couldn't, in the menu's title (not a tooltip)", async () => {
    respond("library_refresh", []);
    render(<PanelStatus {...props()} onSync={() => void syncLibrary().catch(() => undefined)} />);
    await act(async () => {
      await syncLibrary();
    });
    const button = within(line()).getByRole("button", { name: /^Synced/ });
    expect(button).not.toHaveAttribute("title");
    fireEvent.click(button);
    expect(screen.getByRole("menu", { name: "Status and sync" }).querySelector(".el-menu__title")).toHaveTextContent("Synced just now");
    fireEvent.keyDown(screen.getByRole("menu"), { key: "Escape" });
    fail("library_refresh", "The server didn't answer.");
    await act(async () => {
      await syncLibrary().catch(() => undefined);
    });
    fireEvent.click(within(line()).getByRole("button", { name: /^Couldn't sync/ }));
    const menu = screen.getByRole("menu");
    // The error's words start with "Couldn't sync": said once.
    expect(menu.querySelector(".el-menu__title")).toHaveTextContent(/^Couldn't sync: The server didn't answer\.$/);
    // A screen reader hears it on opening: the menu is described by its title.
    expect(menu).toHaveAccessibleDescription("Couldn't sync: The server didn't answer.");
  });

  it("a problem's details start with its words in full (the line may be cut short, in Urdu above all)", async () => {
    await act(() => setLanguage("ur", { root: false }));
    render(<PanelStatus {...props({ failed: 3 })} />);
    fireEvent.click(line().querySelector<HTMLButtonElement>(".el-panel-status__line")!);
    const title = stripIsolates(screen.getByRole("menu").querySelector(".el-menu__title")?.textContent ?? "");
    expect(title.startsWith(stripIsolates(panelLine({ ...base, failed: 3 }).text))).toBe(true);
    expect(title).toContain("نہیں ہوئیں");
  });

  it("recordings that didn't upload: a few words that fit beside Try again; the details and a screen reader get the sentence", async () => {
    const { rerender } = render(<PanelStatus {...props()} />);
    rerender(<PanelStatus {...props({ failed: 1 })} />);
    expect(line().querySelector(".el-panel-status__text")).toHaveTextContent(/^1 not uploaded$/);
    await frame();
    expect(said()).toHaveTextContent("1 recording didn't upload");
    fireEvent.click(within(line()).getByRole("button", { name: /^1 not uploaded/ }));
    expect(screen.getByRole("menu").querySelector(".el-menu__title")).toHaveTextContent(/^1 recording didn't upload · /);
  });

  it("recordings kept on this computer for space: never \"Synced\"; how many wait, and Free up opens Free up space", async () => {
    // Not while a recording runs, after a setup problem and after uploads that failed; before a sync and "Synced".
    expect(panelLine({ ...base, held: 2 })).toEqual({ tone: "problem", text: "2 recordings wait for space", short: "2 wait for space", action: "space" });
    expect(panelLine({ ...base, held: 1, auto: null, syncing: true })).toMatchObject({ short: "1 waits for space", action: "space" });
    expect(panelLine({ ...base, held: 2, failed: 1 })).toMatchObject({ short: "1 not uploaded", action: "retry" });
    expect(panelLine({ ...base, held: 0 })).toEqual({ tone: "ok", text: "Synced · Auto-record on" });
    const Sheet = () => <output data-testid="free-up">{useFreeUpRequest() > 0 ? "open" : "closed"}</output>;
    render(<><PanelStatus {...props({ held: 2, syncedAt: null })} /><Sheet /></>);
    expect(screen.getByTestId("free-up")).toHaveTextContent("closed");
    expect(line()).toHaveTextContent("2 wait for space · Free up");
    expect(line()).not.toHaveTextContent("Synced");
    expect(line().querySelector(".el-panel-status__mark svg")).not.toBeNull();
    fireEvent.click(within(line()).getByRole("button", { name: "Free up" }));
    expect(screen.getByTestId("free-up")).toHaveTextContent("open");
    act(closeFreeUp);
    // Its details: the whole sentence, where they are and why, and the same way out.
    fireEvent.click(within(line()).getByRole("button", { name: /^2 wait for space/ }));
    const menu = screen.getByRole("menu", { name: "Status and sync" });
    expect(items(menu)).toEqual(["Free up space", "Sync now", "Auto-record calls & meetings"]);
    expect(menu.querySelector(".el-menu__title")).toHaveTextContent(/^2 recordings wait for space · On this computer only · storage full · Not synced yet$/);
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Free up space" }));
    expect(screen.getByTestId("free-up")).toHaveTextContent("open");
    act(closeFreeUp);
  });

  it("the short words in Urdu, for one and for several", async () => {
    await act(() => setLanguage("ur", { root: false }));
    const short = (over: Partial<PanelLineInput>) => stripIsolates(panelLine({ ...base, ...over }).short ?? "");
    expect(short({ failed: 1 })).toBe("1 اپ لوڈ ناکام");
    expect(short({ failed: 2 })).toBe("2 اپ لوڈ ناکام");
    // The whole sentence stays for the details and a screen reader.
    expect(stripIsolates(panelLine({ ...base, failed: 2 }).text)).toBe("2 ریکارڈنگز اپ لوڈ نہیں ہوئیں");
    expect(short({ held: 1 })).toBe("1 جگہ کے انتظار میں");
    expect(short({ held: 2 })).toBe("2 جگہ کے انتظار میں");
    expect(stripIsolates(panelLine({ ...base, held: 2 }).text)).toBe("2 ریکارڈنگز جگہ کے انتظار میں");
    render(<PanelStatus {...props({ held: 2 })} />);
    expect(within(line()).getByRole("button", { name: "خالی کریں" })).toBeInTheDocument();
  });

  it("a press on the line while its details are open closes them (they don't open again)", () => {
    render(<PanelStatus {...props()} />);
    const button = within(line()).getByRole("button", { name: /^Synced/ });
    fireEvent.click(button);
    expect(screen.getByRole("menu")).toBeInTheDocument();
    expect(button).toHaveAttribute("aria-expanded", "true");
    fireEvent.pointerDown(button);
    fireEvent.click(button);
    expect(screen.queryByRole("menu")).toBeNull();
    expect(button).toHaveAttribute("aria-expanded", "false");
  });

  it("from the keyboard: Enter opens the details with focus on the first item; Esc closes them, focus back on the line", () => {
    render(<PanelStatus {...props()} />);
    const button = within(line()).getByRole("button", { name: /^Synced/ });
    act(() => button.focus());
    // A button's Enter is its click.
    fireEvent.keyDown(button, { key: "Enter" });
    fireEvent.click(button);
    const menu = screen.getByRole("menu", { name: "Status and sync" });
    expect(within(menu).getByRole("menuitem", { name: "Sync now" })).toHaveFocus();
    fireEvent.keyDown(document.activeElement!, { key: "Escape" });
    expect(screen.queryByRole("menu")).toBeNull();
    expect(button).toHaveFocus();
  });

  it("a problem's action is on the line itself: Fix opens the setup, Retry tries the uploads again, a sync again", () => {
    const p = props({ status: { kind: "setup", text: "Needs setup" } });
    const { rerender } = render(<PanelStatus {...p} />);
    expect(line()).toHaveTextContent("Calls won't record · Fix");
    fireEvent.click(within(line()).getByRole("button", { name: "Fix" }));
    expect(p.onFix).toHaveBeenCalledTimes(1);
    // One name for it: Fix, on the line and in the details.
    fireEvent.click(within(line()).getByRole("button", { name: /^Calls won't record/ }));
    expect(items(screen.getByRole("menu"))).toEqual(["Fix", "Sync now", "Auto-record calls & meetings"]);
    fireEvent.keyDown(screen.getByRole("menu"), { key: "Escape" });
    rerender(<PanelStatus {...p} status={base.status} failed={2} />);
    fireEvent.click(within(line()).getByRole("button", { name: "Try again" }));
    expect(p.onRetry).toHaveBeenCalledTimes(1);
    // The details say it too, with Sync now.
    fireEvent.click(within(line()).getByRole("button", { name: /^2 not uploaded/ }));
    expect(items(screen.getByRole("menu"))).toEqual(["Try again", "Sync now", "Auto-record calls & meetings"]);
  });

  it("Retry runs once at a time: pressed again while it runs, nothing; it is off on the line and in the details until done", async () => {
    let done: () => void = () => undefined;
    const onRetry = vi.fn(() => new Promise<void>((r) => { done = r; }));
    render(<PanelStatus {...props({ failed: 2, onRetry })} />);
    const retry = within(line()).getByRole("button", { name: "Try again" });
    act(() => retry.focus());
    fireEvent.click(retry);
    fireEvent.click(retry);
    expect(onRetry).toHaveBeenCalledTimes(1);
    // Off, and still focused: aria-disabled and the guard, not disabled (which would drop focus to the page).
    expect(retry).toHaveAttribute("aria-disabled", "true");
    expect(retry).toBeEnabled();
    expect(retry).toHaveFocus();
    fireEvent.click(within(line()).getByRole("button", { name: /^2 not uploaded/ }));
    expect(within(screen.getByRole("menu")).getByRole("menuitem", { name: "Try again" })).toHaveAttribute("aria-disabled", "true");
    fireEvent.keyDown(screen.getByRole("menu"), { key: "Escape" });
    await act(async () => {
      done();
      await flushAsync();
    });
    expect(retry).not.toHaveAttribute("aria-disabled");
    fireEvent.click(retry);
    expect(onRetry).toHaveBeenCalledTimes(2);
  });

  it("a viewer's line: recording is off for viewers, with a grey dot and nothing to fix; a sync's problem still comes first", () => {
    const viewer: PanelLineInput = { ...base, auto: null, status: { kind: "idle", text: "Recording is off for viewers" } };
    expect(panelLine(viewer)).toEqual({ tone: "off", text: "Recording is off for viewers" });
    expect(panelLine({ ...viewer, syncedAt: null })).toEqual({ tone: "off", text: "Recording is off for viewers" });
    expect(panelLine({ ...viewer, syncError: "offline" })).toEqual({ tone: "problem", text: "Couldn't sync", action: "sync" });
    render(<PanelStatus {...props({ status: viewer.status, auto: null, onAutoRecord: undefined })} />);
    expect(line()).toHaveTextContent(/^Recording is off for viewers$/);
    expect(line().querySelector(".el-status--idle .el-status__dot")).not.toBeNull();
    expect(within(line()).queryByRole("button", { name: /Fix/ })).toBeNull();
    fireEvent.click(within(line()).getByRole("button", { name: /^Recording is off for viewers/ }));
    expect(items(screen.getByRole("menu"))).toEqual(["Sync now"]);
  });

  it("while recording it says what and for how long; a viewer's computer has no auto-record to offer", () => {
    render(<PanelStatus {...props({ status: { kind: "recording", text: "Recording · Zoom", time: "1:40" }, auto: null, onAutoRecord: undefined })} />);
    expect(line()).toHaveTextContent("Recording · Zoom · 1:40");
    // The " · " is its own, outside the time's left-to-right span (right to left too).
    expect(line().querySelector(".el-panel-status__time")).toHaveTextContent(/^1:40$/);
    fireEvent.click(within(line()).getByRole("button", { name: /^Recording · Zoom/ }));
    expect(items(screen.getByRole("menu"))).toEqual(["Sync now"]);
  });

  it("its live region is outside the button and says only a change of problem or of recording; the Library's own syncs say nothing", async () => {
    respond("library_refresh", []);
    const p = props({ onSync: () => void syncLibrary().catch(() => undefined) });
    const { rerender } = render(<PanelStatus {...p} />);
    expect(said()).toHaveAttribute("role", "status");
    expect(said().closest("button")).toBeNull();
    expect(within(line()).getByRole("button", { name: /^Synced/ }).querySelector('[role="status"], [aria-live]')).toBeNull();
    expect(said()).toHaveTextContent("");
    // A sync of the Library's own (every few seconds while transcribing): no "Syncing…", nothing said.
    let finish: (items: never[]) => void = () => undefined;
    respondWith("library_refresh", () => new Promise((r) => { finish = r; }));
    let background!: Promise<unknown>;
    act(() => {
      background = syncLibrary();
    });
    expect(line()).toHaveTextContent("Synced · Auto-record on");
    await act(async () => {
      finish([]);
      await background;
    });
    await frame();
    expect(said()).toHaveTextContent("");
    // A problem comes: said; the same problem again: nothing new.
    rerender(<PanelStatus {...p} failed={2} />);
    await frame();
    expect(said()).toHaveTextContent("2 recordings didn't upload");
    rerender(<PanelStatus {...p} failed={2} pending={1} />);
    await frame();
    expect(said()).toHaveTextContent("2 recordings didn't upload");
    // It's over: said.
    rerender(<PanelStatus {...p} />);
    await frame();
    expect(said()).toHaveTextContent("Synced · Auto-record on");
    // Recording starts: said, but not its clock.
    rerender(<PanelStatus {...p} status={{ kind: "recording", text: "Recording · Zoom", time: "0:01" }} />);
    await frame();
    expect(said()).toHaveTextContent(/^Recording · Zoom$/);
    rerender(<PanelStatus {...p} status={{ kind: "recording", text: "Recording · Zoom", time: "0:02" }} />);
    await frame();
    expect(said()).toHaveTextContent(/^Recording · Zoom$/);
  });

  it("Sync now shows Syncing… while it runs, and says how it went, each time, the same words too", async () => {
    let finish: (items: never[]) => void = () => undefined;
    respondWith("library_refresh", () => new Promise((r) => { finish = r; }));
    const frames = holdFrames();
    try {
      render(<PanelStatus {...props({ onSync: () => void syncLibrary({ asked: true }).catch(() => undefined) })} />);
      for (let i = 0; i < 2; i++) {
        fireEvent.click(within(line()).getByRole("button", { name: /^Synced/ }));
        fireEvent.click(within(screen.getByRole("menu")).getByRole("menuitem", { name: "Sync now" }));
        expect(line()).toHaveTextContent("Syncing…");
        await act(async () => {
          finish([]);
          await flushAsync();
        });
        expect(line()).toHaveTextContent("Synced · Auto-record on");
        // Emptied, then said on the next frame: the second time is heard too.
        expect(said()).toHaveTextContent("");
        frames.next();
        expect(said()).toHaveTextContent("Synced · Auto-record on");
      }
    } finally {
      vi.unstubAllGlobals();
    }
  });

  it("one sync at a time: an asked one joins a background sync under way (and is said); a background sync after it is quiet", async () => {
    let finish: (items: never[]) => void = () => undefined;
    respondWith("library_refresh", () => new Promise((r) => { finish = r; }));
    render(<PanelStatus {...props()} />);
    let background!: Promise<unknown>;
    let asked!: Promise<unknown>;
    act(() => {
      background = syncLibrary();
    });
    expect(line()).toHaveTextContent("Synced · Auto-record on");
    // Sync now while it runs: no second sync; it shows, and its end is said.
    act(() => {
      asked = syncLibrary({ asked: true });
    });
    expect(asked).toBe(background);
    expect(callsOf("library_refresh")).toHaveLength(1);
    expect(line()).toHaveTextContent("Syncing…");
    // Sync now is off while the asked sync runs.
    fireEvent.click(within(line()).getByRole("button", { name: /^Syncing/ }));
    expect(within(screen.getByRole("menu")).getByRole("menuitem", { name: "Sync now" })).toHaveAttribute("aria-disabled", "true");
    fireEvent.keyDown(screen.getByRole("menu"), { key: "Escape" });
    await act(async () => {
      finish([]);
      await asked;
    });
    await frame();
    expect(said()).toHaveTextContent("Synced · Auto-record on");
    // The Library's own sync right after: a new one, quiet, and Sync now stays on.
    let after!: Promise<unknown>;
    act(() => {
      after = syncLibrary();
    });
    expect(after).not.toBe(asked);
    expect(callsOf("library_refresh")).toHaveLength(2);
    expect(line()).toHaveTextContent("Synced · Auto-record on");
    fireEvent.click(within(line()).getByRole("button", { name: /^Synced/ }));
    expect(within(screen.getByRole("menu")).getByRole("menuitem", { name: "Sync now" })).not.toHaveAttribute("aria-disabled");
    fireEvent.keyDown(screen.getByRole("menu"), { key: "Escape" });
    await act(async () => {
      finish([]);
      await after;
    });
    await frame();
    expect(said()).toHaveTextContent("Synced · Auto-record on");
    expect(said().textContent).toBe("Synced · Auto-record on");
  });

  it("an asked sync is the line's to say only while the line can show it; the search's Sync the library decides when it ends", async () => {
    respond("library_refresh", []);
    const run = vi.fn();
    const sync = () => paletteCommands(makeStatus(), { go: vi.fn(), run }).find((c) => c.id === "sync")!;
    /** The notice the search's sync leaves, read when it ends (none: the line says it). */
    const notice = (i: number) => (run.mock.calls[i][1] as () => string | undefined)();
    // No line (classic, or the panel hidden): the notice says it.
    expect(syncSaid()).toBe(false);
    sync().run();
    await act(async () => void (await run.mock.calls[0][0]()));
    expect(notice(0)).toBe("Library synced");
    const { rerender } = render(<PanelStatus {...props()} />);
    expect(syncSaid()).toBe(true);
    sync().run();
    await act(async () => void (await run.mock.calls[1][0]()));
    expect(notice(1)).toBeUndefined();
    // An error too: nothing is left for a notice; the line says it.
    fail("library_refresh", "The server didn't answer.");
    sync().run();
    await act(async () => expect(await run.mock.calls[2][0]()).toBeUndefined());
    await frame();
    expect(said()).toHaveTextContent("Couldn't sync");
    // The line shows something above a sync (a recording, a setup problem, failed or held uploads): it can't show the
    // sync, so the error is the notice's, as without a line.
    for (const over of [
      { status: { kind: "recording" as const, text: "Recording · Zoom", time: "1:40" } }, { status: { kind: "setup" as const, text: "Needs setup" } },
      { failed: 2 }, { pending: 2, waiting: "maintenance" as const }, { pending: 1, waiting: "update_required" as const },
    ]) {
      rerender(<PanelStatus {...props(over)} />);
      expect(syncSaid(), JSON.stringify(over)).toBe(false);
    }
    sync().run();
    await act(async () => expect(run.mock.calls[3][0]()).rejects.toThrow("The server didn't answer."));
    rerender(<PanelStatus {...props({ pending: 2 })} />);
    expect(syncSaid(), "uploads going up as usual: the line shows a sync").toBe(true);
    cleanup();
    expect(syncSaid()).toBe(false);
  });

  it("how an asked sync went is said in its own words, never the line's other news: during a recording, \"Synced just now\"", async () => {
    respond("library_refresh", []);
    render(<PanelStatus {...props({ status: { kind: "recording", text: "Recording · Zoom", time: "1:40" }, auto: null, onAutoRecord: undefined, syncedAt: undefined })} />);
    await frame();
    expect(said()).toHaveTextContent("");
    await act(async () => void (await syncLibrary({ asked: true })));
    await frame();
    expect(said()).toHaveTextContent(/^Synced just now$/);
    // A failed one while the line can't show it is the notice's: the line says nothing of it.
    fail("library_refresh", "The server didn't answer.");
    await act(async () => void (await syncLibrary({ asked: true }).catch(() => undefined)));
    await frame();
    expect(said()).not.toHaveTextContent("Recording · Zoom");
    expect(said()).not.toHaveTextContent("Couldn't sync");
  });

  it("Retry after \"Couldn't sync\" shows Syncing… while it runs", async () => {
    fail("library_refresh", "The server didn't answer.");
    render(<PanelStatus {...props({ onSync: () => void syncLibrary({ asked: true }).catch(() => undefined) })} />);
    await act(async () => {
      await syncLibrary().catch(() => undefined);
    });
    expect(line()).toHaveTextContent("Couldn't sync · Try again");
    let finish: (items: never[]) => void = () => undefined;
    respondWith("library_refresh", () => new Promise((r) => { finish = r; }));
    fireEvent.click(within(line()).getByRole("button", { name: "Try again" }));
    expect(line()).toHaveTextContent(/^Syncing…$/);
    await act(async () => {
      finish([]);
      await flushAsync();
    });
    expect(line()).toHaveTextContent("Synced · Auto-record on");
  });

  it("a Sync now from elsewhere (the File menu, ⌘R or F5, the search) is the panel's too: Syncing…, then how it went", async () => {
    let finish: (items: never[]) => void = () => undefined;
    respondWith("library_refresh", () => new Promise((r) => { finish = r; }));
    render(<PanelStatus {...props()} />);
    let asked!: Promise<unknown>;
    act(() => {
      asked = syncLibrary({ asked: true });
    });
    expect(line()).toHaveTextContent("Syncing…");
    await act(async () => {
      finish([]);
      await asked;
    });
    await frame();
    expect(said()).toHaveTextContent("Synced · Auto-record on");
  });

  it("in Urdu", async () => {
    await act(() => setLanguage("ur", { root: false }));
    expect(stripIsolates(panelLine(base).text)).toBe("سنک ہو گیا · خودکار ریکارڈنگ آن");
    expect(stripIsolates(panelLine({ ...base, status: { kind: "setup", text: "" } }).text)).toBe("کالز ریکارڈ نہیں ہوں گی");
    expect(stripIsolates(panelLine({ ...base, pending: 3, waiting: "update_required" }).text)).toBe("3 اپ لوڈ باقی");
    expect(stripIsolates(panelLine({ ...base, pending: 3, waiting: "maintenance" }).text)).toBe("سرور کی دیکھ بھال: 3 انتظار میں");
    expect(stripIsolates(panelLine({ ...base, syncedAt: null }).text)).toBe("ابھی سنک نہیں ہوا · خودکار ریکارڈنگ آن");
    const { rerender } = render(<PanelStatus {...props({ status: { kind: "setup", text: "" } })} />);
    expect(within(line()).getByRole("button", { name: "ٹھیک کریں" })).toBeInTheDocument();
    rerender(<PanelStatus {...props({ pending: 3, waiting: "update_required" })} />);
    expect(within(line()).getByRole("button", { name: "اپ ڈیٹ کریں" })).toBeInTheDocument();
    // Sync now, in the details, in Urdu.
    fireEvent.click(line().querySelector<HTMLButtonElement>(".el-panel-status__line")!);
    expect(within(screen.getByRole("menu")).getByRole("menuitem", { name: "ابھی سنک کریں" })).toBeInTheDocument();
  });
});
