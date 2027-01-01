import { describe, expect, it } from "vitest";
import {
  acceleratorFromEvent,
  formatDuration,
  dayMonth,
  formatWhen,
  whenParts,
  prettyShortcut,
  SOURCE_APP_LABELS,
  SOURCE_DEVICE_LABELS,
  recordingSourceLabel,
  sourceAppLabel,
  timestamp,
  transcriptText,
  copiedTranscript,
  DEFAULT_UNSURE,
  markedLine,
  restyleUnsure,
} from "./format";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

// The server enum lives outside the Vite root, so it is read from disk (the Rust test classify_apps.rs does the same).
const serverSourceAppEnum = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "../../../web/app/Enums/SourceApp.php"), "utf8");

describe("formatDuration", () => {
  it("is blank for empty or non-positive input", () => {
    expect(formatDuration(undefined)).toBe("");
    expect(formatDuration(0)).toBe("");
    expect(formatDuration(-5)).toBe("");
  });

  it("formats minutes:seconds and hours:minutes:seconds", () => {
    expect(formatDuration(5_000)).toBe("0:05");
    expect(formatDuration(125_000)).toBe("2:05");
    expect(formatDuration(3_725_000)).toBe("1:02:05");
  });
});

describe("formatWhen", () => {
  const now = new Date("2026-10-24T12:00:00");

  it("labels today and yesterday", () => {
    expect(formatWhen("2026-10-24T09:30:00", now).startsWith("Today")).toBe(true);
    expect(formatWhen("2026-10-23T09:30:00", now).startsWith("Yesterday")).toBe(true);
  });

  it("uses a 12-hour clock with AM/PM", () => {
    expect(formatWhen("2026-10-24T09:30:00", now)).toMatch(/^Today · 9:30\s?AM$/);
    expect(formatWhen("2026-10-24T18:05:00", now)).toMatch(/^Today · 6:05\s?PM$/);
    expect(formatWhen("2026-10-24T00:10:00", now)).toMatch(/12:10\s?AM$/);
  });

  it("falls back to a dated label and tolerates junk", () => {
    // The month-and-day part follows the viewer's locale ("Oct 1" in en-US).
    const monthDay = new Date(2026, 9, 1).toLocaleDateString([], { month: "short", day: "numeric" });
    expect(formatWhen("2026-10-01T09:30:00", now).startsWith(`${monthDay} · `)).toBe(true);
    expect(formatWhen("not a date", now)).toBe("");
    expect(formatWhen(undefined, now)).toBe("");
  });

  it("a day of another year has its year: two calls a year apart never read the same", () => {
    const january = new Date("2027-01-01T12:00:00");
    const day = (y: number, m: number, d: number, year?: "numeric") => new Date(y, m, d).toLocaleDateString([], { year, month: "short", day: "numeric" });
    expect(formatWhen("2026-10-24T14:00:00", january).startsWith(`${day(2026, 9, 24, "numeric")} · `)).toBe(true);
    expect(formatWhen("2025-10-24T14:00:00", january)).toContain("2025");
    expect(formatWhen("2026-12-31T14:00:00", january)).toMatch(/^Yesterday · /);
    expect(formatWhen("2027-03-05T14:00:00", january).startsWith(`${day(2027, 2, 5)} · `)).toBe(true);
    // A link that ends, or a meeting, next year.
    expect(whenParts("2028-01-02T10:00:00", january)?.day).toBe(day(2028, 0, 2, "numeric"));
    expect(dayMonth(new Date(2026, 9, 24), january)).toBe(day(2026, 9, 24, "numeric"));
  });
});

describe("timestamp", () => {
  it("renders session-relative m:ss and switches to h:mm:ss", () => {
    expect(timestamp(0)).toBe("0:00");
    expect(timestamp(65_000)).toBe("1:05");
    expect(timestamp(3_725_000)).toBe("1:02:05");
  });
});

describe("transcriptText", () => {
  const call = [
    { speaker: "Me", start_ms: 0, text: "Hello there." },
    { speaker: "Client", start_ms: 12_400, text: "Hi, thanks for calling." },
  ];

  it("keeps speaker labels for a two-party call", () => {
    expect(transcriptText(call, false)).toBe("Me: Hello there.\nClient: Hi, thanks for calling.");
    expect(transcriptText(call, true)).toBe("[0:00] Me: Hello there.\n[0:12] Client: Hi, thanks for calling.");
  });

  it("drops the label when there is a single speaker", () => {
    const note = [{ speaker: "Speaker", start_ms: 0, text: "A note." }, { speaker: "Speaker", start_ms: 1500, text: "More." }];
    expect(transcriptText(note, false)).toBe("A note.\nMore.");
    expect(transcriptText(note, true)).toBe("[0:00] A note.\n[0:01] More.");
    expect(transcriptText([], true)).toBe("");
  });
});

describe("prettyShortcut", () => {
  it("uses symbols on macOS and words elsewhere", () => {
    expect(prettyShortcut("CommandOrControl+Shift+Space", "macos")).toBe("⇧⌘Space");
    expect(prettyShortcut("CommandOrControl+Shift+R", "windows")).toBe("Ctrl + Shift + R");
    // The Command key by any of its names; never "Super" on screen.
    expect(prettyShortcut("Control+Alt+Super+M", "macos")).toBe("⌃⌥⌘M");
    expect(prettyShortcut("Meta+Shift+K", "macos")).toBe("⇧⌘K");
    expect(prettyShortcut("Cmd+KeyK", "macos")).toBe("⌘K");
    expect(prettyShortcut("Command+Alt+K", "macos")).toBe("⌥⌘K");
    expect(prettyShortcut("Super+Shift+K", "windows")).toBe("Win + Shift + K");
    // Capture screen now's default (Rust's CAPTURE_KEYS) reads as the key recorder's spelling of the same keys does.
    const rust = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "../../src-tauri/src/shortcuts.rs"), "utf8");
    const [, mac, win] = /pub const CAPTURE_KEYS: &str = if cfg!\(target_os = "macos"\) \{ "([^"]+)" \} else \{ "([^"]+)" \};/.exec(rust) ?? [];
    const recorded = (platform: "macos" | "windows") => acceleratorFromEvent({ metaKey: platform === "macos", ctrlKey: true, altKey: true, shiftKey: platform === "windows", code: "KeyM" }, platform)!;
    expect(prettyShortcut(mac, "macos")).toBe("⌃⌥⌘M");
    expect(prettyShortcut(recorded("macos"), "macos")).toBe("⌃⌥⌘M");
    expect(win).toBe(recorded("windows"));
    expect(prettyShortcut(undefined, "windows")).toBe("Not set");
  });

  it("orders a Mac shortcut's modifiers as the Mac's own menus do: ⌃⌥⇧⌘, then the key", () => {
    // However the accelerator lists them (the key recorder writes Command first).
    expect(prettyShortcut("CommandOrControl+Control+Alt+M", "macos")).toBe("⌃⌥⌘M");
    expect(prettyShortcut("Super+Alt+Control+M", "macos")).toBe("⌃⌥⌘M");
    expect(prettyShortcut("CommandOrControl+Alt+Shift+R", "macos")).toBe("⌥⇧⌘R");
    expect(prettyShortcut("Shift+Control+K", "macos")).toBe("⌃⇧K");
    expect(prettyShortcut("CommandOrControl+Shift+Space", "macos")).toBe("⇧⌘Space");
    // The same order as Rust's own label (the pill's tooltip, Live Translate's hint).
    const rust = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "../../src-tauri/src/shortcuts.rs"), "utf8");
    expect(rust).toContain('label("Super+Alt+Control+M", true), "⌃⌥⌘M"');
    // Windows keeps the accelerator's order, in words.
    expect(prettyShortcut("CommandOrControl+Alt+Shift+M", "windows")).toBe("Ctrl + Alt + Shift + M");
  });
});

describe("acceleratorFromEvent", () => {
  it("builds an accelerator with at least one modifier", () => {
    expect(acceleratorFromEvent({ ctrlKey: true, metaKey: false, shiftKey: true, altKey: false, code: "KeyR" }, "windows")).toBe(
      "CommandOrControl+Shift+R",
    );
    expect(acceleratorFromEvent({ ctrlKey: false, metaKey: true, shiftKey: false, altKey: false, code: "Space" }, "macos")).toBe(
      "CommandOrControl+Space",
    );
  });

  it("rejects modifier-only presses and bare keys", () => {
    expect(acceleratorFromEvent({ ctrlKey: true, metaKey: false, shiftKey: false, altKey: false, code: "ShiftLeft" }, "windows")).toBeNull();
    expect(acceleratorFromEvent({ ctrlKey: false, metaKey: false, shiftKey: false, altKey: false, code: "KeyR" }, "windows")).toBeNull();
  });
});

describe("shared labels", () => {
  it("cover every source device and app", () => {
    expect(SOURCE_DEVICE_LABELS).toMatchObject({ phone: "Phone", desktop: "Desktop", web: "Web" });
    expect(SOURCE_APP_LABELS.whatsapp_business).toBe("WhatsApp Business");
    expect(SOURCE_APP_LABELS.voice_note).toBe("Voice note");
  });

  // A6.DU8: the desktop shows the same label as the server and the phone for every source app.
  it("match the server's source app enum, value for value and label for label", () => {
    const values = [...serverSourceAppEnum.matchAll(/case (\w+) = '(\w+)';/g)].map(([, name, value]) => ({ name, value }));
    const getLabel = serverSourceAppEnum.slice(serverSourceAppEnum.indexOf("function getLabel"), serverSourceAppEnum.indexOf("function getIcon"));
    const labels = new Map([...getLabel.matchAll(/self::(\w+) => '([^']+)'/g)].map(([, name, label]) => [name, label]));
    expect(values.map((v) => v.value)).toEqual(expect.arrayContaining(["whatsapp_web", "microsoft_teams"]));
    expect(Object.fromEntries(values.map((v) => [v.value, labels.get(v.name)]))).toEqual(SOURCE_APP_LABELS);
  });

  it("REC-02: a recording's Source other reads Recording (the Library's Recordings), whatever the server calls it; a site rule's app Other stays", () => {
    expect(recordingSourceLabel("other")).toBe("Recording");
    expect(recordingSourceLabel("zoom")).toBe("Zoom");
    expect(recordingSourceLabel("voice_note")).toBe("Voice note");
    expect(sourceAppLabel("other")).toBe("Other");
  });

  it("fall back to the raw id for an app this version does not know", () => {
    expect(sourceAppLabel("microsoft_teams")).toBe("Microsoft Teams");
    expect(sourceAppLabel("whatsapp_web")).toBe("WhatsApp Web");
    expect(sourceAppLabel("signal")).toBe("Signal");
    expect(sourceAppLabel("zangi")).toBe("zangi");
  });
});

describe("plain names (C8)", () => {
  it("names speech engines by their product names", async () => {
    const { providerName } = await import("./format");
    expect(providerName("assemblyai")).toBe("AssemblyAI");
    expect(providerName("elevenlabs")).toBe("ElevenLabs");
    // The Urdu engines (since v1.2) were shown as raw ids: "Final transcript · groq".
    expect(providerName("groq")).toBe("Groq");
    expect(providerName("soniox")).toBe("Soniox");
    expect(providerName("new_engine")).toBe("new_engine");
    expect(providerName(null)).toBe("");
  });

  it("names apps as people know them, not by their file names", async () => {
    const { processName } = await import("./format");
    expect(processName("chrome.exe")).toBe("Google Chrome");
    expect(processName("msedge.exe")).toBe("Microsoft Edge");
    expect(processName("C:\\Program Files\\Zoom\\bin\\Zoom.exe")).toBe("Zoom");
    expect(processName("/Applications/Safari.app")).toBe("Safari");
    expect(processName("Softphone.exe")).toBe("Softphone");
  });
});

describe("unsure words in copied text (plan A4)", () => {
  const words = [
    { text: "Send", confidence: 0.98 },
    { text: "the", confidence: 0.95 },
    { text: "invoice", confidence: 0.31 },
    { text: "[unclear]", confidence: 0.1 },
  ];

  it("marks the words below the threshold in the chosen style, and leaves an edited line as it is", () => {
    expect(markedLine({ text: "Send the invoice, [unclear].", words }, null, DEFAULT_UNSURE)).toBe("Send the [?invoice], [unclear].");
    expect(markedLine({ text: "the cat saw the dog.", words: [{ text: "the", confidence: 0.9 }, { text: "cat", confidence: 0.9 }, { text: "the", confidence: 0.2 }] }, null, DEFAULT_UNSURE)).toBe("the cat saw [?the] dog.");
    expect(markedLine({ text: "Send the invoice [unclear]", words }, null, { ...DEFAULT_UNSURE, threshold: 0.2 })).toBe("Send the invoice [unclear]");
    expect(markedLine({ text: "Send the invoice [unclear]", words }, null, { ...DEFAULT_UNSURE, style: "suffix" })).toBe("Send the invoice(?) [unclear]");
    expect(markedLine({ text: "Edited line" }, null, DEFAULT_UNSURE)).toBe("Edited line");
    // A view's text already carries the marks.
    expect(markedLine({ text: "x", words }, "kal [?meeting] hai", { ...DEFAULT_UNSURE, style: "off" })).toBe("kal meeting hai");
    expect(restyleUnsure("kal [?meeting] hai", "brackets")).toBe("kal [?meeting] hai");
  });

  it("adds the note line for Copy for AI always, and to Copy when the console has it on and there are marks", () => {
    const segments = [{ speaker: "Me", start_ms: 0, text: "Send the invoice [unclear]", words }, { speaker: "Client", start_ms: 1000, text: "Fine" }];
    const note = DEFAULT_UNSURE.note_text;
    expect(copiedTranscript(segments, () => null, false, DEFAULT_UNSURE)).toBe(`${note}\n\nMe: Send the [?invoice] [unclear]\nClient: Fine`);
    expect(copiedTranscript(segments, () => null, false, { ...DEFAULT_UNSURE, note: false })).toBe("Me: Send the [?invoice] [unclear]\nClient: Fine");
    // Marks off: plain text, but Copy for AI still marks and explains.
    expect(copiedTranscript(segments, () => null, false, { ...DEFAULT_UNSURE, style: "off" })).toBe("Me: Send the invoice [unclear]\nClient: Fine");
    expect(copiedTranscript(segments, () => null, false, { ...DEFAULT_UNSURE, style: "off" }, true)).toBe(`${note}\n\nMe: Send the [?invoice] [unclear]\nClient: Fine`);
    expect(copiedTranscript([{ speaker: "Me", start_ms: 0, text: "All good" }], () => null, false, DEFAULT_UNSURE)).toBe("All good");
  });
});
