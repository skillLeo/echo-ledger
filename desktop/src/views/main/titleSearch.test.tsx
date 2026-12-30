// UX-20: the title row's search of everything. Under the row's field, 560 px wide, in groups: Recordings (a title or a
// transcript that matches, the words marked, and "Show all in the list"), Projects, Ask, Settings, Commands (the
// palette's and the action list's, UX-21). Arrow keys and Enter choose; Esc closes.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, createEvent, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { CommandPalette, rowPlacement } from "./CommandPalette";
import { callsOf, fail, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeItem, makeRecording, makeStatus } from "../../test/fixtures";
import { registerAction } from "../../v2/actions/registry";
import { SearchField } from "../../v2/components/fields";
import { MenuList } from "../../v2/components/Menu";
import { TitleRow } from "../../v2/shell/TitleRow";
import type { ClientFolder } from "../../lib/ipc";
import { ProjectPicker } from "./ProjectDialogs";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

beforeEach(() => resetTauriMock());
const offs: (() => void)[] = [];
afterEach(() => offs.splice(0).forEach((off) => off()));

function search(over: Partial<Parameters<typeof CommandPalette>[0]> = {}) {
  respond("search_library", { data: [
    { session: makeItem("s1", { title: "Acme kickoff" }), hit_count: 1,
      hits: [{ transcript_id: "t", kind: "final", segment_index: 1, start_ms: 65_000, end_ms: 66_000, speaker: "Client", snippet: "acme pays the invoice", highlights: [[0, 4]] }] },
  ], next_page: null });
  const props = {
    status: makeStatus(), onClose: vi.fn(), onGo: vi.fn(), run: vi.fn(), onOpenRecording: vi.fn(), look: "v2" as const, inRow: true,
    pages: [
      { id: "project-p1", label: "Acme Holdings", group: "Projects", keywords: "project client", open: vi.fn() },
      { id: "projects", label: "Projects", keywords: "clients folders", open: vi.fn() },
      { id: "activity", label: "Activity", keywords: "notifications bell", open: vi.fn() },
    ],
    settings: (q: string) => (/acme/i.test(q) ? [{ id: "acme-sync", title: "Acme sync", breadcrumb: "Account › Devices", open: vi.fn() }] : []),
    onShowAll: vi.fn(), onAsk: vi.fn(), ...over,
  };
  render(<CommandPalette {...props} />);
  return props;
}
const groups = () => screen.getAllByRole("group").map((g) => g.getAttribute("aria-labelledby") && document.getElementById(g.getAttribute("aria-labelledby")!)!.textContent);
const group = (name: string) => within(screen.getAllByRole("group").find((g) => document.getElementById(g.getAttribute("aria-labelledby")!)!.textContent === name)!);

describe("the title row's search of everything (UX-20)", () => {
  it("groups what it finds: Recordings, Projects, Ask, Settings, Commands", async () => {
    search();
    fireEvent.change(screen.getByRole("combobox"), { target: { value: "acme" } });
    await screen.findByRole("option", { name: /Acme kickoff/ });
    expect(groups()).toEqual(["Recordings", "Projects", "Ask", "Settings"]);
    expect(group("Projects").getByRole("option", { name: /Acme Holdings/ })).toBeInTheDocument();
    expect(group("Settings").getByRole("option", { name: /Acme sync/ })).toBeInTheDocument();
    fireEvent.change(screen.getByRole("combobox"), { target: { value: "activity" } });
    expect(groups()).toContain("Commands");
    expect(group("Commands").getByRole("option", { name: /Go to Activity/ })).toBeInTheDocument();
  });

  it("a recording found by its title or its transcript, the words marked", async () => {
    const p = search();
    fireEvent.change(screen.getByRole("combobox"), { target: { value: "acme" } });
    const row = await screen.findByRole("option", { name: /Acme kickoff/ });
    const marks = [...row.querySelectorAll("mark")].map((m) => m.textContent);
    expect(marks).toEqual(["Acme", "acme"]);
    fireEvent.mouseDown(row);
    expect(p.onOpenRecording).toHaveBeenCalledWith("s1", 65_000);
  });

  it("\"Show all in the list\" turns the Library into the results", async () => {
    const p = search();
    fireEvent.change(screen.getByRole("combobox"), { target: { value: "invoice" } });
    // It comes with the recordings found, under them.
    await screen.findByRole("option", { name: /Acme kickoff/ });
    const all = group("Recordings").getByRole("option", { name: "Show all in the list" });
    fireEvent.mouseDown(all);
    expect(p.onShowAll).toHaveBeenCalledWith("invoice");
    expect(p.onClose).toHaveBeenCalled();
  });

  it("Ask: asks the projects what was typed", async () => {
    const p = search();
    fireEvent.change(screen.getByRole("combobox"), { target: { value: "what did acme agree" } });
    fireEvent.mouseDown(group("Ask").getByRole("option", { name: "Ask about “what did acme agree”" }));
    expect(p.onAsk).toHaveBeenCalledWith("what did acme agree");
  });

  it("Commands include the action list's commands this window can run now (UX-21)", () => {
    const run = vi.fn();
    offs.push(registerAction("file.importAudio", run));
    search();
    fireEvent.change(screen.getByRole("combobox"), { target: { value: "import" } });
    const row = group("Commands").getByRole("option", { name: /Import audio files…/ });
    fireEvent.mouseDown(row);
    expect(run).toHaveBeenCalledTimes(1);
    // One the window has no way to run is not listed.
    fireEvent.change(screen.getByRole("combobox"), { target: { value: "print transcript" } });
    expect(screen.queryByRole("option", { name: /Print transcript/ })).toBeNull();
  });

  it("over a paused recording there is no Pause recording, which would let it go on: Resume recording, once, and only by its own words", () => {
    const toggle = vi.fn();
    offs.push(registerAction("live.pauseRecording", toggle));
    const p = search({ status: makeStatus({ recording: makeRecording(), paused: true }), actionState: { canRecord: true, recording: true } });
    const input = screen.getByRole("combobox");
    for (const typed of ["pause", "pause recording"]) {
      fireEvent.change(input, { target: { value: typed } });
      expect(screen.queryByRole("option", { name: /(Pause|Resume) recording/ })).toBeNull();
      fireEvent.keyDown(input, { key: "Enter" });
    }
    expect(toggle).not.toHaveBeenCalled();
    expect(p.run).not.toHaveBeenCalled();
    fireEvent.change(input, { target: { value: "resume" } });
    expect(screen.getAllByRole("option", { name: /Resume recording/ })).toHaveLength(1);
    expect(markedRow()).toHaveTextContent("Resume recording");
  });

  it("while captions are on, the action list's row says Hide captions, for Show captions would turn them off", () => {
    offs.push(registerAction("live.captions", vi.fn()));
    search({ status: makeStatus({ recording: makeRecording(), captionsLive: true }), actionState: { canRecord: true, recording: true } });
    const input = screen.getByRole("combobox");
    fireEvent.change(input, { target: { value: "captions" } });
    expect(group("Commands").getByRole("option", { name: /Hide captions/ })).toBeInTheDocument();
    expect(screen.queryByRole("option", { name: /Show captions/ })).toBeNull();
    fireEvent.change(input, { target: { value: "show captions" } });
    expect(screen.queryByRole("option", { name: /(Show|Hide) captions/ })).toBeNull();
  });

  it("opened from Search with nothing typed, no row is highlighted, so Enter runs nothing (Record is never one key away)", () => {
    const p = search();
    const input = screen.getByRole("combobox");
    const options = screen.getAllByRole("option");
    expect(options.length).toBeGreaterThan(1);
    expect(screen.queryByRole("option", { selected: true })).toBeNull();
    expect(input).not.toHaveAttribute("aria-activedescendant");
    fireEvent.keyDown(input, { key: "Enter" });
    expect(p.run).not.toHaveBeenCalled();
    expect(p.onGo).not.toHaveBeenCalled();
    expect(p.onClose).not.toHaveBeenCalled();
    p.pages.forEach((page) => expect(page.open).not.toHaveBeenCalled());
    // The arrows start the choice: down at the first row, up at the last.
    fireEvent.keyDown(input, { key: "ArrowDown" });
    expect(screen.getByRole("option", { selected: true })).toBe(screen.getAllByRole("option")[0]);
    cleanup();
    search();
    fireEvent.keyDown(screen.getByRole("combobox"), { key: "ArrowUp" });
    const shown = screen.getAllByRole("option");
    expect(screen.getByRole("option", { selected: true })).toBe(shown[shown.length - 1]);
    // Typing gives the best match the highlight again.
    fireEvent.change(screen.getByRole("combobox"), { target: { value: "acme" } });
    expect(screen.getByRole("option", { selected: true })).toHaveTextContent("Acme Holdings");
    // Cmd+K (not the title row) keeps its default: the best row is highlighted on open.
    cleanup();
    search({ inRow: false });
    expect(screen.getByRole("option", { selected: true })).toBeTruthy();
  });

  it("arrow keys and Enter choose (from the first row, a recording as soon as it is found); Esc closes", async () => {
    const p = search();
    const input = screen.getByRole("combobox");
    fireEvent.change(input, { target: { value: "acme" } });
    // The first row is marked: the project, until a recording comes in above it.
    expect(screen.getByRole("option", { selected: true })).toHaveTextContent("Acme Holdings");
    await screen.findByRole("option", { name: /Acme kickoff/ });
    expect(screen.getByRole("option", { selected: true })).toHaveTextContent("Acme kickoff");
    expect(screen.getByRole("option", { selected: true })).toBe(screen.getAllByRole("option")[0]);
    fireEvent.keyDown(input, { key: "ArrowDown" });
    expect(screen.getByRole("option", { selected: true })).toHaveTextContent("Show all in the list");
    fireEvent.keyDown(input, { key: "ArrowDown" });
    expect(screen.getByRole("option", { selected: true })).toHaveTextContent("Acme Holdings");
    fireEvent.keyDown(input, { key: "ArrowDown" });
    expect(screen.getByRole("option", { selected: true })).toHaveTextContent(/^Ask about/);
    fireEvent.keyDown(input, { key: "ArrowUp" });
    fireEvent.keyDown(input, { key: "Enter" });
    expect(p.pages[0].open).toHaveBeenCalled();
    fireEvent.keyDown(input, { key: "Escape" });
    expect(p.onClose).toHaveBeenCalled();
  });

  // What stands first is marked, and Enter runs the marked row (customer, 30 Dec: "call" marked a setting further down).
  const callRows = {
    pages: [{ id: "project-p2", label: "Invoices", group: "Projects", keywords: "project client", open: vi.fn() }],
    settings: (q: string) => (/^call/i.test(q) ? [
      { id: "after", title: "After each call", breadcrumb: "Recording", open: vi.fn() },
      { id: "calls", title: "Calls & meetings", breadcrumb: "Recording", open: vi.fn() },
    ] : []),
  };
  const callFound = () => respond("search_library", { data: [{ session: makeItem("c1", { title: "Call with +92 300 1234567" }), hit_count: 1,
    hits: [{ transcript_id: "t", kind: "final", segment_index: 1, start_ms: 84_000, end_ms: 86_000, speaker: "Client", snippet: "the invoice before the call", highlights: [[4, 7]] }] }], next_page: null });
  const markedRow = () => screen.queryByRole("option", { selected: true });
  const firstRow = () => screen.getAllByRole("option")[0];

  it("a recording that comes in above a setting or a project takes the mark, and Enter opens it", async () => {
    for (const [words, there] of [["call", "Calls & meetings"], ["invoice", "Invoices"]]) {
      const p = search(callRows);
      callFound();
      const input = screen.getByRole("combobox");
      fireEvent.change(input, { target: { value: words } });
      // At once: the best of what this app knows itself, at the top.
      expect(markedRow()).toHaveTextContent(there);
      expect(markedRow()).toBe(firstRow());
      await screen.findByRole("option", { name: /Call with/ });
      expect(markedRow(), words).toHaveTextContent("Call with +92 300 1234567");
      expect(markedRow()).toBe(firstRow());
      fireEvent.keyDown(input, { key: "Enter" });
      expect(p.onOpenRecording).toHaveBeenCalledWith("c1", 84_000);
      expect(callRows.pages[0].open).not.toHaveBeenCalled();
      cleanup();
    }
  });

  it("the mark stays on a row the mouse was moved over, also the one already marked; another letter gives it back to the first row", async () => {
    for (const name of [/^Calls & meetings/, /^After each call/]) {
      search(callRows);
      callFound();
      const input = screen.getByRole("combobox");
      fireEvent.change(input, { target: { value: "call" } });
      [40, 44].forEach((x) => fireEvent.mouseMove(screen.getByRole("option", { name }), { clientX: x, clientY: 90 }));
      expect(markedRow()).toHaveAccessibleName(name);
      await screen.findByRole("option", { name: /Call with/ });
      expect(markedRow()).toHaveAccessibleName(name);
      fireEvent.change(input, { target: { value: "calls" } });
      await waitFor(() => expect(markedRow()).toHaveTextContent("Call with +92 300 1234567"));
      expect(markedRow()).toBe(firstRow());
      cleanup();
    }
  });

  it("a mouse that lies still over the rows is no choice: the recording that comes in takes the mark", async () => {
    search(callRows);
    callFound();
    fireEvent.change(screen.getByRole("combobox"), { target: { value: "call" } });
    [1, 2].forEach(() => fireEvent.mouseMove(screen.getByRole("option", { name: /^After each call/ }), { clientX: 40, clientY: 90 }));
    await screen.findByRole("option", { name: /Call with/ });
    expect(markedRow()).toHaveTextContent("Call with +92 300 1234567");
  });

  it("the group with the best match stands first, so no weaker match is above the marked row", () => {
    const newProject = vi.fn();
    const weaker = vi.fn();
    search({ extra: { newProject }, settings: () => [{ id: "help", title: "Help", breadcrumb: "About & help", open: weaker }] });
    const input = screen.getByRole("combobox");
    fireEvent.change(input, { target: { value: "new" } });
    expect(groups()).toEqual(["Commands", "Ask", "Settings"]);
    expect(firstRow()).toHaveTextContent("New project");
    expect(markedRow()).toBe(firstRow());
    fireEvent.keyDown(input, { key: "Enter" });
    expect(newProject).toHaveBeenCalledTimes(1);
    expect(weaker).not.toHaveBeenCalled();
  });

  it("a recording found for the words before goes at once when the new words aren't in it, so Enter never opens it for them", async () => {
    const p = search({ pages: [] });
    respond("search_library", { data: [
      { session: makeItem("r1", { title: "Recap of Monday" }), hit_count: 1, hits: [] },
      { session: makeItem("r2", { title: "Record label contract" }), hit_count: 1, hits: [] },
    ], next_page: null });
    const input = screen.getByRole("combobox");
    fireEvent.change(input, { target: { value: "rec" } });
    await screen.findByRole("option", { name: /Recap of Monday/ });
    expect(markedRow()).toHaveTextContent("Recap of Monday");
    fireEvent.change(input, { target: { value: "record" } });
    expect(screen.queryByRole("option", { name: /Recap of Monday/ })).toBeNull();
    expect(markedRow()).toHaveTextContent("Record label contract");
    fireEvent.keyDown(input, { key: "Enter" });
    expect(p.onOpenRecording).toHaveBeenCalledTimes(1);
    expect(p.onOpenRecording).toHaveBeenCalledWith("r2", 0);
  });

  /** Enter as the browser hands it over: pressed at `at` (the page's own clock), handled now. */
  const enterPressedAt = (input: HTMLElement, at: number) => {
    const press = createEvent.keyDown(input, { key: "Enter" });
    Object.defineProperty(press, "timeStamp", { value: at });
    fireEvent(input, press);
  };
  /** "record" typed with Record marked, and the recordings' answer in the test's hand. */
  const recordTyped = async (over: Parameters<typeof search>[0] = {}) => {
    const p = search({ pages: [], ...over });
    let back: (found: unknown) => void = () => undefined;
    respondWith("search_library", () => new Promise((done) => { back = done; }));
    const input = screen.getByRole("combobox");
    fireEvent.change(input, { target: { value: "record" } });
    expect(markedRow()).toHaveTextContent(/^Record( now)?$/);
    const asked = callsOf("search_library").length;
    await waitFor(() => expect(callsOf("search_library").length).toBeGreaterThan(asked));
    return { p, input, found: () => act(async () => back({ data: [{ session: makeItem("r1", { title: "Record label contract" }), hit_count: 1, hits: [] }], next_page: null })) };
  };

  it("Enter with a recording marked opens it and never starts the microphone", async () => {
    const { p, input, found } = await recordTyped();
    await found();
    await waitFor(() => expect(markedRow()).toHaveTextContent("Record label contract"));
    enterPressedAt(input, performance.now());
    expect(p.onOpenRecording).toHaveBeenCalledWith("r1", 0);
    expect(p.run).not.toHaveBeenCalled();
  });

  it("Enter pressed while Record was the marked row on the screen records, though the recordings come in before the key is handled", async () => {
    const { p, input, found } = await recordTyped();
    const pressed = performance.now();
    await found();
    await waitFor(() => expect(markedRow()).toHaveTextContent("Record label contract"));
    enterPressedAt(input, pressed);
    expect(p.run).toHaveBeenCalledTimes(1);
    expect(p.onOpenRecording).not.toHaveBeenCalled();
  });

  it("recordings that are back but not drawn yet mark nothing: the list changes in the window's next frame, never before it", async () => {
    const frames: FrameRequestCallback[] = [];
    const next = vi.spyOn(window, "requestAnimationFrame").mockImplementation((draw) => frames.push(draw));
    try {
      const { p, input, found } = await recordTyped();
      await found();
      expect(markedRow()).toHaveTextContent(/^Record( now)?$/);
      expect(frames).toHaveLength(1);
      act(() => frames[0](performance.now()));
      expect(markedRow()).toHaveTextContent("Record label contract");
      fireEvent.keyDown(input, { key: "Enter" });
      expect(p.onOpenRecording).toHaveBeenCalledWith("r1", 0);
      expect(p.run).not.toHaveBeenCalled();
    } finally {
      next.mockRestore();
    }
  });

  it("Enter pressed on Stop recording just as the recording ends by itself starts no new one", () => {
    const props = { onClose: vi.fn(), onGo: vi.fn(), run: vi.fn(), onOpenRecording: vi.fn() };
    const { rerender } = render(<CommandPalette {...props} status={makeStatus({ recording: makeRecording() })} />);
    const input = screen.getByRole("combobox");
    fireEvent.change(input, { target: { value: "record" } });
    fireEvent.change(input, { target: { value: "recording" } });
    expect(markedRow()).toHaveTextContent("Stop recording");
    const pressed = performance.now() - 1;
    rerender(<CommandPalette {...props} status={makeStatus()} />);
    expect(markedRow()).toHaveTextContent("Record now");
    enterPressedAt(input, pressed);
    expect(props.run).not.toHaveBeenCalled();
    expect(props.onClose).not.toHaveBeenCalled();
    // Seen and pressed: it records.
    enterPressedAt(input, performance.now() + 1);
    expect(props.run).toHaveBeenCalledTimes(1);
  });

  it("Enter pressed on Stop and save voice note just as the note ends by itself starts no new one, whether the arrows or the mouse chose the row", () => {
    const note = makeStatus({ recording: makeRecording({ mode: "mic_note", sourceApp: "voice_note" }) });
    for (const chooseIt of [
      (input: HTMLElement) => { for (let i = 0; i < 9 && !markedRow()?.textContent?.startsWith("Stop and save"); i++) fireEvent.keyDown(input, { key: "ArrowDown" }); },
      () => [10, 14].forEach((at) => fireEvent.mouseMove(screen.getByRole("option", { name: "Stop and save voice note" }), { clientX: at, clientY: 60 })),
    ]) {
      const props = { onClose: vi.fn(), onGo: vi.fn(), run: vi.fn(), onOpenRecording: vi.fn() };
      const { rerender } = render(<CommandPalette {...props} status={note} />);
      const input = screen.getByRole("combobox");
      fireEvent.change(input, { target: { value: "voice note" } });
      chooseIt(input);
      expect(markedRow()).toHaveTextContent("Stop and save voice note");
      const pressed = performance.now() - 1;
      rerender(<CommandPalette {...props} status={makeStatus()} />);
      expect(screen.getByRole("option", { name: "Record a voice note" })).toBeInTheDocument();
      enterPressedAt(input, pressed);
      expect(props.run).not.toHaveBeenCalled();
      expect(props.onClose).not.toHaveBeenCalled();
      cleanup();
    }
  });

  it("Enter pressed on Turn captions off just as the call ends starts no recording: Turn captions on would", () => {
    const props = { onClose: vi.fn(), onGo: vi.fn(), run: vi.fn(), onOpenRecording: vi.fn() };
    const { rerender } = render(<CommandPalette {...props} status={makeStatus({ recording: makeRecording(), captionsLive: true })} />);
    const input = screen.getByRole("combobox");
    fireEvent.change(input, { target: { value: "captions" } });
    expect(markedRow()).toHaveTextContent("Turn captions off");
    const pressed = performance.now() - 1;
    rerender(<CommandPalette {...props} status={makeStatus()} />);
    expect(markedRow()).toHaveTextContent("Turn captions on");
    enterPressedAt(input, pressed);
    expect(props.run).not.toHaveBeenCalled();
    expect(props.onClose).not.toHaveBeenCalled();
  });

  it("Enter pressed on Stop recording runs nothing either when the recording ends and then a recording is found, both before the key is handled", async () => {
    respond("search_library", { data: [{ session: makeItem("r1", { title: "Recording rights" }), hit_count: 1, hits: [] }], next_page: null });
    const props = { onClose: vi.fn(), onGo: vi.fn(), run: vi.fn(), onOpenRecording: vi.fn(), look: "v2" as const, inRow: true };
    const { rerender } = render(<CommandPalette {...props} status={makeStatus({ recording: makeRecording() })} />);
    const input = screen.getByRole("combobox");
    fireEvent.change(input, { target: { value: "recording" } });
    expect(markedRow()).toHaveTextContent("Stop recording");
    const pressed = performance.now();
    rerender(<CommandPalette {...props} status={makeStatus()} />);
    expect(markedRow()).toHaveTextContent(/^Record$/);
    await waitFor(() => expect(markedRow()).toHaveTextContent("Recording rights"));
    enterPressedAt(input, pressed);
    expect(props.run).not.toHaveBeenCalled();
    expect(props.onOpenRecording).not.toHaveBeenCalled();
  });

  it("the window hung for a second or longer after Enter was pressed, and another row is marked by then: nothing runs, however often it was pressed", async () => {
    const props = { onClose: vi.fn(), onGo: vi.fn(), run: vi.fn(), onOpenRecording: vi.fn() };
    const { rerender } = render(<CommandPalette {...props} status={makeStatus({ recording: makeRecording() })} />);
    const input = screen.getByRole("combobox");
    fireEvent.change(input, { target: { value: "recording" } });
    expect(markedRow()).toHaveTextContent("Stop recording");
    rerender(<CommandPalette {...props} status={makeStatus()} />);
    expect(markedRow()).toHaveTextContent("Record now");
    for (const waited of [5_000, 1_500, 1_000]) enterPressedAt(input, performance.now() - waited);
    expect(props.run).not.toHaveBeenCalled();
    expect(props.onClose).not.toHaveBeenCalled();
    // The recordings came in meanwhile: it opens none of them either.
    cleanup();
    const { p, input: field, found } = await recordTyped();
    await found();
    await waitFor(() => expect(markedRow()).toHaveTextContent("Record label contract"));
    enterPressedAt(field, performance.now() - 1_500);
    expect(p.run).not.toHaveBeenCalled();
    expect(p.onOpenRecording).not.toHaveBeenCalled();
  });

  it("the row chosen with the arrows stays chosen when recordings arrive above it", async () => {
    const p = search();
    const input = screen.getByRole("combobox");
    fireEvent.change(input, { target: { value: "acme" } });
    // Before the recordings' answer: Acme Holdings (best), then Ask.
    expect(screen.getByRole("option", { selected: true })).toHaveTextContent("Acme Holdings");
    fireEvent.keyDown(input, { key: "ArrowDown" });
    expect(screen.getByRole("option", { selected: true })).toHaveTextContent(/^Ask about/);
    // The recordings come in above (the first group): the same row stays chosen, and Enter runs it.
    await screen.findByRole("option", { name: /Acme kickoff/ });
    expect(screen.getByRole("option", { selected: true })).toHaveTextContent(/^Ask about/);
    fireEvent.keyDown(input, { key: "Enter" });
    expect(p.onAsk).toHaveBeenCalledWith("acme");
    expect(p.onOpenRecording).not.toHaveBeenCalled();
  });

  it("a chosen row that goes away gives the choice back to the best match (the same words typed)", async () => {
    offs.push(registerAction("file.newRecording", () => undefined));
    const props = { status: makeStatus(), onClose: vi.fn(), onGo: vi.fn(), run: vi.fn(), onOpenRecording: vi.fn(), look: "v2" as const, inRow: true,
      onShowAll: vi.fn(), onAsk: vi.fn(), actionState: { canRecord: true, recording: false } };
    respond("search_library", { data: [], next_page: null });
    const { rerender } = render(<CommandPalette {...props} />);
    const input = screen.getByRole("combobox");
    fireEvent.change(input, { target: { value: "record now" } });
    // Chosen with the arrows: away from Record now and back to it.
    fireEvent.keyDown(input, { key: "ArrowDown" });
    fireEvent.keyDown(input, { key: "ArrowUp" });
    expect(screen.getByRole("option", { selected: true })).toHaveTextContent("Record now");
    // A recording starts: Record now goes from the list; the best match is chosen instead.
    rerender(<CommandPalette {...props} status={makeStatus({ recording: makeRecording() })} actionState={{ canRecord: true, recording: true }} />);
    expect(screen.queryByRole("option", { name: /^Record now/ })).toBeNull();
    // Nothing else is left: Ask, as soon as the recordings' search has found nothing either.
    await waitFor(() => expect(screen.getByRole("option", { selected: true })).toHaveTextContent(/^Ask about/));
  });

  it("a word only recordings have: the found recording is marked, not Ask, and Enter opens it", async () => {
    const p = search();
    const input = screen.getByRole("combobox");
    fireEvent.change(input, { target: { value: "invoice" } });
    // Until the search is back only Ask is there, and it is not marked: nothing was said to be found yet.
    expect(screen.getAllByRole("option").map((o) => o.textContent)).toEqual(["Ask about “invoice”"]);
    expect(screen.queryByRole("option", { selected: true })).toBeNull();
    expect(screen.getByRole("status")).toHaveTextContent("Searching recordings and transcripts…");
    await screen.findByRole("option", { name: /Acme kickoff/ });
    expect(screen.queryByRole("status")).toBeNull();
    expect(screen.getByRole("option", { selected: true })).toHaveTextContent("Acme kickoff");
    fireEvent.keyDown(input, { key: "Enter" });
    expect(p.onOpenRecording).toHaveBeenCalledWith("s1", 65_000);
    expect(p.onAsk).not.toHaveBeenCalled();
  });

  it("nothing found: it says so, with no \"Show all in the list\"; Ask is the one row left, and Enter asks", async () => {
    const p = search();
    respond("search_library", { data: [], next_page: null });
    const input = screen.getByRole("combobox");
    fireEvent.change(input, { target: { value: "qqzz" } });
    await waitFor(() => expect(screen.getByRole("status")).toHaveTextContent("Nothing matches “qqzz” in recordings, transcripts, settings or pages."));
    expect(screen.getAllByRole("option").map((o) => o.textContent)).toEqual(["Ask about “qqzz”"]);
    expect(screen.getByRole("option", { selected: true })).toHaveTextContent(/^Ask about/);
    fireEvent.keyDown(input, { key: "Enter" });
    expect(p.onAsk).toHaveBeenCalledWith("qqzz");
  });

  it("the recordings' search did not come back (no connection): it says so, never \"Nothing matches\", and an Enter pressed before runs nothing", async () => {
    const p = search();
    fail("search_library", "You're offline. Check your internet connection and try again.");
    const input = screen.getByRole("combobox");
    fireEvent.change(input, { target: { value: "budget" } });
    fireEvent.keyDown(input, { key: "Enter" });
    await waitFor(() => expect(screen.getByRole("status")).toHaveTextContent("Couldn't search your recordings. Try again in a moment."));
    expect(screen.queryByText(/Nothing matches/)).toBeNull();
    expect(p.onAsk).not.toHaveBeenCalled();
    // Other rows found: the line stands under them, so no row moves.
    fireEvent.change(input, { target: { value: "acme" } });
    await waitFor(() => expect(screen.getByRole("status")).toHaveTextContent("Couldn't search your recordings. Try again in a moment."));
    const project = screen.getByRole("option", { name: /Acme Holdings/ });
    expect(project.compareDocumentPosition(screen.getByRole("status")) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    // The connection is back: the next search finds, and the line goes.
    respond("search_library", { data: [{ session: makeItem("s1", { title: "Acme kickoff" }), hit_count: 1, hits: [] }], next_page: null });
    fireEvent.change(input, { target: { value: "acme k" } });
    await screen.findByRole("option", { name: /Acme kickoff/ });
    expect(screen.queryByRole("status")).toBeNull();
  });

  it("Enter pressed before the search is back waits for it: the found recording opens, or Ask when nothing was found; typing on calls it off", async () => {
    const p = search();
    const input = screen.getByRole("combobox");
    fireEvent.change(input, { target: { value: "invoice" } });
    fireEvent.keyDown(input, { key: "Enter" });
    expect(p.onClose).not.toHaveBeenCalled();
    await waitFor(() => expect(p.onOpenRecording).toHaveBeenCalledWith("s1", 65_000));
    expect(p.onAsk).not.toHaveBeenCalled();
    cleanup();
    const second = search();
    respond("search_library", { data: [], next_page: null });
    fireEvent.change(screen.getByRole("combobox"), { target: { value: "what was agreed" } });
    fireEvent.keyDown(screen.getByRole("combobox"), { key: "Enter" });
    await waitFor(() => expect(second.onAsk).toHaveBeenCalledWith("what was agreed"));
    cleanup();
    const third = search();
    fireEvent.change(screen.getByRole("combobox"), { target: { value: "invoi" } });
    fireEvent.keyDown(screen.getByRole("combobox"), { key: "Enter" });
    fireEvent.change(screen.getByRole("combobox"), { target: { value: "invoice" } });
    await screen.findByRole("option", { name: /Acme kickoff/ });
    expect(third.onOpenRecording).not.toHaveBeenCalled();
  });

  it("× while an Enter waits for the search calls it off: with every command listed again, no recording starts or stops by itself", async () => {
    for (const recording of [null, makeRecording()]) {
      for (const inRow of [false, true]) {
        const p = search({ status: makeStatus({ recording }), inRow });
        respond("search_library", { data: [], next_page: null });
        const input = screen.getByRole("combobox");
        fireEvent.change(input, { target: { value: "qqzz" } });
        fireEvent.keyDown(input, { key: "Enter" });
        fireEvent.click(screen.getByRole("button", { name: "Clear" }));
        expect(screen.getByRole("option", { name: recording ? "Stop recording" : "Record" })).toBeInTheDocument();
        await act(() => new Promise((done) => setTimeout(done, 300)));
        expect(p.run).not.toHaveBeenCalled();
        expect(p.onClose).not.toHaveBeenCalled();
        cleanup();
      }
    }
  });

  it("an Enter that waits never runs a command, also when its words name one by then", async () => {
    let back: (found: unknown) => void = () => undefined;
    respondWith("search_library", () => new Promise((done) => { back = done; }));
    const props = { onClose: vi.fn(), onGo: vi.fn(), run: vi.fn(), onOpenRecording: vi.fn(), look: "v2" as const };
    const { rerender } = render(<CommandPalette {...props} status={makeStatus()} />);
    const input = screen.getByRole("combobox");
    fireEvent.change(input, { target: { value: "stop" } });
    expect(screen.queryAllByRole("option")).toHaveLength(0);
    fireEvent.keyDown(input, { key: "Enter" });
    await waitFor(() => expect(callsOf("search_library")).toHaveLength(1));
    // A call begins to be recorded meanwhile.
    rerender(<CommandPalette {...props} status={makeStatus({ recording: makeRecording() })} />);
    expect(screen.getByRole("option", { selected: true })).toHaveTextContent("Stop recording");
    await act(async () => back({ data: [], next_page: null }));
    expect(props.run).not.toHaveBeenCalled();
    // Seen and pressed: it stops.
    fireEvent.keyDown(input, { key: "Enter" });
    expect(props.run).toHaveBeenCalledTimes(1);
  });

  it("a row chosen while an Enter waits calls it off: only its own Enter runs it", async () => {
    const chosen = {
      arrows: (input: HTMLElement) => fireEvent.keyDown(input, { key: "ArrowDown" }),
      pointer: () => [40, 44].forEach((x) => fireEvent.mouseMove(screen.getByRole("option", { name: /^Ask about/ }), { clientX: x, clientY: 90 })),
    };
    for (const choose of Object.values(chosen)) {
      const p = search();
      respond("search_library", { data: [], next_page: null });
      const input = screen.getByRole("combobox");
      fireEvent.change(input, { target: { value: "what was agreed" } });
      fireEvent.keyDown(input, { key: "Enter" });
      choose(input);
      expect(screen.getByRole("option", { selected: true })).toHaveTextContent(/^Ask about/);
      await waitFor(() => expect(screen.getByRole("status")).toHaveTextContent(/^Nothing matches/));
      expect(p.onAsk).not.toHaveBeenCalled();
      fireEvent.keyDown(input, { key: "Enter" });
      expect(p.onAsk).toHaveBeenCalledWith("what was agreed");
      cleanup();
    }
  });

  it("focus goes back to the field it was opened from on Esc or a press outside, not after a choice that goes somewhere", () => {
    const field = document.createElement("button");
    field.className = "el-titlerow__search";
    field.textContent = "Search recordings";
    document.body.append(field);
    try {
      field.focus();
      const first = search();
      fireEvent.keyDown(screen.getByRole("combobox"), { key: "Escape" });
      expect(first.onClose).toHaveBeenCalled();
      expect(field).toHaveFocus();
      document.body.querySelector(".palette-backdrop")?.parentElement?.remove();
    } finally {
      field.remove();
    }
  });

  it("the row's search wrapper is never the opener: its field, or its button", () => {
    const wrap = document.createElement("div");
    wrap.className = "el-titlerow__search";
    wrap.setAttribute("role", "search");
    const field = document.createElement("input");
    field.className = "el-titlerow__field";
    wrap.append(field);
    document.body.append(wrap);
    try {
      (document.activeElement as HTMLElement | null)?.blur();
      search();
      fireEvent.keyDown(screen.getByRole("combobox"), { key: "Escape" });
      expect(field).toHaveFocus();
    } finally {
      wrap.remove();
    }
  });

  it("from the ⌕ button too, and a press outside closes it there; a choice leaves focus to where it went", () => {
    const button = document.createElement("button");
    button.className = "el-button";
    const cell = document.createElement("div");
    cell.className = "el-titlerow__middle";
    cell.append(button);
    document.body.append(cell);
    try {
      // WebKit leaves focus on the page when a button is clicked: the row's search is the opener anyway.
      (document.activeElement as HTMLElement | null)?.blur();
      const p = search();
      // The press's own default (focus moving to the page) is stopped, or the browser would take focus away again.
      expect(fireEvent.mouseDown(document.querySelector(".palette-backdrop")!)).toBe(false);
      expect(p.onClose).toHaveBeenCalled();
      expect(button).toHaveFocus();
    } finally {
      cell.remove();
    }
  });

  it("a choice doesn't send focus back to the field", () => {
    const field = document.createElement("button");
    field.className = "el-titlerow__search";
    document.body.append(field);
    try {
      field.focus();
      const p = search();
      fireEvent.change(screen.getByRole("combobox"), { target: { value: "activity" } });
      fireEvent.keyDown(screen.getByRole("combobox"), { key: "Enter" });
      expect(p.onGo).toHaveBeenCalledWith("activity");
      expect(field).not.toHaveFocus();
    } finally {
      field.remove();
    }
  });

  it("the action list's commands follow the window: no Record now where recording can't start; a tick's state is said", () => {
    const record = vi.fn();
    const auto = vi.fn();
    offs.push(registerAction("file.newRecording", record), registerAction("live.autoRecord", auto));
    search({ actionState: { canRecord: false, autoRecord: true } });
    fireEvent.change(screen.getByRole("combobox"), { target: { value: "record now" } });
    expect(screen.queryByRole("option", { name: /^Record now/ })).toBeNull();
    fireEvent.change(screen.getByRole("combobox"), { target: { value: "auto-record" } });
    const tick = group("Commands").getByRole("option", { name: /Auto-record calls & meetings/ });
    expect(tick).toHaveTextContent("On");
  });

  it("the field and the question keep their own direction (Urdu typed in an English window)", () => {
    search();
    const input = screen.getByRole("combobox");
    expect(input).toHaveAttribute("dir", "auto");
    fireEvent.change(input, { target: { value: "قرض کی قسطیں" } });
    const ask = group("Ask").getByRole("option", { name: "Ask about “قرض کی قسطیں”" });
    expect(ask.querySelector("bdi")!.textContent).toBe("قرض کی قسطیں");
  });

  it("drops down 560 px wide under the row's field", () => {
    const css = readFileSync(join(__dirname, "../../v2/styles/v2.css"), "utf8");
    expect(css).toContain("inline-size: min(var(--el-desktop-search-results-width), calc(100% - var(--el-space-16)))");
    search();
    expect(document.querySelector(".palette-backdrop")).toHaveClass("el-palette--row");
  });

  it("D-254: centred on the row's field, kept inside the window, and on a Mac clear of the window buttons in either direction", () => {
    // An English window: the field in the middle, the box centred on it.
    expect(rowPlacement({ left: 400, width: 480, top: 8, height: 36 }, 1280, 560, 80)).toEqual({ position: "fixed", top: 8, left: 640 });
    // Urdu: the field near the window's left. Before, the box stopped 8 px from the edge, under the buttons with its ×;
    // now it starts 80 + 8 px in, the room the title row keeps for them.
    const urdu = rowPlacement({ left: 90, width: 300, top: 8, height: 36 }, 1280, 560, 80);
    expect(urdu.left).toBe(88 + 280);
    expect(rowPlacement({ left: 90, width: 300, top: 8, height: 36 }, 1280, 560, 0).left).toBe(8 + 280);
    // Windows, or a Mac in full screen (no buttons): 8 px as before.
    expect(rowPlacement({ left: 0, width: 200, top: 8, height: 36 }, 1280, 560).left).toBe(288);
    // At the other edge it still stays 8 px inside.
    expect(rowPlacement({ left: 1100, width: 180, top: 8, height: 36 }, 1280, 560, 80).left).toBe(1280 - 8 - 280);
    // A window too narrow for 560 px: the box narrows to what's left, never under the buttons.
    const narrow = rowPlacement({ left: 90, width: 300, top: 8, height: 36 }, 600, 560, 80);
    expect(narrow.inlineSize).toBe(600 - 88 - 8);
    expect((narrow.left as number) - (narrow.inlineSize as number) / 2).toBe(88);
    // Windows' own buttons, 138 px at the right: the box ends 8 px before them, and narrows where it has less room.
    expect(rowPlacement({ left: 795, width: 250, top: 6, height: 36 }, 1280, 560, 0, 138).left).toBe(1280 - 146 - 280);
    const small = rowPlacement({ left: 300, width: 180, top: 6, height: 36 }, 640, 560, 0, 138);
    expect(small.inlineSize).toBe(640 - 8 - 146);
    expect((small.left as number) + (small.inlineSize as number) / 2).toBe(640 - 146);
  });

  it("on Windows the box lies beside Minimize, Maximize and Close, never over them: at the right, in Urdu at the left", () => {
    const width = window.innerWidth;
    const row = document.createElement("div");
    row.className = "el-titlerow";
    row.innerHTML = '<div class="el-titlerow__middle"></div><div class="el-winbuttons"></div>';
    document.body.append(row);
    const at = (name: string, left: number, wide: number) => {
      const cell = row.querySelector(name) as HTMLElement;
      cell.getBoundingClientRect = () => ({ left, width: wide, right: left + wide, top: 6, height: 36, bottom: 42, x: left, y: 6, toJSON: () => ({}) }) as DOMRect;
    };
    const edges = () => {
      const box = document.querySelector(".palette") as HTMLElement;
      const half = Math.min(560, width - 154) / 2;
      return [parseFloat(box.style.left) - half, parseFloat(box.style.left) + half];
    };
    try {
      at(".el-titlerow__middle", width - 400, 200);
      at(".el-winbuttons", width - 138, 138);
      search();
      expect(edges()[1]).toBeLessThanOrEqual(width - 146);
      cleanup();
      at(".el-titlerow__middle", 200, 200);
      at(".el-winbuttons", 0, 138);
      search();
      expect(edges()[0]).toBeGreaterThanOrEqual(146);
    } finally {
      row.remove();
    }
  });

  it("D-254: the window's own state decides: a Mac with its title bar keeps the buttons' room, full screen doesn't", () => {
    const root = document.documentElement;
    const cell = document.createElement("div");
    cell.className = "el-titlerow__middle";
    document.body.append(cell);
    const rect = vi.spyOn(cell, "getBoundingClientRect").mockReturnValue({ left: 90, width: 300, top: 8, height: 36, right: 390, bottom: 44, x: 90, y: 8, toJSON: () => ({}) } as DOMRect);
    const width = window.innerWidth;
    try {
      root.dataset.platform = "macos";
      root.setAttribute("data-titlebar", "");
      search();
      const half = Math.min(560, width - 96) / 2;
      expect((document.querySelector(".palette") as HTMLElement).style.left).toBe(`${Math.min(Math.max(240, 88 + half), width - half - 8)}px`);
      cleanup();
      root.removeAttribute("data-titlebar");
      search();
      const full = Math.min(560, width - 16) / 2;
      expect((document.querySelector(".palette") as HTMLElement).style.left).toBe(`${Math.min(Math.max(240, 8 + full), width - full - 8)}px`);
    } finally {
      rect.mockRestore();
      cell.remove();
      delete root.dataset.platform;
      root.removeAttribute("data-titlebar");
    }
  });

  it("no field that searches lets the system change what is typed: no word correction with its bubble, no capital letter, no spelling mark", () => {
    const nothing = () => undefined;
    search();
    render(
      <>
        <SearchField label="Search help" value="" onChange={nothing} />
        <TitleRow place="library" title={{ title: "All recordings", count: 2, search: { placeholder: "Search recordings", scope: null, query: "", setQuery: nothing } }}
          toggle={null} back={null} forward={null} onEverything={nothing} />
        <MenuList label="Labels" id="labels" className="el-menu" items={[]} search={{ label: "Find a label" }} />
        <ProjectPicker label="Move to" top={{ label: "Inbox", inbox: true }} value={undefined} onChange={nothing} blocked={() => null}
          projects={Array.from({ length: 7 }, (_, i) => ({ id: `p${i}`, name: `Project ${i}`, parent_id: null }) as ClientFolder)} />
      </>,
    );
    const palette = screen.getByRole("combobox");
    for (const field of [palette, ...["Search help", "Search recordings", "Find a label", "Find a project"].map((name) => screen.getByLabelText(name, { selector: "input" }))]) {
      expect(field, field.getAttribute("aria-label") ?? "the search of everything").toHaveAttribute("autocorrect", "off");
      expect(field).toHaveAttribute("autocapitalize", "off");
      expect(field).toHaveAttribute("spellcheck", "false");
    }
  });

  it("outside the title row (classic, the sidebar shell) the palette keeps its groups", () => {
    search({ inRow: false });
    fireEvent.change(screen.getByRole("combobox"), { target: { value: "activity" } });
    expect(groups()[0]).toBe("Actions");
    expect(groups()).not.toContain("Commands");
    expect(screen.queryByRole("option", { name: "Show all in the list" })).toBeNull();
  });
});
