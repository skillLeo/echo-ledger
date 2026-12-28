import { describe, expect, it } from "vitest";
import {
  afterCallTitle,
  aroundName,
  alwaysIgnoreLabel,
  askSeconds,
  askSubject,
  elapsedAt,
  formatTimer,
  isInPerson,
  isMicNote,
  isTwoChannel,
  meterLevel,
  micChanged,
  micChangedLine,
  missingShort,
  otherSideNotRecorded,
  nextAnchor,
  reviewDuration,
  secondsLeft,
  sourceLabel,
} from "./controls";
import { makeAskPayload, makePendingItem, makeRecordingState } from "../test/fixtures";

describe("pill timer", () => {
  it("always shows seconds: m:ss under an hour, h:mm:ss from an hour", () => {
    expect(formatTimer(0)).toBe("0:00");
    expect(formatTimer(999)).toBe("0:00");
    expect(formatTimer(1_000)).toBe("0:01");
    expect(formatTimer(65_000)).toBe("1:05");
    expect(formatTimer(599_999)).toBe("9:59");
    expect(formatTimer(3_599_000)).toBe("59:59");
    expect(formatTimer(3_600_000)).toBe("1:00:00");
    expect(formatTimer(3_725_000)).toBe("1:02:05");
    expect(formatTimer(36_000_000 + 61_000)).toBe("10:01:01");
  });

  it("never shows negative or non-numeric time", () => {
    expect(formatTimer(-5_000)).toBe("0:00");
    expect(formatTimer(Number.NaN)).toBe("0:00");
    expect(formatTimer(Number.POSITIVE_INFINITY)).toBe("0:00");
  });

  it("runs on between the core's events and stands still while paused", () => {
    const running = nextAnchor(null, makeRecordingState({ elapsedMs: 10_000 }), 1_000);
    expect(elapsedAt(running, 1_000)).toBe(10_000);
    expect(elapsedAt(running, 1_750)).toBe(10_750);
    const paused = nextAnchor(running, makeRecordingState({ elapsedMs: 10_800, paused: true }), 1_800);
    expect(elapsedAt(paused, 1_800)).toBe(10_800);
    expect(elapsedAt(paused, 60_000)).toBe(10_800);
    const resumed = nextAnchor(paused, makeRecordingState({ elapsedMs: 10_800 }), 70_000);
    expect(elapsedAt(resumed, 70_500)).toBe(11_300);
  });

  it("does not step a running timer back for an event that arrives a little late", () => {
    const anchor = nextAnchor(null, makeRecordingState({ elapsedMs: 5_000 }), 0);
    const late = nextAnchor(anchor, makeRecordingState({ elapsedMs: 5_900 }), 1_000);
    expect(elapsedAt(late, 1_000)).toBe(6_000);
  });

  it("takes the core's value for large corrections, a new recording and the end", () => {
    const anchor = nextAnchor(null, makeRecordingState({ elapsedMs: 300_000 }), 0);
    expect(elapsedAt(nextAnchor(anchor, makeRecordingState({ elapsedMs: 0 }), 10), 10)).toBe(0);
    expect(elapsedAt(nextAnchor(anchor, makeRecordingState({ elapsedMs: 310_000 }), 1_000), 1_000)).toBe(310_000);
    const stopped = nextAnchor(anchor, makeRecordingState({ active: false, elapsedMs: 301_000 }), 1_000);
    expect(elapsedAt(stopped, 5_000)).toBe(0);
    expect(elapsedAt(null, 5_000)).toBe(0);
  });

  it("scales levels like the Record view meters and clamps them", () => {
    expect(meterLevel(0)).toBe(0);
    expect(meterLevel(0.1)).toBeCloseTo(0.4);
    expect(meterLevel(0.25)).toBe(1);
    expect(meterLevel(0.9)).toBe(1);
    expect(meterLevel(-1)).toBe(0);
    expect(meterLevel(Number.NaN)).toBe(0);
  });

  it("shows Me/Client meters only for two-channel recordings", () => {
    expect(isTwoChannel("call")).toBe(true);
    expect(isTwoChannel(null)).toBe(true);
    expect(isTwoChannel("voice_note")).toBe(false);
    expect(isTwoChannel("mic_note")).toBe(false);
  });
});

describe("labels", () => {
  it("uses the display labels and never a raw id", () => {
    expect(sourceLabel("zoom")).toBe("Zoom");
    expect(sourceLabel("google_meet")).toBe("Google Meet");
    expect(sourceLabel("voice_note")).toBe("Voice note");
    expect(sourceLabel("whatsapp_web")).toBe("WhatsApp Web");
    expect(sourceLabel("microsoft_teams")).toBe("Microsoft Teams");
    // REC-02: Record now with no meeting on records the room (Source "other"): the pill calls it a Recording.
    expect(sourceLabel("other")).toBe("Recording");
    expect(sourceLabel(null)).toBe("Recording");
    expect(sourceLabel("")).toBe("Recording");
    expect(sourceLabel("some_new_app")).toBe("Some new app");
  });

  it("tells Record now's recording in the room from a voice note, though both take the microphone alone (REC-02)", () => {
    const inPerson = { mode: "mic_note" as const, sourceApp: "other" };
    const note = { mode: "mic_note" as const, sourceApp: "voice_note" };
    expect([isInPerson(inPerson), isMicNote(inPerson)]).toEqual([true, false]);
    expect([isInPerson(note), isMicNote(note)]).toEqual([false, true]);
    for (const r of [{ mode: "call" as const, sourceApp: "zoom" }, { mode: "call" as const, sourceApp: "other" }, { mode: "voice_note" as const, sourceApp: "voice_note" }, null, undefined]) {
      expect([isInPerson(r), isMicNote(r)]).toEqual([false, false]);
    }
    // One side, the microphone: no Me and Client meters.
    expect(isTwoChannel(inPerson.mode)).toBe(false);
  });

  it("names a recording after a call by its title, the caller, the app, or 'Voice note'", () => {
    expect(afterCallTitle(makePendingItem("p", { title: "Budget review", callerName: "Omar" }))).toBe("Budget review");
    expect(afterCallTitle(makePendingItem("p", { title: "   ", callerName: " Omar Khan " }))).toBe("Call with Omar Khan");
    expect(afterCallTitle(makePendingItem("p"))).toBe("Zoom");
    expect(afterCallTitle(makePendingItem("p", { sourceApp: "whatsapp", callerName: "" }))).toBe("WhatsApp");
    expect(afterCallTitle(makePendingItem("p", { sourceApp: "other" }))).toBe("Call");
    expect(afterCallTitle(makePendingItem("p", { sourceApp: "voice_note", mode: "voice_note", callerName: "Omar" }))).toBe("Voice note");
    expect(afterCallTitle(makePendingItem("p", { sourceApp: "voice_note", mode: "mic_note" }))).toBe("Voice note");
    expect(afterCallTitle({ title: "کال اسلم کے ساتھ", sourceApp: "whatsapp", mode: "call" })).toBe("کال اسلم کے ساتھ");
  });

  it("formats the length, with 0:00 for an empty recording", () => {
    expect(reviewDuration(750_000)).toBe("12:30");
    expect(reviewDuration(3_725_000)).toBe("1:02:05");
    expect(reviewDuration(0)).toBe("0:00");
  });
});

describe("chip countdown", () => {
  const deadline = "2026-10-24T09:13:30Z";
  const at = (iso: string) => Date.parse(iso);

  it("counts the seconds left down to zero, fractions included", () => {
    expect(secondsLeft(deadline, at("2026-10-24T09:13:20Z"))).toBe(10);
    expect(secondsLeft(deadline, at("2026-10-24T09:13:27.5Z"))).toBe(2.5);
    expect(secondsLeft(deadline, at("2026-10-24T09:14:00Z"))).toBe(0);
    expect(secondsLeft(null, 0)).toBeNull();
    expect(secondsLeft("not a date", 0)).toBeNull();
  });
});

describe("ask chip copy", () => {
  it("names the site for a browser and the app otherwise", () => {
    const browser = makeAskPayload({ name: "chrome.exe", site: "call.example.test" });
    expect(askSubject(browser)).toBe("call.example.test");
    expect(alwaysIgnoreLabel(browser)).toBe("Always ignore this site");
    const app = makeAskPayload({ name: "Softphone.exe", app: null, browser: false, site: null });
    expect(askSubject(app)).toBe("Softphone"); // the app by name, not its file name (C8)
    expect(alwaysIgnoreLabel(app)).toBe("Always ignore this app");
  });

  it("never names a bundle id, and keeps no rule for a whole browser (CA-A6)", () => {
    // The owner's case: Chrome's tab whose site wasn't read said "com.google.Chrome is using the microphone".
    const tab = makeAskPayload({ name: "com.google.Chrome", app: null, site: null, canRule: false });
    expect(askSubject(tab)).toBe("Google Chrome");
    expect(alwaysIgnoreLabel(tab)).toBeNull();
    expect(askSubject(makeAskPayload({ name: "com.zoiper.zoiper5", app: null, browser: false, site: null }))).toBe("Zoiper5");
    expect(askSubject(makeAskPayload({ site: "meet.google.com", product: "Google Meet" }))).toBe("Google Meet");
    // BA-09: a process the system won't name is "An app", never "a protected process"; a name the core knows still wins.
    expect(askSubject(makeAskPayload({ name: "a protected process", app: null, browser: false, site: null }))).toBe("An app");
    expect(askSubject(makeAskPayload({ name: "a protected process", app: "Softphone", browser: false, site: null }))).toBe("Softphone");
  });

  it("stays for the payload's seconds, 8 when missing", () => {
    expect(askSeconds(makeAskPayload({ seconds: 8 }))).toBe(8);
    expect(askSeconds(makeAskPayload({ seconds: 5 }))).toBe(5);
    expect(askSeconds(makeAskPayload({ seconds: 0 }))).toBe(8);
    expect(askSeconds(makeAskPayload({ seconds: Number.NaN }))).toBe(8);
  });
});

describe("missingShort", () => {
  it("says in one short line what the recording holds", () => {
    expect(missingShort(undefined)).toBeNull();
    expect(missingShort([])).toBeNull();
    expect(missingShort([{ kind: "system_audio", sentence: "" }])).toBe("No system audio: recording your voice");
    // The core's 3-second check (2.0.6): the other side is not being recorded although it was let to.
    const notRecorded = { kind: "system_audio" as const, sentence: "The other side isn't being recorded. Allow System Audio Recording for EchoLedger.", otherSide: "permission" as const };
    expect(missingShort([notRecorded])).toBe("The other side isn't being recorded");
    expect(otherSideNotRecorded([notRecorded])).toEqual(notRecorded);
    expect(otherSideNotRecorded([{ kind: "system_audio", sentence: "System audio is off for EchoLedger." }])).toBeNull();
    // Only silence for the call's first 10 s while it plays sound: the computer's sound isn't heard.
    const noSound = { kind: "system_audio" as const, sentence: "Can't hear your computer's sound. Allow System Audio Recording for EchoLedger, and check that the call's sound plays on this Mac.", otherSide: "no_sound" as const };
    expect(missingShort([noSound])).toBe("Can't hear your computer's sound");
    expect(otherSideNotRecorded([noSound])).toEqual(noSound);
    // The computer has not opened its sound yet: whole, and never as a missing permission.
    const notYet = { kind: "system_audio" as const, sentence: "Only your microphone is recorded. The other person is not recorded yet.", otherSide: "not_yet" as const };
    expect(missingShort([notYet])).toBe(notYet.sentence);
    expect(missingShort([{ kind: "microphone", sentence: "" }, notYet])).toMatch(/Nothing is being recorded/);
    expect(missingShort([{ kind: "microphone", sentence: "" }])).toMatch(/recording the other side/);
    expect(missingShort([{ kind: "microphone", sentence: "" }, { kind: "system_audio", sentence: "" }])).toMatch(/Nothing is being recorded/);
    expect(missingShort([{ kind: "screen", sentence: "" }])).toBeNull();
    expect(missingShort([{ kind: "microphone", sentence: "" }], "call")).toMatch(/recording the other side/);
    expect(missingShort([{ kind: "microphone", sentence: "" }], "mic_note")).toMatch(/Nothing is being recorded/);
    expect(missingShort([{ kind: "system_audio", sentence: "" }], "voice_note")).toMatch(/Nothing is being recorded/);
  });

  it("each line fits whole in the new pill's warning row (352-px window: 268 px for the words at 14 px, about 40 letters)", () => {
    // "No system audio: recording your voice only" took 278 px and lost its last word to the ellipsis.
    const kinds = [[{ kind: "system_audio" as const, sentence: "" }], [{ kind: "microphone" as const, sentence: "" }],
      [{ kind: "microphone" as const, sentence: "" }, { kind: "system_audio" as const, sentence: "" }],
      [{ kind: "system_audio" as const, sentence: "", otherSide: "permission" as const }], [{ kind: "system_audio" as const, sentence: "", otherSide: "no_sound" as const }]];
    for (const missing of kinds) expect(missingShort(missing)!.length, missingShort(missing)!).toBeLessThanOrEqual(40);
  });
});

describe("a microphone that changed (the new pill's passing line)", () => {
  it("knows the core's line and the new microphone's name; any other line is not it", () => {
    expect(micChanged("Microphone changed to AirPods Pro. Still recording.")).toEqual({ name: "AirPods Pro" });
    expect(micChanged("Microphone changed to Mic (2- USB Audio). Still recording.")).toEqual({ name: "Mic (2- USB Audio)" });
    expect(micChanged("Microphone changed. Still recording.")).toEqual({ name: null });
    expect(micChanged("Sound output changed to Speakers. Still recording."), "the sound output's news").toBeNull();
    expect(micChanged("No microphone: recording the other side only."), "a warning").toBeNull();
    expect(micChanged("Now using Headset (Jabra Evolve2) for their voice")).toBeNull();
  });

  it("says it in the window's language, with or without the name", () => {
    expect(micChangedLine({ name: "AirPods Pro" })).toBe("Mic changed to AirPods Pro. Still recording.");
    expect(micChangedLine({ name: null })).toBe("Mic changed. Still recording.");
  });
});

describe("a line that names a device (the follow's news)", () => {
  it("splits round the name so the name is cut, never the sentence; the core's isolates go with it", () => {
    const name = "Headset (Jabra Evolve2)";
    expect(aroundName(`Now using ${name} for their voice`, name)).toEqual(["Now using ", name, " for their voice"]);
    expect(aroundName(`ان کی آواز اب \u2068${name}\u2069 سے`, name)).toEqual(["ان کی آواز اب ", name, " سے"]);
    expect(aroundName(`${name} now`, name)).toEqual(["", name, " now"]);
  });

  it("is the line whole without a name, without it in the line, or with it there twice", () => {
    expect(aroundName("Sound output changed. Still recording.", null)).toBeNull();
    expect(aroundName("Sound output changed. Still recording.", undefined)).toBeNull();
    expect(aroundName("Now using Speakers for their voice", "")).toBeNull();
    expect(aroundName("Now using Speakers for their voice", "Headset")).toBeNull();
    expect(aroundName("Now using voice for their voice", "voice")).toBeNull();
  });
});
