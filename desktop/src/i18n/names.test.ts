// V23-02 (PLAN_CALL_ASSISTANT D1): the Call Assistant's names behind `ca_names`. Every line the person can see that
// says "Live Assist" in the files V23-02 owns has its new line (RENAMED) with its Urdu; t() says the new one while the
// flag is on and the old one while it is off; the rail reads Library, Projects, Assistant, Ask, Tools, Activity, Settings
// with the Assistant on ⌘3; the rename notice shows for 30 days to someone who used Live Assist.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { afterEach, describe, expect, it } from "vitest";
import { act } from "@testing-library/react";
import { resetLanguageForTests, setLanguage, stripIsolates, t, tc } from "./index";
import ur from "./ur.json";
import { OLD_NAME_ALIAS, RENAMED, RENAME_NOTICE, newNames, setNewNames } from "./names";
import { keyedPlaces, placeKey, placeName, placeSpokenName, railPlaces } from "../v2/shell/NavRail";
import { renameNoticeShows } from "../v2/live/CoachV2";
import { setting, titleOf } from "../lib/settingsRegistry";
import { GOAL_GROUPS } from "../v2/settings/groups";
import { modeNote } from "../v2/assist/card";
import { setPeopleNames } from "../lib/placeNames";
import { appKeys } from "../views/main/AppSettings";
import { windowKeys } from "../views/main/HelpDialog";

const src = join(dirname(fileURLToPath(import.meta.url)), "..");
const catalogue = ur as Record<string, string>;

/** The files V23-02 owns that show the assistant's name (the card window, the menus' actions.json and the share pages
 * belong to other items). */
const OWNED = [
  "v2/shell/NavRail.tsx", "v2/shell/NavShell.tsx", "v2/shell/Shell.tsx", "v2/shell/PlacePanels.tsx", "v2/shell/FirstRunTips.tsx",
  "v2/live/LiveV2.tsx", "v2/live/CoachV2.tsx", "v2/live/LiveAssistSection.tsx", "v2/live/offered.ts", "v2/home/HomeV2.tsx",
  "v2/library/LibraryTop.tsx", "v2/settings/AccountCard.tsx", "v2/ask/AnswerFeedback.tsx", "v2/controls/RecordingPill.tsx",
  "views/overlay/OverlayApp.tsx", "views/pill/PillApp.tsx", "views/main/PrivacySettings.tsx", "views/main/RecordView.tsx",
  "views/main/ScreenSettings.tsx", "views/main/CommandPalette.tsx", "views/main/HelpDialog.tsx", "views/main/HomeView.tsx",
  "views/dictation/DictationApp.tsx", "lib/callChoice.ts", "lib/settingsRegistry.ts", "lib/assistButton.ts",
];

/** The strings in a file the person can see: its quoted strings and JSX text, comments left out. */
function shownStrings(file: string): string[] {
  const code = readFileSync(join(src, file), "utf8").replace(/\/\*[\s\S]*?\*\//g, "").replace(/^\s*\/\/.*$/gm, "").replace(/\{\/\*[\s\S]*?\*\/\}/g, "");
  const quoted = [...code.matchAll(/"((?:[^"\\\n]|\\.)*)"/g)].map((m) => m[1]);
  const jsx = [...code.matchAll(/>([^<>{}\n]*Live Assist[^<>{}\n]*)</g)].map((m) => m[1].trim());
  return [...quoted, ...jsx];
}

afterEach(() => {
  setNewNames(false);
  setPeopleNames(false);
  resetLanguageForTests();
});

describe("the Call Assistant's names (ca_names)", () => {
  it("every line in V23-02's files that names Live Assist has its new line, with its Urdu", () => {
    const old = OWNED.flatMap((file) => shownStrings(file).filter((s) => s.includes("Live Assist")).map((s) => [file, s] as const));
    expect(old.length).toBeGreaterThan(5);
    const missing = old.filter(([, s]) => !(s.trim() in RENAMED) && s !== OLD_NAME_ALIAS).map(([file, s]) => `${file}: ${s}`);
    expect(missing).toEqual([]);
    for (const [from, to] of Object.entries(RENAMED)) {
      expect(to, from).not.toMatch(/Live Assist/);
      if (catalogue[from]) expect(catalogue[to], `Urdu for ${to}`).toMatch(/[؀-ۿ]/);
    }
    for (const line of [RENAME_NOTICE, "Tools", "Help in interviews and client meetings."]) expect(catalogue[line], line).toMatch(/[؀-ۿ]/);
  });

  it("t() says the new line while the flag is on, the old one while off, in English and Urdu", async () => {
    expect(t("Live Assist")).toBe("Live Assist");
    setNewNames(true);
    expect(newNames()).toBe(true);
    expect(t("Live Assist")).toBe("Call Assistant");
    expect(t("Coach")).toBe("Assistant");
    expect(t("Show Live Assist card")).toBe("Show the assistant card");
    expect(tc("Live Assist: :left of :limit minutes left", 12, { left: 12, limit: 30 })).toBe("Call Assistant: 12 of 30 minutes left");
    // The card's ⋯ (AssistCardV2): its minutes line says the name, never "assist".
    const minutes = ":count minute of assist left this month|:count minutes of assist left this month";
    expect([tc(minutes, 240), tc(minutes, 1)]).toEqual(["240 minutes of Call Assistant left this month", "1 minute of Call Assistant left this month"]);
    resetLanguageForTests(catalogue);
    await act(() => setLanguage("ur", { root: false }));
    setNewNames(true);
    expect(t("Live Assist")).toBe("کال اسسٹنٹ");
    expect(t("Coach")).toBe("اسسٹنٹ");
    expect(stripIsolates(placeName("live"))).toBe("ٹولز");
    expect(stripIsolates(tc(minutes, 240))).toBe("اس مہینے کال اسسٹنٹ کے 240 منٹ باقی ہیں");
    setNewNames(false);
    expect(t("Live Assist")).toBe("لائیو اسسٹ");
  });

  it("a setting's title says the new name in English too: the registry's own entry only while the flag is off", () => {
    const card = setting("share_privacy.card");
    expect(card.title).toBe("Live Assist card");
    expect(setting("share_privacy.card")).toBe(card);
    setNewNames(true);
    expect(titleOf("share_privacy.card")).toBe("Call Assistant card");
    expect(titleOf("share_privacy.main")).toBe("Main window");
  });

  it("the rail: Library, Projects, Assistant, Ask, Tools, Activity, Settings; the Assistant on ⌘3", () => {
    expect(railPlaces()).toEqual(["library", "projects", "live", "coach", "ask", "activity", "settings"]);
    expect(placeName("live")).toBe("Live");
    setNewNames(true);
    expect(railPlaces().map(placeName)).toEqual(["Library", "Projects", "Assistant", "Ask", "Tools", "Activity", "Settings"]);
    expect(keyedPlaces()).toEqual(["library", "projects", "coach", "ask", "live", "activity"]);
    expect(placeKey("coach")).toMatch(/3$/);
    expect(placeKey("live")).toMatch(/5$/);
    expect(placeSpokenName("coach")).toBe("Call Assistant: help in interviews and client meetings");
  });

  it("Help's and Settings' lists of keys name the places ⌘1…⌘6 open, in the keys' own order and by today's names", async () => {
    const listed = (lang: "en" | "ur") => [windowKeys("macos", true, false, lang), appKeys("macos", true)].map((rows) => {
      // Settings has a key of its own, said once in each list.
      expect(rows.filter(([keys]) => keys === "⌘,").map(([, what]) => t(what))).toEqual([t("Open Settings")]);
      return stripIsolates(rows.find(([keys]) => keys === "⌘1 … ⌘6")![1]);
    });
    const opened = () => keyedPlaces().map(placeName);
    expect(listed("en")).toEqual(Array(2).fill("Library, Projects, Live, Ask, Activity, Settings"));
    setNewNames(true);
    setPeopleNames(true);
    expect(listed("en")).toEqual(Array(2).fill("Library, People & projects, Assistant, Ask, Tools, Activity"));
    expect(listed("en")[0].split(", ")).toEqual(opened());
    resetLanguageForTests(catalogue);
    await act(() => setLanguage("ur", { root: false }));
    expect(listed("ur")).toEqual(Array(2).fill("لائبریری، لوگ اور پروجیکٹ، اسسٹنٹ، پوچھیں، ٹولز، سرگرمی"));
    expect(listed("ur")[0].split("، ")).toEqual(opened().map(stripIsolates));
  });

  it("Settings' Live & overlays is Tools & overlays, in the side bar's word for Tools, in English and Urdu", async () => {
    const group = "Live & overlays";
    expect(GOAL_GROUPS.map((g) => g.title)).toContain(group);
    expect(t(group)).toBe("Live & overlays");
    setNewNames(true);
    expect(t(group)).toBe("Tools & overlays");
    expect(t(group).startsWith(placeName("live"))).toBe(true);
    resetLanguageForTests(catalogue);
    await act(() => setLanguage("ur", { root: false }));
    setNewNames(true);
    expect(stripIsolates(t(group))).toBe("ٹولز اور اوورلے");
    expect(stripIsolates(t(group)).startsWith(stripIsolates(placeName("live")))).toBe(true);
    setNewNames(false);
    expect(stripIsolates(t(group))).toBe("لائیو اور اوورلے");
  });

  it("the card's notes on its time say Call Assistant, never assist hours or Assist is paused, in English and Urdu", async () => {
    const used = "This month's assist hours are used. Assist is paused; captions go on.";
    const within = "Switched to :mode to stay within your assist hours.";
    expect(modeNote("captions_only", "budget")).toBe(used);
    expect(modeNote("fast", "budget")).toBe("Switched to Fast to stay within your assist hours.");
    setNewNames(true);
    expect(modeNote("captions_only", "budget")).toBe("This month's Call Assistant time is used up. Captions go on.");
    expect(modeNote("fast", "budget")).toBe("Switched to Fast to stay within your Call Assistant time.");
    for (const line of [modeNote("captions_only", "budget"), modeNote("fast", "budget")]) expect(line).not.toMatch(/assist hours|Assist is/);
    resetLanguageForTests(catalogue);
    await act(() => setLanguage("ur", { root: false }));
    setNewNames(true);
    expect(stripIsolates(modeNote("captions_only", "budget")!)).toBe("اس مہینے کا کال اسسٹنٹ کا وقت ختم ہو گیا ہے۔ کیپشنز چلتے رہیں گے۔");
    expect(stripIsolates(modeNote("fast", "budget")!)).toBe("اپنے کال اسسٹنٹ کے وقت میں رہنے کے لیے تیز پر منتقل کر دیا۔");
    setNewNames(false);
    expect(stripIsolates(modeNote("captions_only", "budget")!)).toBe(stripIsolates(catalogue[used]));
    expect(catalogue[within]).toBeDefined();
  });

  it("Tools is Live Translate, Dictation and Captions: the assistant's card is in its own place", () => {
    const live = readFileSync(join(src, "v2/live/LiveV2.tsx"), "utf8");
    expect(live).toContain("{assistOn && !newNames() && (call ? (");
  });

  it("the rename notice: once someone who used Live Assist sees the new name, for 30 days", () => {
    const day = 24 * 3600 * 1000;
    const now = Date.parse("2027-01-10T00:00:00Z");
    expect(renameNoticeShows(true, true, null, now), "first time").toBe(true);
    expect(renameNoticeShows(true, true, now - 29 * day, now)).toBe(true);
    expect(renameNoticeShows(true, true, now - 30 * day, now), "after 30 days").toBe(false);
    expect(renameNoticeShows(true, false, null, now), "never used it").toBe(false);
    expect(renameNoticeShows(false, true, null, now), "the old names").toBe(false);
  });

  it("the assistant's icon is the headset with either name (the old one too): the sparkle is gone, Interviews a briefcase", () => {
    for (const file of ["v2/shell/NavShell.tsx", "v2/live/LiveV2.tsx", "v2/live/CoachV2.tsx", "v2/controls/RecordingPill.tsx", "views/overlay/OverlayApp.tsx", "v2/library/LibraryTop.tsx"]) {
      const code = readFileSync(join(src, file), "utf8");
      expect(code, file).toMatch(/Icons\.HeadsetIcon|<HeadsetIcon|Icons\.BriefcaseIcon/);
      expect(code, file).not.toMatch(/\?\s*<?(Icons\.)?(HeadsetIcon|BriefcaseIcon)[^:]*:\s*<?(Icons\.)?SparkleIcon/);
    }
    for (const file of ["v2/shell/NavShell.tsx", "v2/live/LiveV2.tsx", "v2/live/CoachV2.tsx", "v2/controls/RecordingPill.tsx", "views/overlay/OverlayApp.tsx"]) {
      expect(readFileSync(join(src, file), "utf8"), `${file}: the assistant's places`).not.toMatch(/SparkleIcon/);
    }
    // The menus' commands too (actions.json): every Call Assistant command is drawn with the headset.
    const { actions } = JSON.parse(readFileSync(join(src, "v2", "actions", "actions.json"), "utf8")) as { actions: { id: string; icon?: string }[] };
    const assistant = actions.filter((a) => /assist|coach/i.test(a.id) && !/stop/i.test(a.id) && a.icon);
    expect(assistant.map((a) => a.id)).toEqual(expect.arrayContaining(["file.newWithAssist", "go.coach", "live.startAssist", "live.openAssistant"]));
    expect(assistant.filter((a) => a.icon !== "HeadsetIcon").map((a) => `${a.id}: ${a.icon}`)).toEqual([]);
    expect(actions.filter((a) => a.icon === "SparkleIcon").map((a) => a.id), "no command keeps the sparkle").toEqual([]);
  });
});
