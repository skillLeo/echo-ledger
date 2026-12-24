// The other open lists follow the server as the Library and a project's page do (PROJECT_LIVE.md: "check every other
// list page"): Shared reads what was shared or sent since, All projects checks the server so its counts follow, and an
// open page's check tells the window only a change (the core's library_refresh with quiet).
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, render, screen } from "@testing-library/react";
import { callsOf, fail, flushAsync, resetTauriMock, respond } from "../test/tauri";
import { makeItem } from "../test/fixtures";
import type { ClientFolder, SharedItem } from "../lib/ipc";
import { SharedV2 } from "./shared/SharedV2";
import { ProjectsListV2 } from "./workspace/ProjectsListV2";
import { syncLibrary } from "./library/syncClock";
import { LIVE_FALLBACK_MS } from "./library/liveLibrary";

vi.mock("@tauri-apps/api/core", async () => (await import("../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../test/tauri")).eventModule);

const sent = (id: string, title: string): SharedItem => ({
  id, kind: "session", from: { name: "Imran", email: "imran@acme.pk" }, note: null, title: null,
  sent_at: new Date().toISOString(), saved_at: null, session: makeItem(`s-${id}`, { title }), client: null,
});
const OMAR: ClientFolder[] = [{ id: "c-omar", name: "Omar Jamaica Client" }];
const comeBack = async () => {
  await act(async () => void window.dispatchEvent(new Event("focus")));
  await act(flushAsync);
};

beforeEach(() => {
  resetTauriMock();
  respond("shared_with_me", { data: [sent("a", "Call about the invoice")] });
  respond("shares_of", { data: [] });
  respond("request_links", { data: [] });
  respond("library_list", []);
  respond("library_refresh", []);
});
afterEach(() => {
  vi.restoreAllMocks();
  vi.useRealTimers();
});

describe("Shared, open", () => {
  const show = async () => {
    render(<SharedV2 tab="with-me" onTab={vi.fn()} notify={vi.fn()} projects={[]} onOpenRecording={vi.fn()} onOpenProject={vi.fn()} />);
    await act(flushAsync);
  };

  it("shows what a teammate sent since when the window comes back, without opening Shared again", async () => {
    await show();
    expect(screen.getByText("Call about the invoice")).toBeInTheDocument();
    respond("shared_with_me", { data: [sent("b", "Kickoff with Omar"), sent("a", "Call about the invoice")] });
    const front = vi.spyOn(document, "hasFocus").mockReturnValue(false);
    await comeBack();
    expect(screen.queryByText("Kickoff with Omar")).toBeNull();
    front.mockReturnValue(true);
    await comeBack();
    expect(screen.getByText("Kickoff with Omar")).toBeInTheDocument();
  });

  it("checks every 10 s while the window is in front; a check that fails keeps the list, with no error", async () => {
    vi.useFakeTimers({ toFake: ["setInterval", "clearInterval"] });
    vi.spyOn(document, "hasFocus").mockReturnValue(true);
    await show();
    const before = callsOf("shared_with_me").length;
    fail("shared_with_me", "The server didn't answer.");
    await act(async () => void vi.advanceTimersByTime(LIVE_FALLBACK_MS));
    await act(flushAsync);
    expect(callsOf("shared_with_me").length).toBe(before + 1);
    expect(screen.getByText("Call about the invoice")).toBeInTheDocument();
    expect(screen.queryByText("The server didn't answer.")).toBeNull();
  });
});

describe("All projects, open", () => {
  it("checks the server when the window comes back and every 10 s in front, quietly (its host reads the news)", async () => {
    vi.useFakeTimers({ toFake: ["setInterval", "clearInterval"] });
    const front = vi.spyOn(document, "hasFocus").mockReturnValue(true);
    render(<ProjectsListV2 projects={OMAR} error={null} onRetry={vi.fn()} items={[]} expanded={new Set()} onToggle={vi.fn()} onOpen={vi.fn()} onNew={vi.fn()} />);
    await act(flushAsync);
    expect(callsOf("library_refresh")).toEqual([]);
    await comeBack();
    expect(callsOf("library_refresh")).toEqual([{ quiet: true }]);
    await act(async () => void vi.advanceTimersByTime(LIVE_FALLBACK_MS));
    await act(flushAsync);
    expect(callsOf("library_refresh")).toHaveLength(2);
    front.mockReturnValue(false);
    await act(async () => void vi.advanceTimersByTime(LIVE_FALLBACK_MS * 3));
    await act(flushAsync);
    expect(callsOf("library_refresh")).toHaveLength(2);
  });
});

describe("an open page's check", () => {
  it("is quiet; a sync the person asks for, or any other, is not", async () => {
    await syncLibrary({ quiet: true });
    await syncLibrary();
    await syncLibrary({ asked: true, quiet: true });
    expect(callsOf("library_refresh")).toEqual([{ quiet: true }, { quiet: false }, { quiet: false }]);
  });
});
