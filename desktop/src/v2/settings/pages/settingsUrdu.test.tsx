// FIX-09: Settings' pages in the new look's Urdu say their values in Urdu: Transcription & language's list of languages
// (it was classic's English list: "Auto (English / Urdu / Arabic)").
import { afterEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { makeSettings } from "../../../test/fixtures";
import { resetLanguageForTests, setLanguage } from "../../../i18n";
import { LanguagePageV2 } from "./TranscriptionV2";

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
});
