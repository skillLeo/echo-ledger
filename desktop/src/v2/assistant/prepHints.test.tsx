// The names typed for a meeting are listened for, and while gt_numbers is on no number is (lib/hintWords.ts): with a number in
// a name, a quiet line under the field says what is listened for. The name is saved as it was typed.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen } from "@testing-library/react";
import { callsOf, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeEntitlements, makeSettings } from "../../test/fixtures";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import { setNumbersKept } from "../../lib/hintWords";
import type { AssistPrepV2 } from "../../lib/ipc";
import { PrepForm } from "./PrepForm";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const PREP = {
  id: "p1", meeting_type: "existing_client", title: "", counterpart: "", company: "", project_id: null, goals: "", done: "", not_done: "", to_discuss: "",
  instructions: "", hint_level: "natural", mode: "balanced", language_help: "off", scheduled_at: null, status: "draft", documents: [], my_name: "Sara",
  use_project: null, keep: null, items: [], limits: null, updated_at: "2026-12-03T09:00:00+00:00",
  prep: { status: "none", tier: null, model: null, built_at: null, error: null, notice: null, corrections_used: 0, corrections_left: 5 },
} as unknown as AssistPrepV2;
const heard = (name: string) => `We listen for “${name}”. Numbers are never suggested to the engine.`;

beforeEach(() => {
  setNumbersKept(true);
  resetTauriMock();
  localStorage.clear();
  resetEntitlementsForTests(makeEntitlements());
  respond("get_settings", makeSettings());
  respond("assist_answer_language", null);
  respond("assist_library_list", []);
  for (const command of ["assist_prep_save", "assist_prep_get", "assist_prep_set_fields"]) respond(command, PREP);
});
afterEach(() => setNumbersKept(false));

async function open() {
  render(<PrepForm kind="client" prep={PREP} projects={[]} callRef={null} entitlements={makeEntitlements()} tiersOn={false} profileName="Sara" onBack={vi.fn()} onStarted={vi.fn()} />);
  await act(flushAsync);
}

describe("a meeting's names with a number in them", () => {
  it.each([["With", "Khalid (2)", "Khalid", "counterpart"], ["Company", "Studio 54", "Studio", "company"]])("%s says what is listened for and keeps the name as typed", async (label, typed, name, field) => {
    await open();
    const input = screen.getByLabelText(label);
    expect(input).not.toHaveAccessibleDescription();
    fireEvent.change(input, { target: { value: typed } });
    expect(input).toHaveAccessibleDescription(heard(name));
    // Information, never an error.
    expect(input).not.toHaveAttribute("aria-invalid");
    fireEvent.blur(input);
    await act(flushAsync);
    expect(JSON.stringify(callsOf("assist_prep_save").at(-1))).toContain(`"${field}":${JSON.stringify(typed)}`);

    fireEvent.change(input, { target: { value: "Farah Khan" } });
    expect(input).not.toHaveAccessibleDescription();
  });

  it("Your name keeps its own line until a number is in it; a title is no name", async () => {
    await open();
    const mine = screen.getByLabelText("Your name");
    expect(mine).toHaveAccessibleDescription("How you introduce yourself.");
    fireEvent.change(mine, { target: { value: "Sara 7" } });
    expect(mine).toHaveAccessibleDescription(heard("Sara"));
    fireEvent.change(screen.getByLabelText("Title"), { target: { value: "Room 12" } });
    expect(screen.getByLabelText("Title")).not.toHaveAccessibleDescription();
  });

  it("every field stays as it was while the engines get numbers too", async () => {
    setNumbersKept(false);
    await open();
    const mine = screen.getByLabelText("Your name");
    fireEvent.change(mine, { target: { value: "Sara 7" } });
    expect(mine).toHaveAccessibleDescription("How you introduce yourself.");
    for (const label of ["With", "Company"]) {
      const input = screen.getByLabelText(label);
      fireEvent.change(input, { target: { value: "Studio 54" } });
      expect(input).not.toHaveAccessibleDescription();
    }
  });
});
