// Desktop Urdu, D-261: the Projects page's name dialogs as the new design shows them (New project, New folder in a
// project, Rename: their titles, buttons and words), the project menu it hands a project's page, and the notices after
// adding, renaming, moving and deleting, in the window's language. A project's or a recording's name is its own, in its
// own isolate. The classic Projects page keeps its English in every window, and English is unchanged.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { useState } from "react";
import type { ClientFolder, ClientWorkspace, LibraryItem } from "../../lib/ipc";
import { callsOf, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { anyTarget, makeItem } from "../../test/fixtures";
import { FSI, PDI, resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import { setPeopleNames } from "../../lib/placeNames";
import { deletedText, ProjectsView, type ProjectPageContext, type ProjectsListContext } from "../../views/main/ProjectsView";
import { movedText } from "../../views/main/ProjectDialogs";
import { NameDialogV2 } from "./ProjectsListV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const iso = (value: string | number) => `${FSI}${value}${PDI}`;
const urdu = () => act(() => setLanguage("ur", { root: false }));
/** Latin letters but the names kept as they are: what an Urdu line of the app's own words must not have. */
const latinIn = (words: string, kept: readonly string[] = []) =>
  /[A-Za-z]/.test(kept.reduce((rest, name) => rest.split(name).join(""), stripIsolates(words)));

const PROJECTS: ClientFolder[] = [
  { id: "c1", name: "Acme Holdings", session_count: 2, ai_notes: true, parent_id: null, path: [], children_count: 1, nested_session_count: 3 },
  { id: "c3", name: "Invoices", session_count: 1, ai_notes: true, parent_id: "c1", path: [{ id: "c1", name: "Acme Holdings" }], children_count: 0, nested_session_count: 1 },
  { id: "c2", name: "Zed Logistics", session_count: 0, ai_notes: true, parent_id: null, path: [], children_count: 0, nested_session_count: 0 },
];
const NAMES = ["Acme Holdings", "Invoices", "Zed Logistics"];
/** What is lost with a project, by the names its page gives the parts. */
const LOST = "Its files, brief, notes, memory, contacts, custom words and filing rules are deleted for good, and its share links stop working. Teammates you sent it to can't open it or its recordings any more. It can't be undone.";
const LOST_PEOPLE = "Its documents, rules, agreements, contacts, custom words and everything remembered about it are deleted for good, and its share links stop working. Teammates you sent it to can't open it or its recordings any more. It can't be undone.";
const RECORDINGS: LibraryItem[] = [
  makeItem("s1", { title: "Kick-off", client: { id: "c1", name: "Acme Holdings" }, started_at: "2026-09-30T10:00:00Z" }),
  makeItem("s2", { title: "Budget review", client: { id: "c1", name: "Acme Holdings" }, started_at: "2026-09-28T10:00:00Z" }),
];
const WORKSPACE = (id: string): ClientWorkspace => ({
  client: { id, name: PROJECTS.find((p) => p.id === id)?.name ?? "", ai_notes: true },
  ai: { configured: true, spent_usd: 0, budget_usd: 5, client_spent_usd: 0 },
  brief: null, memory: [], notes: [], files: [],
});

const notify = vi.fn();
let page: ProjectPageContext | null = null;
/** The new design's list and project page, as far as this page's dialogs need them: New project, and the menu. */
const renderList = (ctx: ProjectsListContext) => <button type="button" data-testid="list-new" onClick={ctx.onNew}>+</button>;
const renderPage = (ctx: ProjectPageContext) => {
  page = ctx;
  return (
    <div>
      <h1>{ctx.project.name}</h1>
      <ul aria-label="project-menu">{ctx.menu.map((m) => <li key={m.label}><button type="button" onClick={m.onPick}>{m.label}</button></li>)}</ul>
    </div>
  );
};

/** The Projects page with MainApp's state for it; `v2` gives it the new design's list, page and name dialog (ui_v2.ask). */
function Harness({ initial, v2 }: { initial: string | null; v2: boolean }) {
  const [projects, setProjects] = useState<ClientFolder[] | null>(PROJECTS);
  const [projectId, setProjectId] = useState<string | null>(initial);
  const [expanded, setExpanded] = useState<Set<string>>(new Set());
  return (
    <ProjectsView notify={notify} onOpenRecording={() => undefined} onReload={async () => undefined} projects={projects}
      onChanged={(change) => setProjects((l) => change(l ?? []))} projectId={projectId} onOpenProject={setProjectId}
      expanded={expanded} onToggle={(id) => setExpanded((s) => new Set(s.has(id) ? [...s].filter((x) => x !== id) : [...s, id]))}
      renderList={v2 ? renderList : null} renderPage={v2 ? renderPage : null} renderNameDialog={v2 ? (props) => <NameDialogV2 {...props} /> : null} />
  );
}

async function open({ project = null as string | null, v2 = true } = {}) {
  respond("library_list", RECORDINGS);
  respondWith("client_workspace", ({ id }) => ({ data: WORKSPACE(String(id)) }));
  render(<Harness initial={project} v2={v2} />);
  await act(flushAsync);
  await act(flushAsync);
}
/** The new design's project menu, item by item as shown. */
const menuWords = () => within(screen.getByRole("list", { name: "project-menu" })).getAllByRole("button").map((b) => b.textContent ?? "");
const pick = (item: string) => fireEvent.click(within(screen.getByRole("list", { name: "project-menu" })).getByRole("button", { name: item }));
const title = (dialog: HTMLElement) => dialog.querySelector("h2")?.textContent ?? "";
const typeName = (dialog: HTMLElement, value: string) => fireEvent.change(within(dialog).getByRole("textbox"), { target: { value } });

beforeEach(() => {
  resetTauriMock();
  resetLanguageForTests();
  notify.mockClear();
  page = null;
});
afterEach(async () => {
  await act(flushAsync);
  resetLanguageForTests();
  setPeopleNames(false);
});

describe("the new design's name dialogs and notices, in Urdu", () => {
  it("New project: its title, words and button in Urdu; the notice keeps the project's name", async () => {
    respond("client_create", { data: { id: "c9", name: "Nova", parent_id: null } });
    await urdu();
    await open();
    fireEvent.click(screen.getByTestId("list-new"));
    const dialog = screen.getByRole("dialog");
    expect(title(dialog)).toBe("نیا پروجیکٹ");
    expect(dialog).toHaveTextContent("پروجیکٹ اپنی کالز، فائلیں، بریف اور نوٹس ایک ساتھ رکھتا ہے، اور “پوچھیں” ان سب سے جواب دیتا ہے۔");
    expect(within(dialog).getByRole("button", { name: "پروجیکٹ شامل کریں" })).toBeDisabled();
    expect(latinIn(dialog.textContent ?? "")).toBe(false);
    typeName(dialog, " Nova ");
    fireEvent.click(within(dialog).getByRole("button", { name: "پروجیکٹ شامل کریں" }));
    await waitFor(() => expect(callsOf("client_create")).toEqual([{ name: "Nova", color: null, avatar: null, parentId: null }]));
    await waitFor(() => expect(notify).toHaveBeenCalledWith(`${iso("Nova")} کو شامل کر لیا گیا`, false, { kind: "project", id: "c9" }));
  });

  it("the project menu in Urdu, and New folder in a project: named after it, its notice naming both", async () => {
    respond("client_create", { data: { id: "c7", name: "Contracts", parent_id: "c1" } });
    await urdu();
    await open({ project: "c1" });
    expect(menuWords()).toEqual(["اندر نیا فولڈر", "نام بدلیں", "منتقل کریں…", "شیئر لنک…", "ساتھی کو بھیجیں…", "پروجیکٹ حذف کریں…"]);
    pick("اندر نیا فولڈر");
    const dialog = screen.getByRole("dialog");
    expect(title(dialog)).toBe(`${iso("Acme Holdings")} میں نیا فولڈر`);
    expect(dialog).toHaveTextContent("فولڈر پروجیکٹ کی کچھ ریکارڈنگز اور فائلیں الگ رکھتا ہے۔ اس کے اپنے نوٹس اور “پوچھیں” ہیں۔");
    expect(latinIn(dialog.textContent ?? "", NAMES)).toBe(false);
    typeName(dialog, "Contracts");
    fireEvent.click(within(dialog).getByRole("button", { name: "فولڈر شامل کریں" }));
    await waitFor(() => expect(callsOf("client_create")).toEqual([{ name: "Contracts", color: null, avatar: null, parentId: "c1" }]));
    await waitFor(() => expect(notify).toHaveBeenCalledWith(`${iso("Contracts")} کو ${iso("Acme Holdings")} میں شامل کر لیا گیا`, false, anyTarget));
  });

  it("Rename: the title names the project, the button and the notice in Urdu", async () => {
    respond("client_update", { data: { ...PROJECTS[0], name: "Acme Group" } });
    await urdu();
    await open({ project: "c1" });
    pick("نام بدلیں");
    const dialog = screen.getByRole("dialog");
    expect(title(dialog)).toBe(`${iso("Acme Holdings")} کا نام بدلیں`);
    expect(within(dialog).getByRole("textbox")).toHaveValue("Acme Holdings");
    expect(within(dialog).getByRole("button", { name: "نام بدلیں" })).toBeDisabled();
    expect(latinIn(dialog.textContent ?? "", NAMES)).toBe(false);
    typeName(dialog, "Acme Group");
    fireEvent.click(within(dialog).getByRole("button", { name: "نام بدلیں" }));
    await waitFor(() => expect(callsOf("client_update")).toEqual([{ id: "c1", patch: { name: "Acme Group" } }]));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("نام بدل گیا", false, { kind: "project", id: "c1" }));
    expect(await screen.findByRole("heading", { name: "Acme Group" })).toBeInTheDocument();
  });

  it("a project moved or deleted, and recordings dropped on a project: the notices in Urdu, the names as they are", async () => {
    respond("client_update", { data: { ...PROJECTS[1], parent_id: "c2" } });
    respond("session_organise", { data: RECORDINGS[0] });
    await urdu();
    await open({ project: "c3" });
    pick("منتقل کریں…");
    // The move dialog (D-263): its title, words, picker and buttons in the window's language, the names as they are.
    const mover = screen.getByRole("dialog");
    expect(title(mover)).toBe(`${iso("Invoices")} منتقل کریں`);
    expect(mover).toHaveTextContent("اس کی ریکارڈنگز، فائلیں اور فولڈرز بھی ساتھ منتقل ہو جاتے ہیں۔");
    expect(within(mover).getByRole("radiogroup", { name: "کہاں منتقل کریں" })).toHaveTextContent("اوپری سطح");
    expect(within(mover).getByRole("radio", { name: /Acme Holdings/ }).closest("label")).toHaveTextContent("ابھی یہیں ہے");
    expect(latinIn(mover.textContent ?? "", NAMES)).toBe(false);
    fireEvent.click(within(mover).getByRole("radio", { name: /Zed Logistics/ }));
    fireEvent.click(within(mover).getByRole("button", { name: "منتقل کریں" }));
    await waitFor(() => expect(notify).toHaveBeenCalledWith(`${iso("Invoices")} کو ${iso("Zed Logistics")} میں منتقل کر دیا گیا`, false, anyTarget));

    act(() => page?.onMoveRecordings(["s1"], "c2"));
    await waitFor(() => expect(notify).toHaveBeenCalledWith(`“${iso("Kick-off")}” ${iso("Zed Logistics")} میں منتقل ہو گئی`, false, { kind: "project", id: "c2" }));
  });

  it("Delete project (D-263): its title, what happens to its recordings and folders, and its buttons in Urdu", async () => {
    await urdu();
    await open({ project: "c1" });
    pick("پروجیکٹ حذف کریں…");
    const dialog = screen.getByRole("dialog");
    expect(title(dialog)).toBe(`${iso("Acme Holdings")} حذف کریں؟`);
    expect([...dialog.querySelectorAll("p")].map((p) => p.textContent)).toEqual([
      "اس کی فائلیں، بریف، نوٹس، یادداشت، رابطے، اپنے الفاظ اور فائلنگ کے قاعدے ہمیشہ کے لیے مٹ جائیں گے، اور اس کے شیئر لنک کام کرنا بند کر دیں گے۔ جن ساتھیوں کو آپ نے یہ بھیجا ہے، وہ اسے اور اس کی ریکارڈنگز اب نہیں کھول سکیں گے۔ یہ واپس نہیں ہو سکتا۔",
      `اس کی ${iso(2)} ریکارڈنگز آپ کی لائبریری میں رہیں گی، بغیر پروجیکٹ کے۔`,
      "اس کا فولڈر اپنی ریکارڈنگز سمیت اوپری سطح پر چلا جاتا ہے۔",
    ]);
    expect(within(dialog).getAllByRole("button").map((b) => b.textContent)).toEqual(["منسوخ کریں", "پروجیکٹ حذف کریں"]);
    expect(latinIn(dialog.textContent ?? "", NAMES)).toBe(false);
  });

  it("Delete project with People & projects on (md_people): the loss in Urdu by the names of the project's page", async () => {
    setPeopleNames(true);
    await urdu();
    await open({ project: "c1" });
    pick("پروجیکٹ حذف کریں…");
    const dialog = screen.getByRole("dialog");
    expect(dialog.querySelector("p")?.textContent).toBe(
      "اس کی دستاویزات، ہدایات، معاہدے، رابطے، اپنے الفاظ اور اس کے بارے میں یاد رکھی ہوئی ہر بات ہمیشہ کے لیے مٹ جائے گی، اور اس کے شیئر لنک کام کرنا بند کر دیں گے۔ جن ساتھیوں کو آپ نے یہ بھیجا ہے، وہ اسے اور اس کی ریکارڈنگز اب نہیں کھول سکیں گے۔ یہ واپس نہیں ہو سکتا۔");
    expect(latinIn(dialog.textContent ?? "", NAMES)).toBe(false);
  });

  it("a delete's notice in Urdu: the project, its recordings still in the Library, its folders up", async () => {
    respond("client_delete", { moved_sessions: 2, moved_projects: 1 });
    await urdu();
    await open({ project: "c1" });
    pick("پروجیکٹ حذف کریں…");
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "پروجیکٹ حذف کریں" }));
    await waitFor(() => expect(notify).toHaveBeenCalledWith(
      `${iso("Acme Holdings")} حذف ہو گیا · ${iso(2)} ریکارڈنگز آپ کی لائبریری میں ہیں · ${iso(1)} فولڈر ایک سطح اوپر چلا گیا`, false, { kind: "library", folder: "inbox" }));
  });

  it("movedText and deletedText in the window's language, each form", async () => {
    await urdu();
    expect(movedText(1, "Kick-off", PROJECTS, "c3")).toBe(`“${iso("Kick-off")}” ${iso("Acme Holdings › Invoices")} میں منتقل ہو گئی`);
    expect(movedText(1, null, PROJECTS, "c3")).toBe(`ریکارڈنگ ${iso("Acme Holdings › Invoices")} میں منتقل ہو گئی`);
    // No project: the new design has no Inbox, the recording left its project (the Library's own words for it).
    expect(movedText(1, "Kick-off", PROJECTS, null)).toBe(`“${iso("Kick-off")}” اپنے پروجیکٹ سے نکال دی گئی`);
    expect(movedText(1, null, PROJECTS, null)).toBe("ریکارڈنگ اپنے پروجیکٹ سے نکال دی گئی");
    expect(movedText(3, null, PROJECTS, "c2")).toBe(`${iso(3)} ریکارڈنگز ${iso("Zed Logistics")} میں منتقل ہو گئیں`);
    expect(movedText(3, null, PROJECTS, null)).toBe(`${iso(3)} ریکارڈنگز اپنے پروجیکٹس سے نکال دی گئیں`);
    expect(movedText(1, "Kick-off", PROJECTS, "gone")).toBe(`“${iso("Kick-off")}” پروجیکٹ میں منتقل ہو گئی`);
    expect(deletedText("Acme", {})).toBe(`${iso("Acme")} حذف ہو گیا`);
    expect(deletedText("Acme", { moved_sessions: 1, moved_projects: 2 })).toBe(`${iso("Acme")} حذف ہو گیا · ${iso(1)} ریکارڈنگ آپ کی لائبریری میں ہے · ${iso(2)} فولڈرز ایک سطح اوپر چلے گئے`);
  });
});

describe("the classic Projects page in an Urdu window keeps its English", () => {
  it("New project: the classic dialog and its notice", async () => {
    respond("client_create", { data: { id: "c9", name: "Nova", parent_id: null } });
    await urdu();
    await open({ v2: false });
    fireEvent.click(screen.getAllByRole("button", { name: "New project" })[0]);
    const dialog = screen.getByRole("dialog", { name: "New project" });
    expect(dialog).toHaveTextContent("A project keeps its calls, files, a brief and notes together, and Ask answers from all of them.");
    typeName(dialog, "Nova");
    fireEvent.click(within(dialog).getByRole("button", { name: "Add project" }));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Nova added", false, { kind: "project", id: "c9" }));
  });

  it("New folder inside and Rename from the classic menu, and their notices", async () => {
    respond("client_create", { data: { id: "c7", name: "Contracts", parent_id: "c1" } });
    respond("client_update", { data: { id: "c7", name: "Agreements", parent_id: "c1" } });
    await urdu();
    await open({ project: "c1", v2: false });
    const menu = (item: string) => {
      fireEvent.click(screen.getByRole("button", { name: "Project menu" }));
      fireEvent.click(screen.getByRole("menuitem", { name: item }));
    };
    menu("New folder inside");
    let dialog = screen.getByRole("dialog", { name: "New folder in Acme Holdings" });
    typeName(dialog, "Contracts");
    fireEvent.click(within(dialog).getByRole("button", { name: "Add folder" }));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Contracts added to Acme Holdings", false, anyTarget));
    await act(flushAsync);
    menu("Rename");
    dialog = screen.getByRole("dialog", { name: "Rename Contracts" });
    typeName(dialog, "Agreements");
    fireEvent.click(within(dialog).getByRole("button", { name: "Rename" }));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Renamed", false, anyTarget));
  });

  it("Move and Delete project from the classic menu stay English (D-263)", async () => {
    await urdu();
    await open({ project: "c3", v2: false });
    const menu = (item: string) => {
      fireEvent.click(screen.getByRole("button", { name: "Project menu" }));
      fireEvent.click(screen.getByRole("menuitem", { name: item }));
    };
    menu("Move…");
    let dialog = screen.getByRole("dialog");
    expect(title(dialog)).toBe("Move Invoices");
    expect(within(dialog).getByRole("radiogroup", { name: "Move to" })).toHaveTextContent("Top level");
    expect(within(dialog).getByRole("radio", { name: /Acme Holdings/ }).closest("label")).toHaveTextContent("It is here now");
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    menu("Delete project…");
    dialog = screen.getByRole("dialog");
    expect(title(dialog)).toBe("Delete Invoices?");
    // The same true sentences as the new design's window: what is lost first, and never "nothing is lost".
    expect([...dialog.querySelectorAll("p")].map((p) => p.textContent)).toEqual([LOST, "Its recording stays in your Library, without a project."]);
    expect(within(dialog).getAllByRole("button").map((b) => b.textContent)).toEqual(["Cancel", "Delete project"]);
  });

  it("movedText and deletedText asked in English stay English in an Urdu window", async () => {
    await urdu();
    expect(movedText(1, "Call", PROJECTS, "c3", "en")).toBe("Moved “Call” to Acme Holdings › Invoices");
    expect(movedText(3, null, PROJECTS, null, "en")).toBe("Moved 3 recordings to the Inbox");
    expect(movedText(1, null, PROJECTS, null, "en")).toBe("Moved “the recording” to the Inbox");
    expect(deletedText("Acme", { moved_sessions: 1, moved_projects: 2 }, "en")).toBe("Deleted Acme · 1 recording moved to the Inbox · 2 folders moved up");
  });
});

describe("deleting a project: what is lost is said first, also for the teammates it was sent to, and no place called Inbox", () => {
  it.each([["Projects", false, LOST], ["People & projects", true, LOST_PEOPLE]] as const)("%s: the loss, then the recordings, then the folders, all in the same size and colour", async (_place, people, lost) => {
    setPeopleNames(people);
    await open({ project: "c1" });
    pick("Delete project…");
    const dialog = screen.getByRole("dialog", { name: "Delete Acme Holdings?" });
    const lines = [...dialog.querySelectorAll("p")];
    expect(lines.map((p) => p.textContent)).toEqual([
      lost, "Its 2 recordings stay in your Library, without a project.", "Its folder moves up to the top level, with its recordings.",
    ]);
    // None of them is the small grey line that hid the loss.
    expect(lines.map((p) => p.className)).toEqual(["", "", ""]);
    expect(dialog).not.toHaveTextContent(/nothing is lost|Inbox/);
  });

  it.each([
    ["one recording", "c3", "Delete Invoices?", "Its recording stays in your Library, without a project."],
    ["none known", "c2", "Delete Zed Logistics?", "Its recordings stay in your Library, without a project."],
  ])("%s", async (_case, project, name, stays) => {
    await open({ project });
    pick("Delete project…");
    expect([...screen.getByRole("dialog", { name }).querySelectorAll("p")].map((p) => p.textContent)).toEqual([LOST, stays]);
  });

  it("the classic window says the same, by the names its own page gives the parts, whatever the place is called", async () => {
    setPeopleNames(true);
    await open({ project: "c2", v2: false });
    fireEvent.click(screen.getByRole("button", { name: "Project menu" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Delete project…" }));
    const dialog = screen.getByRole("dialog", { name: "Delete Zed Logistics?" });
    expect([...dialog.querySelectorAll("p")].map((p) => p.textContent)).toEqual([LOST, "Its recordings stay in your Library, without a project."]);
  });

  it("the notice afterwards says that the recordings are still there", async () => {
    respond("client_delete", { moved_sessions: 2, moved_projects: 1 });
    await open({ project: "c1" });
    pick("Delete project…");
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Delete project" }));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Deleted Acme Holdings · 2 recordings stay in your Library · 1 folder moved up", false, { kind: "library", folder: "inbox" }));
    expect(deletedText("Acme", { moved_sessions: 1 })).toBe("Deleted Acme · 1 recording stays in your Library");
  });
});

describe("the new design's dialogs in English", () => {
  it("New project, and recordings dropped on No project", async () => {
    respond("client_create", { data: { id: "c9", name: "Nova", parent_id: null } });
    await open();
    fireEvent.click(screen.getByTestId("list-new"));
    let dialog = screen.getByRole("dialog", { name: "New project" });
    expect(dialog).toHaveTextContent("A project keeps its calls, files, a brief and notes together, and Ask answers from all of them.");
    typeName(dialog, "Nova");
    fireEvent.click(within(dialog).getByRole("button", { name: "Add project" }));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Nova added", false, { kind: "project", id: "c9" }));
    respond("sessions_bulk", 2);
    act(() => page?.onMoveRecordings(["s1", "s2"], null));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Took 2 recordings out of their projects", false, { kind: "library", folder: "inbox" }));
  });

  it("a project's menu, New folder in it and Rename", async () => {
    respond("client_create", { data: { id: "c7", name: "Contracts", parent_id: "c1" } });
    await open({ project: "c1" });
    expect(menuWords()).toEqual(["New folder inside", "Rename", "Move…", "Share link…", "Send to a teammate…", "Delete project…"]);
    pick("New folder inside");
    let dialog = screen.getByRole("dialog", { name: "New folder in Acme Holdings" });
    expect(within(dialog).getByRole("button", { name: "Add folder" })).toBeDisabled();
    typeName(dialog, "Contracts");
    fireEvent.click(within(dialog).getByRole("button", { name: "Add folder" }));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Contracts added to Acme Holdings", false, anyTarget));
    await act(flushAsync);
    respond("client_update", { data: { id: "c7", name: "Agreements", parent_id: "c1" } });
    pick("Rename");
    dialog = screen.getByRole("dialog", { name: "Rename Contracts" });
    typeName(dialog, "Agreements");
    fireEvent.click(within(dialog).getByRole("button", { name: "Rename" }));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Renamed", false, { kind: "project", id: "c7" }));
  });
});
