// Classic's Request files sheet with request_messages (contract 2.0.0-cc): Message limit, Voice-note limit, Name
// required and Email required go with a new link; each link shows its submissions and what its page asks. Without the
// flag the sheet is as before.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { RequestLinksSheet } from "./RequestLinks";
import type { ClientFolder, RequestLink } from "../../lib/ipc";
import { callsOf, flushAsync, resetTauriMock, respond } from "../../test/tauri";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const PROJECTS: ClientFolder[] = [{ id: "c1", name: "Acme", parent_id: null }];
const REQUEST: RequestLink = {
  id: "rq1", title: "Send me your voice notes", client_id: "c1", expires_at: null, max_files: 20, max_mb: 100, received: 4, revoked_at: null,
  message_max_chars: 20000, voice_note_max_minutes: 15, name_required: false, email_required: true, submissions: 2,
};

beforeEach(() => {
  resetTauriMock();
  respond("request_links", { data: [REQUEST] });
  respond("request_link_create", { data: { ...REQUEST, id: "rq2", url: "https://ledger.example.test/r/tok" } });
});
afterEach(async () => {
  await flushAsync();
  cleanup();
});

describe("classic Request files and request_messages", () => {
  it("off: no message fields, no submissions, the link made as before", async () => {
    render(<RequestLinksSheet projects={PROJECTS} notify={vi.fn()} onClose={vi.fn()} />);
    const list = await screen.findByRole("list", { name: "Request links" });
    expect(within(list).getByRole("listitem")).toHaveTextContent("Acme · 4 files received · Up to 20 files of 100 MB");
    expect(within(list).getByRole("listitem")).not.toHaveTextContent("submission");
    expect(screen.queryByLabelText("Message limit")).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Make link" }));
    await waitFor(() => expect(callsOf("request_link_create")).toHaveLength(1));
    expect(Object.keys((callsOf("request_link_create")[0] as { options: object }).options).sort()).toEqual(["clientId", "expiresAt", "maxFiles", "maxMb", "title"]);
  });

  it("on: the four settings go with the link, a number out of range stops Make link, and each link shows its submissions", async () => {
    render(<RequestLinksSheet projects={PROJECTS} messages notify={vi.fn()} onClose={vi.fn()} />);
    const list = await screen.findByRole("list", { name: "Request links" });
    expect(within(list).getByRole("listitem")).toHaveTextContent("Acme · 2 submissions · 4 files received · Up to 20 files of 100 MB");
    expect(within(list).getByRole("listitem")).toHaveTextContent("Email required · Voice notes up to 15 min");

    const chars = screen.getByLabelText("Message limit");
    expect(chars).toHaveValue(20000);
    expect(chars).toHaveAccessibleDescription("characters, 1,000 to 50,000");
    expect(screen.getByLabelText("Voice-note limit")).toHaveValue(30);
    fireEvent.change(chars, { target: { value: "60000" } });
    expect(chars).toHaveAttribute("aria-invalid", "true");
    expect(screen.getByRole("button", { name: "Make link" })).toBeDisabled();
    fireEvent.change(chars, { target: { value: "8000" } });
    fireEvent.change(screen.getByLabelText("Voice-note limit"), { target: { value: "5" } });
    fireEvent.click(screen.getByRole("checkbox", { name: "Name required" }));
    fireEvent.click(screen.getByRole("button", { name: "Make link" }));
    await waitFor(() => expect(callsOf("request_link_create")).toHaveLength(1));
    expect((callsOf("request_link_create")[0] as { options: object }).options).toMatchObject({
      title: "Send me your voice notes", clientId: null, maxFiles: 20, maxMb: 100,
      messageMaxChars: 8000, voiceNoteMaxMinutes: 5, nameRequired: true, emailRequired: false,
    });
  });
});
