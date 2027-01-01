// The redesigned Projects sidebar (flag projects_v2, PROJECTS_REDESIGN.md 1) and a project's looks (contract 2.0.0-cd).
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { makeItem } from "../../test/fixtures";
import { resetTauriMock } from "../../test/tauri";
import { DROP_ATTRIBUTE } from "../../lib/dragMove";
import { colorOf, crc32, defaultColorToken, initialsOf } from "./looks";
import { NEWEST, OPEN_KEY, ProjectsSidebar, newestIn, shortWhen, type SidebarProjectV2 } from "./ProjectsSidebar";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

describe("a project's looks", () => {
  it("its default colour is its name's CRC-32 (trimmed, lower case, UTF-8) modulo 8, as the server picks it", () => {
    // zlib's crc32 of the same bytes (node:zlib), as PHP's crc32.
    expect(crc32(new TextEncoder().encode("acme holdings"))).toBe(654407650);
    expect(crc32(new TextEncoder().encode("اکمی ہولڈنگز"))).toBe(2934698912);
    expect(defaultColorToken("  Acme Holdings ")).toBe("indigo");
    expect(defaultColorToken("Acme")).toBe("amber");
    expect(defaultColorToken("Omar Jamaica Client")).toBe("pink");
    expect(defaultColorToken("Qureshi Textiles")).toBe("red");
    expect(defaultColorToken("اکمی ہولڈنگز")).toBe("teal");
  });

  it("the server's colour wins when it is one of the 8; anything else is the default", () => {
    expect(colorOf({ name: "Acme", color_token: "green" })).toBe("green");
    expect(colorOf({ name: "Acme", color_token: "violet" })).toBe("amber");
    expect(colorOf({ name: "Acme", color_token: null })).toBe("amber");
  });

  it("its initials: its avatar, else the first letter of its first two words (one word: two letters), whole letters", () => {
    expect(initialsOf({ name: "Acme Holdings" })).toBe("AH");
    expect(initialsOf({ name: "acme" })).toBe("AC");
    expect(initialsOf({ name: "Acme Holdings", avatar: "🚀" })).toBe("🚀");
    expect(initialsOf({ name: "Émile zola" })).toBe("ÉZ");
    // A letter with its mark stays whole (e + combining acute is one letter as the reader sees it).
    expect(initialsOf({ name: "e\u0301cole Normale" })).toBe("E\u0301N");
    expect(initialsOf({ name: "اکمی ہولڈنگز" })).toBe("اہ");
    expect(initialsOf({ name: "   " })).toBe("");
    // A sign between two words is no letter; a name of signs alone keeps them.
    expect(initialsOf({ name: "Ali & Sons" })).toBe("AS");
    expect(initialsOf({ name: "James · Harbor Foods" })).toBe("JH");
    expect(initialsOf({ name: "(Q3) Audit" })).toBe("QA");
    expect(initialsOf({ name: "🦊" })).toBe("🦊");
  });
});

const NOW = new Date(2026, 11, 24, 18, 0);
const at = (days: number, hour = 10) => new Date(2026, 11, 24 - days, hour, 0).toISOString();
const inProject = (id: string, client: string, days: number, title = `Call ${id}`) => makeItem(id, { title, started_at: at(days), client: { id: client, name: client } as never });
const PROJECTS: SidebarProjectV2[] = [
  { id: "acme", name: "Acme Holdings", pinned: true },
  { id: "omar", name: "Omar Jamaica Client" },
  { id: "omar-inv", name: "Invoices", parent_id: "omar" },
  { id: "north", name: "Northwind" },
  { id: "old", name: "Old Client", archived: true },
];
const ITEMS = [
  ...Array.from({ length: 7 }, (_, i) => inProject(`o${i}`, "omar", i, `Omar call ${i}`)),
  inProject("a1", "acme", 1, "Acme kickoff"),
  { ...inProject("gone", "omar", 0, "Deleted call"), deleted: true },
];

beforeEach(() => {
  resetTauriMock();
  localStorage.clear();
});
afterEach(() => vi.useRealTimers());

const show = (over: Partial<Parameters<typeof ProjectsSidebar>[0]> = {}) => {
  const props = { projects: PROJECTS, items: ITEMS, current: null, allCurrent: true, onAll: vi.fn(), onOpen: vi.fn(), onOpenItem: vi.fn(), onMenu: vi.fn(), ...over };
  render(<ProjectsSidebar {...props} />);
  return props;
};
const rowOf = (name: string) => screen.getByRole("button", { name: new RegExp(`^${name}$`) });
const fold = (name: string) => screen.getByRole("button", { name: new RegExp(`(Show|Hide) ${name}'s recordings`) });

describe("the Projects sidebar", () => {
  it("All projects first, then Pinned, Projects (with its sort) and Archived folded; each row with its mark and name", () => {
    show();
    expect(screen.getByRole("button", { name: "All projects" })).toHaveAttribute("aria-current", "page");
    const pinned = screen.getByRole("list", { name: "Pinned" });
    expect(within(pinned).getByRole("button", { name: "Acme Holdings" })).toBeInTheDocument();
    const projects = screen.getByRole("list", { name: "Projects" });
    expect(within(projects).getByRole("button", { name: "Omar Jamaica Client" })).toBeInTheDocument();
    expect(within(projects).getByRole("button", { name: "Northwind" })).toBeInTheDocument();
    expect(within(projects).queryByRole("button", { name: "Acme Holdings" })).toBeNull();
    expect(screen.getByRole("button", { name: /Sort projects/ })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Old Client" })).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: /^Archived/ }));
    expect(screen.getByRole("button", { name: "Old Client" })).toBeInTheDocument();
    // The mark: the initials on the project's colour.
    const mark = rowOf("Omar Jamaica Client").querySelector(".el-project-icon")!;
    expect(mark).toHaveTextContent("OJ");
    expect(mark).toHaveClass("el-project-icon--pink");
  });

  it("a project opens its 5 newest recordings (its folders above them) and View all; which are open is kept", () => {
    const props = show();
    expect(screen.queryByText("Omar call 0")).toBeNull();
    fireEvent.click(fold("Omar Jamaica Client"));
    const list = screen.getByRole("list", { name: "Omar Jamaica Client's recordings" });
    expect(within(list).getByRole("button", { name: "Invoices" })).toBeInTheDocument();
    const titles = [...list.querySelectorAll(".el-pv2-rec__title")].map((n) => n.textContent);
    expect(titles).toEqual(["Omar call 0", "Omar call 1", "Omar call 2", "Omar call 3", "Omar call 4"]);
    expect(titles).toHaveLength(NEWEST);
    fireEvent.click(within(list).getByRole("button", { name: "View all 7" }));
    expect(props.onOpen).toHaveBeenCalledWith("omar");
    fireEvent.click(within(list).getByRole("button", { name: /Omar call 2/ }));
    expect(props.onOpenItem).toHaveBeenCalledWith("o2");
    expect(JSON.parse(localStorage.getItem(OPEN_KEY)!)).toEqual(["omar"]);
    // Again later (a new start): still open; folded again, it stays folded.
    cleanup();
    show();
    expect(screen.getByRole("list", { name: "Omar Jamaica Client's recordings" })).toBeInTheDocument();
    fireEvent.click(fold("Omar Jamaica Client"));
    expect(screen.queryByRole("list", { name: "Omar Jamaica Client's recordings" })).toBeNull();
    expect(JSON.parse(localStorage.getItem(OPEN_KEY)!)).toEqual([]);
    // Nothing in it: no chevron to open.
    expect(screen.queryByRole("button", { name: /Northwind's recordings/ })).toBeNull();
  });

  it("the project and the recording open in the page are marked", () => {
    localStorage.setItem(OPEN_KEY, JSON.stringify(["omar"]));
    show({ current: "omar", currentItem: "o1", allCurrent: false });
    expect(screen.getByRole("button", { name: "All projects" })).not.toHaveAttribute("aria-current");
    expect(rowOf("Omar Jamaica Client")).toHaveAttribute("aria-current", "page");
    expect(screen.getByRole("button", { name: /Omar call 1/ })).toHaveAttribute("aria-current", "page");
  });

  it("keys: ↑ ↓ through every row, → opens a project and goes into it, ← goes back to it and folds it, Shift+F10 its menu", () => {
    const props = show();
    const all = screen.getByRole("button", { name: "All projects" });
    all.focus();
    fireEvent.keyDown(all, { key: "ArrowDown" });
    expect(document.activeElement).toBe(rowOf("Acme Holdings"));
    fireEvent.keyDown(document.activeElement!, { key: "ArrowDown" });
    expect(document.activeElement).toBe(rowOf("Northwind"));
    fireEvent.keyDown(document.activeElement!, { key: "ArrowDown" });
    const omar = rowOf("Omar Jamaica Client");
    expect(document.activeElement).toBe(omar);
    fireEvent.keyDown(omar, { key: "ArrowRight" });
    expect(fold("Omar Jamaica Client")).toHaveAttribute("aria-expanded", "true");
    fireEvent.keyDown(omar, { key: "ArrowRight" });
    expect(document.activeElement).toBe(rowOf("Invoices"));
    fireEvent.keyDown(document.activeElement!, { key: "ArrowDown" });
    expect(document.activeElement).toHaveTextContent("Omar call 0");
    fireEvent.keyDown(document.activeElement!, { key: "ArrowLeft" });
    expect(document.activeElement).toBe(omar);
    fireEvent.keyDown(omar, { key: "ArrowLeft" });
    expect(fold("Omar Jamaica Client")).toHaveAttribute("aria-expanded", "false");
    fireEvent.keyDown(omar, { key: "End" });
    expect(document.activeElement).toBe(rowOf("Omar Jamaica Client"));
    fireEvent.keyDown(document.activeElement!, { key: "Home" });
    expect(document.activeElement).toBe(all);
    fireEvent.keyDown(omar, { key: "F10", shiftKey: true });
    expect(props.onMenu).toHaveBeenCalledWith(expect.objectContaining({ id: "omar" }), expect.objectContaining({ x: expect.any(Number), y: expect.any(Number) }));
  });

  it("a right-click or the row's chevron opens the project's menu; a recording can be dropped on the row", () => {
    const props = show();
    fireEvent.contextMenu(rowOf("Northwind"), { clientX: 30, clientY: 80 });
    expect(props.onMenu).toHaveBeenLastCalledWith(expect.objectContaining({ id: "north" }), { x: 30, y: 80 });
    fireEvent.click(screen.getByRole("button", { name: "More for Northwind" }));
    expect(props.onMenu).toHaveBeenCalledTimes(2);
    expect(rowOf("Northwind").closest(".el-pv2-row")).toHaveAttribute(DROP_ATTRIBUTE, "north");
  });

  it("search, from the panel's head: names that match, Enter opens the first, Esc closes it", () => {
    const props = show({ searching: true, onSearchDone: vi.fn() });
    const box = screen.getByRole("searchbox", { name: "Find a project" });
    expect(box).toHaveFocus();
    fireEvent.change(box, { target: { value: "in" } });
    expect(within(screen.getByRole("list", { name: "Matches" })).getAllByRole("button", { name: /^(Invoices|Northwind)$/ })).toHaveLength(2);
    fireEvent.change(box, { target: { value: "north" } });
    fireEvent.keyDown(box, { key: "Enter" });
    expect(props.onOpen).toHaveBeenCalledWith("north");
    fireEvent.change(box, { target: { value: "zzz" } });
    expect(screen.getByText("No project matches")).toBeInTheDocument();
    fireEvent.keyDown(box, { key: "Escape" });
    fireEvent.keyDown(box, { key: "Escape" });
    expect(props.onSearchDone).toHaveBeenCalled();
  });

  it("newest and short times: the time today, the day this week, the date before", () => {
    expect(newestIn(ITEMS, "omar")).toMatchObject({ total: 7 });
    expect(newestIn(ITEMS, "omar").shown.map((i) => i.id)).toEqual(["o0", "o1", "o2", "o3", "o4"]);
    expect(shortWhen(at(0, 9), NOW)).toMatch(/^9:00\sAM$/);
    expect(shortWhen(at(2), NOW)).toBe(new Date(2026, 11, 22).toLocaleDateString([], { weekday: "short" }));
    expect(shortWhen(at(20), NOW)).toBe("4 Dec");
    expect(shortWhen(at(20), new Date(2027, 0, 20))).toBe("4 Dec 2026");
    expect(shortWhen(null, NOW)).toBe("");
  });
});

