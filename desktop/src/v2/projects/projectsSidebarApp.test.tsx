// In the app: with projects_v2 the Projects panel is the redesigned sidebar, its search and New project in the panel's
// head; without it, today's panel.
import { describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import MainApp from "../../views/main/MainApp";
import { callsOf, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeEntitlements, makeItem, makeSettings, makeStatus } from "../../test/fixtures";
import { resetEntitlementsForTests } from "../../lib/entitlements";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const settle = async () => {
  await act(flushAsync);
  await act(flushAsync);
};
const ITEMS = [makeItem("a", { title: "Delivery dates", source_app: "zoom", client: { id: "c0", name: "Omar Jamaica Client" } as never })];

function app(flags: Record<string, boolean>) {
  resetTauriMock();
  localStorage.clear();
  resetEntitlementsForTests(makeEntitlements());
  respond("app_status", makeStatus());
  respond("get_settings", makeSettings());
  respond("list_clients", { data: [{ id: "c0", name: "Omar Jamaica Client", color_token: "green" }, { id: "c1", name: "Northwind" }] });
  respond("library_list", ITEMS);
  respond("library_refresh", ITEMS);
  respond("bin_list", { data: [] });
  respond("client_screens", null);
  respond("search_library", { data: [], next_page: null });
  respond("mic_users", []);
  respond("session_detail", {});
  respond("request_links", { data: [] });
  respond("account_get", { name: "Ayesha", email: "ayesha@example.test", email_verified: true, two_factor: false, google: false, created_at: null, deletes_at: null });
  respond("ui_flags", { ui_flags: { "ui_v2.shell": true, "ui_v2.library": true, "ui_v2.ask": true, ...flags }, ui_classic: false });
  respond("client_create", { data: { id: "c9", name: "Lagos Traders", color_token: "green", description: "Palm oil imports" } });
  respond("client_rule_add", { data: { id: 1, kind: "contact", value: "+234 803 555 0101" } });
  respond("client_workspace", { data: { client: { id: "c9", name: "Lagos Traders", ai_notes: true }, ai: { configured: true, spent_usd: 0, budget_usd: 5, client_spent_usd: 0 }, brief: null, memory: [], notes: [], files: [] } });
  respond("client_rules", { data: [] });
  respond("project_members", null);
}
const openProjects = async () => {
  render(<MainApp />);
  await settle();
  const rail = await screen.findByRole("navigation", { name: "Main" }, { timeout: 15_000 });
  fireEvent.click(within(rail).getByRole("button", { name: "Projects" }));
  await settle();
  // This window is a small one: the panel comes with its own button.
  fireEvent.click(document.querySelector(".el-titlerow__toggle")!);
  await settle();
  return await screen.findByRole("complementary", { name: "Projects panel" }, { timeout: 10_000 });
};

describe("the Projects panel in the app", () => {
  it("with projects_v2: All projects, the projects with their marks, a project's newest recordings, search and New project in the head", async () => {
    app({ projects_v2: true });
    respond("list_clients", { data: [{ id: "c0", name: "Omar Jamaica Client", color_token: "green" }, { id: "c1", name: "Northwind" }, { id: "c8", name: "Old Client", archived_at: "2026-12-01T10:00:00Z" }] });
    const panel = within(await openProjects());
    // The archived projects are read with the others (2.0.0-ai), each in Archived.
    expect(callsOf("list_clients").some((args) => args?.archived === true)).toBe(true);
    expect(panel.getByRole("button", { name: /Archived/ })).toBeInTheDocument();
    expect(await panel.findByRole("button", { name: "All projects" }, { timeout: 10_000 })).toHaveAttribute("aria-current", "page");
    const omar = panel.getByRole("button", { name: "Omar Jamaica Client" });
    expect(omar.querySelector(".el-project-icon")).toHaveClass("el-project-icon--green");
    fireEvent.click(panel.getByRole("button", { name: "Show Omar Jamaica Client's recordings" }));
    expect(panel.getByRole("button", { name: /Delivery dates/ })).toBeInTheDocument();
    fireEvent.click(panel.getByRole("button", { name: "Find a project" }));
    expect(panel.getByRole("searchbox", { name: "Find a project" })).toHaveFocus();
    // All projects is the page beside it: its tabs and cards.
    expect(await screen.findByRole("tab", { name: /Your projects/ }, { timeout: 10_000 })).toHaveAttribute("aria-selected", "true");
    // New project: the redesigned dialog; the project is made with its colour and line, then its filing rule, and opens.
    fireEvent.click(panel.getByRole("button", { name: "New project" }));
    await settle();
    const dialog = within(await screen.findByRole("dialog", { name: "New project" }, { timeout: 10_000 }));
    fireEvent.change(dialog.getByRole("textbox", { name: "Name" }), { target: { value: "Lagos Traders" } });
    fireEvent.click(dialog.getByRole("radio", { name: "Green" }));
    fireEvent.change(dialog.getByRole("textbox", { name: "What is this project?" }), { target: { value: "Palm oil imports" } });
    const from = dialog.queryByRole("textbox", { name: "Auto-file calls from" });
    if (from) fireEvent.change(from, { target: { value: "+234 803 555 0101" } });
    respond("list_clients", { data: [{ id: "c0", name: "Omar Jamaica Client", color_token: "green" }, { id: "c1", name: "Northwind" }, { id: "c9", name: "Lagos Traders", color_token: "green", description: "Palm oil imports" }] });
    fireEvent.click(dialog.getByRole("button", { name: "Create project" }));
    await settle();
    expect(callsOf("client_create")[0]).toMatchObject({ name: "Lagos Traders", parentId: null, looks: { color_token: "green", description: "Palm oil imports" } });
    if (from) expect(callsOf("client_rule_add")[0]).toEqual({ id: "c9", kind: "contact", value: "+234 803 555 0101" });
    expect(await screen.findByRole("tab", { name: "Overview" }, { timeout: 10_000 })).toHaveAttribute("aria-selected", "true");
  }, 120_000);

  it("in a small window New project closes the panel over the page, and its window has the keyboard", async () => {
    app({ projects_v2: true });
    const panel = await openProjects();
    expect(panel).toHaveClass("el-panel--flyout");
    fireEvent.click(within(panel).getByRole("button", { name: "New project" }));
    const dialog = within(await screen.findByRole("dialog", { name: "New project" }, { timeout: 10_000 }));
    await act(() => new Promise((r) => setTimeout(r, 10)));
    await settle();
    expect(screen.queryByTestId("nav-panel")).toBeNull();
    expect(dialog.getByRole("textbox", { name: "Name" })).toHaveFocus();
  }, 90_000);

  it("without it: today's panel, with no search button in its head", async () => {
    app({});
    const panel = within(await openProjects());
    expect(await panel.findByRole("button", { name: "Omar Jamaica Client" }, { timeout: 10_000 })).toBeInTheDocument();
    expect(panel.queryByRole("button", { name: "Find a project" })).toBeNull();
    expect(panel.queryByRole("button", { name: "Show Omar Jamaica Client's recordings" })).toBeNull();
    expect(document.querySelector(".el-pv2-side")).toBeNull();
    expect(callsOf("list_clients").every((args) => !args?.archived)).toBe(true);
  }, 90_000);
});
