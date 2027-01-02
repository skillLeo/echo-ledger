import { beforeEach, describe, expect, it, onTestFinished, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { callsOf, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeItem, makeSettings, makeStatus } from "../../test/fixtures";
import MainApp from "../../views/main/MainApp";
import { runAction } from "../actions/registry";
import { HelpV2, MESSAGE_MAX, helpError, reportLine, stripTitle } from "./HelpV2";
import { MAX_BLOCKS, MAX_CELLS, MAX_INLINE, MAX_LINES, MAX_ROWS, Markdown, blocks, inline, previewLine } from "./markdown";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const GUIDES = [
  { id: "after-a-call", title: "After a call", excerpt: "What happens to a recording when the call ends." },
  { id: "record-automatically", title: "Record automatically", excerpt: "Calls in WhatsApp, Meet, Zoom and Teams." },
];
const GUIDE = {
  id: "after-a-call", title: "After a call",
  markdown: "## After a call\n\nWhen a call ends, **EchoLedger** asks what to keep.\nIt waits a few seconds.\n\n1. Choose **Transcribe**.\n2. Or choose `Save audio`,\n   which keeps only the sound.\n\n| Choice | What it does |\n|---|---|\n| Transcribe | Writes the words |\n\nSee [the settings](https://example.com/settings).",
};
const RELEASES = [
  { version: "2.0.1", platform: "windows", released_at: "2026-11-15T10:00:00Z", notes: "- Screens on the recording page\n- Faster sign-in" },
  { version: "2.0.0", platform: "windows", released_at: "2026-11-01T10:00:00Z", notes: "The new look." },
];

beforeEach(() => {
  resetTauriMock();
  respondWith("help_guides", ({ q }) => ({ data: q ? GUIDES.filter((g) => g.title.toLowerCase().includes(String(q).toLowerCase())) : GUIDES }));
  respond("help_guide", GUIDE);
  respond("help_whats_new", { data: RELEASES });
  respond("last_device_report", { sentAt: "2026-11-16T09:00:00Z" });
});

const show = async (platform = "windows") => {
  const onBack = vi.fn();
  const onMacCheck = vi.fn();
  render(<div className="el-root"><HelpV2 platform={platform} onBack={onBack} onMacCheck={onMacCheck} /></div>);
  await act(flushAsync);
  return { onBack, onMacCheck };
};
const typeQuery = async (text: string) => {
  fireEvent.change(screen.getByRole("searchbox", { name: "Search help" }), { target: { value: text } });
  await act(async () => { await new Promise((r) => setTimeout(r, 350)); });
  await act(flushAsync);
};

describe("the guide's Markdown", () => {
  it("reads headings, paragraphs, lists with their continued lines, tables and code", () => {
    expect(blocks(GUIDE.markdown).map((b) => b.kind)).toEqual(["heading", "paragraph", "list", "table", "paragraph"]);
    expect(blocks(GUIDE.markdown)[2]).toEqual({ kind: "list", ordered: true, items: ["Choose **Transcribe**.", "Or choose `Save audio`, which keeps only the sound."] });
  });

  it("renders as elements: bold, code, a link's words only, and markup in the text stays text", () => {
    render(<Markdown text={"Press **Send** or `Ctrl+Enter`. See [the guide](https://example.com).\n\n<img src=x onerror=alert(1)>"} />);
    expect(screen.getByText("Send").tagName).toBe("STRONG");
    expect(screen.getByText("Ctrl+Enter").tagName).toBe("CODE");
    expect(screen.queryByRole("link")).toBeNull();
    expect(screen.getByText(/See the guide\./)).toBeInTheDocument();
    expect(document.querySelector("img")).toBeNull();
    expect(screen.getByText("<img src=x onerror=alert(1)>")).toBeInTheDocument();
  });

  it("an app whose core has no help commands yet says so in words", () => {
    expect(helpError("command help_guides not found")).toBe("Help isn't available in this version of the app yet. Update EchoLedger to use it.");
    expect(helpError("The server is out of reach.")).toBe("The server is out of reach.");
  });

  it("every odd line shape ends: each step reads at least one line", () => {
    const odd = ["|", "| not a table", "|a|b|", ">", "> ", "#nospace", "####### seven", "   - indented item", "  1. indented number", "-", "1.", "```", "```\nnever closed",
      "- a\n   - nested\n  - more", "| a |\n| b |", "#", "##", "*", "+ x", "1) y", "\t- tab", "> q\n|t"];
    for (const text of odd) {
      const started = performance.now();
      const out = blocks(text);
      expect(performance.now() - started, JSON.stringify(text)).toBeLessThan(200);
      expect(out.length, JSON.stringify(text)).toBeLessThanOrEqual(text.split("\n").length);
    }
    expect(blocks("| not a table\nnext line")).toEqual([{ kind: "paragraph", text: "| not a table next line" }]);
    expect(blocks("   - indented item")).toEqual([{ kind: "list", ordered: false, items: ["indented item"] }]);
  });

  it("a 100,000-line guide stays bounded in lines, blocks and time", () => {
    const lines = Array.from({ length: 100_000 }, (_, i) => ["|", "- x", "# h", "text", "", "> q", "1. y"][i % 7]).join("\n");
    const started = performance.now();
    const out = blocks(lines);
    expect(performance.now() - started).toBeLessThan(2000);
    expect(out.length).toBeLessThanOrEqual(MAX_BLOCKS);
    expect(out.length).toBeLessThanOrEqual(MAX_LINES);
    const marks = "**a ".repeat(50_000) + "[b ".repeat(50_000);
    const t = performance.now();
    inline(marks);
    expect(performance.now() - t).toBeLessThan(2000);
  });

  it("a table keeps at most 20 cells a row and 200 rows; marks are read only in text up to 2,000 characters", () => {
    const wide = `| ${Array.from({ length: 500 }, (_, i) => `h${i}`).join(" | ")} |\n|---|---|\n| ${Array.from({ length: 500 }, (_, i) => `c${i}`).join(" | ")} |`;
    const table = blocks(wide)[0] as { kind: "table"; head: string[]; rows: string[][] };
    expect(table.head).toHaveLength(MAX_CELLS);
    expect(table.rows[0]).toHaveLength(MAX_CELLS);
    const tall = `| a | b |\n|---|---|\n${"| x | y |\n".repeat(1_000)}After the table.`;
    const out = blocks(tall);
    expect((out[0] as { rows: string[][] }).rows).toHaveLength(MAX_ROWS);
    expect(out[1]).toEqual({ kind: "paragraph", text: "After the table." });
    expect(inline("**bold**")).not.toEqual(["**bold**"]);
    const long = `**bold** ${"word ".repeat(MAX_INLINE / 5)}`;
    expect(inline(long)).toEqual([long]);
  });

  it("no link is clickable, whatever its target: a javascript: link shows its words only", () => {
    render(<Markdown text={"Open [this](javascript:alert(1)) or [that](https://example.com) or [x](data:text/html,hi)."} />);
    expect(screen.queryByRole("link")).toBeNull();
    expect(document.querySelector("a, [href], [onclick]")).toBeNull();
    expect(screen.getByText("Open this or that or x.")).toBeInTheDocument();
  });

  it("drops the section's own heading line when it repeats the title", () => {
    expect(stripTitle("## After a call\n\nText", "After a call")).toBe("\nText");
    expect(stripTitle("Text only", "After a call")).toBe("Text only");
  });
});

describe("Help v2", () => {
  it("no guides yet: says so in account words, never \"your server\"", async () => {
    respond("help_guides", { data: [] });
    await show();
    const empty = screen.getByRole("region", { name: "No guides yet" });
    expect(empty).toHaveTextContent("The user guide isn't here yet. Contact support can help.");
    expect(empty.textContent).not.toMatch(/server/i);
  });

  it("lists the guides, searches them on the server, and opens one to read", async () => {
    const { onBack } = await show();
    expect(screen.getByRole("heading", { level: 1, name: "Help" })).toBeInTheDocument();
    expect(callsOf("help_guides")).toEqual([{ q: null }]);
    const list = screen.getByRole("list", { name: "Guides" });
    expect(within(list).getByRole("button", { name: "After a call" })).toHaveAccessibleDescription("What happens to a recording when the call ends.");
    // The list's titles and lines are the guide's English too.
    expect(within(list).getByText("After a call").closest("[lang]")).toHaveAttribute("lang", "en");
    expect(within(list).getByText("What happens to a recording when the call ends.").closest("[lang]")).toHaveAttribute("lang", "en");
    await typeQuery("record");
    expect(callsOf("help_guides").at(-1)).toEqual({ q: "record" });
    const matching = within(screen.getByRole("list", { name: "Matching guides" }));
    expect(matching.getAllByRole("button")).toHaveLength(1);
    expect(matching.getByRole("button", { name: "Record automatically" })).toBeInTheDocument();

    await typeQuery("");
    fireEvent.click(screen.getByRole("button", { name: "After a call" }));
    await act(flushAsync);
    expect(callsOf("help_guide")).toEqual([{ id: "after-a-call" }]);
    const title = screen.getByRole("heading", { level: 2, name: "After a call" });
    expect(title).toHaveFocus();
    expect(screen.getAllByRole("heading", { name: "After a call" })).toHaveLength(1);
    expect(screen.getByText(/asks what to keep\. It waits a few seconds\./)).toBeInTheDocument();
    expect(screen.getByRole("table")).toHaveTextContent("TranscribeWrites the words");
    // The guide is the server's English in every language (docs/API.md: its text stays English): said so, for a screen
    // reader's voice and the page's type, and the app's own words round it stay the window's.
    expect(title).toHaveAttribute("lang", "en");
    expect(screen.getByRole("table").closest("[lang]")).toHaveAttribute("lang", "en");
    expect(screen.getByRole("button", { name: "All guides" }).closest("[lang]")).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "All guides" }));
    await act(flushAsync);
    expect(screen.getByRole("list", { name: "Guides" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Settings" }));
    expect(onBack).toHaveBeenCalled();
  });

  it("a guide that begins with a table shows its words in the list, never the table's signs", async () => {
    // As the server sends "What works where" (Guides::excerpt): the section on one line, cut after 200 characters.
    respond("help_guides", { data: [{ id: "what-works-where", title: "What works where",
      excerpt: "| | Voice notes and import | Calls and meetings | |---|---|---| | Mac, Apple Silicon or Intel, macOS 14.4 or newer | Yes | Both sides. | | Windows 11 | Yes | Both sides. EchoLedger hears on…" }] });
    await show();
    expect(screen.getByRole("button", { name: "What works where" })).toHaveAccessibleDescription(
      "Voice notes and import · Calls and meetings · Mac, Apple Silicon or Intel, macOS 14.4 or newer · Yes · Both sides. · Windows 11 · Yes · Both sides. EchoLedger hears on…");
    // Found in the middle of the table, or cut inside the line under its heads; a text without a table stays as it is.
    expect(previewLine("…e call's app. | | Windows 10 | Yes | …")).toBe("…e call's app. · Windows 10 · Yes…");
    expect(previewLine("| | Calls | |---|--…")).toBe("Calls…");
    expect(previewLine("What happens to a recording - when the call ends.")).toBe("What happens to a recording - when the call ends.");
  });

  it("no match says so with Clear search; a failed load has Try again", async () => {
    await show();
    await typeQuery("zzz");
    fireEvent.click(within(screen.getByRole("region", { name: "No guide matches" })).getByRole("button", { name: "Clear search" }));
    await act(flushAsync);
    expect(screen.getByRole("list", { name: "Guides" })).toBeInTheDocument();

    fail("help_guides", "The server is out of reach.");
    await typeQuery("after");
    const alert = screen.getByRole("alert");
    expect(alert).toHaveTextContent("The guides didn't loadThe server is out of reach.");
    respondWith("help_guides", () => ({ data: GUIDES }));
    fireEvent.click(within(alert).getByRole("button", { name: "Try again" }));
    await act(async () => { await new Promise((r) => setTimeout(r, 350)); });
    await act(flushAsync);
    expect(screen.getByRole("list", { name: "Matching guides" })).toBeInTheDocument();
  });

  it("the Mac check is there on a Mac only", async () => {
    const { onMacCheck } = await show("macos");
    fireEvent.click(screen.getByRole("button", { name: "Mac check" }));
    expect(onMacCheck).toHaveBeenCalled();
  });

  it("the Windows check on Windows, and no check on another system", async () => {
    const { onMacCheck } = await show("windows");
    expect(screen.queryByRole("button", { name: "Mac check" })).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Windows check" }));
    expect(onMacCheck).toHaveBeenCalled();
    document.body.innerHTML = "";
    await show("other");
    expect(screen.queryByRole("list", { name: "Checks" })).toBeNull();
  });

  it("What's new: this platform's releases, newest first, each with its date and notes", async () => {
    // The year of these releases: another year's day is said with it.
    vi.useFakeTimers({ toFake: ["Date"], now: new Date(2026, 10, 18, 12) });
    onTestFinished(() => void vi.useRealTimers());
    await show();
    fireEvent.click(screen.getByRole("tab", { name: "What's new" }));
    await act(flushAsync);
    expect(callsOf("help_whats_new")).toHaveLength(1);
    const first = screen.getByRole("region", { name: "Version 2.0.1" });
    expect(within(first).getByText("15 Nov")).toBeInTheDocument();
    expect(within(first).getAllByRole("listitem").map((li) => li.textContent)).toEqual(["Screens on the recording page", "Faster sign-in"]);
    expect(screen.getByRole("region", { name: "Version 2.0.0" })).toHaveTextContent("The new look.");
  });

  it("What's new with none says so", async () => {
    respond("help_whats_new", { data: [] });
    await show();
    fireEvent.click(screen.getByRole("tab", { name: "What's new" }));
    await act(flushAsync);
    expect(screen.getByRole("region", { name: "No release notes yet" })).toBeInTheDocument();
  });

  it("Contact support sends the subject and message, with the device check only when ticked", async () => {
    respond("support_send", null);
    await show();
    fireEvent.click(screen.getByRole("tab", { name: "Contact support" }));
    const send = screen.getByRole("button", { name: "Send" });
    expect(send).toBeDisabled();
    fireEvent.change(screen.getByRole("textbox", { name: "Subject" }), { target: { value: "Screens missing " } });
    fireEvent.change(screen.getByRole("textbox", { name: "Message" }), { target: { value: "The strip is empty after a Zoom call." } });
    expect(screen.getByRole("textbox", { name: "Message" })).toHaveAttribute("maxlength", String(MESSAGE_MAX));
    await act(flushAsync);
    const attach = screen.getByRole("checkbox", { name: "Include a report from this computer" });
    expect(attach).not.toBeChecked();
    expect(attach).toHaveAccessibleDescription("Your last Windows check report, from 16 November 2026: the app version, the system and what it allows EchoLedger. Never your recordings or transcripts.");
    fireEvent.click(send);
    await act(flushAsync);
    expect(callsOf("support_send")).toEqual([{ subject: "Screens missing", message: "The strip is empty after a Zoom call.", includeDeviceReport: false }]);
    expect(screen.getByRole("heading", { name: "Message sent" })).toHaveFocus();

    fireEvent.click(screen.getByRole("button", { name: "Write another" }));
    fireEvent.change(screen.getByRole("textbox", { name: "Subject" }), { target: { value: "Again" } });
    fireEvent.change(screen.getByRole("textbox", { name: "Message" }), { target: { value: "With the report." } });
    fireEvent.click(screen.getByRole("checkbox", { name: "Include a report from this computer" }));
    fail("support_send", "You've sent 5 messages this hour. Try again later.");
    fireEvent.click(screen.getByRole("button", { name: "Send" }));
    await act(flushAsync);
    expect(callsOf("support_send")[1]).toEqual({ subject: "Again", message: "With the report.", includeDeviceReport: true });
    expect(screen.getByRole("alert")).toHaveTextContent("You've sent 5 messages this hour. Try again later.");
    expect(screen.getByRole("textbox", { name: "Message" })).toHaveValue("With the report.");
  });
});

describe("Contact support says exactly which report goes with it", () => {
  const contact = async (platform: string) => {
    const { onMacCheck } = await show(platform);
    fireEvent.click(screen.getByRole("tab", { name: "Contact support" }));
    await act(flushAsync);
    return onMacCheck;
  };

  it("on a Mac: the last Mac check report and its date, and Run the Mac check first opens it", async () => {
    const onMacCheck = await contact("macos");
    expect(screen.getByRole("checkbox", { name: "Include a report from this computer" })).toHaveAccessibleDescription(/^Your last Mac check report, from 16 November 2026:/);
    fireEvent.click(screen.getByRole("button", { name: "Run the Mac check first" }));
    expect(onMacCheck).toHaveBeenCalled();
  });

  it("no report yet: says so, and there is nothing to tick; Windows offers its own check first", async () => {
    respond("last_device_report", { sentAt: null });
    respond("support_send", null);
    const onMacCheck = await contact("windows");
    const box = screen.getByRole("checkbox", { name: "Include a report from this computer" });
    expect(box).toBeDisabled();
    expect(box).toHaveAccessibleDescription("No report from this computer yet.");
    expect(screen.queryByRole("button", { name: "Run the Mac check first" })).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Run the Windows check first" }));
    expect(onMacCheck).toHaveBeenCalled();
    expect(reportLine("other", "2026-11-16T10:00:00Z")).toMatch(/^Your last device check report, from /);
  });

  it("a core without the command yet counts as no report", async () => {
    fail("last_device_report", "command last_device_report not found");
    await contact("windows");
    expect(screen.getByRole("checkbox", { name: "Include a report from this computer" })).toHaveAccessibleDescription("No report from this computer yet.");
    expect(reportLine("macos", undefined)).toBe("Looking for this computer's last report…");
  });
});

describe("the app with ui_v2.settings", () => {
  it("Settings › Help opens the new Help page, and its back link returns to Settings", async () => {
    respond("app_status", makeStatus({ platform: "windows" }));
    respond("library_list", [makeItem("a")]);
    respond("library_refresh", [makeItem("a")]);
    respond("get_settings", makeSettings());
    respond("list_clients", { data: [] });
    respond("mic_users", []);
    respond("account_get", null);
    respond("storage_info", null);
    respond("ui_flags", { ui_flags: { "ui_v2.shell": true, "ui_v2.settings": true } });
    render(<MainApp />);
    await act(flushAsync);
    await act(flushAsync);
    fireEvent.click(within(await screen.findByRole("navigation", { name: "Main" })).getByRole("button", { name: "Settings" }));
    await act(flushAsync);
    await act(flushAsync);
    fireEvent.click(await screen.findByRole("button", { name: "Help" }));
    await act(flushAsync);
    await act(flushAsync);
    expect(await screen.findByRole("heading", { level: 1, name: "Help" })).toBeInTheDocument();
    expect(await screen.findByRole("list", { name: "Guides" })).toBeInTheDocument();
    fireEvent.click(document.querySelector("[data-v2=help] > .el-page__back")!);
    expect(await screen.findByRole("heading", { level: 1, name: "Settings" })).toBeInTheDocument();
  });

  it("the palette's Help & shortcuts opens the new Help page on Shortcuts, never classic's English sheet (FIX-09)", async () => {
    respond("app_status", makeStatus({ platform: "windows" }));
    respond("library_list", [makeItem("a")]);
    respond("library_refresh", [makeItem("a")]);
    respond("get_settings", makeSettings());
    respond("list_clients", { data: [] });
    respond("mic_users", []);
    respond("account_get", null);
    respond("storage_info", null);
    respond("ui_flags", { ui_flags: { "ui_v2.shell": true, "ui_v2.settings": true } });
    render(<MainApp />);
    await act(flushAsync);
    await act(flushAsync);
    await screen.findByRole("navigation", { name: "Main" });
    fireEvent.keyDown(document.body, { key: "k", ctrlKey: true });
    const palette = await screen.findByRole("dialog", { name: "Command palette" });
    fireEvent.change(within(palette).getByRole("combobox"), { target: { value: "Help & shortcuts" } });
    await act(flushAsync);
    fireEvent.keyDown(within(palette).getByRole("combobox"), { key: "Enter" });
    await act(flushAsync);
    await act(flushAsync);
    expect(await screen.findByRole("heading", { level: 1, name: "Help" })).toBeInTheDocument();
    expect(screen.getByRole("tab", { name: "Shortcuts" })).toHaveAttribute("aria-selected", "true");
    expect(document.querySelector(".sheet-title")).toBeNull();
  });

  it("the rail's Help and the menu bar's Help open the guides; the ? key and Keyboard shortcuts open the keys", async () => {
    respond("app_status", makeStatus({ platform: "macos" }));
    respond("library_list", [makeItem("a")]);
    respond("library_refresh", [makeItem("a")]);
    respond("get_settings", makeSettings());
    respond("list_clients", { data: [] });
    respond("mic_users", []);
    respond("account_get", null);
    respond("storage_info", null);
    respond("ui_flags", { ui_flags: { "ui_v2.shell": true, "ui_v2.library": true, "ui_v2.settings": true } });
    render(<MainApp />);
    await act(flushAsync);
    await act(flushAsync);
    const settled = async () => { await act(flushAsync); await act(flushAsync); };
    const open = async (tab: "Guides" | "Shortcuts") => {
      await settled();
      expect(await screen.findByRole("heading", { level: 1, name: "Help" })).toBeInTheDocument();
      expect(screen.getByRole("tab", { name: tab })).toHaveAttribute("aria-selected", "true");
    };
    const inRail = within(await screen.findByRole("navigation", { name: "Main" })).getByRole("button", { name: "Help" });
    fireEvent.click(inRail);
    await open("Guides");
    fireEvent.keyDown(document.body, { key: "?" });
    await open("Shortcuts");
    act(() => void runAction("help.help", { platform: "macos" }));
    await open("Guides");
    act(() => void runAction("help.shortcuts", { platform: "macos" }));
    await open("Shortcuts");
  });
});

describe("Help › Shortcuts and Settings › Keyboard shortcuts follow the layout", () => {
  beforeEach(() => {
    resetTauriMock();
    respond("get_settings", makeSettings());
  });

  it("with the three levels: ⌘1…⌘6, ⌥1…⌥9, ⌘\\ and ⌘[ / ⌘] in place of the sidebar's [; without, the [ stays", async () => {
    const { windowKeys } = await import("../../views/main/HelpDialog");
    const { appKeys } = await import("../../views/main/AppSettings");
    for (const keys of [windowKeys("macos", true).map(([k]) => k), appKeys("macos", true).map(([k]) => k)]) {
      expect(keys).not.toContain("[");
      expect(keys).toEqual(expect.arrayContaining(["⌘1 … ⌘6", "⌥1 … ⌥9", "⌘\\", "⌘[ / ⌘]"]));
    }
    expect(appKeys("windows", true).map(([k]) => k)).toEqual(expect.arrayContaining(["Ctrl+1 … Ctrl+6", "Alt+1 … Alt+9", "Ctrl+\\", "Ctrl+[ / Ctrl+]"]));
    expect(windowKeys("windows").map(([k]) => k)).toContain("[");
    for (const keys of [windowKeys("windows", true), appKeys("windows", true)]) expect(keys).toContainEqual(["Ctrl+F", "Find in the open transcript. When no recording is open: search."]);
    // No single key starts the microphone (MX-213): the voice note's own keys, where the window has them.
    for (const keys of [windowKeys, appKeys]) {
      expect(keys("windows", true)).toContainEqual(["Ctrl+Shift+N", "Start or stop a voice note"]);
      expect(keys("macos", true)).toContainEqual(["⇧⌘N", "Start or stop a voice note"]);
      for (const three of [true, false]) expect(keys("macos", three).map(([k]) => k)).not.toContain("N");
      expect(keys("windows").some(([, what]) => what.includes("voice note"))).toBe(false);
    }
    expect(appKeys("windows").map(([k]) => k)).toContain("[");
    // Help's Shortcuts tab reads the layout's list.
    render(<div className="el-root"><HelpV2 platform="macos" onBack={() => undefined} start={{ tab: "shortcuts", seq: 1 }} threeLevels /></div>);
    await act(flushAsync);
    const list = within(document.querySelector<HTMLElement>('dl[aria-label="In this window"]')!);
    expect(list.queryByText("Collapse or expand the sidebar")).toBeNull();
    expect(list.getByText("Hide or show the panel")).toBeInTheDocument();
  });

  it("with screen help, the Call Assistant's keys as set (a Mac's, Windows', none), each with Settings' line that they work during calls only", async () => {
    const anywhere = async (platform: string, screenHelp: boolean, shortcuts: Record<string, string>) => {
      respond("get_settings", { ...makeSettings(), shortcuts: { ...makeSettings().shortcuts, ...shortcuts } });
      const { unmount } = render(<div className="el-root"><HelpV2 platform={platform} onBack={() => undefined} start={{ tab: "shortcuts", seq: 1 }} screenHelp={screenHelp} /></div>);
      await act(flushAsync);
      const rows = [...document.querySelectorAll('dl[aria-label="Anywhere on this computer"] .el-keys__row')].map((row) => [
        row.querySelector("kbd")!.textContent, row.querySelector("dd")!.firstChild!.textContent, row.querySelector(".el-keys__note")?.textContent ?? null,
      ]);
      unmount();
      return rows;
    };
    const defaults = { help_now: "Control+Alt+H", look_at_screen: "Control+Alt+Super+L" };
    const mac = await anywhere("macos", true, defaults);
    expect(mac.slice(-2)).toEqual([["⌃⌥H", "Help me now", "Works during calls only"], ["⌃⌥⌘L", "Look at screen", "Works during calls only"]]);
    // Only these two say it: the others work whenever.
    expect(mac.filter(([, , note]) => note).length).toBe(2);
    const windows = await anywhere("windows", true, { help_now: "Control+Alt+H", look_at_screen: "CommandOrControl+Alt+Shift+L" });
    expect(windows.slice(-2).map(([keys]) => keys)).toEqual(["Ctrl + Alt + H", "Ctrl + Alt + Shift + L"]);
    // Cleared in Settings: Not set, as every other key.
    const cleared = await anywhere("windows", true, { help_now: "", look_at_screen: "" });
    expect(cleared.slice(-2).map(([keys]) => keys)).toEqual(["Not set", "Not set"]);
    // Without screen help, neither is listed.
    const off = await anywhere("windows", false, defaults);
    expect(off.map(([, what]) => what)).not.toContain("Help me now");
    expect(off.map(([, what]) => what)).not.toContain("Look at screen");
    expect(off.length).toBe(mac.length - 2);
  });

  it("with the captions and the card small by default, their size keys, each saying when it works", async () => {
    const anywhere = async (compactFloating: boolean) => {
      respond("get_settings", { ...makeSettings(), shortcuts: { ...makeSettings().shortcuts, small_window: "CommandOrControl+Alt+Shift+1", medium_window: "CommandOrControl+Alt+Shift+2", large_window: "" } });
      const { unmount } = render(<div className="el-root"><HelpV2 platform="windows" onBack={() => undefined} start={{ tab: "shortcuts", seq: 1 }} compactFloating={compactFloating} /></div>);
      await act(flushAsync);
      const rows = [...document.querySelectorAll('dl[aria-label="Anywhere on this computer"] .el-keys__row')].map((row) => [
        row.querySelector("kbd")!.textContent, row.querySelector("dd")!.firstChild!.textContent, row.querySelector(".el-keys__note")?.textContent ?? null,
      ]);
      unmount();
      return rows;
    };
    const on = await anywhere(true);
    const line = "Works while the captions or the Assistant show";
    expect(on.slice(-3)).toEqual([["Ctrl + Alt + Shift + 1", "Small window", line], ["Ctrl + Alt + Shift + 2", "Medium window", line], ["Not set", "Large window", line]]);
    const off = await anywhere(false);
    expect(off.map(([, what]) => what)).not.toContain("Small window");
    expect(off.length).toBe(on.length - 3);
  });
});

describe("the older Help sheet (? when the new Help can't be reached) follows the layout too", () => {
  beforeEach(() => {
    resetTauriMock();
    respond("get_settings", makeSettings());
  });

  it("with the three levels it lists the panel's keys, not the sidebar's [", async () => {
    const { HelpDialog } = await import("../../views/main/HelpDialog");
    const { unmount } = render(<HelpDialog platform="windows" threeLevels onClose={() => undefined} onSettings={() => undefined} />);
    await act(flushAsync);
    expect(screen.queryByText("Collapse or expand the sidebar")).toBeNull();
    expect(screen.getByText("Hide or show the panel")).toBeInTheDocument();
    expect(screen.getByText("Ctrl+1 … Ctrl+6")).toBeInTheDocument();
    unmount();
    render(<HelpDialog platform="windows" onClose={() => undefined} onSettings={() => undefined} />);
    await act(flushAsync);
    expect(screen.getByText("Collapse or expand the sidebar")).toBeInTheDocument();
  });

  it("UX-07: with zoom on, Help › Keyboard shortcuts lists its keys (Ctrl + the wheel off a Mac); without it, not", async () => {
    const { windowKeys } = await import("../../views/main/HelpDialog");
    expect(windowKeys("macos", true, true)).toContainEqual(["⌘+ / ⌘− / ⌘0", "Zoom in, zoom out, or back to 100%"]);
    expect(windowKeys("windows", true, true)).toContainEqual(["Ctrl++ / Ctrl+− / Ctrl+0", "Zoom in, zoom out, or back to 100% (Ctrl + the mouse wheel too)"]);
    expect(windowKeys("windows", true).some(([, what]) => what.startsWith("Zoom"))).toBe(false);
  });
});
