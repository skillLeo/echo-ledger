// Ask keeps the question and its answer while other pages are open: who opens a source to check the answer, or looks into
// the Library with half a question written, comes back to it. "New question" begins the next one.
import { useState } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import MainApp from "../../views/main/MainApp";
import { callsOf, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeEntitlements, makeItem, makeSettings, makeStatus, makeTranscript, withFeature } from "../../test/fixtures";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import { AskV2 } from "./AskV2";
import { createAskMemory, type AskMemory } from "./askMemory";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const PROJECTS = [{ id: "p1", name: "Qureshi Textiles" }, { id: "p2", name: "Kestrel Foods" }];
const ANSWER = "He agreed to pay 5,000.";
const answer = {
  data: {
    answer: ANSWER,
    citations: [
      { type: "call", session_id: "b", title: "Weekly Zoom", at_ms: 64_000 },
      { type: "file", file_id: "f1", title: "Proforma March.pdf", page: 2 },
    ],
  },
};
const question = () => screen.getByRole<HTMLTextAreaElement>("textbox", { name: "Your question" });
const write = (value: string) => fireEvent.change(question(), { target: { value } });
const settle = async () => {
  await act(flushAsync);
  await act(flushAsync);
};

beforeEach(() => {
  Object.defineProperty(window, "innerWidth", { value: 1440, configurable: true, writable: true });
  resetTauriMock();
  resetEntitlementsForTests(withFeature(makeEntitlements(), "ai_notes"));
  localStorage.clear();
});

describe("Ask's memory", () => {
  /** Ask with a button that closes and opens it, as the rail does. */
  function Window({ memory }: { memory: AskMemory }) {
    const [open, setOpen] = useState(true);
    return <>
      <button type="button" onClick={() => setOpen(!open)}>Rail</button>
      {open && <AskV2 projects={PROJECTS} memory={memory} onOpenAt={vi.fn()} onOpenProject={vi.fn()} onLibrary={vi.fn()} />}
    </>;
  }
  const rail = () => fireEvent.click(screen.getByRole("button", { name: "Rail" }));
  const pick = (name: string) => {
    fireEvent.click(screen.getByRole("combobox", { name: /Ask about/ }));
    fireEvent.click(screen.getByRole("option", { name }));
  };
  const press = () => fireEvent.click(screen.getByRole("button", { name: "Ask" }));

  it("the project, half a question and the language are there again, and so is an answer that came while the page was closed", async () => {
    let come: (v: unknown) => void = () => undefined;
    respondWith("client_ask", () => new Promise((r) => (come = r)));
    render(<Window memory={createAskMemory()} />);
    pick("Kestrel Foods");
    fireEvent.click(screen.getByRole("radio", { name: "Roman Urdu" }));
    write("What did");
    rail();
    expect(screen.queryByRole("textbox", { name: "Your question" })).toBeNull();
    rail();
    expect(question()).toHaveValue("What did");
    expect(screen.getByRole("combobox", { name: /Ask about/ })).toHaveAccessibleName("Ask about Kestrel Foods");
    expect(screen.getByRole("radio", { name: "Roman Urdu" })).toHaveAttribute("aria-checked", "true");
    press();
    rail();
    await act(async () => come(answer));
    rail();
    expect(screen.getByText(ANSWER)).toBeInTheDocument();
    expect(question()).toHaveValue("What did");
  });

  it("an answer that comes after another project was picked is not shown as that one's", async () => {
    let come: (v: unknown) => void = () => undefined;
    respondWith("client_ask", () => new Promise((r) => (come = r)));
    render(<Window memory={createAskMemory()} />);
    write("What did he agree?");
    press();
    pick("Kestrel Foods");
    await act(async () => come(answer));
    expect(screen.queryByText(ANSWER)).toBeNull();
    expect(screen.getByRole("region", { name: "Ask your recordings" })).toBeInTheDocument();
  });

  it("the answer about a project that is gone is not shown as the first one's", async () => {
    respond("client_ask", answer);
    const memory = createAskMemory({ projectId: "p2", question: "What did he agree?" });
    const p = { memory, onOpenAt: vi.fn(), onOpenProject: vi.fn(), onLibrary: vi.fn() };
    const { rerender } = render(<AskV2 projects={PROJECTS} {...p} />);
    press();
    await act(flushAsync);
    expect(screen.getByText(ANSWER)).toBeInTheDocument();
    rerender(<AskV2 projects={PROJECTS.slice(0, 1)} {...p} />);
    expect(screen.queryByText(ANSWER)).toBeNull();
  });
});

describe("the app", () => {
  const rail = (name: string | RegExp) => within(screen.getByRole("navigation", { name: "Main" })).getByRole("button", { name });
  const go = async (name: string | RegExp) => { fireEvent.click(rail(name)); await settle(); };

  async function app() {
    respond("app_status", makeStatus({ platform: "macos" }));
    respond("get_settings", makeSettings());
    const items = [makeItem("a", { title: "Bilal Usmani" }), makeItem("b", { title: "Weekly Zoom" })];
    respond("library_list", items);
    respond("library_refresh", items);
    respond("list_clients", { data: PROJECTS });
    respond("projects_list", { data: [] });
    respond("client_workspace", { data: { client: { id: "p1", name: "Qureshi Textiles", ai_notes: true }, ai: { configured: true, spent_usd: 0, budget_usd: 5, client_spent_usd: 0 }, brief: null, memory: [], notes: [], files: [] } });
    respond("client_rules", { data: [] });
    respond("project_members", null);
    respond("client_ask", answer);
    respond("mic_users", []);
    respond("session_detail", {});
    respond("transcript_detail", makeTranscript({ id: "tr-b" }));
    respond("bin_list", { data: [] });
    respond("ui_flags", { ui_flags: { "ui_v2.shell": true, "ui_v2.library": true, "ui_v2.ask": true, projects_v2: true }, ui_classic: false });
    render(<MainApp />);
    await settle();
    // The first test of the file loads the new design's pages: longer than a second on a busy machine.
    await screen.findByRole("navigation", { name: "Main" }, { timeout: 10_000 });
    await go("Ask");
  }

  it("a source opens and Ask shows the same question and answer after it; New question begins afresh", async () => {
    await app();
    write("What did he agree?");
    fireEvent.click(within(screen.getByRole("main")).getByRole("button", { name: "Ask" }));
    await settle();
    fireEvent.click(screen.getByRole("button", { name: /Weekly Zoom/ }));
    await settle();
    expect(screen.queryByText(ANSWER)).toBeNull();
    await go("Ask");
    expect(question()).toHaveValue("What did he agree?");
    expect(screen.getByText(ANSWER)).toBeInTheDocument();
    expect(callsOf("client_ask")).toHaveLength(1);
    // Another project in the side list: the words stay, the answer goes, as with the page's own list.
    fireEvent.click(screen.getByRole("button", { name: "Kestrel Foods" }));
    await settle();
    expect(question()).toHaveValue("What did he agree?");
    expect(screen.queryByText(ANSWER)).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "New question" }));
    await settle();
    expect(question()).toHaveValue("");
  });

  it("a source that is a document opens the project at its Files", async () => {
    await app();
    write("What did he agree?");
    fireEvent.click(within(screen.getByRole("main")).getByRole("button", { name: "Ask" }));
    await settle();
    fireEvent.click(screen.getByRole("button", { name: /Proforma March\.pdf/ }));
    await settle();
    await waitFor(() => expect(screen.getByRole("tab", { name: /^Files/ })).toHaveAttribute("aria-selected", "true"), { timeout: 10_000 });
    expect(screen.getByRole("heading", { level: 1, name: "Qureshi Textiles" })).toBeInTheDocument();
  });
});
