import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { BinPanel, BulkBar, eraseIn, OrganisePanel } from "./LibraryOrganise";
import { StoragePage as StorageCard } from "./SecuritySettings";
import { fileSize } from "../../lib/format";
import { callsOf, fail, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeItem } from "../../test/fixtures";
import { NO_TARGET } from "../../lib/notice";
import { answerConfirm } from "../../test/confirm";
import { resetLanguageForTests, setLanguage } from "../../i18n";
import { limitText } from "./Upgrade";
import { retentionWords } from "../../v2/settings/pages/StorageV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

beforeEach(() => resetTauriMock());

describe("keep, the undo bin and storage (B17)", () => {
  it("says when a binned recording is erased and sizes files", () => {
    const now = Date.parse("2026-10-28T10:00:00Z");
    expect(eraseIn("2026-10-28T15:30:00Z", now)).toBe("erased in 5 hours");
    expect(eraseIn("2026-10-28T11:10:00Z", now)).toBe("erased in 1 hour");
    expect(eraseIn("2026-10-28T10:20:00Z", now)).toBe("erased soon");
    const ten = new Date(2026, 9, 28, 10).getTime();
    expect([165, 47, 48].map((hours) => eraseIn(new Date(ten + hours * 3_600_000).toISOString(), ten))).toEqual(["erased in 7 days", "erased in 47 hours", "erased in 2 days"]);
    // As every app writes a size (web/tests/Fixtures/sizes.json): MB or GB, never B or KB.
    expect(fileSize(512)).toBe("0.1 MB");
    expect(fileSize(640 * 1024)).toBe("0.6 MB");
    expect(fileSize(120 * 1024 ** 2)).toBe("120 MB");
    expect(fileSize(5 * 1024 ** 3)).toBe("5 GB");
    expect(fileSize(1.4 * 1024 ** 3)).toBe("1.4 GB");
    expect(fileSize(1023.7 * 1024)).toBe("1 MB");
  });

  it("PIN-01: a pinned recording offers Unpin with the slashed pin and a kept one Delete with plan; the others Pin and Keep forever", async () => {
    respondWith("session_organise", () => ({ data: {} }));
    const slashed = (el: Element) => !!el.querySelector('svg path[d="m2 2 20 20"]');
    const { unmount } = render(<OrganisePanel item={makeItem("a", { pinned: true, keep: true })} clients={[]} knownLabels={[]} notify={vi.fn()} onClientCreated={vi.fn()} />);
    expect(screen.queryByRole("button", { name: "Pinned" })).toBeNull();
    expect(slashed(screen.getByRole("button", { name: "Unpin" }))).toBe(true);
    fireEvent.click(screen.getByRole("button", { name: "Unpin" }));
    await waitFor(() => expect(callsOf("session_organise")).toEqual([{ id: "a", patch: { pinned: false } }]));
    await waitFor(() => expect(screen.getByRole("button", { name: "Delete with plan" })).toBeEnabled());
    fireEvent.click(screen.getByRole("button", { name: "Delete with plan" }));
    await waitFor(() => expect(callsOf("session_organise").at(-1)).toEqual({ id: "a", patch: { keep: false } }));
    unmount();
    render(<OrganisePanel item={makeItem("b", { pinned: false, keep: false })} clients={[]} knownLabels={[]} notify={vi.fn()} onClientCreated={vi.fn()} />);
    expect(slashed(screen.getByRole("button", { name: "Pin" }))).toBe(false);
    expect(screen.getByRole("button", { name: "Keep forever" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Delete with plan" })).toBeNull();
  });

  it("keeps a recording forever and back", async () => {
    respondWith("session_organise", () => ({ data: {} }));
    render(<OrganisePanel item={makeItem("a", { keep: false })} clients={[]} knownLabels={[]} notify={vi.fn()} onClientCreated={vi.fn()} />);
    fireEvent.click(screen.getByRole("button", { name: "Keep forever" }));
    await waitFor(() => expect(callsOf("session_organise")).toEqual([{ id: "a", patch: { keep: true } }]));
  });

  it("keeps and stops keeping the selection", async () => {
    respond("sessions_bulk", 2);
    render(<BulkBar ids={["a", "b"]} clients={[]} knownLabels={[]} notify={vi.fn()} onDone={vi.fn()} onClientCreated={vi.fn()} />);
    fireEvent.click(screen.getByRole("button", { name: "Keep forever" }));
    await waitFor(() => expect(callsOf("sessions_bulk")).toHaveLength(1));
    fireEvent.click(screen.getByRole("button", { name: "Delete with plan" }));
    await waitFor(() => expect(callsOf("sessions_bulk").map((c) => c.action)).toEqual(["keep", "unkeep"]));
    expect(screen.getByRole("button", { name: "Delete" })).toBeInTheDocument();
  });

  it("restores and erases from Trash", async () => {
    let bin = [
      { id: "s1", title: "Acme kickoff", client: null, started_at: "2026-10-27T09:00:00Z", duration_ms: 1000, deleted_at: "2026-10-28T09:00:00Z", erase_at: new Date(Date.now() + 5 * 3_600_000).toISOString() },
      { id: "s2", title: "Old call", client: { id: "c1", name: "Acme" }, started_at: "2026-10-20T09:00:00Z", duration_ms: 1000, deleted_at: "2026-10-28T09:00:00Z", erase_at: new Date(Date.now() + 3_600_000 * 30).toISOString() },
    ];
    respondWith("bin_list", () => ({ data: bin }));
    respondWith("session_restore", ({ id }) => { bin = bin.filter((b) => b.id !== id); return { data: {} }; });
    respondWith("bin_erase", ({ id }) => { bin = bin.filter((b) => b.id !== id); return undefined; });
    answerConfirm().mockReturnValue(true);
    const notify = vi.fn();
    render(<BinPanel notify={notify} onClose={vi.fn()} />);
    const region = screen.getByRole("region", { name: "Trash" });
    const row = await within(region).findByText("Acme kickoff");
    expect(within(region).getByText(/erased in 4 hours|erased in 5 hours/)).toBeInTheDocument();
    fireEvent.click(within(row.closest("[role=listitem]") as HTMLElement).getByRole("button", { name: "Restore" }));
    await waitFor(() => expect(within(region).queryByText("Acme kickoff")).not.toBeInTheDocument());
    fireEvent.click(within(region).getByRole("button", { name: "Delete now" }));
    await waitFor(() => expect(within(region).getByText("Nothing deleted in the last 7 days.")).toBeInTheDocument());
    expect(callsOf("session_restore")).toEqual([{ id: "s1" }]);
    expect(callsOf("bin_erase")).toEqual([{ id: "s2" }]);
    expect(notify.mock.calls.map((c) => c[0])).toEqual(["Restored · Keep forever", "Erased"]);
  });

  it("a restore offers Keep forever, which keeps that recording for good (the server spares a restored one 7 days only)", async () => {
    respond("bin_list", { data: [{ id: "s1", title: "Acme kickoff", client: null, started_at: "2026-10-27T09:00:00Z", duration_ms: 1000, deleted_at: "2026-10-28T09:00:00Z", erase_at: new Date(Date.now() + 5 * 3_600_000).toISOString() }] });
    respond("session_restore", { data: {} });
    respond("sessions_bulk", 1);
    const notify = vi.fn();
    render(<BinPanel notify={notify} onClose={vi.fn()} />);
    fireEvent.click(await screen.findByRole("button", { name: "Restore" }));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Restored · Keep forever", false, expect.objectContaining({ kind: "action" })));
    await act(async () => notify.mock.calls[0][2].run());
    await waitFor(() => expect(callsOf("sessions_bulk")).toEqual([expect.objectContaining({ ids: ["s1"], action: "keep" })]));
    await waitFor(() => expect(notify).toHaveBeenLastCalledWith("Kept forever", false, NO_TARGET));
  });

  it("says Trash couldn't be loaded, never that it is empty, and Try again loads it (the UX audit)", async () => {
    fail("bin_list", "Server returned 500: Server Error");
    render(<BinPanel notify={vi.fn()} onClose={vi.fn()} />);
    expect(await screen.findByText("Couldn't load Trash. Check the internet connection.")).toBeInTheDocument();
    expect(screen.queryByText(/^Nothing deleted/)).not.toBeInTheDocument();

    respond("bin_list", { data: [] });
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText(/^Nothing deleted/)).toBeInTheDocument();
    expect(screen.queryByText("Couldn't load Trash. Check the internet connection.")).not.toBeInTheDocument();
  });

  it("says why a restore failed", async () => {
    respond("bin_list", { data: [{ id: "s1", title: "Late", client: null, started_at: "2026-10-27T09:00:00Z", duration_ms: 1, deleted_at: "x", erase_at: new Date().toISOString() }] });
    fail("session_restore", "This recording can no longer be restored.");
    const notify = vi.fn();
    render(<BinPanel notify={notify} onClose={vi.fn()} />);
    fireEvent.click(await screen.findByRole("button", { name: "Restore" }));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("This recording can no longer be restored.", true));
  });

  it("shows what is stored against the plan, the count and how long recordings are kept, never the server's disk", async () => {
    respond("storage_info", { recordings_bytes: 125 * 1024 ** 2, recordings_count: 42, disk_free_bytes: 25 * 1024 ** 3, disk_total_bytes: 100 * 1024 ** 3, retention_days: 365 });
    render(<StorageCard limitBytes={1024 ** 3} />);
    expect(await screen.findByText("125 MB of 1 GB")).toBeInTheDocument();
    expect(screen.getByRole("meter", { name: "Storage, 125 MB of 1 GB used" })).toHaveAttribute("aria-valuenow", "12");
    expect(document.getElementById("setting-storage.count")).toHaveTextContent("42 recordings");
    expect(document.getElementById("setting-storage.retention")).toHaveTextContent("1 year");
    expect(screen.queryByText(/Server disk/)).not.toBeInTheDocument();
  });

  // retention_days 0 is Never delete (STO-A): never "0 days", in English or Urdu, wherever the days are said.
  it.each([["en", "Until you delete them"], ["ur", "جب تک آپ حذف نہ کریں"]] as const)("retention_days 0 says recordings stay until deleted, in %s", async (lang, words) => {
    if (lang === "ur") await setLanguage("ur", { root: false });
    try {
      respond("storage_info", { recordings_bytes: 1024, recordings_count: 3, disk_free_bytes: null, disk_total_bytes: null, retention_days: 0 });
      render(<StorageCard limitBytes={1024 ** 3} />);
      await waitFor(() => expect(document.getElementById("setting-storage.retention")).toHaveTextContent(words));
      expect(document.getElementById("setting-storage.retention")).not.toHaveTextContent(/\b0\b/);
      expect(limitText("retention_days", 0)).toBe(words);
      expect(retentionWords(0)).toBe(words);
    } finally {
      resetLanguageForTests();
    }
  });
});
