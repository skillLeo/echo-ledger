// In the app: with projects_v2 the Projects panel is the redesigned sidebar, its search and New project in the panel's
// head; without it, today's panel.
import { describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import MainApp from "../../views/main/MainApp";
import { flushAsync, resetTauriMock, respond } from "../../test/tauri";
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
  respond("ui_flags", { ui_flags: { "ui_v2.shell": true, "ui_v2.library": true, ...flags }, ui_classic: false });
}
const openProjects = async () => {
  render(<MainApp />);
  await settle();
  const rail = await screen.findByRole("navigation", { name: "Main" }, { timeout: 15_000 });
  fireEvent.click(within(rail).getByRole("button", { name: "Projects" }));
  await settle();
  return await screen.findByRole("complementary", { name: "Projects panel" }, { timeout: 10_000 });
};

describe("the Projects panel in the app", () => {
  it("with projects_v2: All projects, the projects with their marks, a project's newest recordings, search and New project in the head", async () => {
    app({ projects_v2: true });
    const panel = within(await openProjects());
    expect(await panel.findByRole("button", { name: "All projects" }, { timeout: 10_000 })).toHaveAttribute("aria-current", "page");
    const omar = panel.getByRole("button", { name: "Omar Jamaica Client" });
    expect(omar.querySelector(".el-project-icon")).toHaveClass("el-project-icon--green");
    fireEvent.click(panel.getByRole("button", { name: "Show Omar Jamaica Client's recordings" }));
    expect(panel.getByRole("button", { name: /Delivery dates/ })).toBeInTheDocument();
    fireEvent.click(panel.getByRole("button", { name: "Find a project" }));
    expect(panel.getByRole("searchbox", { name: "Find a project" })).toHaveFocus();
    fireEvent.click(panel.getByRole("button", { name: "New project" }));
    await settle();
    expect(await screen.findByRole("dialog", { name: "New project" }, { timeout: 10_000 })).toBeInTheDocument();
  }, 90_000);

  it("without it: today's panel, with no search button in its head", async () => {
    app({});
    const panel = within(await openProjects());
    expect(await panel.findByRole("button", { name: "Omar Jamaica Client" }, { timeout: 10_000 })).toBeInTheDocument();
    expect(panel.queryByRole("button", { name: "Find a project" })).toBeNull();
    expect(panel.queryByRole("button", { name: "Show Omar Jamaica Client's recordings" })).toBeNull();
    expect(document.querySelector(".el-pv2-side")).toBeNull();
  }, 90_000);
});
