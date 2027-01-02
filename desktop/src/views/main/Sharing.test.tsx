// Sharing (docs/API.md "Share links", "Sending to a teammate", "Request links", since v1.5): the share dialog of a
// recording and of a project (audience, downloads, expiry, the link shown once, the list with views and Revoke), Send to
// a teammate, the v1.1 dialog on an older server, and Request files.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { useState } from "react";
import { ShareDialog } from "./ShareDialog";
import { RequestLinksSheet } from "./RequestLinks";
import { ProjectsView } from "./ProjectsView";
import { LibraryView } from "./LibraryView";
import type { ClientFolder, ShareLink } from "../../lib/ipc";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeItem, makeSettings, makeTranscript, anyTarget } from "../../test/fixtures";
import { ConfirmHost } from "./ConfirmHost";
import { SharedView } from "./SharedView";
import { answerConfirm, confirmAsked } from "../../test/confirm";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const LINK: ShareLink = {
  id: "sh1", session_id: "s1", has_password: false, include_audio: true, expires_at: "2026-11-11T10:00:00Z", revoked_at: null, active: true,
  view_count: 3, last_viewed_at: "2026-11-02T10:00:00Z", created_by: "Imran", created_at: "2026-11-01T10:00:00Z",
  kind: "session", client_id: null, audience: "people", people: ["ana@example.com"], allow_download: true,
};
const OLD_LINK: ShareLink = { ...LINK, id: "sh0", active: false, revoked_at: "2026-11-01T12:00:00Z", audience: "public", people: [], view_count: 0, last_viewed_at: null, allow_download: false, include_audio: false };
const PROJECTS: ClientFolder[] = [{ id: "c1", name: "Acme", parent_id: null }, { id: "c3", name: "Invoices", parent_id: "c1" }];
const writeText = vi.fn((_text: string) => Promise.resolve());
const session = { kind: "session" as const, id: "s1", title: "Kick-off", hasAudio: true };

beforeEach(() => {
  resetTauriMock();
  writeText.mockClear();
  Object.defineProperty(navigator, "clipboard", { configurable: true, value: { writeText } });
});
afterEach(async () => {
  await flushAsync();
  vi.restoreAllMocks();
});

async function renderShare(target: Parameters<typeof ShareDialog>[0]["target"] = session, links: unknown = { data: [LINK, OLD_LINK] }, start: "link" | "send" = "link", more: { saysWhat?: boolean } = {}) {
  respond("shares_of", links);
  const props = { notify: vi.fn(), onClose: vi.fn(), ...more };
  render(<ShareDialog target={target} start={start} {...props} />);
  await flushAsync();
  return props;
}

describe("the share dialog", () => {
  it("lists the links with who may open them, their views and Revoke", async () => {
    respond("share_revoke", undefined);
    answerConfirm().mockReturnValue(true);
    await renderShare();
    expect(screen.getByRole("dialog", { name: "Share Kick-off" })).toBeInTheDocument();
    expect(callsOf("shares_of")).toEqual([{ sessionId: "s1", clientId: null }]);
    const rows = within(screen.getByRole("list", { name: "Share links" })).getAllByRole("listitem");
    expect(rows[0]).toHaveTextContent("Only ana@example.com");
    expect(rows[0]).toHaveTextContent("Downloads allowed");
    expect(rows[0]).toHaveTextContent(/3 views · last viewed/);
    expect(rows[1]).toHaveTextContent("Revoked");
    expect(rows[1]).toHaveTextContent("Not viewed yet");
    expect(within(rows[1]).queryByRole("button", { name: "Revoke" })).not.toBeInTheDocument();
    fireEvent.click(within(rows[0]).getByRole("button", { name: "Revoke" }));
    await waitFor(() => expect(callsOf("share_revoke")).toEqual([{ id: "sh1" }]));
    expect(confirmAsked).toHaveBeenCalledWith("Revoke this link? It stops working for everyone who has it.");
    await waitFor(() => expect(callsOf("shares_of")).toHaveLength(2));
  });

  it("makes a link anyone can open, with downloads and an expiry, and shows it once to copy", async () => {
    respond("share_link_create", { ...LINK, id: "sh2", url: "https://ledger.example.test/s/tok" });
    const props = await renderShare(session, { data: [] });
    expect(screen.getByText("No links yet.")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("switch", { name: "Allow downloads" }));
    fireEvent.change(screen.getByRole("combobox", { name: "Stops working" }), { target: { value: "day" } });
    const before = Date.now();
    fireEvent.click(screen.getByRole("button", { name: "Make link" }));
    await waitFor(() => expect(callsOf("share_link_create")).toHaveLength(1));
    const sent = callsOf("share_link_create")[0] as { kind: string; id: string; options: Record<string, unknown> };
    expect(sent.kind).toBe("session");
    expect(sent.id).toBe("s1");
    expect(sent.options).toMatchObject({ audience: "public", password: null, people: [], allowDownload: true, view: null });
    const expires = Date.parse(String(sent.options.expiresAt));
    expect(expires - before).toBeGreaterThanOrEqual(86_400_000 - 1000);
    expect(expires - before).toBeLessThan(86_400_000 + 60_000);
    const made = await screen.findByRole("status");
    expect(made).toHaveTextContent("Copy it now. It is shown only once.");
    // v1.6 (P6): the new link is copied at once, one click fewer.
    await waitFor(() => expect(writeText).toHaveBeenCalledWith("https://ledger.example.test/s/tok"));
    expect(props.notify).toHaveBeenCalledWith("Link made and copied", false, { kind: "shared", tab: "links" });
    writeText.mockClear();
    // A share made: the check pops in next to "Link made" (v1.5).
    expect(made).toHaveTextContent("Link made");
    expect(made.querySelector("[data-testid=success-check]")).not.toBeNull();
    fireEvent.click(within(made).getByRole("button", { name: "Copy link" }));
    await waitFor(() => expect(writeText).toHaveBeenCalledWith("https://ledger.example.test/s/tok"));
    await waitFor(() => expect(props.notify).toHaveBeenCalledWith("Link copied", false, { kind: "shared", tab: "links" }));
  });

  it("needs a password of six characters for a password link, and never sends it as a person", async () => {
    respond("share_link_create", { ...LINK, url: "https://ledger.example.test/s/p" });
    await renderShare(session, { data: [] });
    fireEvent.click(screen.getByRole("radio", { name: "Anyone with the link and a password" }));
    fireEvent.change(screen.getByLabelText("Password"), { target: { value: "12345" } });
    expect(screen.getByRole("button", { name: "Make link" })).toBeDisabled();
    fireEvent.change(screen.getByLabelText("Password"), { target: { value: "sesame-42" } });
    fireEvent.change(screen.getByRole("combobox", { name: "Stops working" }), { target: { value: "never" } });
    fireEvent.click(screen.getByRole("button", { name: "Make link" }));
    await waitFor(() => expect(callsOf("share_link_create")).toHaveLength(1));
    expect((callsOf("share_link_create")[0] as { options: unknown }).options).toEqual({ audience: "password", password: "sesame-42", people: [], allowDownload: false, expiresAt: null, view: null });
  });

  it("names the people who may open it and says which typed text is not an email", async () => {
    respond("share_link_create", { ...LINK, url: "https://ledger.example.test/s/q" });
    await renderShare(session, { data: [] });
    fireEvent.click(screen.getByRole("radio", { name: "Only people I choose" }));
    expect(screen.getByRole("button", { name: "Make link" })).toBeDisabled();
    fireEvent.change(screen.getByLabelText("Their emails"), { target: { value: "ana@example.com, bo at x" } });
    expect(screen.getByText("Not an email: bo, at, x")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Make link" })).toBeDisabled();
    fireEvent.change(screen.getByLabelText("Their emails"), { target: { value: "ana@example.com, bo@x.org" } });
    fireEvent.click(screen.getByRole("button", { name: "Make link" }));
    await waitFor(() => expect(callsOf("share_link_create")).toHaveLength(1));
    expect((callsOf("share_link_create")[0] as { options: { people: string[]; audience: string } }).options).toMatchObject({ audience: "people", people: ["ana@example.com", "bo@x.org"] });
  });

  it("needs a day for an expiry on a date", async () => {
    await renderShare(session, { data: [] });
    fireEvent.change(screen.getByRole("combobox", { name: "Stops working" }), { target: { value: "date" } });
    expect(screen.getByRole("button", { name: "Make link" })).toBeDisabled();
    fireEvent.change(screen.getByLabelText("Day"), { target: { value: "2026-12-01" } });
    expect(screen.getByRole("button", { name: "Make link" })).toBeEnabled();
  });

  it("shows the core's refusal in the dialog", async () => {
    fail("share_link_create", "Pick a time in the future for the link to stop working.");
    await renderShare(session, { data: [] });
    fireEvent.click(screen.getByRole("button", { name: "Make link" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("Pick a time in the future for the link to stop working.");
  });

  it("offers the v1.1 link of a recording on an older server", async () => {
    respond("share_list", { data: [] });
    await renderShare(session, null);
    expect(screen.getByText("Share a view-only link")).toBeInTheDocument();
    expect(screen.queryByRole("radio", { name: "Only people I choose" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Send to a teammate" })).not.toBeInTheDocument();
    expect(callsOf("share_list")).toEqual([{ sessionId: "s1" }]);
  });

  it("shares a project with its own links", async () => {
    respond("share_link_create", { ...LINK, kind: "project", url: "https://ledger.example.test/p/tok" });
    await renderShare({ kind: "project", id: "c1", name: "Acme" }, { data: [] });
    expect(callsOf("shares_of")).toEqual([{ sessionId: null, clientId: "c1" }]);
    fireEvent.click(screen.getByRole("button", { name: "Make link" }));
    await waitFor(() => expect((callsOf("share_link_create")[0] as { kind: string; id: string }).kind).toBe("project"));
    expect(await screen.findByText("https://ledger.example.test/p/tok")).toBeInTheDocument();
  });

  describe("what comes into a project by itself", () => {
    const LABEL = "Also show recordings that come in by themselves";
    const project = { kind: "project" as const, id: "c1", name: "Acme" };
    const toggle = () => screen.getByRole("switch", { name: LABEL });
    const members = (more: object) => ({ people: [], links: [], link_yes: false, link_waits: 0, link_asks: true, ...more });
    beforeEach(() => respond("get_settings", makeSettings()));

    it("is shown by its links only after the question, with the number that is there", async () => {
      const asked = answerConfirm();
      let now = members({ link_waits: 12 });
      respondWith("project_members", () => now);
      respondWith("client_update", () => { now = members({ link_yes: true }); return { data: { id: "c1", name: "Acme" } }; });
      await renderShare(project, { data: [] });
      expect(toggle()).toHaveAttribute("aria-checked", "false");
      expect(toggle()).toHaveAccessibleDescription("Every new one, and also the 12 that are there now.");

      fireEvent.click(toggle());
      await flushAsync();
      expect(asked.mock.calls).toEqual([["Show recordings that come in by themselves? The project's share links then show every new one, and also the 12 that are there now."]]);
      expect(callsOf("client_update")).toEqual([]);
      expect(toggle()).toHaveAttribute("aria-checked", "false");

      asked.mockReturnValue(true);
      fireEvent.click(toggle());
      await waitFor(() => expect(toggle()).toHaveAttribute("aria-checked", "true"));
      expect(callsOf("client_update")).toEqual([{ id: "c1", patch: { link_yes: true } }]);
      expect(toggle()).toHaveAccessibleDescription("Every new one.");
    });

    it("is taken back at once, without a question", async () => {
      const asked = answerConfirm();
      let now = members({ link_yes: true, link_asks: false });
      respondWith("project_members", () => now);
      respondWith("client_update", () => { now = members({ link_waits: 1 }); return { data: { id: "c1", name: "Acme" } }; });
      await renderShare(project, { data: [] });
      fireEvent.click(toggle());
      await waitFor(() => expect(toggle()).toHaveAttribute("aria-checked", "false"));
      expect(asked).not.toHaveBeenCalled();
      expect(callsOf("client_update")).toEqual([{ id: "c1", patch: { link_yes: false } }]);
      expect(toggle()).toHaveAccessibleDescription("Every new one, and also the one that is there now.");
    });

    it("stays as it is, with the reason, when the server didn't hear it", async () => {
      respond("project_members", members({ link_yes: true }));
      respondWith("client_update", () => Promise.reject({ code: "network", message: "No connection." }));
      const { notify } = await renderShare(project, { data: [] });
      fireEvent.click(toggle());
      await flushAsync();
      expect(toggle()).toHaveAttribute("aria-checked", "true");
      expect(notify).toHaveBeenCalledWith("No connection.", true);
    });

    it.each([true, false])("says nothing when nobody pressed it: a yes taken back elsewhere stays so (%s)", async (wasOn) => {
      let now = members({ link_yes: wasOn });
      respondWith("project_members", () => now);
      respond("share_link_create", { ...LINK, kind: "project", url: "https://ledger.example.test/p/tok" });
      await renderShare(project, { data: [] });
      expect(toggle()).toHaveAttribute("aria-checked", String(wasOn));
      now = members({ link_yes: !wasOn });
      fireEvent.click(screen.getByRole("button", { name: "Make link" }));
      expect(await screen.findByText("https://ledger.example.test/p/tok")).toBeInTheDocument();
      expect(JSON.stringify(callsOf("share_link_create"))).not.toContain("link_yes");
      expect(callsOf("client_update")).toEqual([]);
    });

    it("shows what the server has when only the answer to a yes got lost", async () => {
      answerConfirm().mockReturnValue(true);
      let now = members({ link_waits: 12 });
      respondWith("project_members", () => now);
      respondWith("client_update", () => { now = members({ link_yes: true }); return Promise.reject({ code: "network", message: "No connection." }); });
      const { notify } = await renderShare(project, { data: [] });
      fireEvent.click(toggle());
      await waitFor(() => expect(toggle()).toHaveAttribute("aria-checked", "true"));
      expect(notify).toHaveBeenCalledWith("No connection.", true);
      expect(callsOf("client_update")).toHaveLength(1);
    });

    it("is asked about for the project of Custom words too, before anything came", async () => {
      respond("get_settings", makeSettings({ clientId: "c1" }));
      respond("project_members", members({ link_asks: false }));
      await renderShare(project, { data: [] });
      expect(toggle()).toHaveAccessibleDescription("Every new one.");
    });

    it.each<[string, unknown]>([
      ["nothing comes in by itself", members({ link_asks: false })],
      ["the server is older", { people: [], links: [] }],
      ["the server has no members", null],
    ])("is not there when %s", async (_why, answer) => {
      respond("project_members", answer);
      await renderShare(project, { data: [] });
      expect(screen.queryByRole("switch", { name: LABEL })).toBeNull();
      expect(screen.getByRole("button", { name: "Make link" })).toBeEnabled();
    });

    it("is not there offline, and a link can be made as before", async () => {
      respondWith("project_members", () => Promise.reject({ code: "network", message: "No connection." }));
      const { notify } = await renderShare(project, { data: [] });
      expect(screen.queryByRole("switch", { name: LABEL })).toBeNull();
      expect(notify).not.toHaveBeenCalled();
    });

    it("is no matter of one recording", async () => {
      await renderShare(session, { data: [] });
      expect(callsOf("project_members")).toEqual([]);
      expect(screen.queryByRole("switch", { name: LABEL })).toBeNull();
    });
  });

  it("says in the new design what of a project the other person gets: a link follows the project, a sending does not", async () => {
    const project = { kind: "project" as const, id: "c1", name: "Acme" };
    respond("sent_of", { data: [] });
    await renderShare(project, { data: [] }, "link", { saysWhat: true });
    expect(screen.getByText(/^They can play and read the recordings in this project, also ones you add later\. From its folders, only those that were put there by hand\. Your notes and files are not shared\./)).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Send to a teammate" }));
    expect(screen.getByText(/in this project and its folders now, not ones you add later\. Your notes and files are not shared\./)).toBeInTheDocument();
    expect(screen.queryByText(/also ones you add later/)).not.toBeInTheDocument();
    await flushAsync();
  });

  it("says nothing of a project for one recording, nor in classic", async () => {
    await renderShare(session, { data: [] }, "link", { saysWhat: true });
    expect(screen.queryByText(/are not shared/)).not.toBeInTheDocument();
    cleanup();
    await renderShare({ kind: "project", id: "c1", name: "Acme" }, { data: [] });
    expect(screen.queryByText(/are not shared/)).not.toBeInTheDocument();
  });
});

describe("send to a teammate", () => {
  it("lists who it was sent to and stops sharing with one of them", async () => {
    respond("sent_of", { data: [{ id: "m1", kind: "session", to: { name: "Ana", email: "ana@example.com" }, title: "Call", note: null, sent_at: "2026-11-01T10:00:00Z", saved_at: "2026-11-02T10:00:00Z" }] });
    respond("stop_sharing", undefined);
    const props = await renderShare(session, { data: [] }, "send");
    const list = await screen.findByRole("list", { name: "Sent to" });
    expect(list).toHaveTextContent("Ana");
    expect(list).toHaveTextContent("they saved a copy");
    expect(callsOf("sent_of")).toEqual([{ sessionId: "s1", clientId: null }]);
    respond("sent_of", { data: [] });
    fireEvent.click(within(list).getByRole("button", { name: "Stop sharing" }));
    await waitFor(() => expect(callsOf("stop_sharing")).toEqual([{ id: "m1" }]));
    await waitFor(() => expect(props.notify).toHaveBeenCalledWith("Stopped sharing", false, undefined));
    await waitFor(() => expect(screen.queryByRole("list", { name: "Sent to" })).not.toBeInTheDocument());
    expect(props.onClose).not.toHaveBeenCalled();
  });

  it("says plainly that someone without an account here gets nothing, and sending works on a server with no list", async () => {
    respond("sent_of", null);
    await renderShare({ kind: "project", id: "c1", name: "Acme" }, { data: [] }, "send");
    expect(screen.getByText(/People without an account here will not receive it/)).toBeInTheDocument();
    await waitFor(() => expect(callsOf("sent_of")).toEqual([{ sessionId: null, clientId: "c1" }]));
    expect(screen.queryByRole("list", { name: "Sent to" })).not.toBeInTheDocument();
  });

  it("sends with a note and closes", async () => {
    respond("send_to_teammate", 1);
    const props = await renderShare(session, { data: [] }, "send");
    expect(screen.getByRole("button", { name: "Send to a teammate" })).toHaveAttribute("aria-pressed", "true");
    fireEvent.change(screen.getByLabelText("Their emails"), { target: { value: "ana@example.com" } });
    fireEvent.change(screen.getByLabelText("Note (optional)"), { target: { value: " for tomorrow " } });
    fireEvent.click(screen.getByRole("button", { name: "Send" }));
    await waitFor(() => expect(callsOf("send_to_teammate")).toEqual([{ kind: "session", id: "s1", to: ["ana@example.com"], note: "for tomorrow" }]));
    await waitFor(() => expect(props.notify).toHaveBeenCalledWith("Sent to ana@example.com", false, anyTarget));
    expect(props.onClose).toHaveBeenCalled();
  });

  it("says in plain words that an address has no account, and sends nothing", async () => {
    fail("send_to_teammate", "There is no account for bo@x.org on this server, so nothing was sent. Check the address.");
    const props = await renderShare({ kind: "project", id: "c1", name: "Acme" }, { data: [] }, "send");
    fireEvent.change(screen.getByLabelText("Their emails"), { target: { value: "bo@x.org" } });
    fireEvent.click(screen.getByRole("button", { name: "Send" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("There is no account for bo@x.org on this server, so nothing was sent.");
    expect(props.onClose).not.toHaveBeenCalled();
  });
});

describe("request files", () => {
  const REQUEST = { id: "rq1", title: "Send me your voice notes", client_id: "c3", expires_at: null, max_files: 20, max_mb: 100, received: 4, revoked_at: null };

  it("makes a link into the Inbox with limits, shows it once and lists what each received", async () => {
    respondWith("request_links", () => ({ data: [REQUEST] }));
    respond("request_link_create", { data: { ...REQUEST, id: "rq2", url: "https://ledger.example.test/r/tok", client_id: null, received: 0 } });
    render(<RequestLinksSheet projects={PROJECTS} notify={vi.fn()} onClose={vi.fn()} />);
    const list = await screen.findByRole("list", { name: "Request links" });
    expect(within(list).getByRole("listitem")).toHaveTextContent("Acme › Invoices · 4 files received · Up to 20 files of 100 MB");
    expect(screen.getByLabelText("Files go to")).toHaveValue("");
    const before = Date.now();
    fireEvent.click(screen.getByRole("button", { name: "Make link" }));
    await waitFor(() => expect(callsOf("request_link_create")).toHaveLength(1));
    const options = (callsOf("request_link_create")[0] as { options: Record<string, unknown> }).options;
    expect(options).toMatchObject({ title: "Send me your voice notes", clientId: null, maxFiles: 20, maxMb: 100 });
    expect(Date.parse(String(options.expiresAt)) - before).toBeGreaterThanOrEqual(7 * 86_400_000 - 1000);
    expect(await screen.findByText("https://ledger.example.test/r/tok")).toBeInTheDocument();
  });

  it("sends into the project it was opened from, with no limits when the fields are empty", async () => {
    respond("request_links", { data: [] });
    respond("request_link_create", { data: { ...REQUEST, url: "https://ledger.example.test/r/x" } });
    render(<RequestLinksSheet projects={PROJECTS} projectId="c3" notify={vi.fn()} onClose={vi.fn()} />);
    await screen.findByText("No request links yet.");
    expect(screen.getByLabelText("Files go to")).toHaveValue("c3");
    fireEvent.change(screen.getByLabelText("At most"), { target: { value: "" } });
    fireEvent.change(screen.getByLabelText("Largest file in MB"), { target: { value: "" } });
    fireEvent.change(screen.getByRole("combobox", { name: "Stops working" }), { target: { value: "never" } });
    fireEvent.click(screen.getByRole("button", { name: "Make link" }));
    await waitFor(() => expect(callsOf("request_link_create")).toEqual([{ options: { title: "Send me your voice notes", clientId: "c3", expiresAt: null, maxFiles: null, maxMb: null } }]));
  });

  it("revokes a link", async () => {
    respond("request_links", { data: [REQUEST] });
    respond("request_link_revoke", undefined);
    answerConfirm().mockReturnValue(true);
    const notify = vi.fn();
    render(<RequestLinksSheet projects={PROJECTS} notify={notify} onClose={vi.fn()} />);
    fireEvent.click(await screen.findByRole("button", { name: "Revoke" }));
    await waitFor(() => expect(callsOf("request_link_revoke")).toEqual([{ id: "rq1" }]));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Request link revoked: it stops taking files at once", false, anyTarget));
  });
});

describe("sharing from the pages", () => {
  function Harness({ initial }: { initial: string | null }) {
    const [projectId, setProjectId] = useState<string | null>(initial);
    return <ProjectsView notify={vi.fn()} projects={PROJECTS} onReload={vi.fn()} onChanged={vi.fn()} projectId={projectId} onOpenProject={setProjectId} onOpenRecording={vi.fn()} expanded={new Set()} onToggle={vi.fn()} />;
  }

  it("offers Request files on the Projects page only when the server has request links", async () => {
    respond("library_list", []);
    respond("request_links", null);
    const { unmount } = render(<Harness initial={null} />);
    await flushAsync();
    expect(screen.queryByRole("button", { name: "Request files" })).not.toBeInTheDocument();
    unmount();
    respond("request_links", { data: [] });
    render(<Harness initial={null} />);
    fireEvent.click(await screen.findByRole("button", { name: "Request files" }));
    expect(await screen.findByRole("dialog", { name: "Request files" })).toBeInTheDocument();
  });

  it("shares a project from its page and requests files into it from its menu", async () => {
    respond("library_list", []);
    respond("request_links", { data: [] });
    respond("shares_of", { data: [] });
    respond("client_workspace", { data: { client: { id: "c3", name: "Invoices", ai_notes: true }, ai: { configured: true, spent_usd: 0, budget_usd: 5, client_spent_usd: 0 }, brief: null, memory: [], notes: [], files: [] } });
    render(<Harness initial="c3" />);
    await flushAsync();
    fireEvent.click(screen.getByRole("button", { name: "Share" }));
    expect(await screen.findByRole("dialog", { name: "Share Invoices" })).toBeInTheDocument();
    expect(callsOf("shares_of")).toEqual([{ sessionId: null, clientId: "c3" }]);
    fireEvent.click(screen.getByRole("button", { name: "Close" }));
    fireEvent.click(screen.getByRole("button", { name: "Project menu" }));
    expect(screen.getAllByRole("menuitem").map((m) => m.textContent)).toEqual(["New folder inside", "Rename", "Move…", "Share link…", "Send to a teammate…", "Request files into it…", "Delete project…"]);
    fireEvent.click(screen.getByRole("menuitem", { name: "Request files into it…" }));
    expect(await screen.findByLabelText("Files go to")).toHaveValue("c3");
  });

  it("opens the share dialog from a recording's page", async () => {
    respond("library_list", [makeItem("s1", { title: "Kick-off" })]);
    respond("library_refresh", [makeItem("s1", { title: "Kick-off" })]);
    respond("pending_list", []);
    respond("upload_list", []);
    respond("unsure_markers", null);
    respond("list_clients", { data: [] });
    respond("transcript_detail", makeTranscript({ id: "tr-s1" }));
    respond("session_detail", { playback_url: null, markers: [], speaker_names: {} });
    respond("shares_of", { data: [] });
    render(<LibraryView notify={vi.fn()} initialSelected="s1" />);
    // Under a full parallel run (and on the slow Intel Mac runner) the page and then the dialog can each take longer
    // than the default second to appear. (It also failed when the click came before the page had read the recording:
    // that read closed every panel, the dialog too. D-166, tested below.)
    fireEvent.click(await screen.findByRole("button", { name: "Share" }, { timeout: 5000 }));
    expect(await screen.findByRole("dialog", { name: "Share Kick-off" }, { timeout: 5000 })).toBeInTheDocument();
    expect(callsOf("shares_of")).toEqual([{ sessionId: "s1", clientId: null }]);
  }, 15_000); // The whole main window renders: under a full parallel run it can pass 5 s.
});

describe("the Share dialog belongs to its recording (D-166)", () => {
  // The recording page reset every panel each time it (re)read the recording's transcript. A Share dialog opened while
  // that ran (a slow computer, or the transcript finishing on the server) closed by itself.
  const opening = (finalStatus: string, finalId: string | null) => makeItem("s1", { title: "Kick-off", transcript: { final_status: finalStatus, final_transcript_id: finalId, live_available: false, preview: null } });

  async function openShare(item: ReturnType<typeof makeItem>) {
    for (const [name, value] of [["library_list", [item]], ["library_refresh", [item]], ["pending_list", []], ["upload_list", []], ["unsure_markers", null],
      ["list_clients", { data: [] }], ["transcript_detail", makeTranscript({ id: "tr-s1" })], ["session_detail", { playback_url: null, markers: [], speaker_names: {} }],
      ["shares_of", { data: [] }]] as const) respond(name, value);
    render(<LibraryView notify={vi.fn()} initialSelected="s1" />);
    fireEvent.click(await screen.findByRole("button", { name: "Share" }));
    return screen.findByRole("dialog", { name: "Share Kick-off" });
  }

  it("stays open when the transcript finishes on the server while it is open", async () => {
    await openShare(opening("processing", null));
    respond("library_list", [opening("completed", "tr-s1")]);
    await emitEvent("library:updated", 1);
    await waitFor(() => expect(callsOf("transcript_detail").length).toBeGreaterThan(0));
    await flushAsync();
    expect(screen.getByRole("dialog", { name: "Share Kick-off" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Share" })).toHaveAttribute("aria-pressed", "true");
  });

  it("still closes with its recording: another recording opens without it", async () => {
    const other = makeItem("s2", { title: "Budget review" });
    await openShare(opening("completed", "tr-s1"));
    respond("library_list", [opening("completed", "tr-s1"), other]);
    await emitEvent("library:updated", 1);
    fireEvent.click(await screen.findByText("Budget review"));
    await flushAsync();
    expect(screen.queryByRole("dialog", { name: /^Share/ })).toBeNull();
  });
});

describe("Revoke asks first (D-072): a link stops working for everyone who has it", () => {
  const REQUEST = { id: "rq1", title: "Send me your voice notes", client_id: "c3", expires_at: null, max_files: 20, max_mb: 100, received: 4, revoked_at: null };

  function renderShared(tab: "links" | "requests") {
    respond("shared_with_me", { data: [] });
    respond("shares_of", { data: [LINK] });
    respond("request_links", { data: [REQUEST] });
    respond("library_list", []);
    respond("share_revoke", undefined);
    respond("request_link_revoke", undefined);
    render(<><ConfirmHost /><SharedView tab={tab} onTab={vi.fn()} notify={vi.fn()} projects={PROJECTS} onOpenShared={vi.fn()} onOpenRecording={vi.fn()} onOpenProject={vi.fn()} /></>);
  }

  it("on the Shared page: Cancel keeps the link working, Revoke revokes it", async () => {
    renderShared("links");
    fireEvent.click(await screen.findByRole("button", { name: "Revoke" }));
    const question = screen.getByRole("alertdialog", { name: "Revoke this link?" });
    expect(question).toHaveAccessibleDescription("It stops working for everyone who has it.");
    expect(within(question).getByRole("button", { name: "Revoke" })).toHaveClass("danger");
    fireEvent.click(within(question).getByRole("button", { name: "Cancel" }));
    await flushAsync();
    expect(callsOf("share_revoke")).toEqual([]);
    fireEvent.click(screen.getByRole("button", { name: "Revoke" }));
    fireEvent.click(within(screen.getByRole("alertdialog", { name: "Revoke this link?" })).getByRole("button", { name: "Revoke" }));
    await waitFor(() => expect(callsOf("share_revoke")).toEqual([{ id: "sh1" }]));
  });

  it("a request link on the Shared page and in the Request files sheet", async () => {
    renderShared("requests");
    fireEvent.click(await screen.findByRole("button", { name: "Revoke" }));
    fireEvent.click(within(screen.getByRole("alertdialog", { name: "Revoke this request link?" })).getByRole("button", { name: "Cancel" }));
    await flushAsync();
    expect(callsOf("request_link_revoke")).toEqual([]);
    const asked = answerConfirm().mockReturnValue(false);
    render(<RequestLinksSheet projects={PROJECTS} notify={vi.fn()} onClose={vi.fn()} />);
    fireEvent.click(within(await screen.findByRole("list", { name: "Request links" })).getByRole("button", { name: "Revoke" }));
    await flushAsync();
    expect(asked).toHaveBeenCalledWith("Revoke this request link? It stops taking files from everyone who has it.");
    expect(callsOf("request_link_revoke")).toEqual([]);
  });

  it("in a recording's Share dialog: no answer, no revoke", async () => {
    const asked = answerConfirm().mockReturnValue(false);
    await renderShare();
    fireEvent.click(within(within(screen.getByRole("list", { name: "Share links" })).getAllByRole("listitem")[0]).getByRole("button", { name: "Revoke" }));
    await flushAsync();
    expect(asked).toHaveBeenCalledTimes(1);
    expect(callsOf("share_revoke")).toEqual([]);
  });
});
