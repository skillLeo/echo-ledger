// Settings > Custom words, "Use terms from project": the chosen project gives its words, and it also gets every new
// recording from this computer (src-tauri/src/actions.rs, recording_project), which a share link of the project then
// opens. The page says so under the field, in both languages and in both designs.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, render, screen } from "@testing-library/react";
import { resetLanguageForTests, setLanguage } from "../../../i18n";
import { makeSettings, makeStatus } from "../../../test/fixtures";
import { flushAsync, resetTauriMock, respond } from "../../../test/tauri";
import { WordsPage } from "../../../views/main/AppSettings";
import { SettingsPagesV2 } from "./SettingsPagesV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../../test/tauri")).eventModule);

const SAYS = "New recordings made on this computer go into the project you choose here, and whoever can open its share link can open them too.";
const newDesign = async () => {
  render(<SettingsPagesV2 section={{ id: "words", seq: 1 }} onHome={vi.fn()} run={(fn) => fn().catch(() => undefined)} status={makeStatus({ platform: "windows" })} onUnpaired={vi.fn()} available={() => true} />);
  await act(flushAsync);
};

beforeEach(() => {
  resetTauriMock();
  respond("get_settings", makeSettings());
  respond("list_clients", { data: [] });
});
afterEach(() => resetLanguageForTests());

describe("Custom words says where new recordings go and who can open them", () => {
  it("in English", async () => {
    await newDesign();
    expect(screen.getByText(SAYS)).toBeVisible();
  });

  it("in Urdu, on a line of its own from the right", async () => {
    await act(() => setLanguage("ur", { root: false }));
    await newDesign();
    expect(screen.getByText("اس کمپیوٹر پر بننے والی نئی ریکارڈنگز یہاں چنے ہوئے پروجیکٹ میں جاتی ہیں، اور جو کوئی اس کا شیئر لنک کھول سکتا ہے، وہ انہیں بھی کھول سکتا ہے۔")).toHaveAttribute("dir", "rtl");
  });

  it("in the classic design too, with the same words", async () => {
    render(<WordsPage settings={makeSettings()} patch={vi.fn().mockResolvedValue(true)} />);
    await act(flushAsync);
    expect(screen.getByText(SAYS)).toBeVisible();
  });
});
