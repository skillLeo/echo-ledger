// What people sent through request links (contract 2.0.0-cc, flag request_messages): a submission's card (who, when,
// through which link, the message from the server's cleaned HTML, its voice notes and files), and what its menus do.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { useState } from "react";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { callsOf, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { answerConfirm } from "../../test/confirm";
import { answerConfirmForTests } from "../../lib/confirm";
import type { ClientFolder, RequestSubmission, SubmissionPart } from "../../lib/ipc";
import type { SharedTab } from "../../views/main/Sidebar";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import { SubmissionsPanel } from "./Submissions";
import { SharedV2 } from "./SharedV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const NOW = new Date(2026, 11, 24, 15, 0);
const PROJECTS = [{ id: "c1", name: "Acme Ltd" } as ClientFolder];
const part = (id: string, kind: SubmissionPart["kind"], overrides: Partial<SubmissionPart> = {}): SubmissionPart => ({
  id, kind, name: null, mime: null, size_bytes: null, client_id: null, session_id: null, file_id: null, removed_at: null, ...overrides,
});
const submission = (id: string, overrides: Partial<RequestSubmission> = {}): RequestSubmission => ({
  id, request_link_id: "rq1", request_link_title: "Send me your files", client_id: null,
  sender: { name: "Ahmed", email: "ahmed@example.com" },
  message_html: '<p>Here are the <strong>invoices</strong>. <a href="https://example.com/terms">Terms</a> <a href="javascript:alert(1)">bad</a></p><script>alert(1)</script>',
  message_text: "Here are the invoices. Terms (https://example.com/terms) bad",
  message_chars: 40, counts: { voice_notes: 1, recordings: 0, screenshots: 1, files: 1 },
  parts: [
    part("pv", "voice_note", { name: "Voice note 1", session_id: "rec-9", size_bytes: 81234 }),
    part("ps", "screenshot", { name: "screen.png", size_bytes: 2048 }),
    part("pf", "file", { name: "invoice.pdf", size_bytes: 120_000 }),
  ],
  created_at: new Date(2026, 11, 24, 9, 30).toISOString(),
  ...overrides,
});

const notify = vi.fn();
const onOpenRecording = vi.fn();
beforeEach(() => {
  resetTauriMock();
  notify.mockClear();
  onOpenRecording.mockClear();
  vi.useFakeTimers({ toFake: ["Date"], now: NOW });
  respond("request_submissions", { data: [submission("s1")], next_cursor: null });
  respond("message_link_open", undefined);
});
afterEach(() => {
  cleanup();
  vi.useRealTimers();
  answerConfirmForTests(null);
  resetLanguageForTests();
});

async function show(clientId = "none") {
  const onCount = vi.fn();
  render(<div className="el-root"><SubmissionsPanel clientId={clientId} projects={PROJECTS} notify={notify} onOpenRecording={onOpenRecording} onCount={onCount} /></div>);
  await act(flushAsync);
  return onCount;
}
const card = () => screen.getByRole("region", { name: "Submission from Ahmed" });
const pick = async (menuName: string, item: string) => {
  fireEvent.click(screen.getByRole("button", { name: menuName }));
  fireEvent.click(within(screen.getByRole("menu")).getByRole("menuitem", { name: item }));
  await act(flushAsync);
};

describe("a submission's card", () => {
  it("says who sent it, through which link and when; the message keeps its formatting and loses what isn't allowed", async () => {
    const onCount = await show();
    expect(callsOf("request_submissions")).toEqual([{ clientId: "none", requestLinkId: null, cursor: null }]);
    expect(onCount).toHaveBeenCalledWith(1);
    expect(within(card()).getByRole("heading", { name: "Ahmed" })).toBeInTheDocument();
    expect(card()).toHaveTextContent("ahmed@example.com · Through Send me your files");
    expect(within(card()).getByText("invoices").tagName).toBe("STRONG");
    expect(card().querySelector("script, a[href]")).toBeNull();
    expect(card()).toHaveTextContent("bad");
    expect(within(card()).queryByRole("link", { name: "bad" })).toBeNull();

    fireEvent.click(within(card()).getByRole("link", { name: "Terms" }));
    await act(flushAsync);
    expect(callsOf("message_link_open")).toEqual([{ url: "https://example.com/terms" }]);
  });

  it("a wide table in the message scrolls inside the card, and its cells break between words only (measured by scripts/requestMessages.mjs)", () => {
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
    const rule = (selector: string) => css.split("\n").find((line) => line.startsWith(`${selector} {`)) ?? "";
    expect(rule(".el-message :where(table)")).toContain("display: block; max-inline-size: 100%; overflow-x: auto;");
    expect(rule(".el-message :where(th, td)")).toContain("overflow-wrap: break-word;");
    expect(rule(".el-message")).toContain("overflow-wrap: anywhere;");
  });

  it("lists voice notes and recordings (they open as recordings) apart from screenshots and files", async () => {
    await show();
    const voices = within(card()).getByRole("region", { name: "Voice notes and recordings" });
    const files = within(card()).getByRole("region", { name: "Screenshots and files" });
    expect(within(voices).getAllByRole("listitem")).toHaveLength(1);
    expect(within(files).getAllByRole("listitem").map((li) => li.textContent)).toEqual([expect.stringContaining("screen.png"), expect.stringContaining("invoice.pdf")]);
    fireEvent.click(within(voices).getByRole("button", { name: "Voice note 1" }));
    expect(onOpenRecording).toHaveBeenCalledWith("rec-9");
    expect(within(files).queryByRole("button", { name: "invoice.pdf" })).toBeNull();
  });

  it("a sender with no name or email is Someone, and a message with no words says so", async () => {
    respond("request_submissions", { data: [submission("s2", { sender: { name: null, email: null }, message_html: null, message_text: null })], next_cursor: null });
    await show();
    const someone = screen.getByRole("region", { name: "Submission from Someone" });
    expect(someone).toHaveTextContent("No message, only files.");
  });

  it("shows nothing when the server has no submissions for this person (the flag off), and says when there are none", async () => {
    respond("request_submissions", null);
    const onCount = await show();
    expect(onCount).toHaveBeenCalledWith(null);
    expect(screen.queryByRole("region")).toBeNull();
    expect(screen.queryByText("No submissions yet")).toBeNull();
    cleanup();
    respond("request_submissions", { data: [], next_cursor: null });
    await show("c1");
    expect(screen.getByText("No submissions yet")).toBeInTheDocument();
    expect(screen.getByText(/this project's request links/)).toBeInTheDocument();
  });

  it("Show more asks for the next page and adds it", async () => {
    respondWith("request_submissions", (args) => (args.cursor ? { data: [submission("s3", { sender: { name: "Sara", email: null } })], next_cursor: null } : { data: [submission("s1")], next_cursor: "c2" }));
    await show();
    fireEvent.click(screen.getByRole("button", { name: "Show more" }));
    await act(flushAsync);
    expect(callsOf("request_submissions")[1]).toEqual({ clientId: "none", requestLinkId: null, cursor: "c2" });
    expect(screen.getByRole("region", { name: "Submission from Sara" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Show more" })).toBeNull();
  });
});

describe("a submission's menus", () => {
  it("Move to project… moves the whole submission; in the Library's Submissions it then leaves the list", async () => {
    respond("request_submission_move", { data: submission("s1", { client_id: "c1" }) });
    await show();
    await pick("Actions for Ahmed", "Move to project…");
    const dialog = screen.getByRole("dialog", { name: "Move this submission" });
    const move = within(dialog).getByRole("button", { name: "Move" });
    expect(move).toBeDisabled();
    fireEvent.click(within(dialog).getByRole("combobox", { name: /^Move to/ }));
    fireEvent.click(screen.getByRole("option", { name: "Acme Ltd" }));
    fireEvent.click(move);
    await act(flushAsync);
    expect(callsOf("request_submission_move")).toEqual([{ id: "s1", clientId: "c1", partIds: [] }]);
    expect(notify).toHaveBeenCalledWith("Moved to Acme Ltd", false, undefined);
    expect(screen.queryByRole("region", { name: "Submission from Ahmed" })).toBeNull();
  });

  it("a part moves on its own and the card stays, saying where it went", async () => {
    respond("request_submission_move", { data: submission("s1", { parts: [part("pv", "voice_note", { name: "Voice note 1", session_id: "rec-9" }), part("ps", "screenshot", { name: "screen.png" }), part("pf", "file", { name: "invoice.pdf", client_id: "c1" })] }) });
    await show();
    await pick("More for invoice.pdf", "Move to project…");
    const dialog = screen.getByRole("dialog", { name: "Move invoice.pdf" });
    expect(dialog).toHaveTextContent("Only this part moves. The rest stays where it is.");
    fireEvent.click(within(dialog).getByRole("combobox", { name: /^Move to/ }));
    fireEvent.click(screen.getByRole("option", { name: "Acme Ltd" }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Move" }));
    await act(flushAsync);
    expect(callsOf("request_submission_move")).toEqual([{ id: "s1", clientId: "c1", partIds: ["pf"] }]);
    expect(card()).toHaveTextContent("In Acme Ltd");
  });

  it("a refused move stays in the dialog with the server's words", async () => {
    fail("request_submission_move", "Restore this part first.");
    await show();
    await pick("Actions for Ahmed", "Move to project…");
    const dialog = screen.getByRole("dialog", { name: "Move this submission" });
    fireEvent.click(within(dialog).getByRole("combobox", { name: /^Move to/ }));
    fireEvent.click(screen.getByRole("option", { name: "Acme Ltd" }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Move" }));
    await act(flushAsync);
    expect(dialog).toHaveTextContent("Restore this part first.");
    expect(card()).toBeInTheDocument();
  });

  it("Remove takes a part to Trash, and Restore brings it back", async () => {
    respond("request_submission_part_remove", { data: submission("s1", { parts: [part("pv", "voice_note", { name: "Voice note 1", session_id: "rec-9" }), part("ps", "screenshot", { name: "screen.png", removed_at: NOW.toISOString() }), part("pf", "file", { name: "invoice.pdf" })] }) });
    respond("request_submission_part_restore", { data: submission("s1") });
    await show();
    await pick("More for screen.png", "Remove");
    expect(callsOf("request_submission_part_remove")).toEqual([{ id: "s1", part: "ps" }]);
    expect(notify).toHaveBeenCalledWith("Moved to Trash. You can restore it for 7 days.", false, undefined);
    const removed = within(card()).getByText("screen.png").closest("li") as HTMLElement;
    expect(removed).toHaveTextContent("In Trash");
    fireEvent.click(within(removed).getByRole("button", { name: "More for screen.png" }));
    expect(within(screen.getByRole("menu")).getAllByRole("menuitem").map((i) => i.textContent)).toEqual(["Restore"]);
    fireEvent.click(within(screen.getByRole("menu")).getByRole("menuitem", { name: "Restore" }));
    await act(flushAsync);
    expect(callsOf("request_submission_part_restore")).toEqual([{ id: "s1", part: "ps" }]);
    expect(within(card()).getByText("screen.png").closest("li")).not.toHaveTextContent("In Trash");
  });

  it("Copy message copies the plain-text copy, never the HTML", async () => {
    const writeText = vi.fn(() => Promise.resolve());
    Object.assign(navigator, { clipboard: { writeText } });
    await show();
    await pick("Actions for Ahmed", "Copy message");
    expect(writeText).toHaveBeenCalledWith("Here are the invoices. Terms (https://example.com/terms) bad");
    expect(notify).toHaveBeenCalledWith("Message copied", false, undefined);
  });

  it("Download all saves the ZIP where the person chooses; a cancel says nothing", async () => {
    respond("request_submission_zip", "/Users/me/Downloads/Ahmed 2026-12-24.zip");
    await show();
    await pick("Actions for Ahmed", "Download all");
    expect(callsOf("request_submission_zip")).toEqual([{ id: "s1" }]);
    expect(notify).toHaveBeenCalledWith("Saved", false, undefined);
    notify.mockClear();
    respond("request_submission_zip", null);
    await pick("Actions for Ahmed", "Download all");
    expect(notify).not.toHaveBeenCalled();
  });

  it("Delete… asks first; declined, nothing goes; confirmed, the card goes", async () => {
    respond("request_submission_delete", undefined);
    const asked = answerConfirm();
    asked.mockReturnValue(false);
    await show();
    await pick("Actions for Ahmed", "Delete…");
    expect(asked).toHaveBeenCalledWith(expect.stringMatching(/^Delete this submission\? Its recordings go to Trash for 7 days\./));
    expect(callsOf("request_submission_delete")).toHaveLength(0);
    asked.mockReturnValue(true);
    await pick("Actions for Ahmed", "Delete…");
    expect(callsOf("request_submission_delete")).toEqual([{ id: "s1" }]);
    expect(screen.queryByRole("region", { name: "Submission from Ahmed" })).toBeNull();
    expect(notify).toHaveBeenCalledWith("Submission deleted", false, undefined);
  });
});

describe("a message too long for the list (message_cut, 2.0.0-cn)", () => {
  const WORDS = "The first words of a very long message";
  const WHOLE = submission("s1", { message_html: `<p>${WORDS}, and <strong>all the rest</strong> of it.</p>`, message_text: `${WORDS}, and all the rest of it.`, message_cut: false });
  const CUT = submission("s1", { message_html: null, message_text: `${WORDS}…`, message_cut: true });
  const showMore = () => within(card()).queryByRole("button", { name: "Show more" });
  const openIt = async () => {
    fireEvent.click(showMore()!);
    await act(flushAsync);
  };
  const copies = (writeText = vi.fn((_text: string) => Promise.resolve())) => {
    Object.assign(navigator, { clipboard: { writeText } });
    return writeText;
  };
  beforeEach(() => {
    respond("request_submissions", { data: [CUT], next_cursor: null });
    respond("request_submission", { data: WHOLE });
  });

  it("shows its first words and Show more, which reads the submission by itself and shows all of it", async () => {
    let answer: (value: unknown) => void = () => undefined;
    respondWith("request_submission", () => new Promise((resolve) => { answer = resolve; }));
    await show();
    expect(card()).toHaveTextContent(`${WORDS}…`);
    expect(card()).not.toHaveTextContent("No message, only files.");
    expect(callsOf("request_submission")).toHaveLength(0);

    await openIt();
    expect(callsOf("request_submission")).toEqual([{ id: "s1" }]);
    const busy = within(card()).getByRole("button", { name: "Loading…" });
    fireEvent.click(busy);
    expect(callsOf("request_submission")).toHaveLength(1);

    answer({ data: WHOLE });
    await act(flushAsync);
    expect(card()).toHaveTextContent(`${WORDS}, and all the rest of it.`);
    expect(within(card()).getByText("all the rest").tagName).toBe("STRONG");
    expect(card()).not.toHaveTextContent("…");
    expect(showMore()).toBeNull();
    expect(notify).not.toHaveBeenCalled();
  });

  it("when it can't be read, says why and keeps the first words and the button", async () => {
    fail("request_submission", "The server can't be reached.");
    await show();
    await openIt();
    expect(notify).toHaveBeenCalledWith("The server can't be reached.", true);
    expect(card()).toHaveTextContent(`${WORDS}…`);
    respond("request_submission", { data: WHOLE });
    await openIt();
    expect(card()).toHaveTextContent("all the rest of it.");
  });

  it("Copy message reads the whole message first and copies all of it; the card stays as it is", async () => {
    const writeText = copies();
    await show();
    await pick("Actions for Ahmed", "Copy message");
    expect(callsOf("request_submission")).toEqual([{ id: "s1" }]);
    expect(writeText.mock.calls).toEqual([[`${WORDS}, and all the rest of it.`]]);
    expect(notify.mock.calls).toEqual([["Message copied", false, undefined]]);
    expect(showMore()).toBeInTheDocument();
  });

  it("Copy message copies nothing when the whole message can't be read, or is gone, and says so", async () => {
    const writeText = copies();
    fail("request_submission", "The server can't be reached.");
    await show();
    await pick("Actions for Ahmed", "Copy message");
    expect(notify.mock.calls).toEqual([["Couldn't copy.", true]]);
    notify.mockClear();
    respond("request_submission", { data: { ...WHOLE, message_html: null, message_text: null } });
    await pick("Actions for Ahmed", "Copy message");
    expect(notify.mock.calls).toEqual([["Couldn't copy.", true]]);
    expect(writeText).not.toHaveBeenCalled();
  });

  it("once opened, it is copied as it is on screen, without asking again", async () => {
    const writeText = copies();
    await show();
    await openIt();
    await pick("Actions for Ahmed", "Copy message");
    expect(writeText).toHaveBeenCalledWith(`${WORDS}, and all the rest of it.`);
    expect(callsOf("request_submission")).toHaveLength(1);
  });

  it("an opened message stays whole when the list is loaded again, and one never opened stays cut", async () => {
    const other = submission("s2", { sender: { name: "Sara", email: null }, message_html: null, message_text: "Sara's first words…", message_cut: true });
    respond("request_submissions", { data: [CUT, other], next_cursor: null });
    const panel = (clientId: string) => <div className="el-root"><SubmissionsPanel clientId={clientId} projects={PROJECTS} notify={notify} onOpenRecording={onOpenRecording} /></div>;
    const { rerender } = render(panel("none"));
    await act(flushAsync);
    await openIt();
    rerender(panel("c1"));
    await act(flushAsync);
    expect(callsOf("request_submissions")).toHaveLength(2);
    expect(card()).toHaveTextContent("all the rest of it.");
    expect(showMore()).toBeNull();
    const sara = screen.getByRole("region", { name: "Submission from Sara" });
    expect(sara).toHaveTextContent("Sara's first words…");
    expect(within(sara).getByRole("button", { name: "Show more" })).toBeInTheDocument();
  });

  it("a message opened while the next page is on its way stays whole when the page comes", async () => {
    let answer: (value: unknown) => void = () => undefined;
    respondWith("request_submissions", (args) => (args.cursor ? new Promise((resolve) => { answer = resolve; }) : { data: [CUT], next_cursor: "c2" }));
    await show();
    fireEvent.click(screen.getAllByRole("button", { name: "Show more" }).find((button) => !card().contains(button))!);
    await openIt();
    answer({ data: [submission("s3", { sender: { name: "Sara", email: null } })], next_cursor: null });
    await act(flushAsync);
    expect(screen.getByRole("region", { name: "Submission from Sara" })).toBeInTheDocument();
    expect(card()).toHaveTextContent("all the rest of it.");
    expect(showMore()).toBeNull();
  });

  it("a change's answer has the message whole: a card still cut stays cut, an opened one stays open", async () => {
    const parts = [part("ps", "screenshot", { name: "screen.png", removed_at: NOW.toISOString() })];
    respond("request_submission_part_remove", { data: { ...WHOLE, parts } });
    respond("request_submission_part_restore", { data: WHOLE });
    await show();
    await pick("More for screen.png", "Remove");
    expect(card()).toHaveTextContent("In Trash");
    expect(card()).toHaveTextContent(`${WORDS}…`);
    await openIt();
    await pick("More for screen.png", "Restore");
    expect(card()).not.toHaveTextContent("In Trash");
    expect(card()).toHaveTextContent("all the rest of it.");
    expect(showMore()).toBeNull();
  });

  it("a server without message_cut works as before: no Show more, and the copy asks for nothing", async () => {
    const writeText = copies();
    const old = submission("s1");
    expect("message_cut" in old).toBe(false);
    respond("request_submissions", { data: [old], next_cursor: null });
    await show();
    expect(within(card()).getByText("invoices").tagName).toBe("STRONG");
    expect(showMore()).toBeNull();
    await pick("Actions for Ahmed", "Copy message");
    expect(writeText).toHaveBeenCalledWith(old.message_text);
    expect(callsOf("request_submission")).toHaveLength(0);
  });

  it("in Urdu its button and its refusals are the catalogue's", async () => {
    await setLanguage("ur", { root: false });
    fail("request_submission", "x");
    copies();
    await show();
    expect(screen.getByRole("button", { name: "مزید دکھائیں" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: /Ahmed/ }));
    fireEvent.click(within(screen.getByRole("menu")).getByRole("menuitem", { name: "پیغام کاپی کریں" }));
    await act(flushAsync);
    expect(notify).toHaveBeenCalledWith("کاپی نہیں ہو سکا۔", true);
  });
});

describe("Shared › Submissions", () => {
  function Page({ messages, start }: { messages: boolean; start: SharedTab }) {
    const [tab, setTab] = useState<SharedTab>(start);
    return <div className="el-root"><SharedV2 tab={tab} onTab={setTab} notify={notify} projects={PROJECTS} messages={messages} onOpenRecording={onOpenRecording} onOpenProject={vi.fn()} /></div>;
  }
  beforeEach(() => {
    respond("shared_with_me", { data: [] });
    respond("shares_of", { data: [] });
    respond("request_links", { data: [] });
    respond("library_list", []);
  });

  it("with request_messages, a third place lists the submissions with no project and counts them", async () => {
    render(<Page messages start="with-me" />);
    await act(flushAsync);
    fireEvent.click(screen.getByRole("tab", { name: /^Submissions/ }));
    await act(flushAsync);
    expect(screen.getByRole("region", { name: "Submission from Ahmed" })).toBeInTheDocument();
    expect(screen.getByRole("tab", { name: "Submissions · 1" })).toHaveAttribute("aria-selected", "true");
    expect(callsOf("request_submissions")).toEqual([{ clientId: "none", requestLinkId: null, cursor: null }]);
  });

  it("without it, no such place, and a request for it opens With me", async () => {
    render(<Page messages={false} start="submissions" />);
    await act(flushAsync);
    expect(screen.queryByRole("tab", { name: /^Submissions/ })).toBeNull();
    expect(screen.getByRole("tab", { name: /^With me/ })).toHaveAttribute("aria-selected", "true");
    expect(callsOf("request_submissions")).toHaveLength(0);
  });

  it("in Urdu the card's words are the catalogue's", async () => {
    await setLanguage("ur", { root: false });
    await show();
    const urdu = screen.getByRole("region", { name: /کا موصول پیغام$/ });
    expect(stripIsolates(urdu.textContent ?? "")).toContain("Send me your files کے ذریعے");
    expect(within(urdu).getByRole("region", { name: "وائس نوٹ اور ریکارڈنگز" })).toBeInTheDocument();
    expect(within(urdu).getByRole("region", { name: "اسکرین شاٹس اور فائلیں" })).toBeInTheDocument();
  });
});
