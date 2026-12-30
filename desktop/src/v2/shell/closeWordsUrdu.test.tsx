// In an Urdu window the × of a strip at the top names itself in Urdu, its hint too; and the recording pill's words that
// only a screen reader hears (its name, a kept screen, saving) are in the window's language as the ones it shows.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { Notice, NoticeLook } from "../../components/Notice";
import { RecordingPill, type PillModel } from "../controls/RecordingPill";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import { emitEvent, resetTauriMock } from "../../test/tauri";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);
vi.mock("@tauri-apps/api/webviewWindow", async () => (await import("../../test/tauri")).windowModule);

const MODEL: PillModel = { elapsed: "02:14", name: "Omar", paused: false, captions: false, language: "UR+EN", screens: { on: true, count: 3 } };
const actions = () => ({
  onCaptions: vi.fn(), onPause: vi.fn(), onStop: vi.fn(), onScreens: vi.fn(), onCapture: vi.fn(), onLanguage: vi.fn(), onChoice: vi.fn(), onAutoSlides: vi.fn(), onAllowScreens: vi.fn(),
});

describe("words only a hint or a screen reader says, in Urdu", () => {
  beforeEach(async () => {
    resetTauriMock();
    await act(() => setLanguage("ur", { root: false }));
  });
  afterEach(() => {
    cleanup();
    act(() => resetLanguageForTests());
  });

  it("the × of a strip at the top", () => {
    render(<NoticeLook.Provider value="v2"><Notice kind="banner" tone="danger" onDismiss={() => undefined}>x</Notice></NoticeLook.Provider>);
    expect(screen.getByRole("button", { name: "ہٹا دیں" })).toHaveAttribute("title", "ہٹا دیں (Esc)");
  });

  it("the recording pill: its name, a kept screen and saving", async () => {
    const { rerender } = render(<RecordingPill model={MODEL} actions={actions()} />);
    const pill = screen.getByRole("toolbar", { name: "ریکارڈنگ کنٹرولز" });
    await act(async () => { await emitEvent("screens:captured", { count: 4 }); });
    expect(stripIsolates(within(pill).getByRole("status").textContent ?? "")).toBe("اسکرین محفوظ ہوئی۔ اس ریکارڈنگ میں 4 اسکرینز۔");
    rerender(<RecordingPill model={{ ...MODEL, saving: true }} actions={actions()} />);
    expect(screen.getByRole("button", { name: "محفوظ ہو رہا ہے…" })).toBeInTheDocument();
  });

  it("the recording pill: how long it records, or that it is paused, and what a click does", () => {
    const { container, rerender } = render(<RecordingPill model={MODEL} actions={actions()} />);
    const face = () => container.querySelector(".el-pill__summary") as HTMLElement;
    const said = () => stripIsolates(face().getAttribute("aria-label") ?? "");
    expect(said()).toBe("ریکارڈنگ 02:14, Omar. کنٹرولز دکھائیں");
    fireEvent.click(face());
    expect(said()).toBe("ریکارڈنگ 02:14, Omar. کنٹرولز چھپائیں");
    rerender(<RecordingPill model={{ ...MODEL, paused: true }} actions={actions()} />);
    expect(said()).toBe("رکی ہوئی 02:14, Omar. کنٹرولز چھپائیں");
  });

  it("the recording pill under the pointer: a click keeps its controls open", async () => {
    const { container } = render(<RecordingPill model={MODEL} actions={actions()} />);
    fireEvent.pointerEnter(screen.getByTestId("recording-pill-v2"));
    await waitFor(() => expect(stripIsolates(container.querySelector(".el-pill__summary")!.getAttribute("aria-label") ?? "")).toBe("ریکارڈنگ 02:14, Omar. کنٹرولز کھلے رکھیں"));
  });
});
