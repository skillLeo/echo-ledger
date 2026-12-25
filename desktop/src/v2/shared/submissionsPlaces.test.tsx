// Where submissions show (flag request_messages): a project's Submissions tab (what came through its request links) and
// the Library's Submissions row (what came with no project). Each is there only with the flag.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen } from "@testing-library/react";
import type { ClientFolder, RequestSubmission } from "../../lib/ipc";
import { callsOf, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeItem } from "../../test/fixtures";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import { WorkspaceV2 } from "../workspace/WorkspaceV2";
import { LibraryNav } from "../library/LibraryNav";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const PROJECT = { id: "c1", name: "Qureshi Textiles", ai_notes: true };
const PROJECTS: ClientFolder[] = [{ id: "c1", name: "Qureshi Textiles" }];
const SENT = (id: string, name: string): RequestSubmission => ({
  id, request_link_id: "rq1", request_link_title: "Send me the March order", client_id: "c1", sender: { name, email: null },
  message_html: "<p>The order sheet.</p>", message_text: "The order sheet.", message_chars: 16,
  counts: { voice_notes: 0, recordings: 0, screenshots: 0, files: 0 }, parts: [], created_at: "2026-12-24T09:30:00Z",
});

beforeEach(() => {
  resetTauriMock();
  resetEntitlementsForTests(null);
  respond("library_list", [makeItem("a", { title: "Cutting schedule", client: { id: "c1", name: "Qureshi Textiles" } })]);
  respond("client_workspace", { data: { client: PROJECT, ai: { configured: true, spent_usd: 0, budget_usd: 5, client_spent_usd: 0 }, brief: null, memory: [], notes: [], files: [] } });
  respond("client_screens", null);
  respond("client_rules", { data: [] });
  respond("project_members", null);
  respond("request_submissions", { data: [SENT("s1", "Bilal"), SENT("s2", "Hina")], next_cursor: null });
});

describe("a project's Submissions tab", () => {
  const show = async (submissions: boolean) => {
    render(<WorkspaceV2 project={PROJECT} projects={PROJECTS} submissions={submissions} onBack={vi.fn()} onOpenRecording={vi.fn()} onLibrary={vi.fn()} onOpenProject={vi.fn()} />);
    await act(flushAsync);
  };

  it("lists what came through the project's request links, and its tab has the count from the start", async () => {
    await show(true);
    // Asked for as the page opens, so the tab doesn't grow (and move the tabs after it) when it's opened.
    const first = { clientId: "c1", requestLinkId: null, cursor: null };
    expect(callsOf("request_submissions")).toEqual([first]);
    expect(screen.getByRole("tab", { name: "Submissions" })).toHaveTextContent("Submissions2");
    fireEvent.click(screen.getByRole("tab", { name: "Submissions" }));
    await act(flushAsync);
    expect(callsOf("request_submissions")).toEqual([first, first]);
    expect(screen.getByRole("region", { name: "Submission from Bilal" })).toBeInTheDocument();
    expect(screen.getByRole("region", { name: "Submission from Hina" })).toBeInTheDocument();
    const tab = screen.getByRole("tab", { name: "Submissions" });
    expect(tab).toHaveAttribute("aria-selected", "true");
    expect(tab).toHaveTextContent("Submissions2");
    expect(tab).toHaveAccessibleDescription("2 submissions");
  });

  it("without request_messages there is no such tab", async () => {
    await show(false);
    expect(screen.queryByRole("tab", { name: /Submissions/ })).toBeNull();
    expect(screen.getAllByRole("tab").map((tab) => tab.textContent?.replace(/\d+/g, "").trim())).not.toContain("Submissions");
  });
});

describe("the Library's Submissions row", () => {
  const nav = (submissions: Parameters<typeof LibraryNav>[0]["submissions"]) => (
    <LibraryNav current="all" counts={null} labelCounts={{}} onScope={vi.fn()} onNewView={vi.fn()} say={vi.fn()} onLibraryChanged={vi.fn()}
      shared={{ tabs: [["with-me", "Shared with me"]], current: submissions?.current ? "submissions" : null, open: vi.fn() }} submissions={submissions} />
  );

  it("says how many came with no project and opens them; Shared isn't the current row while it is", () => {
    const open = vi.fn();
    const { rerender } = render(nav({ count: 3, current: false, open }));
    const row = screen.getByRole("button", { name: "Submissions, 3" });
    expect(row).not.toHaveAttribute("aria-current");
    fireEvent.click(row);
    expect(open).toHaveBeenCalledOnce();
    rerender(nav({ count: 3, current: true, open }));
    expect(screen.getByRole("button", { name: "Submissions, 3" })).toHaveAttribute("aria-current", "page");
    expect(screen.getByRole("button", { name: "Shared" })).not.toHaveAttribute("aria-current");
  });

  it("not there without request_messages (or a server that has none)", () => {
    render(nav(null));
    expect(screen.queryByRole("button", { name: /Submissions/ })).toBeNull();
  });
});
