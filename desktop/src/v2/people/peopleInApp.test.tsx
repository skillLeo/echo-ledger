// In the app: with md_people the place of the projects is People & projects, and everything of today stays one press away, with
// a way back. Without it nothing changes, and nothing new is asked for.
import { afterEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import MainApp from "../../views/main/MainApp";
import { callsOf, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeEntitlements, makeItem, makeSettings, makeStatus, withFeature } from "../../test/fixtures";
import { resetEntitlementsForTests } from "../../lib/entitlements";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);
afterEach(cleanup);

const settle = async () => {
  await act(flushAsync);
  await act(flushAsync);
};
const WAIT = { timeout: 15_000 };
const ITEMS = [makeItem("a", { title: "Delivery dates", source_app: "zoom", client: { id: "c0", name: "Omar Trading" } as never })];
const COUNTS = { calls: 1, voice_notes: 0, documents: 1, agreed: 0, open: 0 };

function app(flags: Record<string, boolean>) {
  resetTauriMock();
  localStorage.clear();
  resetEntitlementsForTests(makeEntitlements());
  const answers: Record<string, unknown> = {
    app_status: makeStatus(), get_settings: makeSettings(), list_clients: { data: [{ id: "c0", name: "Omar Trading", color_token: "green" }] }, library_list: ITEMS, library_refresh: ITEMS,
    bin_list: { data: [] }, client_screens: null, search_library: { data: [], next_page: null }, mic_users: [], session_detail: {}, request_links: { data: [] },
    account_get: { name: "Ayesha", email: "ayesha@example.test", email_verified: true, two_factor: false, google: false, created_at: null, deletes_at: null },
    ui_flags: { ui_flags: { "ui_v2.shell": true, "ui_v2.library": true, "ui_v2.ask": true, projects_v2: true, ...flags }, ui_classic: false },
    client_workspace: { data: { client: { id: "c0", name: "Omar Trading", ai_notes: true }, ai: { configured: true, spent_usd: 0, budget_usd: 5, client_spent_usd: 0 }, brief: null, memory: [], notes: [], files: [] } },
    client_rules: { data: [] }, project_members: null,
    people_list: {
      projects: [{ id: "c0", parent_id: null, name: "Omar Trading", kind: "client", ...COUNTS, last_call_at: "2026-12-01T10:00:00Z", next_call_at: null, last_agreed: [], to_settle: [] }],
      loose: { count: 0, calls: [] }, suggestion: null,
    },
    person_get: {
      project: { id: "c0", name: "Omar Trading", kind: "client" }, next_call_at: null, last_call_at: "2026-12-01T10:00:00Z", read: { done: 1, of: 1 }, counts: COUNTS, topics: [],
      calls: [{ id: "a", title: "Delivery dates", source_app: "zoom", started_at: "2026-12-01T10:00:00Z", duration_ms: 1_800_000, facts: 0 }],
      documents: [{ id: "f1", name: "Offer.pdf", pages: 2, status: "ready", added_at: "2026-12-02T09:00:00Z", facts: 1 }],
    },
    person_where: { where: null, where_guess: null, where_ask: false, choices: { cities: [], countries: [] } }, person_rules: { data: [] },
    person_speak: { me: null, people: [{ name: "James", spoken_to_as: null }] },
  };
  for (const [command, answer] of Object.entries(answers)) respond(command, answer);
}
const openPlace = async (name: string) => {
  render(<MainApp />);
  await settle();
  fireEvent.click(within(await screen.findByRole("navigation", { name: "Main" }, WAIT)).getByRole("button", { name }));
  await settle();
};
const fromMenu = async (item: string) => {
  fireEvent.click(await screen.findByRole("button", { name: "More" }, WAIT));
  fireEvent.click(await screen.findByRole("menuitem", { name: item }));
  await settle();
};
// The column beside the page has a list of the same name: this is the page's.
const list = () => waitFor(() => { const grid = document.querySelector<HTMLElement>(".el-people-grid"); expect(grid).not.toBeNull(); return grid!; }, WAIT);
const back = async (name: string) => { fireEvent.click(within(document.querySelector<HTMLElement>(".el-people-today")!).getByRole("button", { name })); await settle(); };

describe("People & projects in the app", () => {
  it("opens where Projects was, and today's list is one press away and back", async () => {
    app({ md_people: true });
    await openPlace("People & projects");
    expect(within(await list()).getByRole("button", { name: "Omar Trading" })).toBeInTheDocument();
    await fromMenu("Archived and shared");
    expect(await screen.findByRole("tab", { name: /Your projects/ }, WAIT)).toBeInTheDocument();
    await back("People & projects");
    expect(await list()).toBeInTheDocument();
    expect(screen.queryByRole("tab", { name: /Your projects/ })).toBeNull();
  }, 120_000);

  it("opens a person's page; everything of the project, and its document in Files, with a way back to the page", async () => {
    app({ md_people: true });
    await openPlace("People & projects");
    fireEvent.click(within(await list()).getByRole("button", { name: "Omar Trading" }));
    await settle();
    expect(await screen.findByRole("heading", { name: "Omar Trading" }, WAIT)).toBeInTheDocument();
    await fromMenu("Everything in this project");
    expect(await screen.findByRole("tab", { name: "Overview" }, WAIT)).toHaveAttribute("aria-selected", "true");
    await back("Back to Omar Trading");
    fireEvent.click(await screen.findByRole("tab", { name: /Documents/ }, WAIT));
    fireEvent.click(await screen.findByRole("button", { name: "Open: Offer.pdf" }));
    await settle();
    expect(await screen.findByRole("tab", { name: /Files/ }, WAIT)).toHaveAttribute("aria-selected", "true");
    await back("Back to Omar Trading");
    await waitFor(() => expect(document.querySelector(".el-people-today")).toBeNull());
  }, 120_000);

  it("opens the project's Files, not what is known of the person, from the document under an answer of Ask", async () => {
    app({ md_people: true });
    resetEntitlementsForTests(withFeature(makeEntitlements(), "ai_notes"));
    respond("client_ask", { data: { answer: "On December 2.", citations: [{ type: "file", file_id: "f1", title: "Offer.pdf", page: 2 }] } });
    await openPlace("Ask");
    fireEvent.change(await screen.findByRole("textbox", { name: "Your question" }, WAIT), { target: { value: "When?" } });
    fireEvent.click(within(screen.getByRole("main")).getByRole("button", { name: "Ask" }));
    await settle();
    fireEvent.click(await screen.findByRole("button", { name: /Offer\.pdf/ }, WAIT));
    await settle();
    expect(await screen.findByRole("tab", { name: /^Files/ }, WAIT)).toHaveAttribute("aria-selected", "true");
    await back("Back to Omar Trading");
    expect(await screen.findByRole("heading", { name: "Omar Trading" }, WAIT)).toBeInTheDocument();
  }, 120_000);

  // One address of the new pages that fails must not take today's projects away.
  it("keeps today's list and today's page of a project in reach when the new pages cannot be opened", async () => {
    app({ md_people: true });
    for (const command of ["people_list", "person_get"]) respondWith(command, () => Promise.reject({ code: "failed", message: "no" }));
    await openPlace("People & projects");
    expect(await screen.findByText("This could not be opened", {}, WAIT)).toBeInTheDocument();
    await fromMenu("Archived and shared");
    fireEvent.click(await screen.findByRole("tab", { name: /Your projects/ }, WAIT));
    // Its other button is the project's menu.
    fireEvent.click(await waitFor(() => { const tile = document.querySelector<HTMLElement>(".el-people-today .el-pv2-tile__main"); expect(tile?.textContent).toContain("Omar Trading"); return tile!; }, WAIT));
    await settle();
    expect(await screen.findByText("This could not be opened", {}, WAIT)).toBeInTheDocument();
    await fromMenu("Everything in this project");
    expect(await screen.findByRole("tab", { name: "Overview" }, WAIT)).toHaveAttribute("aria-selected", "true");
  }, 120_000);

  it("has a call's page for the other person waiting beside the call, only with its switch on, and says when it did not open", async () => {
    for (const on of [true, false]) {
      app({ md_people: true, md_page: on });
      respond("person_call_page", undefined);
      await openPlace("People & projects");
      fireEvent.click(within(await list()).getByRole("button", { name: "Omar Trading" }));
      await settle();
      fireEvent.click(await screen.findByRole("tab", { name: /Calls/ }, WAIT));
      expect(await screen.findByRole("button", { name: "Hear it: Delivery dates" }, WAIT)).toBeInTheDocument();
      const send = screen.queryByRole("button", { name: "Send a summary: Delivery dates" });
      expect(send !== null).toBe(on);
      if (send) {
        fireEvent.click(send);
        await settle();
        expect(callsOf("person_call_page")).toEqual([{ call: "a", lang: "en" }]);
        respondWith("person_call_page", () => Promise.reject({ code: "no_browser", message: "no" }));
        fireEvent.click(send);
        expect(await screen.findByRole("alert", {}, WAIT)).toBeInTheDocument();
      }
      cleanup();
    }
  }, 120_000);

  it("has a place to try a sentence only where the checks of a call are on", async () => {
    for (const on of [true, false]) {
      app({ md_people: true, md_check: on, md_window: on });
      respond("person_try", { answer: "quiet", card: null });
      await openPlace("People & projects");
      fireEvent.click(within(await list()).getByRole("button", { name: "Omar Trading" }));
      await settle();
      fireEvent.click((await screen.findAllByRole("button", { name: /^Teach / }, WAIT))[0]);
      await settle();
      const field = document.querySelector<HTMLInputElement>("#el-people-could-say");
      expect(field !== null, String(on)).toBe(on);
      if (field) {
        fireEvent.change(field, { target: { value: " We can start on Sunday. " } });
        fireEvent.submit(field.form!);
        expect(await screen.findByText("Nothing to fix")).toBeInTheDocument();
        expect(callsOf("person_try")).toEqual([{ id: "c0", text: "We can start on Sunday." }]);
        fireEvent.click(screen.getByRole("button", { name: "Good answer" }));
        expect(await screen.findByText("Thank you.")).toBeInTheDocument();
        expect(callsOf("person_try_rate")).toEqual([{ id: "c0", check: 0, good: true }]);
      }
      expect(screen.queryByRole("button", { name: "Paste text" }) !== null, String(on)).toBe(on);
      cleanup();
    }
  }, 120_000);

  it("changes nothing while the flag is off, and asks the server for nothing new", async () => {
    app({});
    await openPlace("Projects");
    expect(await screen.findByRole("tab", { name: /Your projects/ }, WAIT)).toBeInTheDocument();
    expect([document.querySelector(".el-people"), callsOf("people_list").length]).toEqual([null, 0]);
  }, 120_000);
});
