// A project's page in the redesigned Projects (flag projects_v2, PROJECTS_REDESIGN.md 3): the header (mark, name that
// renames, line, counts, Record here), Overview first (summary from the brief and memory, Ask box, recent recordings,
// first steps), Settings last (name, line and colour saved; Keep forever and filing rules moved there; Delete), and
// the page without the flag unchanged.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup as cleanupPage, fireEvent, render, screen, within } from "@testing-library/react";
import type { ClientFolder, ClientWorkspace, MemoryLine } from "../../lib/ipc";
import { callsOf, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeEntitlements, makeItem, withFeature } from "../../test/fixtures";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import { WorkspaceV2 } from "../workspace/WorkspaceV2";
import { overviewSummary } from "./ProjectOverview";
import { ProjectSettings, pickableColours } from "./ProjectSettings";
import { ProjectIcon } from "./ProjectIcon";
import { ICON_GROUPS, PROJECT_ICONS } from "../labels/labelIcons";
import { defaultColorToken } from "./looks";
import { COLOR_TOKENS } from "../../lib/projectColours";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

// As a 2.0.0-cd server answers: color_token always (the name's default until one is chosen), and the line.
const PROJECT = { id: "c1", name: "Qureshi Textiles", ai_notes: true, keep_forever: false, color_token: "red", description: "Cotton lawn exports to Rotterdam" };
const PROJECTS: ClientFolder[] = [{ id: "c1", name: "Qureshi Textiles" }];
const line = (id: string, kind: MemoryLine["kind"], text: string, over: Partial<MemoryLine> = {}): MemoryLine =>
  ({ id, kind, text, happened_on: null, pinned: false, source: null, ...over });
const WS: ClientWorkspace = {
  client: { id: "c1", name: "Qureshi Textiles", ai_notes: true },
  ai: { configured: true, spent_usd: 1.2, budget_usd: 5, client_spent_usd: 0.4 },
  brief: { sections: { goal: "Ship 40,000 metres of cotton lawn in March." }, edited: false, status: "ready", error: null, generated_at: null, updated_at: null },
  memory: [
    line("m1", "decision", "40% in advance", { source: { type: "call", id: "bilal", at_ms: 31_000 }, happened_on: "2026-11-14" }),
    line("m2", "question", "Which bank opens the LC?"),
    line("m3", "decision", "Packing done by 21 March", { pinned: true }),
    line("m4", "change", "Delivery moved to the 25th"),
  ],
  notes: [],
  files: [{ id: "f1", name: "Proforma March.pdf", mime: "application/pdf", size_bytes: 120_000, pages: 2, status: "ready", error: null, instructions: false }],
};
const ITEMS = Array.from({ length: 7 }, (_, i) => makeItem(`r${i}`, {
  title: `Call ${i}`, started_at: new Date(Date.UTC(2026, 10, 20 - i, 9)).toISOString(), client: { id: "c1", name: "Qureshi Textiles" } as never,
}));

beforeEach(() => {
  resetTauriMock();
  resetEntitlementsForTests(null);
  respond("library_list", ITEMS);
  respond("client_workspace", { data: WS });
  respond("client_screens", null);
  respond("client_rules", { data: [] });
  respond("search_library", { data: [], next_page: null });
  respond("project_members", null);
  respond("client_update", { data: { ...PROJECTS[0], name: "Qureshi Textiles", color_token: "green", description: "Lawn exports" } });
});

const show = async (over: Record<string, unknown> = {}) => {
  const p = {
    project: PROJECT, projects: PROJECTS, parent: null, folders: [], rules: true, v2: true,
    menu: [{ label: "Rename", onPick: vi.fn() }, { label: "Delete project…", danger: true, onPick: vi.fn() }],
    onShare: vi.fn(), onRequest: vi.fn(), onRename: vi.fn(), onRecordHere: vi.fn(), onDelete: vi.fn(),
    onBack: vi.fn(), onOpenRecording: vi.fn(), onLibrary: vi.fn(), onOpenProject: vi.fn(), onMoveRecordings: vi.fn(), onProjectChanged: vi.fn(),
    ...over,
  };
  render(<WorkspaceV2 {...p} />);
  await act(flushAsync);
  return p;
};
const openTab = async (name: string) => {
  fireEvent.click(screen.getByRole("tab", { name: new RegExp(`^${name}`) }));
  await act(flushAsync);
};

describe("a project's page with projects_v2", () => {
  it("its header: the mark, the name (a click renames), its line and counts, Record here first, Copy for AI in the menu", async () => {
    const p = await show();
    const heading = screen.getByRole("heading", { level: 1, name: "Qureshi Textiles" });
    expect(document.querySelector(".el-pv2-project__head .el-project-icon--lg")).toHaveTextContent("QT");
    fireEvent.click(within(heading).getByRole("button", { name: "Qureshi Textiles" }));
    expect(p.onRename).toHaveBeenCalledTimes(1);
    expect(screen.getByText("Cotton lawn exports to Rotterdam")).toBeInTheDocument();
    expect(screen.getByTestId("project-summary")).toHaveTextContent(/^7 recordings · 1 file · Last call/);
    const record = screen.getByRole("button", { name: "Record here" });
    expect(record).toHaveClass("el-button--primary");
    fireEvent.click(record);
    expect(p.onRecordHere).toHaveBeenCalledTimes(1);
    expect(screen.queryByRole("button", { name: "Copy for AI" })).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Project menu" }));
    expect(screen.getByRole("menuitem", { name: "Copy for AI" })).toBeInTheDocument();
  });

  it("tabs Overview (first, open), Recordings, Files, Ask, Memory & instructions, Members, Settings", async () => {
    await show();
    const tabs = screen.getAllByRole("tab").map((t) => t.textContent?.replace(/\d+$/, ""));
    expect(tabs).toEqual(["Overview", "Recordings", "Files", "Ask", "Memory & instructions", "Members", "Settings"]);
    expect(screen.getByRole("tab", { name: "Overview" })).toHaveAttribute("aria-selected", "true");
  });

  it("Overview: what it is, the open questions and decisions (pinned first) from the brief and memory, with Open at the call", async () => {
    const p = await show();
    const summary = within(screen.getByRole("region", { name: "Summary" }));
    expect(summary.getByText("Ship 40,000 metres of cotton lawn in March.")).toBeInTheDocument();
    expect(summary.getByText("Which bank opens the LC?")).toBeInTheDocument();
    const decisions = summary.getAllByRole("listitem").map((li) => li.textContent);
    expect(decisions.findIndex((d) => d?.startsWith("Packing done"))).toBeLessThan(decisions.findIndex((d) => d?.startsWith("40% in advance")));
    expect(summary.queryByText("Delivery moved to the 25th")).toBeNull();
    fireEvent.click(summary.getByRole("button", { name: "Open the call at 0:31" }));
    expect(p.onOpenRecording).toHaveBeenCalledWith("bilal", 31_000);
  });

  it("the summary is read only while the project's AI runs; off, the Overview has the recent recordings and no summary", async () => {
    expect(overviewSummary({ brief: null, memory: [] })).toBeNull();
    respond("client_workspace", { data: { ...WS, client: { ...WS.client, ai_notes: false } } });
    await show({ project: { ...PROJECT, ai_notes: false }, aiNotesInPlan: true });
    expect(screen.queryByRole("region", { name: "Summary" })).toBeNull();
    expect(screen.getByRole("region", { name: "Recent" })).toBeInTheDocument();
  });

  it("the five newest recordings, View all opens Recordings; the Ask box opens Ask with the question asked", async () => {
    respond("client_ask", { data: { answer: "Meezan Bank.", citations: [] } });
    const p = await show();
    const recent = within(screen.getByRole("region", { name: "Recent" }));
    const rows = recent.getAllByRole("listitem");
    expect(rows).toHaveLength(5);
    expect(rows[0]).toHaveTextContent("Call 0");
    fireEvent.click(recent.getByRole("button", { name: /Call 0/ }));
    expect(p.onOpenRecording).toHaveBeenCalledWith("r0");
    fireEvent.change(screen.getByRole("textbox", { name: "Ask anything about this project" }), { target: { value: "Which bank opens the LC?" } });
    fireEvent.click(screen.getByRole("button", { name: "Ask" }));
    await act(flushAsync);
    expect(screen.getByRole("tab", { name: "Ask" })).toHaveAttribute("aria-selected", "true");
    expect(callsOf("client_ask")[0]).toMatchObject({ id: "c1", question: "Which bank opens the LC?" });
    await openTab("Overview");
    fireEvent.click(within(screen.getByRole("region", { name: "Recent" })).getByRole("button", { name: "View all" }));
    expect(screen.getByRole("tab", { name: /^Recordings/ })).toHaveAttribute("aria-selected", "true");
  });

  it("the Ask box's question is sent once: not again when the plan ends and is back, nor when its tab opens again", async () => {
    respond("client_ask", { data: { answer: "Meezan Bank.", citations: [] } });
    resetEntitlementsForTests(withFeature(makeEntitlements(), "ai_notes"));
    await show();
    fireEvent.change(screen.getByRole("textbox", { name: "Ask anything about this project" }), { target: { value: "Which bank opens the LC?" } });
    fireEvent.click(screen.getByRole("button", { name: "Ask" }));
    await act(flushAsync);
    expect(screen.getByText("Meezan Bank.")).toBeInTheDocument();
    act(() => resetEntitlementsForTests(makeEntitlements()));
    expect(screen.getByTestId("locked-ai_notes")).toBeInTheDocument();
    expect(screen.getByText("Meezan Bank.")).toBeInTheDocument();
    await openTab("Overview");
    expect(screen.queryByRole("textbox", { name: "Ask anything about this project" })).toBeNull();
    await openTab("Ask");
    act(() => resetEntitlementsForTests(withFeature(makeEntitlements(), "ai_notes")));
    await act(flushAsync);
    await openTab("Overview");
    await openTab("Ask");
    expect(screen.getByRole("textbox", { name: "Your question" })).toHaveValue("Which bank opens the LC?");
    expect(screen.getByText("Meezan Bank.")).toBeInTheDocument();
    expect(callsOf("client_ask")).toHaveLength(1);
  });

  it("a project with nothing in it: three first steps (Record here, Request files, Add a filing rule → Settings)", async () => {
    respond("library_list", []);
    respond("client_workspace", { data: { ...WS, files: [], memory: [], brief: null } });
    const p = await show();
    const steps = within(screen.getByRole("region", { name: "Get started" }));
    fireEvent.click(steps.getByRole("button", { name: "Record here" }));
    expect(p.onRecordHere).toHaveBeenCalledTimes(1);
    fireEvent.click(steps.getByRole("button", { name: "Request files" }));
    expect(p.onRequest).toHaveBeenCalledTimes(1);
    fireEvent.click(steps.getByRole("button", { name: "Add a filing rule" }));
    await act(flushAsync);
    expect(screen.getByRole("tab", { name: "Settings" })).toHaveAttribute("aria-selected", "true");
    expect(screen.getByRole("region", { name: "Filing rules" })).toBeInTheDocument();
  });

  it("Keep forever and the filing rules are in Settings, not Recordings", async () => {
    await show();
    await openTab("Recordings");
    expect(screen.queryByRole("checkbox", { name: "Keep this project's recordings forever" })).toBeNull();
    expect(screen.queryByRole("region", { name: "Filing rules" })).toBeNull();
    await openTab("Settings");
    expect(screen.getByRole("switch", { name: "Keep this project's recordings forever" })).toBeInTheDocument();
    expect(screen.getByRole("region", { name: "Filing rules" })).toBeInTheDocument();
  });

  it("Settings saves the name, the line and the colour in one change; an empty name says so; Delete opens the dialog", async () => {
    const p = await show();
    await openTab("Settings");
    expect(within(screen.getByRole("radiogroup", { name: "Colour" })).getAllByRole("radio").map((r) => r.getAttribute("aria-label"))).toEqual(["Red", "Amber", "Green", "Teal", "Blue", "Indigo", "Purple", "Pink"]);
    // Qureshi Textiles' default is red.
    expect(screen.getByRole("radio", { name: "Red" })).toHaveAttribute("aria-checked", "true");
    const save = screen.getByRole("button", { name: "Save changes" });
    expect(save).toBeDisabled();
    fireEvent.change(screen.getByRole("textbox", { name: "Name" }), { target: { value: "  " } });
    fireEvent.click(save);
    expect(screen.getByText("Give the project a name.")).toBeInTheDocument();
    expect(callsOf("client_update")).toHaveLength(0);
    fireEvent.change(screen.getByRole("textbox", { name: "Name" }), { target: { value: "Qureshi Textiles" } });
    fireEvent.change(screen.getByRole("textbox", { name: "What is this project?" }), { target: { value: " Lawn exports " } });
    fireEvent.click(screen.getByRole("radio", { name: "Green" }));
    fireEvent.click(screen.getByRole("button", { name: "Save changes" }));
    await act(flushAsync);
    expect(callsOf("client_update")[0]).toEqual({ id: "c1", patch: { description: "Lawn exports", color_token: "green" } });
    expect(p.onProjectChanged).toHaveBeenCalledWith(expect.objectContaining({ id: "c1", color_token: "green", description: "Lawn exports" }));
    fireEvent.click(screen.getByRole("button", { name: "Delete project…" }));
    expect(p.onDelete).toHaveBeenCalledTimes(1);
  });

  it("Settings › Delete says first, and not in grey, what is deleted for good; then that the recordings stay", async () => {
    await show();
    await openTab("Settings");
    const part = screen.getByRole("region", { name: "Delete" });
    const [lost, stays] = part.querySelectorAll("p");
    expect(lost).toHaveTextContent("Its files, brief, notes, memory, contacts, custom words and filing rules are deleted for good, and its share links stop working. Teammates you sent it to can't open it or its recordings any more. It can't be undone.");
    expect(lost.className).toBe("");
    expect(stays).toHaveTextContent("Its recordings stay in your Library, without a project.");
    expect(part).not.toHaveTextContent(/nothing is lost|Inbox/);
  });

  it("Settings offers its 30 icons and No icon (its initials); the icon is sent with the change and drawn in the mark", async () => {
    await show();
    await openTab("Settings");
    const icons = within(screen.getByRole("radiogroup", { name: "Icon" })).getAllByRole("radio");
    expect(icons).toHaveLength(31);
    expect(icons[0]).toHaveAccessibleName("No icon");
    expect(icons[0]).toHaveAttribute("aria-checked", "true");
    // In the contract's order, each named by its first English word, without the label picker's groups.
    const words = new Map(ICON_GROUPS.flatMap((g) => g.icons).map((i) => [i.name, i.en[0]]));
    expect(icons.slice(1).map((r) => r.getAttribute("aria-label"))).toEqual(PROJECT_ICONS.map((n) => words.get(n)));
    expect(screen.queryByRole("heading", { name: "Status" })).toBeNull();
    fireEvent.click(icons[1]);
    expect(document.querySelector(".el-pv2-settings__looks .el-project-icon svg")).not.toBeNull();
    expect(document.querySelector(".el-pv2-settings__looks .el-project-icon__letters")).toBeNull();
    respond("client_update", { data: { ...PROJECT, icon: "briefcase" } });
    fireEvent.click(screen.getByRole("button", { name: "Save changes" }));
    await act(flushAsync);
    expect(callsOf("client_update").at(-1)).toEqual({ id: "c1", patch: { icon: "briefcase" } });
  });

  it("a project's mark draws one of its 30 icons in place of its initials, and its initials for any other name", () => {
    const mark = (icon: string | null) => {
      const { container, unmount } = render(<ProjectIcon project={{ name: "Qureshi Textiles", color_token: "teal", icon }} size="md" />);
      const shown = { glyph: !!container.querySelector(".el-project-icon svg"), letters: container.querySelector(".el-project-icon__letters")?.textContent ?? null };
      unmount();
      return shown;
    };
    expect(mark("briefcase")).toEqual({ glyph: true, letters: null });
    expect(mark(null)).toEqual({ glyph: false, letters: "QT" });
    // A label's icon that isn't among the projects' 30, or a name this app doesn't know: the initials.
    expect(mark("flame")).toEqual({ glyph: false, letters: "QT" });
    expect(mark("not-an-icon")).toEqual({ glyph: false, letters: "QT" });
  });

  it("Archive is in the menu and in Settings; an archived project says Unarchive", async () => {
    const onArchive = vi.fn();
    await show({ onArchive });
    fireEvent.click(screen.getByRole("button", { name: "Project menu" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Archive" }));
    expect(onArchive).toHaveBeenCalledTimes(1);
    await openTab("Settings");
    fireEvent.click(within(screen.getByRole("region", { name: "Archive" })).getByRole("button", { name: "Archive" }));
    expect(onArchive).toHaveBeenCalledTimes(2);
    cleanupPage();
    await show({ onArchive, archived: true });
    await openTab("Settings");
    expect(within(screen.getByRole("region", { name: "Unarchive" })).getByRole("button", { name: "Unarchive" })).toBeInTheDocument();
  });

  it("all 8 colours are offered and drawn as stored, indigo and purple too, with the labels' shades", () => {
    expect(pickableColours().map((c) => c.value).sort()).toEqual([...COLOR_TOKENS].sort());
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
    for (const c of COLOR_TOKENS) {
      expect(css, c).toContain(`.el-project-icon--${c} { background: var(--el-role-label-${c}-fill); color: var(--el-role-label-${c}-text); }`);
    }
    render(<ProjectIcon project={{ name: "Acme Holdings", color_token: "purple" }} size="md" />);
    expect(document.querySelector(".el-project-icon")).toHaveClass("el-project-icon--purple");
  });

  it("without the flag the page is as before: Recordings first, Copy for AI a button, no Overview, Settings or Record here", async () => {
    await show({ v2: false });
    expect(screen.getAllByRole("tab")[0]).toHaveTextContent(/^Recordings/);
    expect(screen.queryByRole("tab", { name: "Overview" })).toBeNull();
    expect(screen.queryByRole("tab", { name: "Settings" })).toBeNull();
    expect(screen.queryByRole("button", { name: "Record here" })).toBeNull();
    expect(screen.getByRole("button", { name: "Copy for AI" })).toBeInTheDocument();
    expect(document.querySelector(".el-project-icon")).toBeNull();
  });
});

describe("a project's Settings on today's server (before 2.0.0-cd)", () => {
  // Today's server keeps neither the colour nor the line: it drops both without a word and answers without them.
  const OLD = { id: "c1", name: "Qureshi Textiles", ai_notes: true };
  const settings = (project: Record<string, unknown>, onProjectChanged = vi.fn(), say = vi.fn()) => {
    const view = render(<ProjectSettings project={project as never} onProjectChanged={onProjectChanged} say={say} />);
    return { ...view, onProjectChanged, say, rerenderWith: (next: Record<string, unknown>) => view.rerender(<ProjectSettings project={next as never} onProjectChanged={onProjectChanged} say={say} />) };
  };

  it("offers neither the colour, the line nor the icon; a rename sends the name only and shows what the server answered", async () => {
    respond("client_update", { data: { id: "c1", name: "Acme", ai_notes: true } });
    const p = settings(OLD);
    expect(screen.queryByRole("radiogroup", { name: "Colour" })).toBeNull();
    expect(screen.queryByRole("textbox", { name: "What is this project?" })).toBeNull();
    expect(screen.queryByRole("radiogroup", { name: "Icon" })).toBeNull();
    fireEvent.change(screen.getByRole("textbox", { name: "Name" }), { target: { value: "Acme" } });
    fireEvent.click(screen.getByRole("button", { name: "Save changes" }));
    await act(flushAsync);
    expect(callsOf("client_update")).toEqual([{ id: "c1", patch: { name: "Acme" } }]);
    expect(p.onProjectChanged).toHaveBeenLastCalledWith({ id: "c1", name: "Acme", ai_notes: true });
    expect(p.say).toHaveBeenLastCalledWith("Saved");
    // The page passes the renamed project back: the mark takes the new name's colour and nothing is left to save.
    p.rerenderWith({ ...OLD, name: "Acme" });
    expect(document.querySelector(".el-pv2-settings__looks .el-project-icon")).toHaveClass(`el-project-icon--${defaultColorToken("Acme")}`);
    expect(screen.getByRole("button", { name: "Save changes" })).toBeDisabled();
  });

  it("with the colour offered, a rename elsewhere moves a colour never chosen with it: Save stays off and sends no colour", async () => {
    // A 2.0.0-cd answer for a project with no colour chosen: the name's default.
    const p = settings({ ...OLD, color_token: defaultColorToken("Qureshi Textiles") });
    expect(screen.getByRole("radio", { name: "Red" })).toHaveAttribute("aria-checked", "true");
    p.rerenderWith({ ...OLD, name: "Acme", color_token: defaultColorToken("Acme") });
    expect(screen.getByRole("radio", { name: titleCase(defaultColorToken("Acme")) })).toHaveAttribute("aria-checked", "true");
    expect(screen.getByRole("button", { name: "Save changes" })).toBeDisabled();
  });

  it("a colour or line the server answers without is not said as saved", async () => {
    respond("client_update", { data: { id: "c1", name: "Qureshi Textiles", ai_notes: true } });
    const p = settings({ ...OLD, color_token: "red", description: null });
    fireEvent.click(screen.getByRole("radio", { name: "Green" }));
    fireEvent.click(screen.getByRole("button", { name: "Save changes" }));
    await act(flushAsync);
    expect(callsOf("client_update")).toEqual([{ id: "c1", patch: { color_token: "green" } }]);
    expect(p.onProjectChanged).toHaveBeenLastCalledWith({ id: "c1", name: "Qureshi Textiles", ai_notes: true });
    expect(p.say).not.toHaveBeenCalled();
    expect(screen.getByText("This server didn't keep the colour or the line. Ask the person who runs it to update.")).toBeInTheDocument();
  });
});

describe("a project's page with the other launch flags on too", () => {
  const glyph = ICON_GROUPS[0].icons[0].name;
  const labelled = () => respond("library_list", [makeItem("r1", {
    title: "Call 1", started_at: new Date(Date.UTC(2026, 10, 20, 9)).toISOString(), client: { id: "c1", name: "Qureshi Textiles" } as never,
    labels: ["Urgent"], label_colors: { Urgent: "#e5484d" },
  })]);

  it("labels_v2: its rows draw labels as the Library's chips, with the label's icon; without it dots, and no labels asked for", async () => {
    labelled();
    respond("lists_get", [{ key: "urgent", name: "Urgent", color: "#e5484d", position: 0, count: 1, icon: glyph }]);
    await show({ labelsV2: true });
    const recent = screen.getByRole("region", { name: "Recent" });
    const chip = recent.querySelector(".el-rec__label--chip")!;
    expect(chip).toHaveTextContent("Urgent");
    expect(chip.querySelector(".el-label-icon svg")).not.toBeNull();
    await openTab("Recordings");
    expect(document.querySelector(".el-rec__label--chip .el-label-icon svg")).not.toBeNull();
    cleanupPage();
    resetTauriMock();
    labelled();
    respond("client_workspace", { data: WS });
    await show();
    expect(screen.getByRole("region", { name: "Recent" }).querySelector(".el-rec__label--chip")).toBeNull();
    expect(screen.getByRole("region", { name: "Recent" }).querySelector(".el-rec__label")).not.toBeNull();
    expect(callsOf("lists_get")).toHaveLength(0);
  });

  it("request_messages: the Submissions tab has its count before it's opened, so the row of tabs stays put", async () => {
    respond("request_submissions", { data: [{ id: "s1" }, { id: "s2" }], next_cursor: null });
    await show({ submissions: true });
    const tab = screen.getByRole("tab", { name: /^Submissions/ });
    expect(tab).toHaveAttribute("aria-selected", "false");
    expect(tab.querySelector(".el-tab__count")).toHaveTextContent("2");
    expect(callsOf("request_submissions")[0]).toMatchObject({ clientId: "c1" });
  });

  it("is as wide as All projects, and its breadcrumb is the way back (no back button above it)", async () => {
    const p = await show({ onProjects: vi.fn() });
    const page = document.querySelector('[data-v2="workspace"]')!;
    expect(page).toHaveClass("el-page");
    expect(page).not.toHaveClass("el-page--narrow");
    expect(page.querySelector(".el-page__back")).toBeNull();
    fireEvent.click(within(screen.getByRole("navigation", { name: "Where this project is" })).getByRole("button", { name: "Projects" }));
    expect(p.onProjects).toHaveBeenCalledTimes(1);
    cleanupPage();
    await show({ v2: false, onProjects: vi.fn() });
    expect(document.querySelector('[data-v2="workspace"]')).toHaveClass("el-page--narrow");
    expect(document.querySelector(".el-page__back")).not.toBeNull();
  });

  it("its menu has an icon on every item, as the row menu does; the page before projects_v2 keeps its menu without", async () => {
    const icon = () => <svg data-testid="rename-glyph" />;
    await show({ onArchive: vi.fn(), menu: [{ label: "Rename", icon, onPick: vi.fn() }] });
    fireEvent.click(screen.getByRole("button", { name: "Project menu" }));
    for (const name of ["Copy for AI", "Archive", "Rename"]) expect(screen.getByRole("menuitem", { name }).querySelector("svg"), name).not.toBeNull();
    cleanupPage();
    await show({ v2: false, menu: [{ label: "Rename", icon, onPick: vi.fn() }] });
    fireEvent.click(screen.getByRole("button", { name: "Project menu" }));
    expect(screen.getByRole("menuitem", { name: "Rename" }).querySelector("svg")).toBeNull();
  });
});

const titleCase = (word: string) => word[0].toUpperCase() + word.slice(1);

