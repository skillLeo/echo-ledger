// UX-19: at most three first-run tips in the whole app, two of them on the desktop (the phone has the third): from the
// second time the app opens, one a session, each with its ×, and never shown again once closed or once the person uses
// what it points at. 1: Record, "More ways to record: voice note, import". 2: the avatar, "Your account, theme, zoom and
// settings are here".
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { NavShell } from "./NavShell";
import { firstRunTipsForTests, nextTip, TIPS } from "./FirstRunTips";
import { resetLanguageForTests, setLanguage } from "../../i18n";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

function Shell() {
  return (
    <NavShell place="library" onPlace={() => undefined} onHome={() => undefined} status={{ kind: "ready", text: "Ready to record" }}
      onSetupHealth={() => undefined} onHelp={() => undefined} onRecord={() => undefined} onUpload={() => undefined} onVoiceNote={() => undefined}
      callRecording={{ on: true, toggle: () => undefined }} onSearch={() => undefined} searchKeys="⌘K"
      me={{ name: "Ayesha Khan", email: "ayesha@example.test", plan: null }} account={[{ label: "Sign out", onPick: () => undefined }]}
      panels={{ library: <p>Views</p> }} layoutFor="ledger.example.test|ayesha@example.test|w1">
      <p>The page</p>
    </NavShell>
  );
}

/** One run of the app: a new session (sessionStorage is the window's), the shell shown. */
const open = async () => {
  cleanup();
  window.sessionStorage.clear();
  render(<Shell />);
  await act(async () => undefined);
};
const tip = () => screen.queryByRole("status", { name: /^Tip/ });

describe("first-run tips (UX-19)", () => {
  beforeEach(() => {
    Object.defineProperty(window, "innerWidth", { value: 1440, configurable: true, writable: true });
    window.localStorage.clear();
    firstRunTipsForTests(true);
  });
  afterEach(() => {
    firstRunTipsForTests(false);
    resetLanguageForTests();
  });

  it("chooses none on the first open, then each in turn until it is done (pure)", () => {
    expect(TIPS).toEqual(["record", "avatar"]);
    expect(nextTip(1, [])).toBeNull();
    expect(nextTip(2, [])).toBe("record");
    expect(nextTip(5, ["record"])).toBe("avatar");
    expect(nextTip(9, ["record", "avatar"])).toBeNull();
  });

  it("none the first time; from the second, Record's, beside it; its × closes it for good, and one a session", async () => {
    await open();
    expect(tip()).toBeNull();
    await open();
    const shown = tip()!;
    expect(shown).toHaveTextContent("More ways to record: voice note, import");
    expect(shown).toHaveAttribute("data-tip", "record");
    fireEvent.click(within(shown).getByRole("button", { name: "Close tip" }));
    expect(tip()).toBeNull();
    // The same session (a reload is the same one): no second tip.
    cleanup();
    render(<Shell />);
    await act(async () => undefined);
    expect(tip()).toBeNull();
    // The next run: the avatar's.
    await open();
    expect(tip()).toHaveTextContent("Your account, theme, zoom and settings are here");
    expect(tip()).toHaveAttribute("data-tip", "avatar");
    fireEvent.click(within(tip()!).getByRole("button", { name: "Close tip" }));
    await open();
    expect(tip()).toBeNull();
    await open();
    expect(tip()).toBeNull();
  });

  it("a tip not closed comes back the next run; using what it points at is as good as closing it", async () => {
    await open();
    await open();
    expect(tip()).toHaveAttribute("data-tip", "record");
    await open();
    expect(tip()).toHaveAttribute("data-tip", "record");
    // Record's menu opened (its arrow now; the one button after REC-01): any press on Record.
    fireEvent.pointerDown(document.querySelector(".el-rail__record button:last-of-type")!);
    expect(tip()).toBeNull();
    await open();
    expect(tip()).toHaveAttribute("data-tip", "avatar");
    fireEvent.pointerDown(screen.getByRole("button", { name: /^Account, Ayesha Khan/ }));
    expect(tip()).toBeNull();
    await open();
    expect(tip()).toBeNull();
  });

  it("in Urdu", async () => {
    await setLanguage("ur");
    await open();
    await open();
    expect(screen.getByRole("status", { name: /^ٹپ/ })).toHaveTextContent("ریکارڈ کرنے کے مزید طریقے: وائس نوٹ، امپورٹ");
    expect(screen.getByRole("button", { name: "ٹپ بند کریں" })).toBeInTheDocument();
  });

  it("no tip in any other test (vitest.setup.ts turns them off)", async () => {
    firstRunTipsForTests(false);
    await open();
    await open();
    expect(tip()).toBeNull();
  });
});
