// D-252: the core's own words (the tray, the Dock, the Jump List, its notifications) follow the window's language. The
// window sends each English line the core says (i18n/coreWords.json, which the core reads too) through its catalogue,
// whenever its language changes; none in English. The after-call notice's sentence, the core's, is said in it too.
import { afterEach, describe, expect, it, vi } from "vitest";
import { act, render, screen } from "@testing-library/react";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { callsOf, flushAsync, resetTauriMock, respond } from "../test/tauri";
import { makeStatus } from "../test/fixtures";
import { resetLanguageForTests, setLanguage } from "../i18n";
import { KEPT_LANGUAGE_KEY, useFollowLanguage } from "../i18n/language";
import { CORE_LINES, CoreWords, coreLine, coreWordLines } from "./coreWords";
import { AfterCallNoticeV2 } from "../v2/shell/AfterCallNotice";

vi.mock("@tauri-apps/api/core", async () => (await import("../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../test/tauri")).eventModule);

const UR = JSON.parse(readFileSync(join(__dirname, "../i18n/ur.json"), "utf8")) as Record<string, string>;
const NOTICE = "After each call now asks before transcribing. To transcribe every call as before, choose Transcribe every call";

afterEach(() => {
  resetLanguageForTests();
  resetTauriMock();
});

describe("the core's own words in the window's language (D-252)", () => {
  it("every line the core says has its Urdu, and none is listed twice", () => {
    expect(CORE_LINES.length).toBeGreaterThan(30);
    expect(new Set(CORE_LINES).size).toBe(CORE_LINES.length);
    expect(CORE_LINES.filter((line) => !UR[line])).toEqual([]);
    // The core's own Rust reads the same list (words.rs KNOWN).
    expect(readFileSync(join(__dirname, "../../src-tauri/src/words.rs"), "utf8")).toContain('include_str!("../../src/i18n/coreWords.json")');
  });

  it("English sends none (the core's own English); Urdu sends each line through the catalogue, its placeholders kept", async () => {
    expect(coreWordLines("en")).toEqual({});
    resetLanguageForTests(UR);
    await act(() => setLanguage("ur"));
    const lines = coreWordLines("ur");
    expect(Object.keys(lines)).toEqual([...CORE_LINES]);
    expect(lines["Open EchoLedger"]).toBe("EchoLedger کھولیں");
    expect(lines["Recording · :time"]).toBe("ریکارڈنگ · :time");
    expect(lines["Review Recordings (:count)"]).toBe("ریکارڈنگز دیکھیں (:count)");
    // The small after-call card's notifications (UX-12): the app's own Undo, as the card says it.
    expect(lines["Undo"]).toBe("واپس کریں");
    // The grouped notification's headline, the grouped card's own: both forms go, the core picks one as tc() does.
    expect(lines[":count calls"]).toBe(":count کال|:count کالز");
    expect(lines[":count calls saved as audio"]).toBe(":count کال کی آڈیو محفوظ ہو گئی|:count کالز کی آڈیو محفوظ ہو گئی");
  });

  it("a log-out that was called off: both notices have their Urdu, and begin with an Urdu letter", () => {
    // Windows lays a notification out by its first letter: a line that begins with a Latin name would read left to right.
    const source = readFileSync(join(__dirname, "../../src-tauri/src/app_life/goes_on.rs"), "utf8");
    const notices = [...source.matchAll(/^pub const (?:GOES_ON|STOPPED): \(&str, &str\) = \(\s*"([^"]+)",\s*"([^"]+)",\s*\);/gm)].flatMap(([, title, body]) => [title, body]);
    expect(notices).toHaveLength(4);
    for (const line of notices) {
      expect(CORE_LINES).toContain(line);
      expect(UR[line], line).toMatch(/^[\u0600-\u06FF]/);
    }
    expect(notices[3]).toContain(" Press Record ");
    expect(UR[notices[3]], "the button's own word").toContain(`“${UR["Record"]}”`);
  });

  /** The main window's part that decides its language and sends the core's words (MainApp). */
  function Window(props: { urdu: boolean; known: boolean; signedIn: boolean | null; account?: { language: string | null } | null }) {
    const decided = useFollowLanguage(props.urdu, props.known, props.signedIn, props.account as never);
    return <CoreWords decided={decided} />;
  }

  it("a start with Urdu kept sends Urdu, never English first (the window starts in English until it knows)", async () => {
    respond("core_words_set", null);
    resetLanguageForTests(UR);
    localStorage.setItem(KEPT_LANGUAGE_KEY, JSON.stringify({ on: true, account: "ur" }));
    try {
      // The core hasn't said yet whether this computer is signed in, nor the server its flags: nothing is decided.
      const { rerender } = render(<Window urdu={false} known={false} signedIn={null} />);
      await act(flushAsync);
      expect(callsOf("core_words_set")).toEqual([]);
      // Signed in, the flags still on their way: still nothing.
      rerender(<Window urdu={false} known={false} signedIn={true} />);
      await act(flushAsync);
      expect(callsOf("core_words_set")).toEqual([]);
      // The flags say Urdu is on; the account still loads: the language kept here decides, and only Urdu goes.
      rerender(<Window urdu={true} known={true} signedIn={true} />);
      await act(flushAsync);
      const sent = callsOf("core_words_set") as { language: string; lines: Record<string, string> }[];
      expect(sent.map((c) => c.language)).toEqual(["ur"]);
      expect(sent[0].lines["Quit EchoLedger"]).toBe("EchoLedger بند کریں");
      // The account says English: English goes, after it.
      rerender(<Window urdu={true} known={true} signedIn={true} account={{ language: "en" }} />);
      await act(flushAsync);
      expect(callsOf("core_words_set").at(-1)).toEqual({ language: "en", lines: {} });
    } finally {
      localStorage.removeItem(KEPT_LANGUAGE_KEY);
    }
  });

  it("classic or Urdu off decides English as it is; a decided language is sent once, and again only when it changes", async () => {
    respond("core_words_set", null);
    resetLanguageForTests(UR);
    const { rerender } = render(<Window urdu={false} known={true} signedIn={true} />);
    await act(flushAsync);
    expect(callsOf("core_words_set")).toEqual([{ language: "en", lines: {} }]);
    rerender(<Window urdu={false} known={true} signedIn={true} account={{ language: "en" }} />);
    await act(flushAsync);
    expect(callsOf("core_words_set")).toHaveLength(1);
    // The leaf on its own: nothing until a language is decided.
    render(<CoreWords decided={null} />);
    await act(flushAsync);
    expect(callsOf("core_words_set")).toHaveLength(1);
  });

  it("the after-call notice: the core's sentence, its button and its answer in the window's language", async () => {
    respond("after_call_notice_answer", makeStatus());
    resetLanguageForTests(UR);
    await act(() => setLanguage("ur"));
    render(<AfterCallNoticeV2 text={NOTICE} onStatus={vi.fn()} />);
    expect(screen.getByTestId("after-call-notice-v2")).toHaveTextContent(UR[NOTICE]);
    act(() => screen.getByRole("button", { name: "ہر کال ٹرانسکرائب کریں" }).click());
    await act(flushAsync);
    expect(screen.getByText("اب ہر کال ٹرانسکرائب ہوتی ہے۔")).toBeInTheDocument();
  });

  it("the core's notice sentence is the one the catalogue translates", () => {
    const settings = readFileSync(join(__dirname, "../../src-tauri/src/settings.rs"), "utf8");
    expect(settings).toContain(`pub const AFTER_CALL_NOTICE: &str = "${NOTICE}";`);
    expect(UR[NOTICE]).toBeTruthy();
  });
});

describe("the core's fixed sentences the window shows as they come, in its language", () => {
  /** The fixed sentences of a core file: its string constants and the sentences it sets as an update's message. */
  const sentences = (file: string, pattern: RegExp) => {
    const source = readFileSync(join(__dirname, `../../src-tauri/src/${file}`), "utf8").split("#[cfg(test)]")[0];
    return [...source.matchAll(pattern)].map((m) => m[1]);
  };

  it("Home's permission banners: each sentence about a permission that is off has its Urdu", () => {
    const lines = sentences("permissions.rs", /const (?:NO_|NOTHING_|SYSTEM_)[A-Z_]+: &str = "([^"]+)";/g);
    expect(lines.length).toBeGreaterThanOrEqual(9);
    expect(lines.filter((line) => !UR[line])).toEqual([]);
  });

  it("About's update line: each of the updater's own sentences has its Urdu", () => {
    const lines = [
      ...sentences("updates.rs", /const (?:NEEDS_HTTPS|NOT_SIGNED_IN|INSTALLING): &str = "([^"]+)";/g),
      ...sentences("updates.rs", /(?:UpdatePhase::\w+, |Some\()"([^"{}]+)"\.into\(\)/g),
    ];
    expect(lines).toContain("You have the latest version.");
    expect(lines.length).toBeGreaterThanOrEqual(12);
    expect(lines.filter((line) => !UR[line])).toEqual([]);
  });
});

describe("a core line with a list (D-295)", () => {
  const SENTENCE = { line: "Not recorded by themselves: :apps.", values: { apps: ["Zoom", "Google Meet"] } };

  it("in Urdu says each item in its own isolate, the list in a right-to-left one: the first item on the right", async () => {
    await setLanguage("ur", { root: false });
    const said = coreLine("Not recorded by themselves: Zoom, Google Meet.", SENTENCE);
    // Zoom first, read from the right: one left-to-right run "Zoom, Google Meet" would put Zoom on the left.
    expect(said).toContain("\u2067\u2068Zoom\u2069، \u2068Google Meet\u2069\u2069");
    expect(said.replace(/[\u2066-\u2069]/g, "")).toBe("ان کی کالز خودبخود ریکارڈ نہیں ہوتیں: Zoom، Google Meet۔");
  });

  it("in English joins the items as they are, with no marks", () => {
    expect(coreLine("Not recorded by themselves: Zoom, Google Meet.", SENTENCE)).toBe("Not recorded by themselves: Zoom, Google Meet.");
    expect(coreLine("x", { line: "Not recorded by themselves: :apps.", values: { apps: [] } })).toBe("Not recorded by themselves: none.");
  });
});
