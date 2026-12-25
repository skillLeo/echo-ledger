// All projects in the redesigned Projects (flag projects_v2, PROJECTS_REDESIGN.md 2): tabs, search, sort and view kept
// for the account, the cards' words and order, the project menu, Shared with me, and the page with no project.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { makeItem } from "../../test/fixtures";
import { callsOf, resetTauriMock, respond } from "../../test/tauri";
import type { ClientFolder, SharedItem } from "../../lib/ipc";
import { resetLanguageForTests, setLanguage } from "../../i18n";
import { setProjectsAccount } from "../shell/kept";
import { AllProjectsV2, SORT_KEY, VIEW_KEY, allProjectsOrder, cardLine, lastActivity } from "./AllProjects";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);
const { openAt } = vi.hoisted(() => ({ openAt: vi.fn() }));
vi.mock("../shell/ProjectMenu", () => ({ useProjectMenu: () => ({ openAt, view: null }) }));

const NOW = new Date(2026, 11, 24, 18, 0);
const today = (hour: number) => new Date(2026, 11, 24, hour, 0).toISOString();
// Ids are ULIDs: their order is when each project was made.
const PROJECTS: ClientFolder[] = [
  { id: "01j0acme00000000000000000a", name: "Acme Holdings", pinned: true, description: "Shipping contracts for the Karachi port" },
  { id: "01j2omar00000000000000000o", name: "Omar Jamaica Client" },
  { id: "01j3invc00000000000000000i", name: "Invoices", parent_id: "01j2omar00000000000000000o", path: [{ id: "01j2omar00000000000000000o", name: "Omar Jamaica Client" }] },
  { id: "01j1zeph00000000000000000z", name: "Zephyr Labs", last_activity_at: today(15), file_count: 2 },
  { id: "01j0bays00000000000000000b", name: "Bayside" },
  { id: "01h0oldc00000000000000000x", name: "Old Client", archived: true },
];
const [ACME, OMAR, INVOICES, ZEPHYR, BAYSIDE] = PROJECTS;
const ITEMS = [
  makeItem("o1", { started_at: today(9), client: { id: OMAR.id, name: OMAR.name } as never }),
  makeItem("i1", { started_at: today(8), client: { id: INVOICES.id, name: INVOICES.name } as never }),
];

beforeEach(() => {
  resetTauriMock();
  localStorage.clear();
  openAt.mockClear();
  vi.useFakeTimers({ toFake: ["Date"] });
  vi.setSystemTime(NOW);
  setProjectsAccount("server|me@example.test|ws");
});
afterEach(() => {
  cleanup();
  vi.useRealTimers();
  setProjectsAccount(null);
  resetLanguageForTests();
});

const show = (over: Partial<Parameters<typeof AllProjectsV2>[0]> = {}) => {
  const props = { projects: PROJECTS, error: null, onRetry: vi.fn(), items: ITEMS, onOpen: vi.fn(), onNew: vi.fn(), onRequest: vi.fn(), onOpenShared: vi.fn(), ...over };
  const view = render(<AllProjectsV2 {...props} />);
  return { ...props, ...view };
};
const names = () => [...document.querySelectorAll(".el-pv2-tile__name")].map((n) => n.textContent);
const flush = () => act(async () => { for (let i = 0; i < 10; i++) await Promise.resolve(); });

describe("All projects (projects_v2)", () => {
  it("is titled Projects with what a project is; New project is the one primary button, Request files beside it", () => {
    const p = show();
    expect(screen.getByRole("heading", { name: "Projects", level: 1 })).toBeInTheDocument();
    expect(screen.getByText("Keep each client's calls, voice notes and files in one place.")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "New project" }));
    expect(p.onNew).toHaveBeenCalledTimes(1);
    fireEvent.click(screen.getByRole("button", { name: "Request files" }));
    expect(p.onRequest).toHaveBeenCalledTimes(1);
    expect(document.querySelectorAll(".el-button--primary")).toHaveLength(1);
  });

  it("tabs Your projects, Archived and Shared with me; a folder stays inside its project, archived ones in their tab", () => {
    show();
    expect(screen.getByRole("tab", { name: /Your projects/ })).toHaveAttribute("aria-selected", "true");
    expect(names()).toEqual(["Acme Holdings", "Zephyr Labs", "Omar Jamaica Client", "Bayside"]);
    fireEvent.click(screen.getByRole("tab", { name: /Archived/ }));
    expect(names()).toEqual(["Old Client"]);
    expect(screen.getByRole("tab", { name: /Shared with me/ })).toBeInTheDocument();
  });

  it("each card: its mark, name, description, recordings, files once counted, its last call, and the pin", () => {
    show();
    expect(cardLine(OMAR, PROJECTS, ITEMS)).toBe("2 recordings · Last call Today");
    expect(cardLine(ZEPHYR, PROJECTS, ITEMS)).toBe("No recordings yet · 2 files");
    expect(cardLine(BAYSIDE, PROJECTS, ITEMS)).toBe("No recordings yet");
    const acme = screen.getByRole("button", { name: /^Acme Holdings/ });
    expect(acme).toHaveTextContent("Shipping contracts for the Karachi port");
    expect(acme).toHaveTextContent(", pinned");
    expect(acme.querySelector(".el-project-icon")).toHaveTextContent("AH");
    expect(screen.getByRole("button", { name: /^Omar Jamaica Client/ })).toHaveTextContent("2 recordings · Last call Today");
  });

  it("sorts by last activity first (pinned always first); Name and Date created are kept for the account", () => {
    const { unmount } = show();
    expect(screen.getByRole("button", { name: "Sort: Last activity" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Sort: Last activity" }));
    fireEvent.click(screen.getByRole("menuitemradio", { name: "Name" }));
    expect(names()).toEqual(["Acme Holdings", "Bayside", "Omar Jamaica Client", "Zephyr Labs"]);
    fireEvent.click(screen.getByRole("button", { name: "Sort: Name" }));
    fireEvent.click(screen.getByRole("menuitemradio", { name: "Date created" }));
    expect(names()).toEqual(["Acme Holdings", "Omar Jamaica Client", "Zephyr Labs", "Bayside"]);
    expect(localStorage.getItem(`${SORT_KEY}:server|me@example.test|ws`)).toBe("created");
    unmount();
    show();
    expect(screen.getByRole("button", { name: "Sort: Date created" })).toBeInTheDocument();
  });

  it("the order and last activity as pure functions: the server's time or the newest recording, folders included", () => {
    expect(lastActivity(OMAR, PROJECTS, ITEMS)).toBe(Date.parse(today(9)));
    expect(lastActivity(ZEPHYR, PROJECTS, ITEMS)).toBe(Date.parse(today(15)));
    expect(lastActivity(BAYSIDE, PROJECTS, ITEMS)).toBeNull();
    const activity = new Map(PROJECTS.map((p) => [p.id, lastActivity(p, PROJECTS, ITEMS)]));
    expect([BAYSIDE, OMAR, ZEPHYR, ACME].sort(allProjectsOrder("activity", activity)).map((p) => p.name)).toEqual(["Acme Holdings", "Zephyr Labs", "Omar Jamaica Client", "Bayside"]);
  });

  it("Grid or List, kept for the account", () => {
    const { unmount } = show();
    expect(document.querySelector(".el-pv2-tiles--grid")).not.toBeNull();
    fireEvent.click(screen.getByRole("radio", { name: "List" }));
    expect(document.querySelector(".el-pv2-tiles--list")).not.toBeNull();
    expect(localStorage.getItem(`${VIEW_KEY}:server|me@example.test|ws`)).toBe("list");
    unmount();
    show();
    expect(screen.getByRole("radio", { name: "List" })).toHaveAttribute("aria-checked", "true");
    expect(document.querySelector(".el-pv2-tiles--list")).not.toBeNull();
  });

  it("search finds names and descriptions, folders too (with where they are); nothing found says so", () => {
    show();
    const search = screen.getByRole("searchbox", { name: "Search projects" });
    fireEvent.change(search, { target: { value: "inv" } });
    expect(names()).toEqual(["Invoices"]);
    expect(screen.getByText("In Omar Jamaica Client")).toBeInTheDocument();
    fireEvent.change(search, { target: { value: "karachi" } });
    expect(names()).toEqual(["Acme Holdings"]);
    fireEvent.change(search, { target: { value: "nothing like it" } });
    expect(screen.getByText("No project matches")).toBeInTheDocument();
  });

  it("a card opens its project; its chevron, a right click and Shift+F10 open the project menu", () => {
    const p = show();
    fireEvent.click(screen.getByRole("button", { name: /^Omar Jamaica Client/ }));
    expect(p.onOpen).toHaveBeenCalledWith(OMAR.id);
    fireEvent.click(screen.getByRole("button", { name: "More for Acme Holdings" }));
    expect(openAt).toHaveBeenLastCalledWith(ACME, expect.objectContaining({ x: expect.any(Number), y: expect.any(Number) }));
    fireEvent.contextMenu(screen.getByRole("button", { name: /^Zephyr Labs/ }), { clientX: 40, clientY: 60 });
    expect(openAt).toHaveBeenLastCalledWith(ZEPHYR, { x: 40, y: 60 });
    fireEvent.keyDown(screen.getByRole("button", { name: /^Bayside/ }), { key: "F10", shiftKey: true });
    expect(openAt).toHaveBeenLastCalledWith(BAYSIDE, expect.anything());
    expect(openAt).toHaveBeenCalledTimes(3);
  });

  it("Shared with me is read when its tab opens: the projects teammates sent, each opening in Shared with me", async () => {
    const sent: SharedItem[] = [
      { id: "sh1", kind: "project", from: { name: "Sara Khan" } as never, note: "Their Q4 calls", title: null, sent_at: today(10), saved_at: null, session: null, client: { id: "c9", name: "Lagos Traders" } },
      { id: "sh2", kind: "session", from: null, note: null, title: "A call", sent_at: today(11), saved_at: null, session: makeItem("s9"), client: null },
    ];
    respond("shared_with_me", { data: sent });
    const p = show();
    expect(callsOf("shared_with_me")).toHaveLength(0);
    fireEvent.click(screen.getByRole("tab", { name: /Shared with me/ }));
    await flush();
    expect(callsOf("shared_with_me")).toHaveLength(1);
    expect(names()).toEqual(["Lagos Traders"]);
    const card = screen.getByRole("button", { name: /^Lagos Traders/ });
    expect(card).toHaveTextContent("From Sara Khan");
    expect(card).toHaveTextContent("Their Q4 calls");
    fireEvent.click(card);
    expect(p.onOpenShared).toHaveBeenCalledWith("sh1");
  });

  it("without a way to open what was shared there is no Shared with me tab", () => {
    show({ onOpenShared: null });
    expect(screen.queryByRole("tab", { name: /Shared with me/ })).toBeNull();
  });

  it("with no project: what a project is and Create your first project, never a dialog by itself; loading shows shapes", () => {
    const p = show({ projects: [] });
    expect(screen.queryByRole("tablist")).toBeNull();
    expect(screen.queryByRole("dialog")).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Create your first project" }));
    expect(p.onNew).toHaveBeenCalledTimes(1);
    cleanup();
    show({ projects: null });
    expect(screen.getByRole("status")).toHaveTextContent("Loading projects");
  });

  it("in Urdu: the page's words are Urdu, the project names their own", async () => {
    await act(async () => { await setLanguage("ur", { root: false }); });
    show();
    expect(screen.getByRole("heading", { name: "پروجیکٹس", level: 1 })).toBeInTheDocument();
    expect(screen.getByText("ہر کلائنٹ کی کالز، وائس نوٹس اور فائلیں ایک جگہ رکھیں۔")).toBeInTheDocument();
    expect(screen.getByRole("tab", { name: /آپ کے پروجیکٹس/ })).toBeInTheDocument();
    expect(screen.getByRole("radio", { name: "گرڈ" })).toBeInTheDocument();
    expect(names()).toContain("Acme Holdings");
  });
});
