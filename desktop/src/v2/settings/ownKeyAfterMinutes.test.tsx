// The free plan with transcription on EchoLedger (contract 2.0.0-cw): "120 minutes a month, then your own Groq key". The key
// page is there before a key is saved and says when the key is used; with one saved, nothing says "paused" once the minutes
// are used up. In both looks, and without a word of it on a paid plan or from an older server.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { confirmAsked, answerConfirm } from "../../test/confirm";
import { flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeEntitlements } from "../../test/fixtures";
import type { Entitlements } from "../../lib/ipc";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import { rowDate } from "../../lib/format";
import { setting } from "../../lib/settingsRegistry";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import { settingsAvailability } from "../../views/main/SettingsView";
import { ThisMonth, TranscriptionKeyPage } from "../../views/main/Upgrade";
import { AccountCard } from "./AccountCard";
import { PlanPageV2 } from "./pages/PlanV2";
import { KeyPageV2 } from "./pages/TranscriptionV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const ACCOUNT = { name: "Ayesha Siddiqui", email: "ayesha@qureshitextiles.pk", email_verified: true, two_factor: false, google: false, created_at: null, workspace: null, deletes_at: null };
const RESETS = "2027-01-01";
const UNTIL = rowDate(RESETS);

/** A plan with transcription on EchoLedger and 120 minutes a month, all used unless said; [then]: the key takes over (2.0.0-cw). */
function plan({ then = true, key = false, used = 120 }: { then?: boolean; key?: boolean; used?: number } = {}): Entitlements {
  const e = makeEntitlements({ limits: { monthly_minutes: { limit: 120, used, resets_at: RESETS } }, transcription_key: { provider: "groq", set: key, last4: key ? "7c2e" : null } });
  return { ...e, plan: { ...e.plan!, own_key_after_minutes: then }, features: { ...e.features, platform_transcription: { ...e.features.platform_transcription, enabled: true } } };
}

const words = () => stripIsolates(document.body.textContent ?? "").replace(/\s+/g, " ");

beforeEach(() => {
  resetTauriMock();
  resetLanguageForTests();
  respond("account_get", ACCOUNT);
});
afterEach(() => {
  cleanup();
  resetLanguageForTests();
  resetEntitlementsForTests();
});

describe("the key page on the free plan with minutes", () => {
  const there = (e: Entitlements) => settingsAvailability({ entitlements: e, role: "owner" } as Parameters<typeof settingsAvailability>[0])(setting("key"));

  it("is in Settings before a key is saved, and stays away on a plan that never uses it and from an older server", () => {
    expect(there(plan())).toBe(true);
    expect(there(plan({ then: false }))).toBe(false);
    const older = plan();
    delete older.plan!.own_key_after_minutes;
    expect(there(older)).toBe(false);
  });

  it("says when the key is used, before and after one is saved", () => {
    const { rerender } = render(<KeyPageV2 e={plan()} />);
    expect(words()).toContain("Free includes 120 transcription minutes a month. After that, your recordings are transcribed with your own free Groq key.");
    rerender(<KeyPageV2 e={plan({ key: true })} />);
    expect(words()).toContain("Used once this month's 120 minutes are used up.");
    expect(words()).not.toContain("only if you choose it");
    rerender(<KeyPageV2 e={plan({ then: false, key: true })} />);
    expect(words()).toContain("Your own key is used only if you choose it on a recording.");
  });

  it("says so in Urdu too", async () => {
    await act(() => setLanguage("ur"));
    const { rerender } = render(<KeyPageV2 e={plan()} />);
    expect(words()).toContain("ہر مہینے Free پلان میں 120 ٹرانسکرپشن منٹ شامل ہیں۔");
    rerender(<KeyPageV2 e={plan({ key: true })} />);
    expect(words()).toContain("اس مہینے کے 120 منٹ ختم ہونے کے بعد یہ کلید استعمال ہوتی ہے۔");
  });

  it("asks before a removal with what happens then", () => {
    answerConfirm().mockReturnValue(false);
    render(<KeyPageV2 e={plan({ key: true })} />);
    fireEvent.click(screen.getByRole("button", { name: "Remove key" }));
    expect(confirmAsked).toHaveBeenCalledWith("Remove your Groq key? Once this month's minutes are used up, new recordings wait for the next month.");
  });

  it("says the same in the old look", () => {
    const { rerender } = render(<TranscriptionKeyPage e={plan()} />);
    expect(words()).toContain("Free includes 120 transcription minutes a month. After that, your recordings are transcribed with your own free Groq key.");
    rerender(<TranscriptionKeyPage e={plan({ key: true })} />);
    expect(words()).toContain("Used once this month's 120 minutes are used up.");
  });
});

describe("once the month's minutes are used up", () => {
  const pages: [string, (e: Entitlements) => Promise<void>][] = [
    ["the profile card", async (e) => {
      resetEntitlementsForTests(e);
      render(<AccountCard />);
      await act(flushAsync);
    }],
    ["Account & plan", async (e) => {
      render(<PlanPageV2 e={e} role="owner" workspace="Mine" onKey={vi.fn()} />);
      await act(flushAsync);
    }],
    ["Account & plan in the old look", async (e) => {
      render(<ThisMonth e={e} quiet onKey={vi.fn()} />);
      await act(flushAsync);
    }],
  ];
  it.each(pages)("%s says the key goes on, and a pause only without one", async (_, show) => {
    await show(plan({ key: true }));
    expect(words()).toContain(`Your own Groq key is used until ${UNTIL}.`);
    expect(words()).not.toContain("Transcription is paused");
    cleanup();
    for (const e of [plan(), plan({ then: false, key: true })]) {
      await show(e);
      expect(words()).toContain(`Transcription is paused until ${UNTIL}.`);
      expect(words()).not.toContain("Your own Groq key is used");
      cleanup();
    }
  });
});
