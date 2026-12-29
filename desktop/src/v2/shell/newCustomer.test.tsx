// What a new customer stumbled over on the walk from the first start to after the call: warnings that stayed English in an
// Urdu window, an Urdu word that ran into the name before it, answers torn apart on a person's page.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, render, screen, within } from "@testing-library/react";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { resetTauriMock, respond } from "../../test/tauri";
import { missingShort } from "../../lib/controls";
import type { MissingPermission } from "../../lib/ipc";
import { scriptWarning } from "../../lib/languages";
import { titleOf } from "../../lib/settingsRegistry";
import { CommandPalette } from "../../views/main/CommandPalette";
import { lostLine } from "../../views/main/Permissions";
import { makeStatus } from "../../test/fixtures";
import { RecordingPill, type PillActions, type PillModel } from "../controls/RecordingPill";
import ur from "../../i18n/ur.json";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const src = join(dirname(fileURLToPath(import.meta.url)), "../..");
const lines = ur as Record<string, string>;
const urdu = async () => { resetLanguageForTests(lines); await act(() => setLanguage("ur", { root: false })); };
const LATIN = /[A-Za-z]{2,}/g;
/** The words left in Latin letters, without names that stay as they are. */
const english = (text: string) => (text.match(LATIN) ?? []).filter((word) => !["EchoLedger", "macOS", "System", "Settings", "Audio", "Recording", "Screen", "Mac"].includes(word));

beforeEach(() => { resetTauriMock(); resetLanguageForTests(); });
afterEach(() => { cleanup(); resetLanguageForTests(); });

const missing = (kind: MissingPermission["kind"], otherSide?: MissingPermission["otherSide"]): MissingPermission => ({ kind, sentence: "", ...(otherSide ? { otherSide } : {}) });

describe("the warnings of a recording, in the window's language", () => {
  const all: [string, MissingPermission[]][] = [
    ["no sound", [missing("system_audio", "no_sound")]],
    ["the other side", [missing("system_audio", "permission")]],
    ["the microphone", [missing("microphone")]],
    ["the computer's sound", [missing("system_audio")]],
    ["both", [missing("microphone"), missing("system_audio")]],
  ];
  it.each(all)("%s has its Urdu", (_, what) => {
    const line = missingShort(what)!;
    expect(lines[line], line).toBeTruthy();
    expect(english(lines[line])).toEqual([]);
  });

  it("the recording controls say it in Urdu, its buttons too, and mark the row as Urdu", async () => {
    await urdu();
    const model: PillModel = { elapsed: "02:14", name: "Omar", paused: false, captions: false, language: "UR+EN", screens: null,
      warning: { text: "Can't hear your computer's sound", sentence: "Can't hear your computer's sound. Allow System Audio Recording for EchoLedger, and check that the call's sound plays on this Mac.", notRecorded: true } };
    respond("ui_flags", { ui_flags: {} });
    render(<RecordingPill model={model} actions={{} as PillActions} />);
    const row = screen.getByTestId("missing-permission");
    expect(row).toHaveTextContent(lines["Can't hear your computer's sound"]);
    expect(row).toHaveAttribute("lang", "ur");
    expect(within(row).getAllByRole("button").map((b) => b.textContent)).toEqual([lines["Open System Settings"], lines["Try again"]]);
  });

  it("what macOS took away is said whole, for one, two and three of them; a line it does not know stays as the core said it", async () => {
    const one = "macOS no longer lets EchoLedger use the microphone.";
    const two = "macOS no longer lets EchoLedger use the microphone and system audio.";
    const three = "macOS no longer lets EchoLedger use the microphone, system audio and Screen Recording.";
    for (const line of [one, two, three, "Something new."]) expect(lostLine(line)).toBe(line);
    await urdu();
    expect(stripIsolates(lostLine(one))).toBe("مائیکروفون اب EchoLedger کے لیے بند ہے: macOS نے اجازت واپس لے لی۔");
    for (const line of [one, two, three]) expect(english(lostLine(line)), line).toEqual([]);
    expect(stripIsolates(lostLine(three))).toContain("مائیکروفون، سسٹم آڈیو اور Screen Recording");
    expect(lostLine("Something new.")).toBe("Something new.");
  });
});

describe("words a customer can follow", () => {
  it("a wrong script names the menu on the same page, not the website's console, in both languages", async () => {
    const both = () => ["latin", "devanagari"].map((kind) => scriptWarning(kind) ?? "");
    const before = both();
    for (const line of before) { expect(line).toContain("⋯"); expect(line).not.toMatch(/console|engine/i); }
    await urdu();
    for (const line of both()) { expect(line).toContain("⋯"); expect(line).not.toMatch(/کنسول|انجن/); }
  });

  it("the app's own zoom is an Urdu word; the call app keeps its name", async () => {
    expect([titleOf("appearance.zoom"), titleOf("calls.app.zoom")]).toEqual(["Zoom", "Zoom"]);
    await urdu();
    expect([titleOf("appearance.zoom"), titleOf("calls.app.zoom")]).toEqual(["زوم", "Zoom"]);
  });
});

describe("the look", () => {
  it("a search opened before the title row is drawn stands whole in the window, not cut off at its left", () => {
    expect(document.querySelector(".el-titlerow__middle")).toBeNull();
    render(<CommandPalette status={makeStatus()} onClose={() => undefined} onGo={() => undefined} run={() => undefined} onOpenRecording={() => undefined} look="v2" inRow />);
    // The style moves it back by half its width, so its `left` is its middle.
    const { left, position } = screen.getByRole("dialog").style;
    expect(position).toBe("fixed");
    expect(parseFloat(left)).toBe(window.innerWidth / 2);
  });

  it("the invisible marks around a name have a face without width in both style sheets, so the next Urdu word keeps its space", () => {
    for (const file of ["styles.css", "v2/styles/v2.css"]) {
      const faces = [...readFileSync(join(src, file), "utf8").matchAll(/@font-face\s*\{[^}]*font-family: "EL Nastaliq";[^}]*\}/g)].map(([rule]) => rule);
      const marks = faces.filter((rule) => rule.includes("madad-signs.ttf"));
      expect(marks, file).toHaveLength(1);
      expect(marks[0], file).toMatch(/unicode-range:[^;]*U\+2066-2069/);
    }
  });

  it("an Urdu warning under the recording controls takes the pill's own line, so it stays inside the pill's window", () => {
    const css = readFileSync(join(src, "v2/styles/v2.css"), "utf8");
    expect(css).toMatch(/\.el-pill-warning:lang\(ur\) \{[^}]*line-height: var\(--el-component-pill-text-urdu-line\)/);
    expect(css).toMatch(/\.el-pill-warning:lang\(ur\) \.el-button \{[^}]*block-size: var\(--el-component-pill-text-urdu-line\)/);
  });

  it("the setup guide fills the window, so its card stands in the middle on one background", () => {
    expect(readFileSync(join(src, "styles.css"), "utf8")).toMatch(/\.onboarding-window \{ display: grid; min-height: 100vh; \}/);
    expect(readFileSync(join(src, "views/main/MainApp.tsx"), "utf8")).toMatch(/onboarding-window"><OnboardingV2 /);
  });

  it("the answers about a person's place stand in one group, and a page starts at its very top", () => {
    const css = readFileSync(join(src, "v2/people/people.css"), "utf8");
    expect(css).toMatch(/\.el-people-where__answers \{[^}]*display: inline-flex/);
    expect(css).toMatch(/\.el-people__in \{ scroll-margin-block-start: calc\(/);
    const page = readFileSync(join(src, "v2/people/Whereabouts.tsx"), "utf8");
    const group = page.slice(page.indexOf("el-people-where__answers"), page.indexOf("</span>", page.indexOf("el-people-where__answers")));
    for (const word of ['w("yes")', 'w("otherPlace")', 'w("no")']) expect(group).toContain(word);
  });
});
