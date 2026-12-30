// The Record button and the account's storage (STO-C, plan §3): almost full (urgent) and full say so under the button and
// in its name, while recording is still allowed; nothing below urgent, with Unlimited storage, or before it is known.
import { afterEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, render, screen } from "@testing-library/react";
import { RecordButton } from "./RecordButton";
import { noteStorage } from "../../lib/storage";
import { resetLanguageForTests, setLanguage } from "../../i18n";
import { makeSpace } from "../../test/storageFixtures";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const show = () => render(<RecordButton state="idle" menu={[]} ctx={{ platform: "windows" } as never} />);

afterEach(() => {
  cleanup();
  act(() => noteStorage(null));
  resetLanguageForTests();
});

describe("the Record button and the storage", () => {
  it("says Almost full at urgent and Storage full at full (short, for the rail); its name says it whole", () => {
    show();
    expect(screen.queryByTestId("record-storage")).toBeNull();
    act(() => noteStorage(makeSpace({ level: "urgent" })));
    expect(screen.getByTestId("record-storage")).toHaveTextContent(/^Almost full$/);
    expect(screen.getByRole("button", { name: "Record · storage almost full" })).toBeInTheDocument();
    act(() => noteStorage(makeSpace({ level: "full" })));
    expect(screen.getByTestId("record-storage")).toHaveTextContent(/^Storage full$/);
    expect(screen.getByRole("button", { name: "Record · storage full" })).toBeInTheDocument();
  });

  it("in Urdu, two short words a line, each on the button's caption, the whole words in its name", async () => {
    await act(() => setLanguage("ur", { root: false }));
    show();
    act(() => noteStorage(makeSpace({ level: "urgent" })));
    const note = screen.getByTestId("record-storage");
    expect(note).toHaveTextContent(/^تقریباً بھری$/);
    expect(note).toHaveAttribute("aria-hidden", "true");
    expect(note.children).toHaveLength(0);
    expect(screen.getByRole("button", { name: /اسٹوریج تقریباً بھر گئی/ })).toBeInTheDocument();
    act(() => noteStorage(makeSpace({ level: "full" })));
    expect(screen.getByTestId("record-storage")).toHaveTextContent(/^جگہ بھر گئی$/);
    expect(screen.getByRole("button", { name: /اسٹوریج بھر گئی/ })).toBeInTheDocument();
  });

  it("a word is never broken inside to fit, and at most two lines show", async () => {
    const { readFileSync } = await import("node:fs");
    const { dirname, join } = await import("node:path");
    const { fileURLToPath } = await import("node:url");
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
    const rule = css.match(/^\.el-rail__storage \{[^}]*\}/m)?.[0] ?? "";
    expect(rule).not.toMatch(/overflow-wrap: anywhere|word-break/);
    expect(rule).toMatch(/-webkit-line-clamp: 2/);
  });

  it("in Urdu nothing of a letter is cut: its strokes reach 3 px past the two lines, and the words stay where they were", async () => {
    const { readFileSync } = await import("node:fs");
    const { dirname, join } = await import("node:path");
    const { fileURLToPath } = await import("node:url");
    const here = dirname(fileURLToPath(import.meta.url));
    const css = readFileSync(join(here, "..", "styles", "v2.css"), "utf8"), tokens = readFileSync(join(here, "..", "..", "tokens.css"), "utf8");
    const rule = css.match(/^:lang\(ur\) \.el-rail__storage \{[^}]*\}/m)?.[0] ?? "";
    const [, token] = / padding: var\((--el-space-\d+)\);/.exec(rule) ?? [];
    expect(token, "room on every side").toBeDefined();
    expect(Number(new RegExp(`${token}: (\\d+)px;`).exec(tokens)![1])).toBeGreaterThanOrEqual(3);
    expect(rule).toContain(`margin: calc(-1 * var(${token}));`);
    // The box counts its room as its width: without this a line had 8 px less and broke elsewhere.
    expect(rule).toContain(`max-inline-size: calc(100% + 2 * var(${token}));`);
  });

  it("nothing at warning or with Unlimited storage", () => {
    show();
    act(() => noteStorage(makeSpace({ level: "warning" })));
    expect(screen.queryByTestId("record-storage")).toBeNull();
    act(() => noteStorage(makeSpace({ level: "full", total_bytes: null })));
    expect(screen.queryByTestId("record-storage")).toBeNull();
  });
});
