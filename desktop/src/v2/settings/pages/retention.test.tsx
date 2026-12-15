// Settings › Storage › Keep recordings for and What to delete (STO-A, contract 2.0.0-al): the server's choice per person,
// capped by the plan. The row says the days in use; a longer choice the plan leaves out wears its plan's tag and opens the
// plans; Custom… takes a number of days with a live line; a shorter choice first asks the server what it would delete now,
// and asks the person when that is anything. A project can keep its recordings forever.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import type { Account, Entitlements, Retention } from "../../../lib/ipc";
import { callsOf, flushAsync, resetTauriMock, respond, respondWith } from "../../../test/tauri";
import { makeItem, makeSettings, makeStatus, sampleEntitlements } from "../../../test/fixtures";
import { closeUpgradeSheet, resetEntitlementsForTests, useUpgradeSheet } from "../../../lib/entitlements";
import { resetLanguageForTests, setLanguage } from "../../../i18n";
import { SettingsPagesV2 } from "./SettingsPagesV2";
import { setting } from "../../../lib/settingsRegistry";
import { searchSettings } from "../../../lib/settingsIndex";
import { WorkspaceV2 } from "../../workspace/WorkspaceV2";
import { rowModel } from "../../library/model";

vi.mock("@tauri-apps/api/core", async () => (await import("../../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../../test/tauri")).eventModule);

const option = (days: number, available = true, lowest_plan: string | null = null) => ({ days, available, lowest_plan });
const RETENTION: Retention = {
  days: null, scope: "audio", effective_days: 30, default_days: 30, max_days: 30, never_allowed: false,
  options: [option(7), option(14), option(30), option(60, false, "pro"), option(90, false, "pro"), option(0, false, "business")],
  custom: { min: 1, max: 30 }, trash_days: 7, trash_hours: 168,
};
/** The server's own answers (docs/api-samples, kept true by the server's ApiSamplesTest), read from disk. */
const realSample = <T,>(name: string): T =>
  JSON.parse(readFileSync(join(dirname(fileURLToPath(import.meta.url)), `../../../../../docs/api-samples/${name}.json`), "utf8")) as T;
const ACCOUNT: Account = { name: "Ayesha Siddiqui", email: "ayesha@qureshitextiles.pk", email_verified: true, two_factor: false, google: false, created_at: null,
  workspace: null, deletes_at: null };
const withRetention = (over: Partial<Retention> | null): Account => ({ ...ACCOUNT, retention: over ? { ...RETENTION, ...over } : undefined });
/** The core's answer to the PUT: the `retention` object as the server has it now. */
const answered = (retention: Partial<Retention>) => ({ ok: true, status: 200, data: { ...RETENTION, ...retention }, code: null, message: null,
  accepts: [], errorCodes: null, errors: null, retryAfter: null, qr: null });
const preview = (recordings: number, bytes = 3_328_599_654) => ({ days: 7, scope: "audio", recordings, bytes, trash_days: 7 });

let said: { ok: string[]; errors: string[] };
const run = async <T,>(fn: () => Promise<T>, ok?: string) => {
  try {
    const result = await fn();
    if (ok) said.ok.push(ok);
    return result;
  } catch (e) {
    said.errors.push(e instanceof Error ? e.message : String(e));
    return undefined;
  }
};

function Sheet() {
  const sheet = useUpgradeSheet();
  return <output data-testid="sheet">{sheet ? `${sheet.feature ?? ""}|${sheet.plan ?? ""}` : "closed"}</output>;
}

const page = (seq: number) => <div className="el-root"><Sheet /><SettingsPagesV2 section={{ id: "storage", seq }} onHome={vi.fn()} run={run} status={makeStatus()} onUnpaired={vi.fn()} /></div>;
const show = async (account: Account | null) => {
  respond("account_get", account);
  const view = render(page(1));
  await act(flushAsync);
  return view;
};
const keep = () => screen.getByRole("combobox", { name: /^Keep recordings for/ });
const scope = () => screen.getByRole("combobox", { name: /^What to delete/ });
const choose = async (box: HTMLElement, name: string | RegExp) => {
  fireEvent.click(box);
  fireEvent.click(screen.getByRole("option", { name }));
  await act(flushAsync);
};
const writes = () => callsOf("account_call").filter((c) => c.action === "retention").map((c) => c.body);
const asked = () => callsOf("retention_preview");

beforeEach(() => {
  resetTauriMock();
  said = { ok: [], errors: [] };
  respond("get_settings", makeSettings());
  respond("trash_keep_hours", 168);
  respond("storage_info", { recordings_bytes: 1024, recordings_count: 3, disk_free_bytes: null, disk_total_bytes: null, retention_days: 30 });
  respondWith("account_call", (args) => {
    const body = args.body as { days?: number | null; scope?: "audio" | "all" };
    const days = body.days === undefined ? RETENTION.days : body.days;
    return answered({ days, scope: body.scope ?? RETENTION.scope, effective_days: days === 0 ? null : days ?? 30 });
  });
  respond("retention_preview", preview(42));
  resetEntitlementsForTests(sampleEntitlements("free"));
  closeUpgradeSheet();
});
afterEach(() => {
  cleanup();
  resetLanguageForTests();
});

describe("Keep recordings for", () => {
  it("is on Storage, says the days the server uses, with What to delete and the line under them", async () => {
    await show(withRetention({ days: 14, effective_days: 14 }));
    expect(keep()).toHaveTextContent("14 days");
    expect(scope()).toHaveTextContent("Audio only");
    expect(screen.getByText("Keep transcripts, summaries and screen moments. Recommended.")).toBeInTheDocument();
    expect(document.body.textContent).toContain("Recordings you keep forever, projects kept forever, and recordings still uploading or transcribing are never deleted automatically.");
  });

  it("says Never delete when nothing is deleted", async () => {
    await show(withRetention({ days: 0, effective_days: null, default_days: null, never_allowed: true, max_days: null }));
    expect(keep()).toHaveTextContent("Never delete");
  });

  it("is left out on a server that doesn't send it", async () => {
    await show(ACCOUNT);
    expect(screen.queryByRole("combobox", { name: /^Keep recordings for/ })).toBeNull();
    expect(screen.queryByRole("combobox", { name: /^What to delete/ })).toBeNull();
  });

  it("lengthening saves at once without asking, and says so", async () => {
    await show(withRetention({ days: 14, effective_days: 14 }));
    await choose(keep(), "30 days");
    expect(asked()).toEqual([]);
    expect(screen.queryByRole("alertdialog")).toBeNull();
    expect(writes()).toEqual([{ days: 30 }]);
    expect(said.ok).toEqual(["Keeping recordings for 30 days."]);
    expect(keep()).toHaveTextContent("30 days");
  });

  it("a saved change has the storage read again, so Settings' Storage row says the new days", async () => {
    await show(withRetention({ days: 7, effective_days: 7 }));
    const before = callsOf("storage_space").length;
    await choose(keep(), "30 days");
    expect(writes()).toEqual([{ days: 30 }]);
    expect(callsOf("storage_space").length).toBeGreaterThan(before);
  });

  it("under it: what is never deleted, and the warning 3 days before anything moves (the web's words)", async () => {
    await show(withRetention({}));
    const note = screen.getByText(/never deleted automatically/).closest(".el-group__note")!;
    expect(note).toHaveTextContent("Recordings you keep forever, projects kept forever, and recordings still uploading or transcribing are never deleted automatically.");
    expect(note).toHaveTextContent("We tell you 3 days before anything moves to Trash.");
  });

  it("shows what the server answers to the PUT, not the choice made here", async () => {
    // The server keeps 14 days (another device chose them a moment ago, or it held the choice back): the row says 14.
    respond("account_call", answered({ days: 14, effective_days: 14 }));
    await show(withRetention({ days: 7, effective_days: 7 }));
    await choose(keep(), "30 days");
    expect(writes()).toEqual([{ days: 30 }]);
    expect(keep()).toHaveTextContent("14 days");
    fireEvent.click(keep());
    expect(screen.getByRole("option", { name: "14 days" })).toHaveAttribute("aria-selected", "true");
  });

  it("shortening asks the server what goes now, then asks before deleting; nothing is saved until Delete", async () => {
    await show(withRetention({}));
    await choose(keep(), "7 days");
    expect(asked()).toEqual([{ days: 7, scope: "audio" }]);
    const dialog = screen.getByRole("alertdialog", { name: "Keep recordings for 7 days?" });
    expect(dialog).toHaveTextContent("The audio of 42 recordings (3.1 GB) moves to Trash at the next daily cleanup, around 03:00, and stays there for 7 days.");
    expect(writes()).toEqual([]);
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    expect(screen.queryByRole("alertdialog")).toBeNull();
    expect(writes()).toEqual([]);
    expect(keep()).toHaveTextContent("30 days");

    await choose(keep(), "7 days");
    fireEvent.click(within(screen.getByRole("alertdialog")).getByRole("button", { name: "Move to Trash" }));
    await act(flushAsync);
    expect(writes()).toEqual([{ days: 7 }]);
    expect(said.ok).toEqual(["Keeping recordings for 7 days."]);
    expect(keep()).toHaveTextContent("7 days");
  });

  it("shortening that deletes nothing now saves without asking", async () => {
    respond("retention_preview", preview(0, 0));
    await show(withRetention({}));
    await choose(keep(), "14 days");
    expect(asked()).toEqual([{ days: 14, scope: "audio" }]);
    expect(screen.queryByRole("alertdialog")).toBeNull();
    expect(writes()).toEqual([{ days: 14 }]);
  });

  it("an option the plan leaves out wears its plan's tag and opens the plans; Never delete too", async () => {
    await show(withRetention({}));
    fireEvent.click(keep());
    const locked = screen.getByRole("option", { name: "90 days, in Pro" });
    expect(within(locked).getByText("Pro")).toBeInTheDocument();
    fireEvent.click(locked);
    await act(flushAsync);
    expect(screen.getByTestId("sheet")).toHaveTextContent("|pro");
    fireEvent.click(keep());
    fireEvent.click(screen.getByRole("option", { name: "Never delete, in Business" }));
    await act(flushAsync);
    expect(screen.getByTestId("sheet")).toHaveTextContent("|business");
    expect(writes()).toEqual([]);
    expect(asked()).toEqual([]);
  });

  it("Never delete, when the plan allows it, saves 0 and says recordings stay", async () => {
    await show(withRetention({ max_days: null, never_allowed: true, options: [7, 14, 30, 60, 90, 0].map((d) => option(d)), custom: { min: 1, max: 3650 } }));
    await choose(keep(), "Never delete");
    expect(asked()).toEqual([]);
    expect(writes()).toEqual([{ days: 0 }]);
    expect(said.ok).toEqual(["Recordings are kept until you delete them."]);
  });

  it("an option no plan offers here is not available", async () => {
    await show(withRetention({ options: [option(7), option(14), option(30), option(60, false), option(90, false), option(0, false)] }));
    fireEvent.click(keep());
    const off = screen.getByRole("option", { name: /^60 days/ });
    expect(off).toHaveAttribute("aria-disabled", "true");
    expect(off).toHaveTextContent("Not available");
    fireEvent.click(off);
    await act(flushAsync);
    expect(writes()).toEqual([]);
    expect(screen.getByTestId("sheet")).toHaveTextContent("closed");
  });

  it("Custom… takes a number of days within the plan, with a live line; a longer one says the plan's most", async () => {
    await show(withRetention({ max_days: 365, custom: { min: 1, max: 365 }, options: [7, 14, 30, 60, 90].map((d) => option(d)).concat(option(0, false, "business")) }));
    await choose(keep(), "Custom…");
    const dialog = screen.getByRole("dialog", { name: "Keep recordings for" });
    const days = within(dialog).getByRole("spinbutton", { name: "Number of days" });
    fireEvent.change(days, { target: { value: "45" } });
    expect(dialog).toHaveTextContent("Audio of recordings older than 45 days will be deleted");
    fireEvent.change(days, { target: { value: "400" } });
    expect(dialog).toHaveTextContent("Up to 365 days on your plan");
    expect(within(dialog).getByRole("button", { name: "Save" })).toBeDisabled();
    fireEvent.change(days, { target: { value: "120" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await act(flushAsync);
    expect(asked()).toEqual([]);
    expect(writes()).toEqual([{ days: 120 }]);
    expect(keep()).toHaveTextContent("120 days");
    fireEvent.click(keep());
    expect(screen.getByRole("option", { name: "Custom…" })).toHaveAttribute("aria-selected", "true");
  });

  it("a plan default that isn't one of the choices is its own option, and choosing it goes back to the plan", async () => {
    respond("account_call", answered({ days: null, effective_days: 45, default_days: 45 }));
    await show(withRetention({ days: 14, effective_days: 14, default_days: 45, max_days: 45 }));
    fireEvent.click(keep());
    const options = screen.getAllByRole("option");
    expect(options[0]).toHaveTextContent("Plan default (45 days)");
    expect(screen.getByRole("option", { name: "14 days" })).toHaveAttribute("aria-selected", "true");
    fireEvent.click(options[0]);
    await act(flushAsync);
    expect(writes()).toEqual([{ days: null }]);
    expect(said.ok).toEqual(["Keeping recordings for 45 days."]);
  });

  it("a refusal is said as the app says errors, and nothing changes", async () => {
    respond("account_call", { ok: false, status: 403, data: null, code: "feature_not_in_plan", message: "Keeping recordings longer is not in your plan.",
      accepts: [], errorCodes: null, errors: null, retryAfter: null, qr: null });
    await show(withRetention({ days: 14, effective_days: 14 }));
    await choose(keep(), "30 days");
    expect(said.errors).toEqual(["Keeping recordings longer is not in your plan."]);
    expect(keep()).toHaveTextContent("14 days");
  });

  it("What to delete: Everything asks with the preview when it would delete now; Audio only never asks", async () => {
    await show(withRetention({}));
    await choose(scope(), "Everything");
    expect(asked()).toEqual([{ days: 30, scope: "all" }]);
    const dialog = screen.getByRole("alertdialog", { name: "Keep recordings for 30 days?" });
    expect(dialog).toHaveTextContent("42 recordings (3.1 GB) move to Trash at the next daily cleanup, around 03:00, and stay there for 7 days.");
    fireEvent.click(within(dialog).getByRole("button", { name: "Move to Trash" }));
    await act(flushAsync);
    expect(writes()).toEqual([{ scope: "all" }]);
    expect(scope()).toHaveTextContent("Everything");
    await choose(scope(), /^Audio only/);
    expect(asked()).toHaveLength(1);
    expect(writes()).toEqual([{ scope: "all" }, { scope: "audio" }]);
  });

  it("is read again when Settings opens Storage again (a change on another device shows)", async () => {
    const view = await show(withRetention({ days: 14, effective_days: 14 }));
    respond("account_get", withRetention({ days: 7, effective_days: 7 }));
    view.rerender(page(2));
    await act(flushAsync);
    expect(keep()).toHaveTextContent("7 days");
  });

  it("the confirm for Everything says the whole recordings move, in Urdu too", async () => {
    await setLanguage("ur", { root: false });
    await show(withRetention({}));
    fireEvent.click(screen.getByRole("combobox", { name: /^کیا حذف ہو/ }));
    fireEvent.click(screen.getByRole("option", { name: named("سب کچھ") }));
    await act(flushAsync);
    expect(words(screen.getByRole("alertdialog"))).toContain("42 ریکارڈنگز (3.1 GB) اگلی روزانہ صفائی پر، تقریباً 03:00 بجے، ردی میں چلی جائیں گی اور وہاں 7 دن رہیں گی۔");
  });

  it("is in the registry on Storage, found by how long recordings are kept", () => {
    expect(setting("storage.retention")).toMatchObject({ title: "Keep recordings for", page: "storage", kind: "choice" });
    expect(setting("storage.retention_scope")).toMatchObject({ title: "What to delete", page: "storage", kind: "choice" });
    const ids = (q: string) => searchSettings(q, () => true)?.settings.map((r) => r.entry.id) ?? [];
    expect(ids("keep recordings")[0]).toBe("storage.retention");
    expect(ids("auto delete")).toContain("storage.retention");
    expect(ids("kitne din")).toContain("storage.retention");
  });
});

describe("the confirm's words: one recording or more, and what its button does", () => {
  const confirmOf = async (recordings: number, scopeTo: "audio" | "all", lang: "en" | "ur", trash = 7) => {
    if (lang === "ur") await setLanguage("ur", { root: false });
    respond("retention_preview", { ...preview(recordings, recordings === 1 ? 52_428_800 : 104_857_600), scope: scopeTo, trash_days: trash });
    await show(withRetention({}));
    if (scopeTo === "audio") {
      fireEvent.click(screen.getAllByRole("combobox")[0]);
      fireEvent.click(screen.getAllByRole("option")[0]);
    } else {
      fireEvent.click(screen.getAllByRole("combobox")[1]);
      fireEvent.click(screen.getAllByRole("option")[1]);
    }
    await act(flushAsync);
    return screen.getByRole("alertdialog");
  };
  const cases: [number, "audio" | "all", "en" | "ur", string][] = [
    [1, "audio", "en", "The audio of 1 recording (50 MB) moves to Trash at the next daily cleanup, around 03:00, and stays there for 7 days."],
    [2, "audio", "en", "The audio of 2 recordings (100 MB) moves to Trash at the next daily cleanup, around 03:00, and stays there for 7 days."],
    [1, "all", "en", "1 recording (50 MB) moves to Trash at the next daily cleanup, around 03:00, and stays there for 7 days."],
    [2, "all", "en", "2 recordings (100 MB) move to Trash at the next daily cleanup, around 03:00, and stay there for 7 days."],
    [1, "audio", "ur", "1 ریکارڈنگ کی آڈیو (50 MB) اگلی روزانہ صفائی پر، تقریباً 03:00 بجے، ردی میں چلی جائے گی اور وہاں 7 دن رہے گی۔"],
    [2, "audio", "ur", "2 ریکارڈنگز کی آڈیو (100 MB) اگلی روزانہ صفائی پر، تقریباً 03:00 بجے، ردی میں چلی جائے گی اور وہاں 7 دن رہے گی۔"],
    [1, "all", "ur", "1 ریکارڈنگ (50 MB) اگلی روزانہ صفائی پر، تقریباً 03:00 بجے، ردی میں چلی جائے گی اور وہاں 7 دن رہے گی۔"],
    [2, "all", "ur", "2 ریکارڈنگز (100 MB) اگلی روزانہ صفائی پر، تقریباً 03:00 بجے، ردی میں چلی جائیں گی اور وہاں 7 دن رہیں گی۔"],
  ];
  it.each(cases)("%i recording(s), %s, in %s", async (recordings, scopeTo, lang, text) => {
    const dialog = await confirmOf(recordings, scopeTo, lang);
    expect(words(dialog)).toContain(text);
  });

  // Trash's days are the server's, with their singular: "1 day", never "1 days" or "1 day days".
  const trashCases: [number, number, "audio" | "all", "en" | "ur", string][] = [
    [1, 1, "audio", "en", "The audio of 1 recording (50 MB) moves to Trash at the next daily cleanup, around 03:00, and stays there for 1 day."],
    [1, 2, "all", "en", "2 recordings (100 MB) move to Trash at the next daily cleanup, around 03:00, and stay there for 1 day."],
    [7, 1, "all", "en", "1 recording (50 MB) moves to Trash at the next daily cleanup, around 03:00, and stays there for 7 days."],
    [7, 2, "audio", "en", "The audio of 2 recordings (100 MB) moves to Trash at the next daily cleanup, around 03:00, and stays there for 7 days."],
    [1, 1, "audio", "ur", "1 ریکارڈنگ کی آڈیو (50 MB) اگلی روزانہ صفائی پر، تقریباً 03:00 بجے، ردی میں چلی جائے گی اور وہاں 1 دن رہے گی۔"],
    [1, 2, "all", "ur", "2 ریکارڈنگز (100 MB) اگلی روزانہ صفائی پر، تقریباً 03:00 بجے، ردی میں چلی جائیں گی اور وہاں 1 دن رہیں گی۔"],
    [7, 1, "all", "ur", "1 ریکارڈنگ (50 MB) اگلی روزانہ صفائی پر، تقریباً 03:00 بجے، ردی میں چلی جائے گی اور وہاں 7 دن رہے گی۔"],
    [7, 2, "audio", "ur", "2 ریکارڈنگز کی آڈیو (100 MB) اگلی روزانہ صفائی پر، تقریباً 03:00 بجے، ردی میں چلی جائے گی اور وہاں 7 دن رہے گی۔"],
  ];
  it.each(trashCases)("Trash keeps %i day(s): %i recording(s), %s, in %s", async (trash, recordings, scopeTo, lang, text) => {
    const dialog = await confirmOf(recordings, scopeTo, lang, trash);
    expect(words(dialog)).toContain(text);
    expect(words(dialog)).not.toMatch(/1 days|days days|دن دن/);
  });

  it.each([["en", "Move to Trash", "Delete"], ["ur", "ردی میں ڈالیں", "حذف کریں"]] as const)("the button says Move to Trash, in %s", async (lang, label, old) => {
    const dialog = await confirmOf(2, "audio", lang);
    expect(within(dialog).getByRole("button", { name: label })).toBeInTheDocument();
    expect(within(dialog).queryByRole("button", { name: old })).toBeNull();
    fireEvent.click(within(dialog).getByRole("button", { name: label }));
    await act(flushAsync);
    expect(writes()).toEqual([{ days: 7 }]);
  });
});

describe("the locks are the server's (docs/api-samples/settings_retention_locked.json)", () => {
  const locked = realSample<Retention>("settings_retention_locked");
  /** Each choice in the open list: its words, whether it is open, and the plan its tag names ("" when none). */
  const shown = () => {
    fireEvent.click(keep());
    return screen.getAllByRole("option").map((o) => ({
      label: o.querySelector(".el-menu__label")?.textContent ?? o.textContent ?? "",
      plan: o.querySelector(".plan-badge")?.textContent ?? "",
      off: o.getAttribute("aria-disabled") === "true",
    }));
  };
  const expected = [
    { label: "7 days", plan: "", off: false }, { label: "14 days", plan: "", off: false }, { label: "30 days", plan: "", off: false },
    { label: "60 days", plan: "Pro", off: false }, { label: "90 days", plan: "Pro", off: false }, { label: "Custom…", plan: "", off: false },
    { label: "Never delete", plan: "Business", off: false },
  ];

  it("locks exactly 60 and 90 in Pro and Never delete in Business, and leaves 7, 14 and 30 open, with the real plans", async () => {
    resetEntitlementsForTests(realSample<Entitlements>("entitlements"));
    await show({ ...ACCOUNT, retention: locked });
    expect(shown()).toEqual(expected);
    expect(screen.getByRole("option", { name: "60 days, in Pro" })).toBeInTheDocument();
    expect(screen.getByRole("option", { name: "90 days, in Pro" })).toBeInTheDocument();
    expect(screen.getByRole("option", { name: "Never delete, in Business" })).toBeInTheDocument();
    for (const open of ["7 days", "14 days", "30 days"]) expect(screen.getByRole("option", { name: open })).toBeInTheDocument();
  });

  it("names the same plans before the plans are known (the key with a capital)", async () => {
    resetEntitlementsForTests(null);
    await show({ ...ACCOUNT, retention: locked });
    expect(shown()).toEqual(expected);
  });

  it("follows the options even where the plan's longest says otherwise", async () => {
    // No longest (max_days null) and Never delete allowed, yet the server's options lock 90 and Never delete: they stay locked.
    await show(withRetention({ max_days: null, never_allowed: true, custom: { min: 1, max: 3650 },
      options: [option(7), option(14), option(30), option(60), option(90, false, "pro"), option(0, false, "business")] }));
    const all = shown();
    expect(all.find((o) => o.label === "60 days")).toEqual({ label: "60 days", plan: "", off: false });
    expect(all.find((o) => o.label === "90 days")).toEqual({ label: "90 days", plan: "Pro", off: false });
    expect(all.find((o) => o.label === "Never delete")).toEqual({ label: "Never delete", plan: "Business", off: false });
    fireEvent.click(screen.getByRole("option", { name: "90 days, in Pro" }));
    await act(flushAsync);
    expect(writes()).toEqual([]);
    expect(screen.getByTestId("sheet")).toHaveTextContent("|pro");
  });
});

describe("a project's recordings kept forever", () => {
  beforeEach(() => {
    respond("library_list", []);
    respond("client_workspace", { data: { client: { id: "c1", name: "Qureshi Textiles", ai_notes: true }, ai: { configured: false, spent_usd: 0, budget_usd: null, client_spent_usd: 0 },
      brief: null, memory: [], notes: [], files: [] } });
    respond("client_rules", { data: [] });
    respond("search_library", { data: [], next_page: null });
    respond("client_update", { data: { id: "c1", name: "Qureshi Textiles", keep_forever: true } });
  });
  const props = { onBack: vi.fn(), onOpenRecording: vi.fn(), onLibrary: vi.fn() };

  it("the switch writes keep_forever and tells the Projects list", async () => {
    const onProjectChanged = vi.fn();
    render(<WorkspaceV2 project={{ id: "c1", name: "Qureshi Textiles", keep_forever: false }} onProjectChanged={onProjectChanged} {...props} />);
    await act(flushAsync);
    const sw = screen.getByRole("switch", { name: "Keep this project's recordings forever" });
    expect(sw).not.toBeChecked();
    fireEvent.click(sw);
    await act(flushAsync);
    expect(callsOf("client_update")).toEqual([{ id: "c1", patch: { keep_forever: true } }]);
    expect(onProjectChanged).toHaveBeenCalledWith({ id: "c1", keep_forever: true });
    expect(sw).toBeChecked();
  });

  it("is left out on a server that doesn't send it", async () => {
    render(<WorkspaceV2 project={{ id: "c1", name: "Qureshi Textiles" }} {...props} />);
    await act(flushAsync);
    expect(screen.queryByRole("switch", { name: "Keep this project's recordings forever" })).toBeNull();
  });
});

describe("a recording whose audio went to Trash", () => {
  it("its row says Audio in Trash before its first words", () => {
    const item = makeItem("r1", { audio_deleted_at: "2026-12-10T03:00:00Z" });
    expect(rowModel(item).meta).toMatch(/^Audio in Trash/);
    expect(rowModel(makeItem("r2")).meta).not.toMatch(/Audio in Trash/);
  });
});

/** An element's words without the isolates the window puts around a value in a right-to-left line. */
const bare = (text: string) => text.replace(/[⁦-⁩]/g, "");
const words = (el: HTMLElement) => bare(el.textContent ?? "");
const named = (text: string) => (name: string) => bare(name) === text;

describe("Keep recordings for, in Urdu", () => {
  it("says the rows, the choices, the question and the line in Urdu", async () => {
    await setLanguage("ur", { root: false });
    await show(withRetention({}));
    const select = screen.getByRole("combobox", { name: /^ریکارڈنگز کتنے دن رکھیں/ });
    expect(words(select)).toContain("30 دن");
    expect(words(screen.getByRole("combobox", { name: /^کیا حذف ہو/ }))).toContain("صرف آڈیو");
    expect(words(document.body)).toContain("ہمیشہ کے لیے رکھی گئی ریکارڈنگز، ہمیشہ رکھے گئے پروجیکٹ، اور اپ لوڈ یا ٹرانسکرائب ہوتی ریکارڈنگز خود بخود کبھی حذف نہیں ہوتیں۔");
    expect(words(document.body)).toContain("کچھ بھی ردی میں جانے سے 3 دن پہلے ہم آپ کو بتاتے ہیں۔");
    fireEvent.click(select);
    const options = screen.getAllByRole("option").map(words);
    expect(options).toContain("اپنی مرضی…");
    expect(options.some((o) => o.startsWith("کبھی حذف نہ کریں"))).toBe(true);
    fireEvent.click(screen.getByRole("option", { name: named("7 دن") }));
    await act(flushAsync);
    const dialog = screen.getByRole("alertdialog", { name: named("ریکارڈنگز 7 دن رکھیں؟") });
    expect(words(dialog)).toContain("42 ریکارڈنگز کی آڈیو (3.1 GB) اگلی روزانہ صفائی پر، تقریباً 03:00 بجے، ردی میں چلی جائے گی اور وہاں 7 دن رہے گی۔");
    fireEvent.click(within(dialog).getByRole("button", { name: "ردی میں ڈالیں" }));
    await act(flushAsync);
    expect(said.ok.map(bare)).toEqual(["ریکارڈنگز اب 7 دن رکھی جائیں گی۔"]);
  });

  it("Custom…'s line and the plan's most, in Urdu", async () => {
    await setLanguage("ur", { root: false });
    await show(withRetention({}));
    fireEvent.click(screen.getByRole("combobox", { name: /^ریکارڈنگز کتنے دن رکھیں/ }));
    fireEvent.click(screen.getByRole("option", { name: named("اپنی مرضی…") }));
    const dialog = screen.getByRole("dialog");
    const days = within(dialog).getByRole("spinbutton");
    fireEvent.change(days, { target: { value: "20" } });
    expect(words(dialog)).toContain("20 دن سے پرانی ریکارڈنگز کی آڈیو حذف ہو جائے گی");
    fireEvent.change(days, { target: { value: "40" } });
    expect(words(dialog)).toContain("آپ کے پلان میں زیادہ سے زیادہ 30 دن");
  });
});
