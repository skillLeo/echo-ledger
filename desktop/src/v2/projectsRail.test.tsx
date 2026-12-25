// The rail's Projects opens All projects, never the New project dialog (owner's report, 24 Dec): the dialog opens only
// from + or a New project button, once for each press, also after Projects was left and opened again.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import MainApp from "../views/main/MainApp";
import { flushAsync, resetTauriMock, respond } from "../test/tauri";
import { makeEntitlements, makeItem, makeSettings, makeStatus } from "../test/fixtures";
import { resetEntitlementsForTests } from "../lib/entitlements";

vi.mock("@tauri-apps/api/core", async () => (await import("../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../test/tauri")).eventModule);

const rail = () => within(screen.getByRole("navigation", { name: "Main" }));
/** + : Record's menu, New project… (the app's New project, as the menu bar's and the palette's). */
const plusNewProject = () => {
  fireEvent.click(screen.getByRole("button", { name: "More ways to record" }));
  fireEvent.click(screen.getByRole("menuitem", { name: "New project…" }));
};
const settle = async () => {
  await act(flushAsync);
  await act(flushAsync);
};

function app(projects: { id: string; name: string }[]) {
  resetTauriMock();
  resetEntitlementsForTests(makeEntitlements());
  respond("app_status", makeStatus());
  respond("get_settings", makeSettings());
  respond("list_clients", { data: projects });
  respond("library_list", [makeItem("a", { title: "Weekly Zoom", source_app: "zoom" })]);
  respond("library_refresh", [makeItem("a", { title: "Weekly Zoom", source_app: "zoom" })]);
  respond("bin_list", { data: [] });
  respond("client_screens", null);
  respond("search_library", { data: [], next_page: null });
  respond("mic_users", []);
  respond("session_detail", {});
  respond("request_links", { data: [] });
  respond("account_get", { name: "Ayesha", email: "ayesha@example.test", email_verified: true, two_factor: false, google: false, created_at: null, deletes_at: null });
  respond("ui_flags", { ui_flags: { "ui_v2.shell": true }, ui_classic: false });
}

beforeEach(() => app([{ id: "c0", name: "Omar Jamaica Client" }]));

describe("Projects in the rail", () => {
  it("opens All projects, and after a New project from +, coming back to Projects opens no dialog", async () => {
    render(<MainApp />);
    await settle();
    await screen.findByRole("navigation", { name: "Main" }, { timeout: 15_000 });
    fireEvent.click(rail().getByRole("button", { name: "Projects" }));
    await settle();
    expect(await screen.findByRole("heading", { name: "Projects" }, { timeout: 10_000 })).toBeInTheDocument();
    expect(screen.queryByRole("dialog")).not.toBeInTheDocument();

    // + makes a project: its dialog, then Cancel.
    plusNewProject();
    await settle();
    const dialog = await screen.findByRole("dialog", { name: "New project" }, { timeout: 10_000 });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await settle();
    expect(screen.queryByRole("dialog")).not.toBeInTheDocument();

    // Away and back, twice: All projects each time, and no dialog.
    for (const _ of [1, 2]) {
      fireEvent.click(rail().getByRole("button", { name: "Library" }));
      await settle();
      fireEvent.click(rail().getByRole("button", { name: "Projects" }));
      await settle();
      expect(await screen.findByRole("heading", { name: "Projects" }, { timeout: 10_000 })).toBeInTheDocument();
      expect(screen.queryByRole("dialog")).not.toBeInTheDocument();
    }

    // + still works, once for each press.
    plusNewProject();
    await settle();
    expect(await screen.findByRole("dialog", { name: "New project" }, { timeout: 10_000 })).toBeInTheDocument();
  }, 90_000);
});

describe("Projects in the classic sidebar", () => {
  const sidebar = () => within(document.querySelector(".sidebar") as HTMLElement);

  it("opens the projects, and after a New project from Create, coming back to Projects opens no dialog", async () => {
    respond("ui_flags", { ui_flags: {}, ui_classic: true });
    render(<MainApp />);
    await settle();
    await screen.findByRole("button", { name: "Create" }, { timeout: 15_000 });
    fireEvent.click(screen.getByRole("button", { name: "Create" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "New project" }));
    await settle();
    const dialog = await screen.findByRole("dialog", { name: "New project" }, { timeout: 10_000 });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await settle();
    expect(screen.queryByRole("dialog")).not.toBeInTheDocument();
    for (const _ of [1, 2]) {
      fireEvent.click(sidebar().getByRole("button", { name: "Library" }));
      await settle();
      fireEvent.click(sidebar().getByRole("button", { name: "Projects" }));
      await settle();
      expect(await screen.findByRole("heading", { name: "Projects" }, { timeout: 10_000 })).toBeInTheDocument();
      expect(screen.queryByRole("dialog")).not.toBeInTheDocument();
    }
  }, 90_000);
});

describe("Projects with no project yet", () => {
  it.each([
    ["the new shell", { "ui_v2.shell": true }],
    ["the new shell and pages", { "ui_v2.shell": true, "ui_v2.ask": true }],
  ])("in %s: the rail opens the first-project page, three lines and one button, and no dialog until it is pressed", async (_, flags) => {
    app([]);
    respond("ui_flags", { ui_flags: flags, ui_classic: false });
    render(<MainApp />);
    await settle();
    await screen.findByRole("navigation", { name: "Main" }, { timeout: 15_000 });
    fireEvent.click(rail().getByRole("button", { name: "Projects" }));
    await settle();
    const empty = await screen.findByRole("region", { name: "No projects yet" }, { timeout: 10_000 });
    expect(within(empty).getAllByRole("listitem").map((li) => li.textContent)).toEqual([
      "Keep a client's calls, voice notes and files in one place.",
      "Calls can go in by themselves, with a filing rule.",
      "Ask questions about everything in it.",
    ]);
    expect(within(empty).getAllByRole("button").map((b) => b.textContent)).toEqual(["Create your first project"]);
    expect(screen.queryByRole("dialog")).not.toBeInTheDocument();
    fireEvent.click(within(empty).getByRole("button", { name: "Create your first project" }));
    await settle();
    expect(await screen.findByRole("dialog", { name: "New project" }, { timeout: 10_000 })).toBeInTheDocument();
  }, 90_000);
});
