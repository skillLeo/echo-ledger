// FIX-09: Settings' pages in the new look's Urdu say their values in Urdu: Transcription & language's list of languages
// (it was classic's English list: "Auto (English / Urdu / Arabic)"), and Account & plan's "Checking your payment" says
// the server's sentence about receipts in Urdu (an English one after the Urdu flipped its full stop).
import { afterEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { makeSettings, makeUpgradeRequest, sampleEntitlements } from "../../../test/fixtures";
import { FSI, PDI, resetLanguageForTests, setLanguage } from "../../../i18n";
import { LanguagePageV2 } from "./TranscriptionV2";
import { PlanPageV2 } from "./PlanV2";
import { ReplacementsPageV2 } from "./VoiceV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../../test/tauri")).eventModule);

describe("Settings' values in Urdu", () => {
  afterEach(() => {
    cleanup();
    resetLanguageForTests();
  });

  it("Transcription & language lists the languages in Urdu, Auto first", async () => {
    await setLanguage("ur", { root: false });
    render(<LanguagePageV2 settings={makeSettings({ transcriptionLanguage: null })} patch={async () => true} />);
    const select = screen.getByRole("combobox");
    expect(select).toHaveTextContent("خودکار (انگریزی / اردو / عربی)");
    fireEvent.click(select);
    const options = screen.getAllByRole("option").map((o) => o.textContent ?? "");
    expect(options[0]).toBe("خودکار (انگریزی / اردو / عربی)");
    expect(options.join(" ")).not.toMatch(/Auto|English only|Urdu \(with/);
  });

  it("Replacements: a pair runs from right to left as its arrow does, also between two English words", async () => {
    const settings = makeSettings({ dictationReplacements: [{ from: "kuraishi", to: "Qureshi" }] });
    const pair = () => screen.getByText("kuraishi").parentElement!;
    const english = render(<ReplacementsPageV2 settings={settings} patch={async () => true} />);
    expect(pair()).toHaveAttribute("dir", "ltr");
    expect(pair()).toHaveTextContent("kuraishi → Qureshi");
    english.unmount();
    await setLanguage("ur", { root: false });
    render(<ReplacementsPageV2 settings={settings} patch={async () => true} />);
    expect(pair()).toHaveAttribute("dir", "rtl");
    expect(pair()).toHaveTextContent("kuraishi ← Qureshi");
  });

  it("Checking your payment: the server's sentence about receipts in Urdu, another English one in its own isolate", async () => {
    await setLanguage("ur", { root: false });
    const request = makeUpgradeRequest("in_review");
    const page = (review_hours: string | null) => render(<PlanPageV2 e={{ ...sampleEntitlements("free"), upgrade_request: { ...request, payment: request.payment && { ...request.payment, review_hours } } }}
      role={null} workspace={null} onKey={() => undefined} />);
    const line = () => screen.getByText((_, el) => el?.tagName === "P" && /رسیدیں/.test(el.textContent ?? ""));
    const own = page("We check receipts every day. Most are done within a few hours.");
    expect(line()).toHaveTextContent("ہم ہر روز رسیدیں دیکھتے ہیں۔ زیادہ تر چند گھنٹوں میں ہو جاتی ہیں۔");
    expect(line().textContent).not.toMatch(/We check/);
    expect(line()).toHaveAttribute("dir", "rtl");
    own.unmount();
    page("Receipts are checked on weekdays.");
    const other = screen.getByText((_, el) => el?.tagName === "P" && /weekdays/.test(el.textContent ?? ""));
    expect(other.textContent).toContain(`${FSI}Receipts are checked on weekdays.${PDI}`);
    expect(other).toHaveAttribute("dir", "rtl");
  });
});
