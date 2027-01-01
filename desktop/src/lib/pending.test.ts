import { describe, expect, it, vi } from "vitest";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { resetLanguageForTests, setLanguage } from "../i18n";
import {
  claimDeleteQuestion,
  claimTitle,
  claimableUploads,
  claimedNotice,
  deleteWaitingQuestion,
  deletedNotice,
  DISCARD_QUESTION,
  NO_AUDIO_HINT,
  bulkNotice,
  discardAllQuestion,
  discardUploadQuestion,
  failedUploads,
  notUploaded,
  pendingTitle,
  skippedLine,
  skippedMeta,
  recordingTitle,
  uploadTitle,
  verifyingUploads,
  waitingItems,
  waitingLine,
  waitingSummary,
} from "./pending";
import type { UploadItem } from "./ipc";
import { onDay } from "../test/day";
import { makePendingItem, makeSkippedItem, makeStatus, makeUploadItem } from "../test/fixtures";

describe("waitingSummary", () => {
  onDay(new Date(2026, 10, 2, 12));

  const call = (id: string, startedAt: string, durationMs: number) => makePendingItem(id, { startedAt, durationMs });

  it("is empty when nothing waits", () => {
    expect(waitingSummary([])).toBe("");
  });

  it("counts calls, names the oldest day and adds up the time", () => {
    const items = [
      call("a", "2026-10-31T10:00:00Z", 36_000),
      call("b", "2026-10-30T09:00:00Z", 30_000),
      call("c", "2026-10-31T08:00:00Z", 42_000),
      call("d", "2026-10-30T15:00:00Z", 30_000),
    ];
    expect(waitingSummary(items, "UTC")).toBe("4 calls waiting · oldest Oct 30 · 2:18 total");
  });

  it("reads one call without 'oldest'", () => {
    expect(waitingSummary([call("a", "2026-10-30T12:00:00Z", 36_000)], "UTC")).toBe("1 call waiting · Oct 30 · 0:36 total");
  });

  it("says the year of a call that waits since last year, as the year is where the day is read", () => {
    vi.setSystemTime(Date.parse("2027-01-01T12:00:00Z"));
    expect(waitingSummary([call("a", "2026-10-30T12:00:00Z", 36_000)], "UTC")).toBe("1 call waiting · Oct 30, 2026 · 0:36 total");
    const night = [call("a", "2026-12-31T20:00:00Z", 36_000)];
    expect(waitingSummary(night, "UTC")).toBe("1 call waiting · Dec 31, 2026 · 0:36 total");
    expect(waitingSummary(night, "Asia/Karachi")).toBe("1 call waiting · Jan 1 · 0:36 total");
  });

  it("says recordings when any item is not a call", () => {
    const voice = makePendingItem("v", { mode: "mic_note", sourceApp: "voice_note", startedAt: "2026-10-29T12:00:00Z", durationMs: 5_000 });
    expect(waitingSummary([voice], "UTC")).toBe("1 recording waiting · Oct 29 · 0:05 total");
    expect(waitingSummary([call("a", "2026-10-30T12:00:00Z", 10_000), voice], "UTC")).toBe("2 recordings waiting · oldest Oct 29 · 0:15 total");
    const byMode = makePendingItem("m", { mode: "voice_note", sourceApp: "zoom", startedAt: "2026-10-30T12:00:00Z", durationMs: 0 });
    expect(waitingSummary([byMode], "UTC")).toBe("1 recording waiting · Oct 30 · 0:00 total");
    const bySource = makePendingItem("s", { mode: "call", sourceApp: "voice_note", startedAt: "2026-10-30T12:00:00Z", durationMs: 0 });
    expect(waitingSummary([bySource], "UTC")).toBe("1 recording waiting · Oct 30 · 0:00 total");
  });

  it("shows 0:00 when no time was recorded, and hours for long totals", () => {
    expect(waitingSummary([call("a", "2026-10-30T12:00:00Z", 0), call("b", "2026-10-30T13:00:00Z", 0)], "UTC")).toBe("2 calls waiting · oldest Oct 30 · 0:00 total");
    expect(waitingSummary([call("a", "2026-10-30T12:00:00Z", 3_600_000), call("b", "2026-10-30T13:00:00Z", 65_000)], "UTC")).toBe("2 calls waiting · oldest Oct 30 · 1:01:05 total");
  });

  it("names the oldest day in the given time zone", () => {
    const items = [call("a", "2026-10-31T02:00:00Z", 60_000), call("b", "2026-10-31T05:00:00Z", 60_000)];
    expect(waitingSummary(items, "UTC")).toBe("2 calls waiting · oldest Oct 31 · 2:00 total");
    expect(waitingSummary(items, "America/New_York")).toBe("2 calls waiting · oldest Oct 30 · 2:00 total");
    expect(waitingSummary(items, "Asia/Karachi")).toBe("2 calls waiting · oldest Oct 31 · 2:00 total");
  });

  it("leaves out the day when no start time can be read", () => {
    expect(waitingSummary([call("a", "not a date", 36_000)], "UTC")).toBe("1 call waiting · 0:36 total");
  });
});

describe("bulk copy", () => {
  it("counts recordings in the Discard all question and the notices", () => {
    expect(discardAllQuestion(4)).toEqual({ title: "Discard all 4 recordings?", body: "It can't be undone.", confirm: "Discard all", tone: "danger" });
    expect(discardAllQuestion(1)).toBe(DISCARD_QUESTION);
    expect(bulkNotice("Transcribing", 3)).toBe("Transcribing 3 recordings");
    expect(bulkNotice("Deleted", 2)).toBe("Deleted 2 recordings");
    expect(deleteWaitingQuestion(1)).toEqual({ title: "Delete this recording?", body: "You can undo it for a few seconds.", confirm: "Delete", tone: "danger" });
    expect(deleteWaitingQuestion(3)).toEqual({ title: "Delete all 3 recordings?", body: "You can undo it for a few seconds.", confirm: "Delete all", tone: "danger" });
    expect(deletedNotice(1)).toBe("Deleted · Undo");
    expect(deletedNotice(3)).toBe("Deleted 3 recordings · Undo");
    expect(bulkNotice("Saved as audio", 2)).toBe("Saved 2 recordings as audio");
    expect(bulkNotice("Discarded", 1)).toBe("Discarded 1 recording");
  });
});

describe("recordingTitle", () => {
  it("uses the title when there is one, trimmed", () => {
    expect(recordingTitle("  Weekly sync ", "zoom")).toBe("Weekly sync");
  });

  it("falls back to <Label> call with the display label", () => {
    expect(recordingTitle(null, "zoom")).toBe("Zoom call");
    expect(recordingTitle("", "whatsapp_web")).toBe("WhatsApp Web call");
    expect(recordingTitle("   ", "microsoft_teams")).toBe("Microsoft Teams call");
    expect(recordingTitle(undefined, "other")).toBe("Other call");
  });

  it("calls voice notes Voice note, by mode or by source", () => {
    expect(recordingTitle(null, "voice_note", "mic_note")).toBe("Voice note");
    expect(recordingTitle(null, "zoom", "voice_note")).toBe("Voice note");
    expect(recordingTitle(null, "voice_note")).toBe("Voice note");
  });

  it("titles pending items and uploads the same way", () => {
    expect(pendingTitle(makePendingItem("p", { title: null, sourceApp: "google_meet" }))).toBe("Google Meet call");
    expect(pendingTitle(makePendingItem("p", { mode: "mic_note", sourceApp: "voice_note" }))).toBe("Voice note");
    expect(uploadTitle(makeUploadItem("u", { title: "Board" }))).toBe("Board");
    expect(uploadTitle(makeUploadItem("u", { sourceApp: "whatsapp" }))).toBe("WhatsApp call");
  });

  it("REC-02: Record now's recording in the room is a Recording, waiting or uploading; never a voice note or a call", async () => {
    expect(recordingTitle(null, "other", "mic_note")).toBe("Recording");
    expect(pendingTitle(makePendingItem("p", { mode: "mic_note", sourceApp: "other", title: null }))).toBe("Recording");
    expect(pendingTitle(makePendingItem("p", { mode: "mic_note", sourceApp: "other", title: "Standup" }))).toBe("Standup");
    expect(uploadTitle(makeUploadItem("u", { sourceApp: "other", recordingMode: "in_person" }))).toBe("Recording");
    expect(uploadTitle(makeUploadItem("u", { sourceApp: "other", recordingMode: "in_person", title: "Standup" }))).toBe("Standup");
    // A call with no app named is still a call, and a voice note a voice note.
    expect(uploadTitle(makeUploadItem("u", { sourceApp: "other" }))).toBe("Other call");
    expect(pendingTitle(makePendingItem("p", { mode: "mic_note", sourceApp: "voice_note" }))).toBe("Voice note");
    // In Urdu: ریکارڈنگ.
    resetLanguageForTests(JSON.parse(readFileSync(join(__dirname, "../i18n/ur.json"), "utf8")) as Record<string, string>);
    await setLanguage("ur", { root: false });
    try {
      expect(recordingTitle(null, "other", "mic_note", null, "ur")).toBe("ریکارڈنگ");
      expect(uploadTitle(makeUploadItem("u", { sourceApp: "other", recordingMode: "in_person" }), "ur")).toBe("ریکارڈنگ");
    } finally {
      resetLanguageForTests();
    }
  });

  it("names the other side of an untitled call when the meeting app did (v1.5)", () => {
    expect(pendingTitle(makePendingItem("p", { callerName: " Omar Khan " }))).toBe("Call with Omar Khan");
    expect(pendingTitle(makePendingItem("p", { callerName: "  " }))).toBe("Zoom call");
    expect(pendingTitle(makePendingItem("p", { title: "Budget", callerName: "Omar" }))).toBe("Budget");
    expect(pendingTitle(makePendingItem("p", { mode: "mic_note", sourceApp: "voice_note", callerName: "Omar" }))).toBe("Voice note");
  });
});

describe("waiting line (v1.5)", () => {
  it("lists only recordings that wait for the person, not one whose after-call chip counts down", () => {
    const items = [makePendingItem("a"), makePendingItem("b", { deadlineAt: "2026-11-04T10:00:10Z" }), makePendingItem("c")];
    expect(waitingItems(items).map((i) => i.id)).toEqual(["a", "c"]);
    expect(waitingItems([])).toEqual([]);
  });

  it("counts calls, and says recordings once a voice note is among them", () => {
    expect(waitingLine([])).toBe("");
    expect(waitingLine([makePendingItem("a")])).toBe("1 call waiting");
    expect(waitingLine([makePendingItem("a"), makePendingItem("b")])).toBe("2 calls waiting");
    expect(waitingLine([makePendingItem("a"), makePendingItem("v", { mode: "mic_note", sourceApp: "voice_note" })])).toBe("2 recordings waiting");
    expect(waitingLine([makePendingItem("v", { mode: "mic_note", sourceApp: "voice_note" })])).toBe("1 recording waiting");
  });
});

describe("upload filters", () => {
  const items = [
    makeUploadItem("a", { state: "queued" }),
    makeUploadItem("b", { state: "failed" }),
    makeUploadItem("c", { state: "verifying" }),
    makeUploadItem("d", { state: "uploading" }),
    makeUploadItem("e", { state: "failed" }),
  ];

  it("keeps the queue order", () => {
    expect(failedUploads(items).map((i) => i.id)).toEqual(["b", "e"]);
    expect(verifyingUploads(items).map((i) => i.id)).toEqual(["c"]);
    expect(failedUploads([])).toEqual([]);
  });
});

describe("the recordings not in the account yet (what Sign out says of them)", () => {
  const held = (count: number) => ({ count, bytes: 1 });

  it("counts those on their way, those that failed and those kept here for space", () => {
    expect(notUploaded(makeStatus({ pendingUploads: 0 }))).toBe(0);
    expect(notUploaded(makeStatus({ pendingUploads: 2 }))).toBe(2);
    expect(notUploaded(makeStatus({ pendingUploads: 0, failedUploads: 2 }))).toBe(2);
    expect(notUploaded(makeStatus({ pendingUploads: 1, failedUploads: 2, storageHeld: held(3) }))).toBe(6);
  });

  it("with the list read, exactly this account's own: another account's wait for their own sign-in", () => {
    const status = makeStatus({ pendingUploads: 1, failedUploads: 2, storageHeld: held(1) });
    const uploads = [
      makeUploadItem("a", { state: "queued" }), makeUploadItem("b", { state: "failed" }), makeUploadItem("c", { state: "storage_full" }),
      makeUploadItem("d", { state: "failed", heldFor: "bina@example.test" }),
    ];
    expect(notUploaded(status, uploads)).toBe(3);
    expect(notUploaded(status, [])).toBe(0);
    // A list that couldn't be read: what the status knows.
    expect(notUploaded(status, null)).toBe(4);
  });
});

describe("the claim row (recordings made here before the sign-in)", () => {
  it("lists only what the core marks claimable, in the queue's order", () => {
    const items = [makeUploadItem("a", { claimable: true, heldFor: "ledger.example.test" }), makeUploadItem("b", { heldFor: "sara@example.test" }), makeUploadItem("c"), makeUploadItem("d", { claimable: true, heldFor: "ledger.example.test" })];
    expect(claimableUploads(items).map((i) => i.id)).toEqual(["a", "d"]);
    expect(claimableUploads([])).toEqual([]);
  });

  it("its words, its question and its notice, for one and for several", () => {
    expect(claimTitle(3, "en")).toBe("3 recordings made on this computer before you signed in");
    expect(claimTitle(1, "en")).toBe("1 recording made on this computer before you signed in");
    expect(claimDeleteQuestion(3, "en")).toEqual({ title: "Delete all 3 recordings?", body: "It can't be undone.", confirm: "Delete all", tone: "danger" });
    expect(claimDeleteQuestion(1, "en")).toEqual({ title: "Delete this recording?", body: "It's only on this computer and was never saved to your account. This can't be undone.", confirm: "Delete", tone: "danger" });
    expect(claimedNotice(3, "ayesha@example.test", "en")).toBe("Added 3 recordings to ayesha@example.test");
    expect(claimedNotice(1, "ayesha@example.test", "en")).toBe("Added 1 recording to ayesha@example.test");
  });

  it("in Urdu, with no English word left but the account", async () => {
    try {
      await setLanguage("ur", { root: false });
      const plain = (text: string) => text.replace(/[\u2066-\u2069]/g, "");
      expect(plain(claimTitle(3))).toBe("آپ کے سائن اِن کرنے سے پہلے اس کمپیوٹر پر بنی 3 ریکارڈنگز");
      expect(plain(claimTitle(1))).toBe("آپ کے سائن اِن کرنے سے پہلے اس کمپیوٹر پر بنی 1 ریکارڈنگ");
      expect(plain(claimedNotice(2, "ayesha@example.test"))).toBe("2 ریکارڈنگز ayesha@example.test میں شامل ہو گئیں");
      for (const q of [claimDeleteQuestion(1), claimDeleteQuestion(2)]) expect(`${q.title} ${q.body} ${q.confirm}`).not.toMatch(/[A-Za-z]/);
    } finally {
      resetLanguageForTests();
    }
  });
});

describe("the question before a recording that is not uploaded is thrown away", () => {
  const mine = makeUploadItem("a", { state: "failed" });
  const theirs = (id: string) => makeUploadItem(id, { state: "failed", heldFor: "bina@example.test" });

  it("one's own: this computer has the only copy; another account's: whose it is", () => {
    expect(discardUploadQuestion([mine])).toEqual({ title: "Discard this recording?", body: "It's only on this computer and was never saved to your account. This can't be undone.", confirm: "Discard", tone: "danger" });
    expect(discardUploadQuestion([theirs("b")])).toEqual({ title: "Discard this recording?", body: "It belongs to bina@example.test and is only on this computer. This can't be undone.", confirm: "Discard", tone: "danger" });
    expect(discardUploadQuestion([theirs("b"), theirs("c")])).toEqual({ title: "Discard all 2 recordings?", body: "They belong to bina@example.test and are only on this computer. This can't be undone.", confirm: "Discard all", tone: "danger" });
  });

  it("once the server knows it, its transcript may be in the account: it says that Discard deletes that too, and only the audio is on this computer alone", () => {
    const known = (item: UploadItem): UploadItem => ({ ...item, sessionId: `s-${item.id}` });
    expect(discardUploadQuestion([known(mine)])).toEqual({ title: "Discard this recording?", body: "Its audio is only on this computer. Any transcript of it in your account is deleted too. This can't be undone.", confirm: "Discard", tone: "danger" });
    expect(discardUploadQuestion([known(theirs("b"))]).body).toBe("It belongs to bina@example.test. Its audio is only on this computer, and any transcript of it in that account is deleted too. This can't be undone.");
    // One of several is enough: nothing is said of all of them that isn't true of that one.
    expect(discardUploadQuestion([theirs("b"), known(theirs("c"))]).body).toBe("They belong to bina@example.test. Their audio is only on this computer, and any transcripts of them in that account are deleted too. This can't be undone.");
    expect(discardUploadQuestion([known(mine)], "en")).toBe(DISCARD_QUESTION);
  });

  it("made before any sign-in, it names no account: what it waits for is a server", () => {
    const before = (id: string) => makeUploadItem(id, { claimable: true, heldFor: "ledger.example.test" });
    expect(discardUploadQuestion([before("a")]).body).toBe("It's only on this computer and was never saved to your account. This can't be undone.");
    expect(discardUploadQuestion([before("a"), before("b")]).body).toBe("It can't be undone.");
  });

  it("classic keeps its words", () => {
    expect(discardUploadQuestion([mine], "en")).toBe(DISCARD_QUESTION);
    expect(discardUploadQuestion([theirs("b"), theirs("c")], "en")).toEqual(discardAllQuestion(2, "en"));
  });

  it("in Urdu, with no English word left but the account", async () => {
    try {
      await setLanguage("ur", { root: false });
      const plain = (items: UploadItem[]) => (discardUploadQuestion(items).body ?? "").replace(/[\u2066-\u2069]/g, "");
      expect(plain([mine])).toBe("یہ صرف اس کمپیوٹر پر ہے اور کبھی آپ کے اکاؤنٹ میں محفوظ نہیں ہوئی۔ اسے واپس نہیں لایا جا سکتا۔");
      expect(plain([theirs("b")])).toBe("یہ bina@example.test کی ہے اور صرف اس کمپیوٹر پر ہے۔ اسے واپس نہیں لایا جا سکتا۔");
      expect(plain([theirs("b"), theirs("c")])).toBe("یہ bina@example.test کی ہیں اور صرف اس کمپیوٹر پر ہیں۔ انہیں واپس نہیں لایا جا سکتا۔");
      const known = (item: UploadItem): UploadItem => ({ ...item, sessionId: `s-${item.id}` });
      expect(plain([known(mine)])).toBe("اس کی آڈیو صرف اس کمپیوٹر پر ہے۔ آپ کے اکاؤنٹ میں اس کا ٹرانسکرپٹ ہوا تو وہ بھی حذف ہو جائے گا۔ اسے واپس نہیں لایا جا سکتا۔");
      expect(plain([known(theirs("b"))])).toBe("یہ bina@example.test کی ہے۔ اس کی آڈیو صرف اس کمپیوٹر پر ہے، اور اُس اکاؤنٹ میں اس کا ٹرانسکرپٹ ہوا تو وہ بھی حذف ہو جائے گا۔ اسے واپس نہیں لایا جا سکتا۔");
      expect(plain([known(theirs("b")), known(theirs("c"))])).toBe("یہ bina@example.test کی ہیں۔ ان کی آڈیو صرف اس کمپیوٹر پر ہے، اور اُس اکاؤنٹ میں ان کے ٹرانسکرپٹس ہوئے تو وہ بھی حذف ہو جائیں گے۔ انہیں واپس نہیں لایا جا سکتا۔");
    } finally {
      resetLanguageForTests();
    }
  });
});

describe("copy", () => {
  it("matches the contract", () => {
    expect(NO_AUDIO_HINT).toBe("Check your microphone and the audio device, then try again.");
    expect(DISCARD_QUESTION).toEqual({ title: "Discard this recording?", body: "It can't be undone.", confirm: "Discard", tone: "danger" });
  });
});

describe("skipped calls (v1.5)", () => {
  it("counts them the way the phone does", () => {
    expect(skippedLine(1)).toBe("Skipped 1 short call");
    expect(skippedLine(3)).toBe("Skipped 3 short calls");
  });

  it("names a skipped call by its title, the caller, else the app, then when, how long and why", () => {
    const now = new Date(2026, 9, 24, 12, 0, 0);
    const at = new Date(2026, 9, 24, 9, 12).toISOString();
    expect(skippedMeta(makeSkippedItem("a", { startedAt: at }), now)).toBe("WhatsApp · Today · 9:12 AM · 0:06 · Too short");
    expect(skippedMeta(makeSkippedItem("b", { startedAt: at, callerName: " Omar ", reason: "no_speech", durationMs: 0 }), now)).toBe("Call with Omar · Today · 9:12 AM · 0:00 · No speech");
    expect(skippedMeta(makeSkippedItem("c", { startedAt: at, title: "Stand-up", callerName: "Omar" }), now)).toBe("Stand-up · Today · 9:12 AM · 0:06 · Too short");
  });
});
