// UX-05: the panel's foot is one status line ("✓ Synced · Auto-record on"); on a problem it says the problem and its one
// action ("Calls won't record · Fix"); a press on the line opens its details, which hold Sync now.
import { afterEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { PanelStatus, panelLine, type PanelLineInput } from "./PanelStatus";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";

const base: PanelLineInput = { status: { kind: "ready", text: "Ready to record" }, auto: true, syncing: false, syncError: null, pending: 0, waiting: false, failed: 0 };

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
    expect(panelLine({ ...base, pending: 3, waiting: true })).toEqual({ tone: "problem", text: "3 waiting to upload", action: "retry" });
    expect(panelLine({ ...base, failed: 2 })).toEqual({ tone: "problem", text: "2 recordings didn't upload", action: "retry" });
    expect(panelLine({ ...base, failed: 2, status: { kind: "setup", text: "Needs setup" } })).toEqual({ tone: "problem", text: "Calls won't record", action: "fix" });
    expect(panelLine({ ...base, failed: 2, status: { kind: "recording", text: "Recording · Zoom", time: "1:40" } }))
      .toEqual({ tone: "recording", text: "Recording · Zoom", time: "1:40" });
  });

  const props = (over: Partial<Parameters<typeof PanelStatus>[0]> = {}) => ({
    status: base.status, auto: true, pending: 0, waiting: false, failed: 0,
    onSync: vi.fn(), onFix: vi.fn(), onRetry: vi.fn(), onAutoRecord: vi.fn(), ...over,
  });
  const line = () => screen.getByTestId("panel-status");
  const items = (menu: HTMLElement) => [...menu.querySelectorAll('[role^="menuitem"]')].map((m) => m.textContent);

  it("is one line; a press opens its details: what it says, Sync now and Auto-record, each doing its thing", () => {
    const p = props();
    render(<PanelStatus {...p} />);
    expect(line()).toHaveTextContent("Synced · Auto-record on");
    expect(screen.queryByRole("button", { name: /Fix|Retry/ })).toBeNull();
    fireEvent.click(within(line()).getByRole("button", { name: /^Synced · Auto-record on/ }));
    const menu = screen.getByRole("menu", { name: "Status and sync" });
    expect(items(menu)).toEqual(["Sync now", "Auto-record calls & meetings"]);
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Sync now" }));
    expect(p.onSync).toHaveBeenCalledTimes(1);
    fireEvent.click(within(line()).getByRole("button", { name: /^Synced/ }));
    fireEvent.click(within(screen.getByRole("menu")).getByRole("menuitemcheckbox", { name: "Auto-record calls & meetings" }));
    expect(p.onAutoRecord).toHaveBeenCalledTimes(1);
  });

  it("a problem's action is on the line itself: Fix opens the setup, Retry tries the uploads again, a sync again", () => {
    const p = props({ status: { kind: "setup", text: "Needs setup" } });
    const { rerender } = render(<PanelStatus {...p} />);
    expect(line()).toHaveTextContent("Calls won't record · Fix");
    fireEvent.click(within(line()).getByRole("button", { name: "Fix" }));
    expect(p.onFix).toHaveBeenCalledTimes(1);
    rerender(<PanelStatus {...p} status={base.status} failed={2} />);
    fireEvent.click(within(line()).getByRole("button", { name: "Retry" }));
    expect(p.onRetry).toHaveBeenCalledTimes(1);
    // The details say it too, with Sync now.
    fireEvent.click(within(line()).getByRole("button", { name: /^2 recordings didn't upload/ }));
    expect(items(screen.getByRole("menu"))).toEqual(["Retry", "Sync now", "Auto-record calls & meetings"]);
  });

  it("while recording it says what and for how long; a viewer's computer has no auto-record to offer", () => {
    render(<PanelStatus {...props({ status: { kind: "recording", text: "Recording · Zoom", time: "1:40" }, auto: null, onAutoRecord: undefined })} />);
    expect(line()).toHaveTextContent("Recording · Zoom · 1:40");
    fireEvent.click(within(line()).getByRole("button", { name: /^Recording · Zoom/ }));
    expect(items(screen.getByRole("menu"))).toEqual(["Sync now"]);
  });

  it("in Urdu", async () => {
    await act(() => setLanguage("ur", { root: false }));
    expect(stripIsolates(panelLine(base).text)).toBe("سنک ہو گیا · خودکار ریکارڈنگ آن");
    expect(stripIsolates(panelLine({ ...base, status: { kind: "setup", text: "" } }).text)).toBe("کالز ریکارڈ نہیں ہوں گی");
    expect(stripIsolates(panelLine({ ...base, pending: 3, waiting: true }).text)).toBe("3 اپ لوڈ کے انتظار میں");
    render(<PanelStatus {...props({ status: { kind: "setup", text: "" } })} />);
    expect(within(line()).getByRole("button", { name: "ٹھیک کریں" })).toBeInTheDocument();
  });
});
