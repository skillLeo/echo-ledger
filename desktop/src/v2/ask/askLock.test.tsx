// A plan without Ask (`ai_notes`) says so before anything is typed, with the way to the plans, and sends no question.
// What was written or answered before stays; when the plan gets Ask the page opens by itself, and while the plan is not
// known nothing is locked.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, renderHook, screen, within } from "@testing-library/react";
import MainApp from "../../views/main/MainApp";
import { callsOf, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeEntitlements, makeItem, makeSettings, makeStatus, sampleEntitlements, withFeature } from "../../test/fixtures";
import { closeUpgradeSheet, refreshEntitlements, resetEntitlementsForTests, useUpgradeSheet } from "../../lib/entitlements";
import { AskV2 } from "./AskV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const PROJECTS = [{ id: "c1", name: "Qureshi Textiles" }, { id: "c2", name: "Kestrel Foods" }];
const ANSWER = "He agreed to pay 5,000.";
const SOURCE = { type: "call", session_id: "b", title: "Weekly Zoom", at_ms: 64_000 };
const FREE = makeEntitlements();
const WITH_ASK = withFeature(FREE, "ai_notes");

const props = () => ({ onOpenAt: vi.fn(), onOpenProject: vi.fn(), onLibrary: vi.fn() });
const plan = (e: Parameters<typeof resetEntitlementsForTests>[0]) => act(() => resetEntitlementsForTests(e));
const lock = () => screen.queryByTestId("locked-ai_notes");
const question = () => screen.getByRole<HTMLTextAreaElement>("textbox", { name: "Your question" });
const write = (value: string) => fireEvent.change(question(), { target: { value } });
const askButton = () => screen.queryByRole("button", { name: "Ask" });
const settle = async () => {
  await act(flushAsync);
  await act(flushAsync);
};

beforeEach(() => {
  resetTauriMock();
  closeUpgradeSheet();
  resetEntitlementsForTests(FREE);
});

describe("Ask on a plan without it", () => {
  it("says so before anything is typed: no question, no Ask, and the tag opens the plans at Ask", async () => {
    const sheet = renderHook(() => useUpgradeSheet());
    render(<AskV2 projects={PROJECTS} {...props()} />);
    await act(flushAsync);
    expect(screen.getByRole("heading", { level: 1, name: "Ask" })).toBeInTheDocument();
    expect(lock()).toHaveTextContent("Ask: answers about your projects, from their recordings and files");
    expect(screen.getByRole("status")).toHaveTextContent("Not in your plan");
    expect(screen.queryByRole("textbox")).toBeNull();
    expect(askButton()).toBeNull();
    expect(screen.queryByRole("region", { name: "Ask your recordings" })).toBeNull();
    fireEvent.click(within(lock()!).getByRole("button", { name: "Call notes, memory and Ask, in Business" }));
    expect(sheet.result.current?.feature).toBe("ai_notes");
  });

  it("Pro says it too, Business has Ask", () => {
    resetEntitlementsForTests(sampleEntitlements("pro"));
    render(<AskV2 projects={PROJECTS} {...props()} />);
    expect(within(lock()!).getByRole("button")).toHaveTextContent("Business");
    plan(sampleEntitlements("business"));
    expect(lock()).toBeNull();
    expect(askButton()).toBeInTheDocument();
  });

  it("without a project it says the plan first, not to fill a project", () => {
    render(<AskV2 projects={[]} {...props()} />);
    expect(lock()).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Open Library" })).toBeNull();
    plan(WITH_ASK);
    expect(screen.getByRole("button", { name: "Open Library" })).toBeInTheDocument();
  });

  it("inside a project it speaks of this project, and a question handed over is not sent", async () => {
    respond("client_ask", { data: { answer: ANSWER, citations: [] } });
    render(<AskV2 projects={PROJECTS.slice(0, 1)} embedded askNow initialQuestion="What did he agree?" {...props()} />);
    await act(flushAsync);
    expect(lock()).toHaveTextContent("Ask: answers about this project, from its recordings and files");
    expect(question()).toHaveValue("What did he agree?");
    fireEvent.keyDown(question(), { key: "Enter", ctrlKey: true });
    await act(flushAsync);
    expect(callsOf("client_ask")).toEqual([]);
  });

  it("the server without AI is not mentioned: it would not help this plan", async () => {
    respond("client_workspace", { data: { ai: { configured: false } } });
    render(<AskV2 projects={PROJECTS} {...props()} />);
    await act(flushAsync);
    expect(screen.queryByTestId("ask-no-ai")).toBeNull();
    plan(WITH_ASK);
    expect(screen.getByTestId("ask-no-ai")).toBeInTheDocument();
  });
});

describe("the plan changes while Ask is open", () => {
  it("a typed question stays to be read when the plan ends, and is the question again when it is back", async () => {
    respond("client_ask", { data: { answer: ANSWER, citations: [] } });
    resetEntitlementsForTests(WITH_ASK);
    render(<AskV2 projects={PROJECTS} {...props()} />);
    write("What did he agree?");
    plan(FREE);
    expect(lock()).toBeInTheDocument();
    expect(question()).toHaveValue("What did he agree?");
    expect(question()).toHaveAttribute("readonly");
    expect(askButton()).toBeNull();
    plan(WITH_ASK);
    expect(lock()).toBeNull();
    expect(question()).toHaveValue("What did he agree?");
    expect(question()).not.toHaveAttribute("readonly");
    expect(question(), "nothing else had the cursor").toHaveFocus();
    fireEvent.click(askButton()!);
    await act(flushAsync);
    expect(callsOf("client_ask")).toEqual([{ id: "c1", question: "What did he agree?", language: "en" }]);
    expect(screen.getByText(ANSWER)).toBeInTheDocument();
  });

  it("a lock that comes while someone types leaves the cursor in the same field, which takes no more letters", () => {
    resetEntitlementsForTests(WITH_ASK);
    render(<AskV2 projects={PROJECTS} {...props()} />);
    const field = question();
    expect(field).toHaveFocus();
    write("What did he agree o");
    plan(FREE);
    expect(question(), "the same field, not another one in its place").toBe(field);
    expect(field).toHaveFocus();
    expect(field).toHaveAttribute("readonly");
    plan(WITH_ASK);
    expect(question()).toBe(field);
    expect(field).toHaveFocus();
    expect(field).not.toHaveAttribute("readonly");
  });

  it("with nothing typed yet the field stays only as long as the cursor is in it", () => {
    resetEntitlementsForTests(WITH_ASK);
    render(<AskV2 projects={PROJECTS} {...props()} />);
    const field = question();
    plan(FREE);
    expect(lock()).toBeInTheDocument();
    expect(question()).toBe(field);
    expect(field).toHaveFocus();
    act(() => field.blur());
    expect(screen.queryByRole("textbox")).toBeNull();
  });

  it("the cursor stays where the person has it when the plan brings Ask", () => {
    render(<><input aria-label="Transaction ID" /><AskV2 projects={PROJECTS} {...props()} /></>);
    const elsewhere = screen.getByRole("textbox", { name: "Transaction ID" });
    act(() => elsewhere.focus());
    plan(WITH_ASK);
    expect(question()).toBeInTheDocument();
    expect(elsewhere).toHaveFocus();
  });

  it("an answer stays with its sources, also one that comes after the plan ended", async () => {
    let come: (v: unknown) => void = () => undefined;
    respondWith("client_ask", () => new Promise((r) => (come = r)));
    resetEntitlementsForTests(WITH_ASK);
    const p = props();
    render(<AskV2 projects={PROJECTS} {...p} />);
    write("What did he agree?");
    fireEvent.click(askButton()!);
    plan(FREE);
    await act(async () => come({ data: { answer: ANSWER, citations: [SOURCE] } }));
    expect(lock()).toBeInTheDocument();
    expect(screen.getByText(ANSWER)).toBeInTheDocument();
    expect(screen.getByText("Project: Qureshi Textiles"), "the project's choice is away").toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Copy answer" })).toBeInTheDocument();
    fireEvent.click(within(screen.getByRole("list", { name: "From" })).getByRole("button", { name: "Weekly Zoom" }));
    expect(p.onOpenAt).toHaveBeenCalledWith("b", 64_000);
  });

  it("a failed answer offers no Ask again while the plan leaves it out", async () => {
    fail("client_ask", "Server returned 502: Bad gateway");
    resetEntitlementsForTests(WITH_ASK);
    render(<AskV2 projects={PROJECTS} {...props()} />);
    write("What did he agree?");
    fireEvent.click(askButton()!);
    await act(flushAsync);
    expect(screen.getByRole("alert")).toBeInTheDocument();
    plan(FREE);
    expect(screen.queryByRole("alert")).toBeNull();
    expect(askButton()).toBeNull();
  });
});

describe("the plan is not known", () => {
  it.each([["not read yet", undefined], ["an older server", null]] as const)("%s: nothing is locked", (_name, unknown) => {
    resetEntitlementsForTests(unknown);
    render(<AskV2 projects={PROJECTS} {...props()} />);
    expect(lock()).toBeNull();
    expect(screen.queryByText("Not in your plan")).toBeNull();
    expect(question()).toHaveFocus();
    expect(askButton()).toBeInTheDocument();
  });

  it("offline at the start nothing is locked, and offline later the last answer stays", async () => {
    fail("entitlements_get", "You're offline. Check your internet connection and try again.");
    resetEntitlementsForTests();
    render(<AskV2 projects={PROJECTS} {...props()} />);
    await act(() => refreshEntitlements());
    expect(lock()).toBeNull();
    plan(WITH_ASK);
    await act(() => refreshEntitlements());
    expect(lock()).toBeNull();
  });
});

describe("the app", () => {
  async function app(e = FREE) {
    resetEntitlementsForTests(e);
    Object.defineProperty(window, "innerWidth", { value: 1440, configurable: true, writable: true });
    localStorage.clear();
    const items = [makeItem("a", { title: "Bilal Usmani" })];
    respond("app_status", makeStatus({ platform: "macos" }));
    respond("get_settings", makeSettings());
    respond("library_list", items);
    respond("library_refresh", items);
    respond("list_clients", { data: PROJECTS });
    respond("projects_list", { data: [] });
    respond("mic_users", []);
    respond("session_detail", {});
    respond("bin_list", { data: [] });
    respond("search_library", { data: [], next_page: null });
    respond("entitlements_get", e);
    respond("ui_flags", { ui_flags: { "ui_v2.shell": true, "ui_v2.library": true, "ui_v2.ask": true }, ui_classic: false });
    render(<MainApp />);
    await settle();
    // The first test of the file loads the new design's pages: longer than a second on a busy machine.
    await screen.findByRole("navigation", { name: "Main" }, { timeout: 10_000 });
  }

  /** The window comes to the front, and the server's answer is this one now. */
  const back = async (e: typeof FREE) => {
    respond("entitlements_get", e);
    fireEvent(window, new Event("focus"));
    await settle();
  };
  const searchAsk = async (words: string) => {
    fireEvent.keyDown(window, { key: "k", metaKey: true });
    await settle();
    fireEvent.change(screen.getByRole("combobox"), { target: { value: words } });
    const row = screen.getByRole("option", { name: `Ask about “${words}”` });
    const tag = row.querySelector(".plan-badge")?.textContent ?? null;
    fireEvent.mouseDown(row);
    await settle();
    await settle();
    return tag;
  };

  it("the answer kept when the plan ended stays, whatever is pressed: a project, New question, Ask again, the search", async () => {
    await app(WITH_ASK);
    respond("client_ask", { data: { answer: ANSWER, citations: [] } });
    const rail = () => within(screen.getByRole("navigation", { name: "Main" })).getByRole("button", { name: "Ask" });
    fireEvent.click(rail());
    await settle();
    write("What did he agree?");
    fireEvent.click(within(screen.getByRole("main")).getByRole("button", { name: "Ask" }));
    await settle();
    expect(screen.getByText(ANSWER)).toBeInTheDocument();
    await back(FREE);
    const kept = (after: string) => {
      expect(lock(), after).toBeInTheDocument();
      expect(screen.getByText(ANSWER), after).toBeInTheDocument();
      expect(question(), after).toHaveValue("What did he agree?");
      expect(screen.getByText("Project: Qureshi Textiles"), after).toBeInTheDocument();
    };
    kept("the plan ended");
    fireEvent.click(screen.getByRole("button", { name: "Kestrel Foods" }));
    await settle();
    kept("a project of the side list");
    fireEvent.click(screen.getByRole("button", { name: "New question" }));
    await settle();
    kept("New question");
    fireEvent.click(rail());
    await settle();
    kept("Ask pressed again");
    expect(await searchAsk("what about delivery")).toBe("Business");
    kept("the search");
    await back(WITH_ASK);
    fireEvent.click(screen.getByRole("button", { name: "New question" }));
    await settle();
    expect(question()).toHaveValue("");
    expect(screen.queryByText(ANSWER)).toBeNull();
    expect(callsOf("client_ask")).toHaveLength(1);
  });

  it("a question from the search waits under the lock, and Ask opens with it once the window comes back with the plan", async () => {
    await app();
    await searchAsk("what did bilal agree");
    expect(lock()).toBeInTheDocument();
    expect(question()).toHaveValue("what did bilal agree");
    expect(question()).toHaveAttribute("readonly");
    // A project of the side list comes to the same page, with the question.
    fireEvent.click(screen.getByRole("button", { name: "Kestrel Foods" }));
    await settle();
    expect(lock()).toBeInTheDocument();
    expect(question()).toHaveValue("what did bilal agree");
    fireEvent.click(screen.getByRole("button", { name: "New question" }));
    await settle();
    expect(question(), "it cannot be asked yet, so it is not dropped").toHaveValue("what did bilal agree");
    await back(WITH_ASK);
    expect(lock()).toBeNull();
    expect(question()).toHaveValue("what did bilal agree");
    expect(screen.getByRole("combobox", { name: /Ask about/ })).toHaveAccessibleName("Ask about Kestrel Foods");
    expect(question()).not.toHaveAttribute("readonly");
    fireEvent.click(screen.getByRole("button", { name: "New question" }));
    await settle();
    expect(question()).toHaveValue("");
  });
});
