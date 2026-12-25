// A request link's message page (contract 2.0.0-cc, flag request_messages) in the new design: the Request files sheet
// sets Message limit, Voice-note limit, Name required and Email required; Shared › Request links shows each link's
// submissions and rules, and Message settings… changes them, sending only what changed. Without the flag, nothing of
// it shows and the link is made exactly as before.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { useState } from "react";
import { callsOf, fail, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import type { ClientFolder, RequestLink } from "../../lib/ipc";
import type { SharedTab } from "../../views/main/Sidebar";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import { SharedV2 } from "./SharedV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const NOW = new Date(2026, 11, 24, 15, 0);
const requestLink = (id: string, overrides: Partial<RequestLink> = {}): RequestLink => ({
  id, title: "Send me your voice notes", client_id: null, expires_at: null, max_files: 20, max_mb: 100, received: 0, revoked_at: null,
  message_max_chars: 20000, voice_note_max_minutes: 30, name_required: true, email_required: false, submissions: 3, ...overrides,
});
const REQUESTS = [requestLink("r1", { client_id: "c1", received: 4 }), requestLink("r2", { title: "Old drop", revoked_at: NOW.toISOString(), submissions: 0 })];

beforeEach(() => {
  resetTauriMock();
  vi.useFakeTimers({ toFake: ["Date"], now: NOW });
  respond("shared_with_me", { data: [] });
  respond("shares_of", { data: [] });
  respond("request_links", { data: REQUESTS });
  respond("library_list", []);
});
afterEach(() => {
  cleanup();
  vi.useRealTimers();
  resetLanguageForTests();
});

function Page({ messages }: { messages: boolean }) {
  const [tab, setTab] = useState<SharedTab>("requests");
  return (
    <div className="el-root">
      <SharedV2 tab={tab} onTab={setTab} notify={notify} projects={[{ id: "c1", name: "Acme Ltd" } as ClientFolder]} messages={messages}
        onOpenRecording={vi.fn()} onOpenProject={vi.fn()} />
    </div>
  );
}
const notify = vi.fn();
async function show(messages: boolean) {
  notify.mockClear();
  render(<Page messages={messages} />);
  await act(flushAsync);
}
const activeRow = () => within(screen.getByRole("list", { name: "Request links" })).getAllByRole("listitem")[0];
const menuOf = (row: HTMLElement, title = "Send me your voice notes") => {
  fireEvent.click(within(row).getByRole("button", { name: `More for ${title}` }));
  return screen.getByRole("menu");
};

describe("request_messages off", () => {
  it("the sheet has no message page, the link is made as before, and rows and menus are unchanged", async () => {
    respond("request_link_create", { data: requestLink("r9", { url: "https://echo.test/r/abc" }) });
    await show(false);
    expect(activeRow()).toHaveTextContent("Into Acme Ltd · 4 files received · Up to 20 files of 100 MB");
    expect(activeRow()).not.toHaveTextContent("submission");
    expect(activeRow()).not.toHaveTextContent("Name required");
    expect(within(menuOf(activeRow())).getAllByRole("menuitem").map((i) => i.textContent)).toEqual(["Revoke"]);
    fireEvent.keyDown(screen.getByRole("menu"), { key: "Escape" });

    fireEvent.click(screen.getByRole("button", { name: "New request link" }));
    const sheet = screen.getByRole("dialog", { name: "Request files" });
    expect(within(sheet).queryByText("Message page")).toBeNull();
    expect(within(sheet).queryByLabelText("Message limit")).toBeNull();
    fireEvent.click(within(sheet).getByRole("button", { name: "Make link" }));
    await act(flushAsync);
    expect(callsOf("request_link_create")).toEqual([{ options: { title: "Send me your voice notes", clientId: null, expiresAt: expect.any(String), maxFiles: 20, maxMb: 100 } }]);
    expect(callsOf("request_link_update")).toHaveLength(0);
  });
});

describe("request_messages on", () => {
  it("the sheet's Message page starts at the server's defaults, refuses numbers out of range and sends all four with the link", async () => {
    respond("request_link_create", { data: requestLink("r9", { url: "https://echo.test/r/abc" }) });
    await show(true);
    fireEvent.click(screen.getByRole("button", { name: "New request link" }));
    const sheet = screen.getByRole("dialog", { name: "Request files" });
    const group = within(sheet).getByRole("region", { name: "Message page" });
    const chars = within(group).getByLabelText("Message limit");
    const minutes = within(group).getByLabelText("Voice-note limit");
    expect(chars).toHaveValue(20000);
    expect(chars).toHaveAccessibleDescription("characters, 1,000 to 50,000");
    expect(minutes).toHaveValue(30);
    expect(within(group).getByRole("checkbox", { name: "Name required" })).not.toBeChecked();
    expect(within(group).getByRole("checkbox", { name: "Email required" })).not.toBeChecked();
    expect(within(group).getByRole("checkbox", { name: "Name required" })).toHaveAccessibleDescription("People give their name before they send.");

    const make = within(sheet).getByRole("button", { name: "Make link" });
    for (const [field, value, error] of [[chars, "999", "Choose from 1,000 to 50,000 characters."], [chars, "50001", "Choose from 1,000 to 50,000 characters."], [chars, "", "Choose from 1,000 to 50,000 characters."], [minutes, "0", "Choose from 1 to 60 minutes."], [minutes, "61", "Choose from 1 to 60 minutes."]] as const) {
      fireEvent.change(field, { target: { value } });
      expect(make).toBeDisabled();
      expect(sheet).toHaveTextContent(error);
      fireEvent.change(field, { target: { value: field === chars ? "20000" : "30" } });
      expect(make).toBeEnabled();
    }

    fireEvent.change(chars, { target: { value: "5000" } });
    fireEvent.change(minutes, { target: { value: "10" } });
    fireEvent.click(within(group).getByRole("checkbox", { name: "Name required" }));
    fireEvent.click(within(group).getByRole("checkbox", { name: "Email required" }));
    fireEvent.click(make);
    await act(flushAsync);
    expect(callsOf("request_link_create")).toEqual([{ options: {
      title: "Send me your voice notes", clientId: null, expiresAt: expect.any(String), maxFiles: 20, maxMb: 100,
      messageMaxChars: 5000, voiceNoteMaxMinutes: 10, nameRequired: true, emailRequired: true,
    } }]);
    expect(within(sheet).getByText("https://echo.test/r/abc")).toBeInTheDocument();
  });

  it("a request link's row shows its submissions and what the page asks; only an active link offers Message settings…", async () => {
    await show(true);
    expect(activeRow()).toHaveTextContent("Into Acme Ltd · 3 submissions · 4 files received · Up to 20 files of 100 MB · Name required · Voice notes up to 30 min");
    const old = screen.getByText("Old drop").closest("li") as HTMLElement;
    expect(old).toHaveTextContent("No submissions yet");
    expect(within(old).queryByRole("button", { name: "More for Old drop" })).toBeNull();
    expect(within(menuOf(activeRow())).getAllByRole("menuitem").map((i) => i.textContent)).toEqual(["Message settings…", "Revoke"]);
  });

  it("Message settings… starts at the link's own values and sends only what changed; the row follows the answer", async () => {
    respond("request_link_update", { data: requestLink("r1", { client_id: "c1", received: 4, email_required: true }) });
    await show(true);
    fireEvent.click(within(menuOf(activeRow())).getByRole("menuitem", { name: "Message settings…" }));
    const dialog = screen.getByRole("dialog", { name: "Message settings" });
    expect(dialog).toHaveAccessibleDescription("Send me your voice notes");
    // The dialog's title says what the group is: no second heading under it, the group still named.
    expect(within(dialog).queryByRole("heading", { name: "Message page" })).toBeNull();
    expect(within(dialog).getByRole("region", { name: "Message page" })).toBeInTheDocument();
    expect(within(dialog).getByLabelText("Message limit")).toHaveValue(20000);
    expect(within(dialog).getByRole("checkbox", { name: "Name required" })).toBeChecked();
    const save = within(dialog).getByRole("button", { name: "Save" });
    expect(save).toBeDisabled();
    fireEvent.click(within(dialog).getByRole("checkbox", { name: "Email required" }));
    expect(save).toBeEnabled();
    fireEvent.change(within(dialog).getByLabelText("Voice-note limit"), { target: { value: "75" } });
    expect(save).toBeDisabled();
    fireEvent.change(within(dialog).getByLabelText("Voice-note limit"), { target: { value: "30" } });
    fireEvent.click(save);
    await act(flushAsync);
    expect(callsOf("request_link_update")).toEqual([{ id: "r1", settings: { emailRequired: true } }]);
    expect(screen.queryByRole("dialog", { name: "Message settings" })).toBeNull();
    expect(notify).toHaveBeenCalledWith("Message settings saved", false, undefined);
    expect(activeRow()).toHaveTextContent("Name and email required · Voice notes up to 30 min");
  });

  it("a refusal stays in the dialog with the server's words, and nothing in the row changes", async () => {
    fail("request_link_update", "That request link is gone. It may have been deleted on another device.");
    await show(true);
    fireEvent.click(within(menuOf(activeRow())).getByRole("menuitem", { name: "Message settings…" }));
    const dialog = screen.getByRole("dialog", { name: "Message settings" });
    fireEvent.change(within(dialog).getByLabelText("Message limit"), { target: { value: "1000" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await act(flushAsync);
    expect(dialog).toHaveTextContent("That request link is gone. It may have been deleted on another device.");
    expect(within(dialog).getByRole("button", { name: "Save" })).toBeEnabled();
    expect(callsOf("request_link_update")).toEqual([{ id: "r1", settings: { messageMaxChars: 1000 } }]);
    expect(notify).not.toHaveBeenCalled();
  });

  it("in Urdu every word of the message page and the row is the catalogue's", async () => {
    await setLanguage("ur", { root: false });
    await show(true);
    const row = screen.getByText("Send me your voice notes").closest("li") as HTMLElement;
    expect(stripIsolates(row.textContent ?? "")).toContain("3 پیغامات موصول ہوئے");
    expect(row).toHaveTextContent("نام ضروری ہے");
    expect(stripIsolates(row.textContent ?? "")).toContain("وائس نوٹ 30 منٹ تک");
    fireEvent.click(screen.getByRole("button", { name: "نیا درخواست کا لنک" }));
    const sheet = screen.getByRole("dialog");
    const group = within(sheet).getByRole("region", { name: "پیغام کا صفحہ" });
    expect(within(group).getByLabelText("پیغام کی حد")).toHaveValue(20000);
    expect(within(group).getByLabelText("وائس نوٹ کی حد")).toHaveValue(30);
    expect(within(group).getByRole("checkbox", { name: "ای میل ضروری ہے" })).toBeInTheDocument();
    for (const english of ["Message page", "Message limit", "Voice-note limit", "Name required", "Email required", "characters"]) expect(sheet).not.toHaveTextContent(english);
    fireEvent.click(within(sheet).getAllByRole("button", { name: "بند کریں" }).at(-1)!);
    fireEvent.click(within(row).getByRole("button", { name: /کے مزید اختیارات/ }));
    fireEvent.click(screen.getByRole("menuitem", { name: "پیغام کی ترتیبات…" }));
    const dialog = screen.getByRole("dialog", { name: "پیغام کی ترتیبات" });
    // The link's English title under the Urdu title starts at the same edge, in its own direction.
    const description = dialog.querySelector(`#${dialog.getAttribute("aria-describedby")}`) as HTMLElement;
    expect(description).toHaveAttribute("dir", "rtl");
    expect(stripIsolates(description.textContent ?? "").replace("\u200F", "")).toBe("Send me your voice notes");
  });
});
