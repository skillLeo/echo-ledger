// A change to the connected project folder (V23-29): the diff is shown before anything is written, Apply names exactly
// the diff shown, a file saved since is read again and never written over, Undo takes the same place, and a change that
// can't be applied is Copy only; in English and in Urdu.
import { afterEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, renderHook, screen, waitFor } from "@testing-library/react";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../../i18n";
import ur from "../../../i18n/ur.json";
import { callsOf, fail, respond, respondWith } from "../../../test/tauri";
import { APPLY_LINE, AppliedChanges, ProjectChange, SHOWN_LINES, SHOW_ALL_FIRST, useProjectChanges, visible, type ChangePreview, type ProjectChangeProps } from "./ProjectChange";
import { CONFIRM_LINE } from "./screenHelp";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

vi.mock("@tauri-apps/api/core", async () => (await import("../../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../../test/tauri")).eventModule);

const PREVIEW: ChangePreview = {
  hash: "h1",
  reason: null,
  files: [
    {
      path: "app/Http/Controllers/UserController.php", new: false, added: 1, removed: 0,
      lines: [
        { kind: "gap", lines: 16 },
        { kind: "same", line: 17, text: "            'name' => ['required', 'string', 'max:255']," },
        { kind: "same", line: 18, text: "            'email' => ['required', 'email', 'unique:users']," },
        { kind: "added", line: 19, text: "            'phone' => ['nullable', 'string', 'max:20']," },
        { kind: "same", line: 20, text: "        ]);" },
        { kind: "gap", lines: 4 },
      ],
    },
    { path: "database/migrations/2026_02_01_add_phone.php", new: true, added: 2, removed: 0, lines: [{ kind: "added", line: 1, text: "<?php" }, { kind: "added", line: 2, text: "// phone" }] },
  ],
};
const EDITS = [{ path: "app/Http/Controllers/UserController.php", find: "'email' => …,", replace: "'email' => …,\n'phone' => …," }];

function draw(props: Partial<ProjectChangeProps> = {}) {
  const actions = { onApply: vi.fn(), onUndo: vi.fn(), onCopy: vi.fn() };
  render(<ProjectChange id="1f3a-2" folder="shop-admin" edits={EDITS} preview={PREVIEW} applied={false} confirming={false} error={null} {...actions} {...props} />);
  return actions;
}

afterEach(() => {
  cleanup();
  resetLanguageForTests();
});

describe("a change to the project folder", () => {
  it("shows each file's diff before Apply: the lines added and removed with their numbers, the rest as gaps", () => {
    const a = draw();
    const controller = screen.getByRole("figure", { name: "Change to app/Http/Controllers/UserController.php" });
    expect(controller).toHaveTextContent("+1 −0");
    expect(controller).toHaveTextContent("16 unchanged lines");
    // The + and − are drawn; a screen reader hears the words.
    expect(controller.querySelector(".el-pc__line--added")).toHaveTextContent("19+Line added 'phone' => ['nullable', 'string', 'max:20'],");
    expect(screen.getByRole("figure", { name: "Change to database/migrations/2026_02_01_add_phone.php" })).toHaveTextContent("(new)");
    // Nothing is written until the person presses Apply, which names the diff shown.
    expect(screen.getByText("Writes only these files in shop-admin. Undo puts them back.")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Apply to my project" }));
    expect(a.onApply).toHaveBeenCalledWith("h1");
  });

  it("while the files are read, it says so; an applied change offers Undo where Apply was", () => {
    draw({ preview: null });
    expect(screen.getByRole("status")).toHaveTextContent("Reading your files…");
    expect(screen.queryByRole("button", { name: "Apply to my project" })).toBeNull();
    cleanup();
    const a = draw({ applied: true });
    expect(screen.getByRole("status")).toHaveTextContent("Applied to your project");
    expect(screen.getByRole("figure", { name: "Change to app/Http/Controllers/UserController.php" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Undo" }));
    expect(a.onUndo).toHaveBeenCalled();
  });

  it("a file other tools can run asks for a second click; a refused Apply says why", () => {
    const a = draw({ confirming: true, error: "A file has changed since, so nothing was written." });
    expect(screen.getByText(CONFIRM_LINE)).toBeInTheDocument();
    expect(screen.getByText("A file has changed since, so nothing was written.")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Apply anyway" }));
    expect(a.onApply).toHaveBeenCalledWith("h1", true);
  });

  it("a change that can't be applied as the files are now: the reason, and the edits with Copy only", () => {
    const a = draw({ preview: { hash: "", files: [], reason: "The text to change is in a file more than once, so nothing was written." } });
    expect(screen.getByRole("status")).toHaveTextContent("more than once");
    expect(screen.queryByRole("button", { name: "Apply to my project" })).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Copy" }));
    expect(a.onCopy).toHaveBeenCalledWith(EDITS[0].replace);
  });

  it("a long change shows its first rows, then how many more lines aren't shown with Show all; Apply waits until all is seen", () => {
    const rows = Array.from({ length: SHOWN_LINES + 50 }, (_, i) => ({ kind: "added" as const, line: i + 1, text: `INSERT INTO t VALUES (${i + 1});` }));
    const big: ChangePreview = { hash: "h9", reason: null, files: [{ path: "database/seed.sql", new: true, added: rows.length, removed: 0, lines: rows }, PREVIEW.files[0]] };
    const a = draw({ preview: big });
    const seed = screen.getByRole("figure", { name: "Change to database/seed.sql" });
    expect(seed.querySelectorAll(".el-pc__line")).toHaveLength(SHOWN_LINES);
    // Never called unchanged: its own row, with Show all.
    expect(seed).toHaveTextContent("50 more lines not shown");
    expect(seed).not.toHaveTextContent("unchanged");
    const apply = screen.getByRole("button", { name: "Apply to my project" });
    expect(apply).toBeDisabled();
    expect(screen.getByText(SHOW_ALL_FIRST)).toBeInTheDocument();
    fireEvent.click(apply);
    expect(a.onApply).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole("button", { name: "Show all" }));
    expect(seed.querySelectorAll(".el-pc__line")).toHaveLength(SHOWN_LINES + 50);
    expect(seed).not.toHaveTextContent("more lines not shown");
    expect(screen.getByRole("button", { name: "Apply to my project" })).toBeEnabled();
    // Its Show all is gone, and nothing is left to show: focus goes to Apply, never lost.
    expect(screen.getByRole("button", { name: "Apply to my project" })).toHaveFocus();
    fireEvent.click(screen.getByRole("button", { name: "Apply to my project" }));
    expect(a.onApply).toHaveBeenCalledWith("h9");
  });

  it("a diff read again (a file saved since) must be shown whole again before Apply: Show all counts for the diff it was pressed on", () => {
    const rows = (n: number, tag: string) => Array.from({ length: SHOWN_LINES + n }, (_, i) => ({ kind: "added" as const, line: i + 1, text: `${tag} ${i + 1}` }));
    const first: ChangePreview = { hash: "h9", reason: null, files: [{ path: "database/seed.sql", new: true, added: SHOWN_LINES + 5, removed: 0, lines: rows(5, "first") }] };
    const actions = { onApply: vi.fn(), onUndo: vi.fn(), onCopy: vi.fn() };
    const at = (preview: ChangePreview) => <ProjectChange id="1f3a-2" folder="shop-admin" edits={EDITS} preview={preview} applied={false} confirming={false} error={null} {...actions} />;
    const view = render(at(first));
    fireEvent.click(screen.getByRole("button", { name: "Show all" }));
    expect(screen.getByRole("button", { name: "Apply to my project" })).toBeEnabled();
    // Refused as changed since: the core reads the diff again, the same file with other rows.
    view.rerender(at({ ...first, hash: "h10", files: [{ ...first.files[0], lines: rows(9, "second") }] }));
    expect(screen.getByRole("button", { name: "Apply to my project" })).toBeDisabled();
    expect(screen.getByText(SHOW_ALL_FIRST)).toBeInTheDocument();
    expect(screen.getByRole("figure", { name: "Change to database/seed.sql" })).toHaveTextContent("9 more lines not shown");
    fireEvent.click(screen.getByRole("button", { name: "Apply to my project" }));
    expect(actions.onApply).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole("button", { name: "Show all" }));
    fireEvent.click(screen.getByRole("button", { name: "Apply to my project" }));
    expect(actions.onApply).toHaveBeenCalledWith("h10");
  });

  it("after Show all, focus goes to that file's diff while another file still has rows to show", () => {
    const rows = (n: number, name: string) => Array.from({ length: SHOWN_LINES + n }, (_, i) => ({ kind: "added" as const, line: i + 1, text: `${name} ${i + 1}` }));
    const two: ChangePreview = { hash: "h8", reason: null, files: [
      { path: "database/seed.sql", new: true, added: SHOWN_LINES + 5, removed: 0, lines: rows(5, "seed") },
      { path: "database/more.sql", new: true, added: SHOWN_LINES + 7, removed: 0, lines: rows(7, "more") },
    ] };
    draw({ preview: two });
    const [first, second] = screen.getAllByRole("button", { name: "Show all" });
    fireEvent.click(first);
    const seed = screen.getByRole("figure", { name: "Change to database/seed.sql" });
    expect(seed.querySelector("pre")).toHaveFocus();
    expect(screen.getByRole("button", { name: "Apply to my project" })).toBeDisabled();
    fireEvent.click(second);
    expect(screen.getByRole("button", { name: "Apply to my project" })).toHaveFocus();
  });

  it("the line numbers, the signs and their words for a screen reader are never copied with the code", () => {
    draw();
    const added = document.querySelector(".el-pc__line--added")!;
    for (const part of [".el-pc__no", ".el-pc__sign", ".el-pc__said"]) expect(added.querySelector(part), part).not.toBeNull();
    expect(added.querySelector(".el-pc__said")).toHaveTextContent("Line added");
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "projectChange.css"), "utf8");
    expect(css).toMatch(/\.el-pc__no, \.el-pc__sign, \.el-pc__said \{ -webkit-user-select: none; user-select: none; \}/);
  });

  it("characters that change how text reads without being seen show as their codes, in the diff and the Copy-only edits", () => {
    expect(visible("let ok = 1;\u202E // ;1 = ko\u200B")).toBe("let ok = 1;⟨U+202E⟩ // ;1 = ko⟨U+200B⟩");
    expect(visible("plain code, اردو")).toBe("plain code, اردو");
    // Bidi controls, zero-width spaces and tag characters show as codes.
    expect(visible("a\u2067b\u200E\uFEFF\u{E0041}")).toBe("a⟨U+2067⟩b⟨U+200E⟩⟨U+FEFF⟩⟨U+E0041⟩");
    // The joiners stay only where the words need them: Urdu and Persian words, an Indic conjunct, emoji sequences.
    for (const kept of ["نمی\u200Cخواهم", "// اردو میں\u200Cلکھا ہے", "क्\u200Dष", "👩\u200D💻", "👩🏽\u200D💻", "🏳️\u200D🌈", "❤️\u200D🔥"]) {
      expect(visible(kept), kept).toBe(kept);
    }
    // Anywhere else, the code: inside a name or a word in Latin letters, beside digits, next to an Urdu word but not
    // inside it, between two emoji with a non-joiner, and in a file's path whatever is around it.
    expect(visible("const pass\u200Dword = 1;")).toBe("const pass⟨U+200D⟩word = 1;");
    expect(visible("if (isAdmin\u200C)")).toBe("if (isAdmin⟨U+200C⟩)");
    expect(visible("1\u200D2")).toBe("1⟨U+200D⟩2");
    expect(visible("user\u200Cاردو")).toBe("user⟨U+200C⟩اردو");
    expect(visible("\u200Dاردو")).toBe("⟨U+200D⟩اردو");
    expect(visible("👩\u200C💻")).toBe("👩⟨U+200C⟩💻");
    expect(visible("app/Http/User\u200DController.php", { path: true })).toBe("app/Http/User⟨U+200D⟩Controller.php");
    expect(visible("docs/نمی\u200Cخواهم.md", { path: true })).toBe("docs/نمی⟨U+200C⟩خواهم.md");
    draw({ preview: { ...PREVIEW, files: [{ ...PREVIEW.files[1], lines: [{ kind: "added", line: 1, text: "if (isAdmin\u2066) {" }] }] } });
    expect(document.querySelector(".el-pc__text")).toHaveTextContent("if (isAdmin⟨U+2066⟩) {");
    cleanup();
    // A file's path on the diff: a joiner shows as its code there.
    draw({ preview: { ...PREVIEW, files: [{ ...PREVIEW.files[1], path: "app/pass\u200Dword.php" }] } });
    expect(screen.getByRole("figure", { name: "Change to app/pass\u200Dword.php" })).toHaveTextContent("app/pass⟨U+200D⟩word.php");
    cleanup();
    draw({ edits: [{ path: "a.js", find: "x\u202E", replace: "y" }], preview: { hash: "", files: [], reason: "A file has changed since, so nothing was written." } });
    expect(document.querySelector(".el-sh__line--removed")).toHaveTextContent("x⟨U+202E⟩");
  });

  it("while an Apply or Undo runs, every Apply and Undo button says so and takes no click", () => {
    const a = draw({ busy: true });
    const apply = screen.getByRole("button", { name: "Apply to my project" });
    expect(apply).toHaveAttribute("aria-busy", "true");
    fireEvent.click(apply);
    expect(a.onApply).not.toHaveBeenCalled();
    cleanup();
    const b = draw({ busy: true, applied: true });
    fireEvent.click(screen.getByRole("button", { name: "Undo" }));
    expect(screen.getByRole("button", { name: "Undo" })).toHaveAttribute("aria-busy", "true");
    expect(b.onUndo).not.toHaveBeenCalled();
    cleanup();
    // Another change's Undo runs: these wait too.
    const onUndo = vi.fn();
    const applied = [{ id: "s1", files: ["routes/web.php"] }, { id: "s2", files: ["app/Order.php"] }];
    render(<AppliedChanges changes={applied} shown={null} busy="s2" errors={{}} onUndo={onUndo} />);
    for (const undo of screen.getAllByRole("button", { name: "Undo" })) {
      expect(undo).toHaveAttribute("aria-busy", "true");
      fireEvent.click(undo);
    }
    expect(onUndo).not.toHaveBeenCalled();
  });

  it("each Undo is described by its own line", () => {
    draw({ applied: true });
    expect(screen.getByRole("button", { name: "Undo" })).toHaveAccessibleDescription("Applied to your project");
    cleanup();
    const applied = [{ id: "s1", files: ["routes/web.php"] }, { id: "s2", files: ["app/Order.php"] }];
    render(<AppliedChanges changes={applied} shown={null} busy={null} errors={{}} onUndo={vi.fn()} />);
    const [one, two] = screen.getAllByRole("button", { name: "Undo" });
    expect(one).toHaveAccessibleDescription("Applied to your project: routes/web.php");
    expect(two).toHaveAccessibleDescription("Applied to your project: app/Order.php");
  });

  it("every other change applied this call keeps its Undo, with the files it wrote", () => {
    const onUndo = vi.fn();
    const applied = [{ id: "s1", files: ["routes/web.php"] }, { id: "s2", files: ["app/Order.php", "resources/views/orders.blade.php"] }];
    render(<AppliedChanges changes={applied} shown="s2" busy={null} errors={{ s1: "A file has changed since, so nothing was undone." }} onUndo={onUndo} />);
    const list = screen.getByRole("list", { name: "Applied changes" });
    expect(list).toHaveTextContent("Applied to your project: routes/web.php");
    expect(list).not.toHaveTextContent("app/Order.php");
    expect(screen.getByRole("alert")).toHaveTextContent("A file has changed since, so nothing was undone.");
    fireEvent.click(screen.getByRole("button", { name: "Undo" }));
    expect(onUndo).toHaveBeenCalledWith("s1");
  });

  it("in Urdu: its lines in Urdu, the code left to right", async () => {
    resetLanguageForTests(ur as Record<string, string>);
    await act(() => setLanguage("ur", { root: false }));
    draw();
    expect(screen.getByRole("button", { name: "میرے پروجیکٹ میں لگائیں" })).toBeInTheDocument();
    expect(document.querySelector(".el-pc__code")).toHaveAttribute("dir", "ltr");
    expect(stripIsolates(document.querySelector(".el-pc__gap")?.textContent ?? "")).toBe("16 لائنیں نہیں بدلیں");
    const catalogue = ur as Record<string, string>;
    const lines = [APPLY_LINE, "Reading your files…", "Change to :file", ":count unchanged line|:count unchanged lines", "Copy the change into your editor instead.",
      "When a look sends your files, it uses one Go deeper.", "No Go deeper left: looks go without your files.", SHOW_ALL_FIRST,
      ":count more line not shown|:count more lines not shown", "Line added", "Line removed", "Applied changes", "Applied to your project: :files",
      "A file is too large to change here, so nothing was written.", "A file is in a folder Apply never writes to, so nothing was written.",
      "A file the change is for didn't go with the question, so it can't be applied.", "Some files couldn't be put back: :files. Their copies are in :folder."];
    expect(lines.filter((line) => !catalogue[line] || /[A-Za-z]{3}/.test(catalogue[line].replace(/:[a-z]+/g, "")))).toEqual([]);
  });
});

describe("useProjectChanges", () => {
  it("one Apply or Undo at a time: a second press while one runs does nothing, and the busy change is named", async () => {
    respond("screen_help_preview", PREVIEW);
    let finish: (value: unknown) => void = () => undefined;
    respondWith("screen_help_apply", () => new Promise((done) => { finish = done; }));
    const { result } = renderHook(() => useProjectChanges("1f3a-5", true, false));
    await waitFor(() => expect(result.current.previews["1f3a-5"]?.hash).toBe("h1"));
    act(() => result.current.apply("1f3a-5", "h1"));
    act(() => result.current.apply("1f3a-5", "h1"));
    act(() => result.current.undo("1f3a-5"));
    expect(result.current.busy).toBe("1f3a-5");
    expect(callsOf("screen_help_apply").filter((c) => c.requestId === "1f3a-5")).toHaveLength(1);
    expect(callsOf("screen_help_undo").filter((c) => c.requestId === "1f3a-5")).toHaveLength(0);
    await act(async () => finish(["app/Http/Controllers/UserController.php"]));
    await waitFor(() => expect(result.current.busy).toBeNull());
  });

  it("reads the diff when the answer comes, and again after a refused Apply; Apply names the hash shown", async () => {
    let n = 0;
    respondWith("screen_help_preview", () => ({ ...PREVIEW, hash: `h${++n}` }));
    const { result } = renderHook(({ applied }) => useProjectChanges("1f3a-2", true, applied), { initialProps: { applied: false } });
    await waitFor(() => expect(result.current.previews["1f3a-2"]?.hash).toBe("h1"));
    // Someone saved a file after the diff was shown: nothing written, the diff read again.
    fail("screen_help_apply", "A file has changed since, so nothing was written.");
    act(() => result.current.apply("1f3a-2", "h1"));
    await waitFor(() => expect(result.current.previews["1f3a-2"]?.hash).toBe("h2"));
    expect(result.current.errors["1f3a-2"]).toBe("A file has changed since, so nothing was written.");
    expect(callsOf("screen_help_apply").at(-1)).toEqual({ requestId: "1f3a-2", shown: "h1", confirmed: false });
    // A file tools run: the second click, never a write on the first.
    fail("screen_help_apply", CONFIRM_LINE);
    act(() => result.current.apply("1f3a-2", "h2"));
    await waitFor(() => expect(result.current.confirming).toBe("1f3a-2"));
    respond("screen_help_apply", ["app/Http/Controllers/UserController.php"]);
    act(() => result.current.apply("1f3a-2", "h2", true));
    await waitFor(() => expect(result.current.confirming).toBeNull());
    expect(callsOf("screen_help_apply").at(-1)).toEqual({ requestId: "1f3a-2", shown: "h2", confirmed: true });
  });

  it("a press while another Apply or Undo runs leaves a second click that waits as it is", async () => {
    respond("screen_help_preview", PREVIEW);
    fail("screen_help_apply", CONFIRM_LINE);
    const { result } = renderHook(() => useProjectChanges("1f3a-6", true, false));
    await waitFor(() => expect(result.current.previews["1f3a-6"]?.hash).toBe("h1"));
    act(() => result.current.apply("1f3a-6", "h1"));
    await waitFor(() => expect(result.current.confirming).toBe("1f3a-6"));
    let finish: (value: unknown) => void = () => undefined;
    respondWith("screen_help_undo", () => new Promise((done) => { finish = done; }));
    act(() => result.current.undo("s1"));
    // Apply anyway, pressed while that Undo runs: nothing sent, and the warning with its Apply anyway stays.
    act(() => result.current.apply("1f3a-6", "h1", true));
    expect(result.current.confirming).toBe("1f3a-6");
    expect(callsOf("screen_help_apply")).toHaveLength(1);
    await act(async () => finish(null));
    await waitFor(() => expect(result.current.busy).toBeNull());
    expect(result.current.confirming).toBe("1f3a-6");
  });

  it("reads the diff again after Undo, and never without a folder", async () => {
    respond("screen_help_preview", PREVIEW);
    respond("screen_help_undo", null);
    const { result, rerender } = renderHook(({ applied, folder }) => useProjectChanges("1f3a-3", folder, applied), { initialProps: { applied: true, folder: true } });
    expect(callsOf("screen_help_preview").filter((c) => c.requestId === "1f3a-3")).toEqual([]);
    act(() => result.current.undo("1f3a-3"));
    rerender({ applied: false, folder: true });
    await waitFor(() => expect(result.current.previews["1f3a-3"]?.hash).toBe("h1"));
    renderHook(() => useProjectChanges("1f3a-4", false, false));
    expect(callsOf("screen_help_preview").filter((c) => c.requestId === "1f3a-4")).toEqual([]);
  });
});
