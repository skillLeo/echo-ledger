// The place's name behind `md_people` (placeNames.ts): "Projects" while it is off, "People & projects" while it is on.
// Two searches keep it whole: one through the source of every screen, for a text that writes the old name itself, and one
// through the screens as they are drawn with the flag on, in English and in Urdu (their texts, names, tips and hints).
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createElement as h, type ReactElement } from "react";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { readFileSync, readdirSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import ts from "typescript";
import { PLACE_LINES, peopleNames, placeEnglish, placeText, setPeopleNames, type PlaceLineId } from "./placeNames";
import ur from "../i18n/ur.json";
import actions from "../v2/actions/actions.json";
import { ACTIONS, actionLabel, type Platform } from "../v2/actions/registry";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../i18n";
import { flushAsync, resetTauriMock, respond } from "../test/tauri";
import { makeEntitlements, makeItem, makeSettings, makeStatus } from "../test/fixtures";
import { resetEntitlementsForTests } from "./entitlements";
import type { ClientFolder, ClientWorkspace as Workspace } from "./ipc";
import MainApp from "../views/main/MainApp";
import { CommandPalette } from "../views/main/CommandPalette";
import { ClientWorkspace } from "../views/main/ClientWorkspace";
import { HelpDialog, navKeys } from "../views/main/HelpDialog";
import { LibraryColumn, ProjectsColumn } from "../views/main/SecondaryColumn";
import { Sidebar } from "../views/main/Sidebar";
import { AllProjectsV2 } from "../v2/projects/AllProjects";
import { ProjectsSidebar } from "../v2/projects/ProjectsSidebar";
import { ProjectsPanel, placeList, placeName } from "../v2/shell/NavRail";
import { Shell } from "../v2/shell/Shell";
import { ProjectsListV2 } from "../v2/workspace/ProjectsListV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../test/tauri")).eventModule);

const src = join(dirname(fileURLToPath(import.meta.url)), "..");
const LINES = Object.entries(PLACE_LINES) as [PlaceLineId, (typeof PLACE_LINES)[PlaceLineId]][];
/** The old name in a text a person reads: the place "Projects" (never "projects" in a sentence), or a "client file". */
const OLD_NAME = /\bProjects\b|\bclient files?\b|\bClient files?\b/;
/** The old name in Urdu, as the catalogue says the place. */
const OLD_NAME_UR = "پروجیکٹس";

afterEach(() => {
  cleanup();
  setPeopleNames(false);
  resetLanguageForTests();
});

describe("the place's name by the flag", () => {
  it("off, every line is the catalogue's as before, in English and in Urdu", async () => {
    expect(peopleNames()).toBe(false);
    for (const [id, line] of LINES) {
      expect(placeText(id)).toBe(line.off);
      expect(placeEnglish(id)).toBe(line.off);
    }
    await setLanguage("ur", { root: false });
    for (const [id, line] of LINES) expect(placeText(id)).toBe((ur as Record<string, string>)[line.off] ?? line.off);
  });

  it("on, every line says the new name (the rail its first word) and never the old one, in English and in Urdu", async () => {
    setPeopleNames(true);
    expect(placeText("name")).toBe("People & projects");
    for (const [id, line] of LINES) {
      expect(placeText(id)).toBe(line.on);
      expect(line.on).toContain(id === "rail" ? "People" : "People & projects");
      expect(line.on).not.toMatch(OLD_NAME);
    }
    await setLanguage("ur", { root: false });
    expect(placeText("name")).toBe("لوگ اور پروجیکٹ");
    for (const [id, line] of LINES) {
      expect(placeText(id)).toBe(line.ur);
      expect(line.ur).toContain(id === "rail" ? "لوگ" : "لوگ اور پروجیکٹ");
      expect(line.ur).not.toContain(OLD_NAME_UR);
      expect(placeEnglish(id)).toBe(line.on);
    }
  });

  it("fills a line's values in, each line with the same ones in every form", () => {
    const values = (line: string) => line.match(/:[a-z_]+/g) ?? [];
    for (const [, line] of LINES) expect([values(line.on), values(line.ur)]).toEqual([values(line.off), values(line.off)]);
    expect(placeText("restored", { name: "Bayside" })).toBe("Bayside is back in Projects");
    setPeopleNames(true);
    expect(placeText("restored", { name: "Bayside" })).toBe("Bayside is back in People & projects");
  });
});

/** Every text in a source file that says the old name (strings, templates and text between tags; never a comment). */
function oldNamesIn(file: string, code: string): string[] {
  const sf = ts.createSourceFile(file, code, ts.ScriptTarget.Latest, true, file.endsWith("x") ? ts.ScriptKind.TSX : ts.ScriptKind.TS);
  const found: string[] = [];
  const visit = (node: ts.Node): void => {
    const text = ts.isStringLiteralLike(node) || ts.isJsxText(node) || ts.isTemplateHead(node) || ts.isTemplateMiddleOrTemplateTail(node) ? node.text : null;
    if (text !== null && OLD_NAME.test(text)) found.push(text.trim());
    ts.forEachChild(node, visit);
  };
  visit(sf);
  return found;
}

/** Not the place's name: the plural of the label "Project", on its chip over the list of People & projects. It stays. */
const LABELS: Readonly<Record<string, readonly string[]>> = { "v2/people/words.ts": ["Projects"] };

describe("no screen writes the old name itself", () => {
  it("every text in the app's source asks placeNames.ts", () => {
    const files = (readdirSync(src, { recursive: true }) as string[]).map((f) => f.split("\\").join("/"))
      .filter((f) => /\.tsx?$/.test(f) && !/\.test\.tsx?$/.test(f) && !f.startsWith("test/") && !f.startsWith("v2/gallery/") && f !== "lib/placeNames.ts");
    expect(files.length).toBeGreaterThan(200);
    const found: Record<string, string[]> = {};
    for (const file of files) {
      const code = readFileSync(join(src, file), "utf8");
      const texts = OLD_NAME.test(code) ? oldNamesIn(file, code) : [];
      if (texts.length > 0) found[file] = texts;
    }
    expect(found).toEqual(LABELS);
  });

  it("the menus' commands say it in one label only, Go › Projects, and that one asks placeNames.ts", async () => {
    // The list itself keeps today's word: the phone and the console hold the same file, byte for byte.
    const labels: string[] = [];
    JSON.stringify(actions, (_key, value: unknown) => {
      if (typeof value === "string" && OLD_NAME.test(value)) labels.push(value);
      return value;
    });
    expect(labels).toEqual(["Projects"]);
    const said = (platform: Platform) => ACTIONS.map((a) => actionLabel(a.id, { platform }));
    expect(said("macos").filter((label) => OLD_NAME.test(label))).toEqual(["Projects"]);
    setPeopleNames(true);
    for (const platform of ["macos", "windows"] as const) expect(said(platform).filter((label) => OLD_NAME.test(label.replace("People & Projects", "")))).toEqual([]);
    expect(actionLabel("go.projects", { platform: "macos" })).toBe("People & Projects");
    expect(actionLabel("go.projects", { platform: "windows" })).toBe("People & projects");
    await setLanguage("ur", { root: false });
    expect(actionLabel("go.projects", { platform: "macos" })).toBe("لوگ اور پروجیکٹ");
    // A window still in English asks for English.
    expect(actionLabel("go.projects", { platform: "macos", lang: "en" })).toBe("People & Projects");
  });

  it("no error of the core says it", () => {
    const rust = readFileSync(join(src, "..", "src-tauri", "src", "error.rs"), "utf8");
    const texts = [...rust.matchAll(/"((?:[^"\\\n]|\\.)*)"/g)].map((m) => m[1]);
    expect(texts.length).toBeGreaterThan(100);
    expect(texts.filter((text) => OLD_NAME.test(text))).toEqual([]);
  });

  it("the search finds a string, a template and text between tags, and leaves comments and small letters alone", () => {
    const code = "// Projects\nconst a = t(\"Projects\"); const b = `Go to Projects ${a}`; const c = <p title=\"Client file\">Open Projects</p>; const d = \"your projects\";";
    expect(oldNamesIn("a.tsx", code)).toEqual(["Projects", "Go to Projects", "Client file", "Open Projects"]);
  });
});

const PROJECTS: ClientFolder[] = [
  { id: "p1", name: "Acme Holdings", pinned: true } as ClientFolder,
  { id: "p2", name: "Bayside" } as ClientFolder,
  { id: "p3", name: "Invoices", parent_id: "p2" } as ClientFolder,
  { id: "p4", name: "Zephyr Labs" } as ClientFolder,
];
const WORKSPACE = {
  client: { id: "p2", name: "Bayside", ai_notes: true }, ai: { configured: true, spent_usd: 0, budget_usd: 5, client_spent_usd: 0 },
  brief: null, memory: [], notes: [], files: [],
} as unknown as Workspace;

beforeEach(() => {
  resetTauriMock();
  localStorage.clear();
  resetEntitlementsForTests(makeEntitlements());
  respond("app_status", makeStatus());
  respond("get_settings", makeSettings());
  respond("list_clients", { data: PROJECTS });
  respond("library_list", [makeItem("a", { title: "Weekly call" })]);
  respond("library_refresh", [makeItem("a", { title: "Weekly call" })]);
  respond("bin_list", { data: [] });
  respond("client_screens", null);
  respond("client_workspace", WORKSPACE);
  respond("search_library", { data: [], next_page: null });
  respond("mic_users", []);
  respond("session_detail", {});
  respond("request_links", { data: [] });
  respond("account_get", { name: "Ayesha", email: "ayesha@example.test", email_verified: true, two_factor: false, google: false, created_at: null, deletes_at: null });
});

/** Everything on the page a person reads or hears: its texts, and the names, tips and hints of its parts. */
function shown(): string[] {
  const parts: string[] = [];
  const walk = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  while (walk.nextNode()) parts.push(walk.currentNode.textContent ?? "");
  for (const el of document.body.querySelectorAll("*")) {
    for (const name of ["aria-label", "aria-description", "aria-roledescription", "aria-valuetext", "title", "placeholder", "alt"]) parts.push(el.getAttribute(name) ?? "");
  }
  return parts.map((part) => stripIsolates(part).trim()).filter(Boolean);
}
const oldNamesShown = (urdu = false) => shown().filter((part) => (urdu ? part === OLD_NAME_UR || OLD_NAME.test(part) : OLD_NAME.test(part)));

const nothing = () => undefined;
const none: ReadonlySet<string> = new Set();
const SCREENS: Readonly<Record<string, () => ReactElement>> = {
  "the sidebar with its places": () => h(Shell, {
    tab: "library", onGo: nothing, status: { kind: "ready", text: "Ready to record" }, projectTree: PROJECTS, onProject: nothing, onNewProject: nothing, library: h("p", null, "Views"),
  } as unknown as Parameters<typeof Shell>[0], h("p", null, "The page")),
  "the rail and its panel": () => h(Shell, {
    tab: "projects", onGo: nothing, status: { kind: "ready", text: "Ready to record" }, projectTree: PROJECTS, onProject: nothing, onNewProject: nothing, library: h("p", null, "Views"), nav: { noProjects: false },
  } as unknown as Parameters<typeof Shell>[0], h("p", null, "The page")),
  "the panel's list": () => h(ProjectsPanel, {
    projects: PROJECTS, current: null, allCurrent: true, onAll: nothing, onOpen: nothing, onNew: nothing, tree: () => null,
  } as unknown as Parameters<typeof ProjectsPanel>[0]),
  "the redesigned sidebar": () => h(ProjectsSidebar, {
    projects: PROJECTS, items: [], current: null, allCurrent: true, onAll: nothing, onOpen: nothing, onOpenItem: nothing, onMenu: nothing,
  } as unknown as Parameters<typeof ProjectsSidebar>[0]),
  "the redesigned page": () => h(AllProjectsV2, {
    projects: PROJECTS, error: null, onRetry: nothing, items: [], onOpen: nothing, onNew: nothing, onRequest: nothing, onOpenShared: nothing,
  } as unknown as Parameters<typeof AllProjectsV2>[0]),
  "the new design's page": () => h(ProjectsListV2, {
    projects: PROJECTS, error: null, onRetry: nothing, items: [], onOpen: nothing, onNew: nothing, expanded: none, onToggle: nothing,
  } as unknown as Parameters<typeof ProjectsListV2>[0]),
  "the search window": () => h(CommandPalette, {
    status: makeStatus(), onClose: nothing, onGo: nothing, run: nothing, onOpenRecording: nothing,
  } as unknown as Parameters<typeof CommandPalette>[0]),
  "Help": () => h(HelpDialog, { platform: "macos", threeLevels: true, onClose: nothing, onSettings: nothing }),
  "the classic sidebar": () => h(Sidebar, {
    tab: "projects", collapsed: false, onCollapse: nothing, width: 240, onWidth: nothing, needsYou: 0, recording: false, places: [], folder: null, view: null, onPlace: nothing,
    projects: PROJECTS, projectId: null, onProject: nothing, sharedTab: null, onShared: nothing, onGo: nothing, onUpload: nothing, onHelp: nothing, onSearch: nothing, searchKeys: "⌘K",
    uploading: null, canUpload: true,
  }),
  "the classic Library's column": () => h(LibraryColumn, { places: [], folder: null, view: null, onOpen: nothing, projects: PROJECTS, expanded: none, onToggle: nothing, onProject: nothing }),
  "the classic page's column": () => h(ProjectsColumn, { projects: PROJECTS, selectedId: null, expanded: none, onToggle: nothing, onOpen: nothing, onNew: nothing }),
  "a classic project": () => h(ClientWorkspace, {
    client: PROJECTS[1], projects: PROJECTS, items: [], onOpenProject: nothing, onOpenRecording: nothing, notify: nothing, onClientChanged: nothing,
  } as unknown as Parameters<typeof ClientWorkspace>[0]),
};
/** The screens only the new design has: they speak Urdu too (classic stays in English). */
const IN_URDU = ["the sidebar with its places", "the rail and its panel", "the panel's list", "the redesigned sidebar", "the redesigned page", "the new design's page", "the search window"];

describe("the screens as they are drawn", () => {
  it.each(Object.keys(SCREENS))("%s: off it says Projects as today, on it says People & projects and never the old name", async (name) => {
    render(SCREENS[name]());
    await act(flushAsync);
    expect(oldNamesShown().length).toBeGreaterThan(0);
    expect(shown().join("\n")).not.toContain("People & projects");
    cleanup();
    setPeopleNames(true);
    render(SCREENS[name]());
    await act(flushAsync);
    expect(oldNamesShown()).toEqual([]);
    expect(shown().join("\n")).toContain("People & projects");
  });

  it.each(IN_URDU)("%s, in Urdu: the new name, and no English left in its place", async (name) => {
    await act(() => setLanguage("ur", { root: false }));
    setPeopleNames(true);
    render(SCREENS[name]());
    await act(flushAsync);
    expect(oldNamesShown(true)).toEqual([]);
    expect(shown().join("\n")).toContain("لوگ اور پروجیکٹ");
    expect(shown().join("\n")).not.toContain("People & projects");
  });

  it.each(["the classic sidebar", "the classic Library's column", "the classic page's column", "a classic project"])("%s stays in English in an Urdu window, off and on", async (name) => {
    await act(() => setLanguage("ur", { root: false }));
    for (const [on, says] of [[false, /^Projects\b/], [true, /^People & projects\b/]] as const) {
      setPeopleNames(on);
      render(SCREENS[name]());
      await act(flushAsync);
      expect(shown().filter((part) => says.test(part)).length).toBeGreaterThan(0);
      expect(shown().filter((part) => part.includes("پروجیکٹ"))).toEqual([]);
      cleanup();
    }
  });

  it("the search finds the place by its new name and still by the old one, and a group's name reaches its rows", async () => {
    setPeopleNames(true);
    for (const typed of ["people", "projects"]) {
      render(SCREENS["the search window"]());
      fireEvent.change(screen.getByRole("combobox"), { target: { value: typed } });
      expect(screen.getByRole("option", { name: /Go to People & projects/ })).toBeInTheDocument();
      cleanup();
    }
  });

  it("the places' names: the rail, More's menu and the line of all of them", () => {
    expect(placeName("projects")).toBe("Projects");
    setPeopleNames(true);
    expect(placeName("projects")).toBe("People & projects");
    expect(placeList(["library", "projects", "ask"])).toBe("Library, People & projects and Ask");
    expect(navKeys("macos")[0][1]).toBe("Library, People & projects, Live, Ask, Activity, Settings");
  });

  it("the rail: the short name under the icon, the whole one in the tooltip and for a screen reader, in English and Urdu", async () => {
    const item = () => {
      const { container } = render(SCREENS["the rail and its panel"]());
      return container.querySelector<HTMLElement>('.el-rail [data-place="projects"]')!;
    };
    const says = async (label: string, whole: string) => {
      const button = item();
      expect(button.querySelector(".el-rail__label")!.textContent).toBe(label);
      expect(button).toHaveAttribute("aria-label", whole);
      fireEvent.pointerEnter(button);
      expect(stripIsolates((await screen.findByRole("tooltip", {}, { timeout: 10_000 })).textContent ?? "")).toContain(whole);
      cleanup();
    };
    await says("Projects", "Projects");
    setPeopleNames(true);
    await says("People", "People & projects");
    await act(() => setLanguage("ur", { root: false }));
    await says("لوگ", "لوگ اور پروجیکٹ");
  });

  it("the whole app in the new design: the rail's item opens the page, both by the new name", async () => {
    // The app itself puts the name on, from the flag the server sends.
    respond("ui_flags", { ui_flags: { "ui_v2.shell": true, "ui_v2.library": true, "ui_v2.ask": true, projects_v2: true, md_people: true }, ui_classic: false });
    render(h(MainApp));
    await act(flushAsync);
    await act(flushAsync);
    const main = await screen.findByRole("navigation", { name: "Main" }, { timeout: 15_000 });
    expect(oldNamesShown()).toEqual([]);
    fireEvent.click(within(main).getByRole("button", { name: "People & projects" }));
    await act(flushAsync);
    // This window is a small one: the panel comes with its own button.
    fireEvent.click(document.querySelector(".el-titlerow__toggle")!);
    await act(flushAsync);
    // The panel's head, the title of its list, and the page's own title (for a screen reader too while it waits).
    expect(await screen.findAllByRole("heading", { name: "People & projects" }, { timeout: 10_000 })).toHaveLength(3);
    expect(oldNamesShown()).toEqual([]);
  });
});
