// UX-19: at most three first-run tips in the whole app, two of them on the desktop (the phone has the third): from the
// second time the app opens, one a session, each with its ×, and never shown again once closed or once the person uses
// what it points at. 1: Record, "More ways to record: voice note, import". 2: the avatar, "Your account, theme, zoom and
// settings are here".
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { NavShell } from "./NavShell";
import { firstRunTipsForTests, nextTip, SHOWINGS, TIPS } from "./FirstRunTips";
import { runAction } from "../actions/registry";
import { TIP_DELAY_MS } from "../components/Tip";
import { resetLanguageForTests, setLanguage } from "../../i18n";
import { SPEAK_EVENT } from "../../lib/speak";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const AYESHA = { name: "Ayesha Khan", email: "ayesha@example.test", plan: null };
type ShellProps = { me?: typeof AYESHA | null; canRecord?: boolean; recording?: boolean; coach?: boolean; place?: "library" | "coach" };
function Shell({ me = AYESHA, canRecord = true, recording = false, coach = false, place = "library" }: ShellProps) {
  return (
    <NavShell place={place} coach={coach} onPlace={() => undefined} onHome={() => undefined} status={{ kind: "ready", text: "Ready to record" }}
      onSetupHealth={() => undefined} onHelp={() => undefined} onRecord={canRecord ? () => undefined : undefined} recording={recording}
      onUpload={canRecord ? () => undefined : undefined} onVoiceNote={canRecord ? () => undefined : undefined}
      callRecording={{ on: true, toggle: () => undefined }} onSearch={() => undefined} searchKeys="⌘K"
      me={me ?? undefined} account={[{ label: "Sign out", onPick: () => undefined }]}
      panels={{ library: <p>Views</p> }} layoutFor="ledger.example.test|ayesha@example.test|w1">
      <p>The page</p>
    </NavShell>
  );
}

/** One run of the app: a new session (sessionStorage is the window's), the shell shown. */
const open = async (props: ShellProps = {}) => {
  cleanup();
  window.sessionStorage.clear();
  const shown = render(<Shell {...props} />);
  await act(async () => undefined);
  return shown;
};
const tip = () => screen.queryByRole("note", { name: "Tip" });
const frame = () => act(() => new Promise<void>((r) => requestAnimationFrame(() => r())));
/** Record's tip done, so this run's is the avatar's. */
const recordDone = () => window.localStorage.setItem("echoledger-first-run-tips", JSON.stringify({ opens: 1, done: ["record"] }));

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
    expect(TIPS).toEqual(["coach", "record", "avatar"]);
    expect(nextTip(1, [])).toBeNull();
    expect(nextTip(2, [])).toBe("coach");
    expect(nextTip(2, ["coach"])).toBe("record");
    expect(nextTip(5, ["coach", "record"])).toBe("avatar");
    expect(nextTip(9, ["coach", "record", "avatar"])).toBeNull();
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

  it("PR-H01: with Coach in the rail its tip comes first, beside it; opening Coach is using it, then Record's comes", async () => {
    await open({ coach: true });
    await open({ coach: true });
    const shown = tip()!;
    expect(shown).toHaveAttribute("data-tip", "coach");
    expect(shown).toHaveTextContent("Interview or big meeting coming up? Practise with Coach");
    const coach = screen.getByRole("button", { name: "Live Assist, interview and meeting coach" });
    expect(coach).toHaveAccessibleDescription("Interview or big meeting coming up? Practise with Coach");
    fireEvent.pointerDown(coach);
    expect(tip()).toBeNull();
    await open({ coach: true });
    expect(tip()).toHaveAttribute("data-tip", "record");
    // Coach reached another way (the Live page's card): as good as using it.
    window.localStorage.clear();
    await open({ coach: true });
    await open({ coach: true, place: "coach" });
    expect(tip()).toBeNull();
    await open({ coach: true });
    expect(tip()).toHaveAttribute("data-tip", "record");
  });

  it("without Live Assist (no Coach in the rail) there is no Coach tip: Record's comes", async () => {
    await open();
    await open();
    expect(tip()).toHaveAttribute("data-tip", "record");
  });

  it("closed from the keyboard, Coach's tip gives focus to Coach", async () => {
    await open({ coach: true });
    await open({ coach: true });
    const close = screen.getByRole("button", { name: "Close tip" });
    close.focus();
    fireEvent.click(close, { detail: 0 });
    expect(screen.getByRole("button", { name: "Live Assist, interview and meeting coach" })).toHaveFocus();
  });

  it("a tip not closed comes back the next run; using what it points at is as good as closing it", async () => {
    await open();
    await open();
    expect(tip()).toHaveAttribute("data-tip", "record");
    await open();
    expect(tip()).toHaveAttribute("data-tip", "record");
    // Record pressed (its one button, REC-01: it opens Record's menu).
    fireEvent.pointerDown(within(screen.getByRole("navigation", { name: "Main" })).getByRole("button", { name: "Record" }));
    expect(tip()).toBeNull();
    await open();
    expect(tip()).toHaveAttribute("data-tip", "avatar");
    fireEvent.pointerDown(screen.getByRole("button", { name: /^Account, Ayesha Khan/ }));
    expect(tip()).toBeNull();
    await open();
    expect(tip()).toBeNull();
  });

  it(`one neither closed nor used is shown in ${SHOWINGS} sessions, then the next one comes`, async () => {
    await open();
    for (let i = 0; i < SHOWINGS; i++) {
      await open();
      expect(tip()).toHaveAttribute("data-tip", "record");
      // A reload is the same session: it counts once.
      cleanup();
      render(<Shell />);
      await act(async () => undefined);
      expect(tip()).toHaveAttribute("data-tip", "record");
    }
    await open();
    expect(tip()).toHaveAttribute("data-tip", "avatar");
    for (let i = 1; i < SHOWINGS; i++) await open();
    expect(tip()).toHaveAttribute("data-tip", "avatar");
    await open();
    expect(tip()).toBeNull();
  });

  it("the avatar's waits for the avatar: drawn once the account has answered, the tip comes beside it", async () => {
    recordDone();
    const { rerender } = await open({ me: null });
    expect(document.querySelector(".el-rail__me")).toBeNull();
    expect(tip()).toBeNull();
    rerender(<Shell me={AYESHA} />);
    await act(async () => undefined);
    expect(tip()).toHaveAttribute("data-tip", "avatar");
  });

  it("none while something is recorded: the tip waits, and comes back when it ends", async () => {
    await open();
    const { rerender } = await open({ recording: true });
    expect(tip()).toBeNull();
    rerender(<Shell recording={false} />);
    await act(async () => undefined);
    expect(tip()).toHaveAttribute("data-tip", "record");
  });

  it("someone who can't record has no Record's tip: the avatar's comes, even when the role is known after the window opens", async () => {
    await open();
    await open({ canRecord: false });
    expect(tip()).toHaveAttribute("data-tip", "avatar");
    // A later run: the role answers after the window opened (Record's chosen first, then the avatar's instead).
    window.localStorage.clear();
    await open();
    const { rerender } = await open();
    expect(tip()).toHaveAttribute("data-tip", "record");
    rerender(<Shell canRecord={false} />);
    await act(async () => undefined);
    expect(tip()).toHaveAttribute("data-tip", "avatar");
  });

  it("from the keyboard: Esc closes it for good (not while typing); Enter or Space on Record or the avatar is using it", async () => {
    await open();
    await open();
    expect(tip()).toHaveAttribute("data-tip", "record");
    // Esc in a field is the field's.
    const field = document.createElement("input");
    document.body.append(field);
    fireEvent.keyDown(field, { key: "Escape" });
    expect(tip()).toHaveAttribute("data-tip", "record");
    field.remove();
    fireEvent.keyDown(document.body, { key: "Escape" });
    expect(tip()).toBeNull();
    // The next run: the avatar's, used by Enter on it.
    await open();
    expect(tip()).toHaveAttribute("data-tip", "avatar");
    fireEvent.keyDown(screen.getByRole("button", { name: /^Account, Ayesha Khan/ }), { key: "Enter" });
    expect(tip()).toBeNull();
    await open();
    expect(tip()).toBeNull();
    // Space on Record.
    window.localStorage.clear();
    await open();
    await open();
    fireEvent.keyDown(document.querySelector(".el-rail__record button")!, { key: " " });
    expect(tip()).toBeNull();
    await open();
    expect(tip()).toHaveAttribute("data-tip", "avatar");
  });

  it.each([["file.newVoiceNote"], ["file.importAudio"]])("%s (its keys, a menu, the menu bar) is Record's tip used", async (id) => {
    await open();
    await open();
    expect(tip()).toHaveAttribute("data-tip", "record");
    act(() => void runAction(id, { platform: "macos", state: { canRecord: true, recording: false, autoRecord: true } }));
    expect(tip()).toBeNull();
    await open();
    expect(tip()).toHaveAttribute("data-tip", "avatar");
  });

  it("its × is the next Tab stop after the rail, and the rail's tooltip waits while the tip is beside it", async () => {
    recordDone();
    await open();
    const nav = screen.getByRole("navigation", { name: "Main" });
    const tabbable = [...document.querySelectorAll<HTMLElement>("button, a[href], input, select, textarea, [tabindex]")]
      .filter((el) => !nav.contains(el) && el.tabIndex >= 0 && !(nav.compareDocumentPosition(el) & Node.DOCUMENT_POSITION_PRECEDING));
    expect(tabbable[0]).toHaveAccessibleName("Close tip");
    // The avatar's own tooltip waits; once the tip is closed it shows again.
    const avatar = screen.getByRole("button", { name: /^Account, Ayesha Khan/ });
    vi.useFakeTimers();
    try {
      fireEvent.pointerEnter(avatar);
      act(() => vi.advanceTimersByTime(TIP_DELAY_MS));
      expect(screen.queryByRole("tooltip")).toBeNull();
      fireEvent.pointerLeave(avatar);
      fireEvent.click(screen.getByRole("button", { name: "Close tip" }));
      fireEvent.pointerEnter(avatar);
      act(() => vi.advanceTimersByTime(TIP_DELAY_MS));
      expect(screen.getByRole("tooltip")).toHaveTextContent("Account, theme and settings");
    } finally {
      vi.useRealTimers();
    }
  });

  it("for assistive tools: what it points at and its × are described by it; its words are said once a session, a moment after it is drawn, by the window's spoken region", async () => {
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    const said: string[] = [];
    const hear = (e: Event) => said.push((e as CustomEvent<string>).detail);
    window.addEventListener(SPEAK_EVENT, hear);
    try {
      await open();
      await open();
      const text = tip()!.querySelector(".el-first-tip__text")!;
      for (const button of document.querySelectorAll(".el-rail__record button")) {
        expect(button.getAttribute("aria-describedby")?.split(" ")).toContain(text.id);
      }
      expect(screen.getByRole("button", { name: /^Record$/ })).toHaveAccessibleDescription("More ways to record: voice note, import");
      expect(screen.getByRole("button", { name: "Close tip" })).toHaveAccessibleDescription("More ways to record: voice note, import");
      // No region of its own: the window's, already there, says it once the tip has settled.
      expect(screen.queryByTestId("first-tip-said")).toBeNull();
      expect(said).toEqual([]);
      act(() => vi.advanceTimersByTime(300));
      expect(said).toEqual(["Tip: More ways to record: voice note, import"]);
      // Drawn again the same session (a reload): not said again.
      cleanup();
      render(<Shell />);
      await act(async () => undefined);
      act(() => vi.advanceTimersByTime(300));
      expect(said).toHaveLength(1);
      fireEvent.click(screen.getByRole("button", { name: "Close tip" }));
      for (const button of document.querySelectorAll(".el-rail__record button")) expect(button).not.toHaveAttribute("aria-describedby");
    } finally {
      window.removeEventListener(SPEAK_EVENT, hear);
      vi.useRealTimers();
    }
  });

  it("closed from the keyboard, focus goes to what it pointed at; a mouse close leaves focus alone", async () => {
    await open();
    await open();
    const close = screen.getByRole("button", { name: "Close tip" });
    close.focus();
    // A keyboard press of a button is a click with no pointer (detail 0).
    fireEvent.click(close, { detail: 0 });
    expect(tip()).toBeNull();
    expect(screen.getByRole("button", { name: "Record" })).toHaveFocus();
    window.localStorage.clear();
    await open();
    await open();
    screen.getByRole("button", { name: "Close tip" }).focus();
    fireEvent.keyDown(screen.getByRole("button", { name: "Close tip" }), { key: "Escape" });
    expect(tip()).toBeNull();
    expect(screen.getByRole("button", { name: "Record" })).toHaveFocus();
    window.localStorage.clear();
    await open();
    await open();
    fireEvent.click(screen.getByRole("button", { name: "Close tip" }), { detail: 1 });
    expect(screen.getByRole("button", { name: "Record" })).not.toHaveFocus();
  });

  it("Esc is the tip's only when nothing else took it: a key a page or a control handled (defaultPrevented) leaves the tip", async () => {
    await open();
    await open();
    const page = screen.getByText("The page");
    page.addEventListener("keydown", (e) => e.preventDefault());
    fireEvent.keyDown(page, { key: "Escape" });
    expect(tip()).toHaveAttribute("data-tip", "record");
    fireEvent.keyDown(document.body, { key: "Escape" });
    expect(tip()).toBeNull();
  });

  it("in a small window it hides while the panel's flyout is open, and comes back when it closes", async () => {
    Object.defineProperty(window, "innerWidth", { value: 900, configurable: true, writable: true });
    await open();
    await open();
    expect(tip()).toHaveAttribute("data-tip", "record");
    fireEvent.click(screen.getByRole("button", { name: "Show the Library panel" }));
    await act(async () => undefined);
    expect(tip()).toBeNull();
    fireEvent.keyDown(document.body, { key: "Escape" });
    await act(async () => undefined);
    expect(screen.queryByTestId("nav-panel")).toBeNull();
    expect(tip()).toHaveAttribute("data-tip", "record");
  });

  it("on the menus' layer: dialogs, the palette, drawers and toasts cover it", () => {
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
    const rule = css.slice(css.indexOf(".el-first-tip {"), css.indexOf("}", css.indexOf(".el-first-tip {")));
    expect(rule).toContain("z-index: var(--el-layer-menu)");
  });

  it("in Urdu", async () => {
    await setLanguage("ur");
    await open();
    await open();
    expect(screen.getByRole("note", { name: "ٹپ" })).toHaveTextContent("ریکارڈ کرنے کے مزید طریقے: وائس نوٹ، امپورٹ");
    expect(screen.getByRole("button", { name: "ٹپ بند کریں" })).toBeInTheDocument();
    window.localStorage.clear();
    await open({ coach: true });
    await open({ coach: true });
    expect(screen.getByRole("note", { name: "ٹپ" })).toHaveTextContent("انٹرویو یا اہم میٹنگ آنے والی ہے؟ کوچ کے ساتھ مشق کریں");
  });

  it("no tip in any other test (vitest.setup.ts turns them off)", async () => {
    firstRunTipsForTests(false);
    await open();
    await open();
    expect(tip()).toBeNull();
  });
});
