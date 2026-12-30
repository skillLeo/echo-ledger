// The storage's plain rules (STO-C): sizes in words, which banner a level gets and for how long a closed warning stays
// away, Get more storage or Upgrade, the page's lines, how long a held recording waited, and Free up space's sums and
// requests. The server decides the level and the sizes; nothing here knows a plan's size or a level's percent.
import { afterEach, describe, expect, it } from "vitest";
import { makeFreeUp, makeSpace } from "../test/storageFixtures";
import {
  bannerText, chosenBytes, chosenSpace, choiceLine, closable, closeBanner, closedBanner, DAY_MS, fillOf, freedText, freeUpLabel, freeUpRequest, GB, getMoreLabel, heldLine,
  heldRowLine, heldTooLong, hoursLeftLine, levelOf, MB, nothingToFree, opensStorage, previewAll, safetyNetLine, sizeText, storageBanner, toneOf,
  usedLine, usedPercentLine, OLD_AUDIO_DEFAULT, fullSheetDue, noteFullSheet, forgetStorageMemory, closeBanner as closeIt, type FreeUpChoice,
} from "./storage";

afterEach(() => window.localStorage.clear());

describe("sizes in words", () => {
  it("MB below 1 GB, GB from 1 GB (1024³ bytes), one decimal without a trailing .0", () => {
    expect(sizeText(0)).toBe("0 MB");
    expect(sizeText(512 * MB)).toBe("512 MB");
    expect(sizeText(31.5 * MB)).toBe("31.5 MB");
    expect(sizeText(140 * MB)).toBe("140 MB");
    expect(sizeText(Math.round(1.8 * GB))).toBe("1.8 GB");
    expect(sizeText(2 * GB)).toBe("2 GB");
    expect(sizeText(GB)).toBe("1 GB");
    expect(sizeText(10 * GB)).toBe("10 GB");
  });

  it("a size that rounds to 1024 MB says 1 GB, and nothing odd comes in as 0 MB", () => {
    expect(sizeText(Math.round(1023.96 * MB))).toBe("1 GB");
    expect(sizeText(Math.round(1023.9 * MB))).toBe("1023.9 MB");
    expect(sizeText(-5)).toBe("0 MB");
    expect(sizeText(Number.NaN)).toBe("0 MB");
  });

  it("half a tenth rounds up", () => {
    expect(sizeText(1.25 * MB)).toBe("1.3 MB");
    expect(sizeText(1.24 * MB)).toBe("1.2 MB");
  });
});

describe("the banner", () => {
  const now = 1_800_000_000_000;

  it("none below warning, with Unlimited storage, or without an answer", () => {
    expect(storageBanner(makeSpace({ level: "ok" }), null, now)).toBeNull();
    expect(storageBanner(makeSpace({ level: "notice" }), null, now)).toBeNull();
    expect(storageBanner(makeSpace({ level: "full", total_bytes: null }), null, now)).toBeNull();
    expect(storageBanner(null, null, now)).toBeNull();
    expect(storageBanner(undefined, null, now)).toBeNull();
    expect(storageBanner(makeSpace({ level: "refused" }), null, now)).toBeNull();
  });

  it("warning closed stays away for 24 hours, then comes back", () => {
    const closed = { level: "warning" as const, at: now };
    expect(storageBanner(makeSpace(), null, now)).toBe("warning");
    expect(storageBanner(makeSpace(), closed, now + 1)).toBeNull();
    expect(storageBanner(makeSpace(), closed, now + DAY_MS - 1)).toBeNull();
    expect(storageBanner(makeSpace(), closed, now + DAY_MS)).toBe("warning");
    // The clock went back: it shows.
    expect(storageBanner(makeSpace(), closed, now - 1000)).toBe("warning");
  });

  it("a warning closed at a lower level comes back at once; urgent and full are never closed", () => {
    expect(storageBanner(makeSpace(), { level: "notice", at: now }, now + 1)).toBe("warning");
    expect(storageBanner(makeSpace({ level: "urgent" }), { level: "warning", at: now }, now + 1)).toBe("urgent");
    expect(storageBanner(makeSpace({ level: "full" }), { level: "full", at: now }, now + 1)).toBe("full");
    expect(closable("warning")).toBe(true);
    expect(closable("urgent")).toBe(false);
    expect(closable("full")).toBe(false);
  });

  it("the closed warning is kept on this computer, and a broken one reads as none", () => {
    expect(closedBanner()).toBeNull();
    closeBanner("warning", now);
    expect(closedBanner()).toEqual({ level: "warning", at: now });
    window.localStorage.setItem("echoledger-storage-banner-closed", "{not json");
    expect(closedBanner()).toBeNull();
    window.localStorage.setItem("echoledger-storage-banner-closed", JSON.stringify({ level: "huge", at: 1 }));
    expect(closedBanner()).toBeNull();
  });

  it("says the server's sizes, and Get more storage only when the plan takes add-ons", () => {
    expect(bannerText("warning", makeSpace(), "en")).toBe("Storage almost full: 1.8 GB of 2 GB. New recordings won't be saved to your account when it's full.");
    expect(bannerText("urgent", makeSpace({ used_bytes: Math.round(1.9 * GB) }), "en")).toContain("1.9 GB of 2 GB");
    expect(bannerText("full", makeSpace(), "en")).toBe("Storage full: new recordings can't be saved to your account. They stay on this computer.");
    // The safety net off (0 days): calls aren't recorded while full, so nothing "stays on this computer".
    expect(bannerText("full", makeSpace({ full_device_days: 0 }), "en")).toBe("Storage full: new calls aren't recorded until there's space.");
    expect(getMoreLabel(makeSpace({ addons_allowed: true }), "en")).toBe("Get more storage");
    expect(getMoreLabel(makeSpace({ addons_allowed: false }), "en")).toBe("Upgrade");
  });
});

describe("the page's lines", () => {
  it("used of total, or used alone with Unlimited storage", () => {
    expect(usedLine(makeSpace(), "en")).toBe("1.8 GB of 2 GB used");
    expect(usedLine(makeSpace({ total_bytes: null, used_bytes: 40 * GB }), "en")).toBe("40 GB used");
  });

  it("about how many hours of calls are left (whole hours, down), none with Unlimited storage or when full", () => {
    expect(hoursLeftLine(makeSpace(), "en")).toBe("about 14 hours of calls left");
    expect(hoursLeftLine(makeSpace({ hours_left: 1.2 }), "en")).toBe("about 1 hour of calls left");
    expect(hoursLeftLine(makeSpace({ hours_left: 0.4 }), "en")).toBe("less than an hour of calls left");
    expect(hoursLeftLine(makeSpace({ hours_left: 0, level: "full" }), "en")).toBeNull();
    expect(hoursLeftLine(makeSpace({ hours_left: null }), "en")).toBeNull();
    expect(hoursLeftLine(makeSpace({ total_bytes: null }), "en")).toBeNull();
  });

  it("the percent from notice up, the server's own", () => {
    expect(usedPercentLine(makeSpace({ level: "ok", percent: 40 }), "en")).toBeNull();
    expect(usedPercentLine(makeSpace({ level: "notice", percent: 81.7 }), "en")).toBe("You've used 81% of your storage");
    // As the phone: the percent to one decimal first, then down (89.96 is 90.0, so 90).
    expect(usedPercentLine(makeSpace({ level: "warning", percent: 89.96 }), "en")).toBe("You've used 90% of your storage");
    expect(usedPercentLine(makeSpace({ level: "warning", percent: 89.94 }), "en")).toBe("You've used 89% of your storage");
    expect(usedPercentLine(makeSpace({ level: "full", percent: 104 }), "en")).toBe("You've used 100% of your storage");
  });

  it("the bar's fill and tone", () => {
    expect(fillOf(makeSpace())).toBeCloseTo(0.9, 2);
    expect(fillOf(makeSpace({ used_bytes: 3 * GB }))).toBe(1);
    expect(fillOf(makeSpace({ total_bytes: null }))).toBeNull();
    expect(toneOf(makeSpace({ level: "notice" }))).toBe("");
    expect(toneOf(makeSpace({ level: "warning" }))).toBe("warn");
    expect(toneOf(makeSpace({ level: "urgent" }))).toBe("full");
    expect(levelOf(makeSpace({ level: "full" }))).toBe("full");
    expect(levelOf(null)).toBe("ok");
  });

  it("the safety net with the plan's days, and what waits here", () => {
    expect(safetyNetLine(makeSpace({ full_device_days: 7 }), "en")).toBe("When storage is full, new recordings stay on this computer for up to 7 days and upload once there's space.");
    expect(safetyNetLine(makeSpace({ full_device_days: 1 }), "en")).toContain("up to 1 day and");
    expect(safetyNetLine(makeSpace({ full_device_days: 0 }), "en")).toBe("When storage is full, new calls aren't recorded until there's space.");
    expect(heldLine({ count: 2, bytes: 140 * MB }, "en")).toBe("2 recordings · 140 MB");
    expect(heldLine({ count: 1, bytes: 31.5 * MB }, "en")).toBe("1 recording · 31.5 MB");
  });
});

describe("a recording kept here for full storage", () => {
  const at = "2026-12-01T10:00:00Z";
  const start = Date.parse(at);

  it("asks to free up space only once it waited longer than the plan's days, and never with 0 days", () => {
    expect(heldTooLong(at, 7, start + 6 * DAY_MS)).toBe(false);
    expect(heldTooLong(at, 7, start + 7 * DAY_MS + 1)).toBe(true);
    expect(heldTooLong(at, 0, start + 100 * DAY_MS)).toBe(false);
    expect(heldTooLong(null, 7, start + 100 * DAY_MS)).toBe(false);
    expect(heldTooLong("not a time", 7, start + 100 * DAY_MS)).toBe(false);
    expect(heldRowLine(at, 7, "en", start + DAY_MS)).toBe("On this computer only · storage full");
    expect(heldRowLine(at, 7, "en", start + 8 * DAY_MS)).toBe("Storage still full. Free up space to upload it.");
  });

  it("an Activity storage alert opens Settings › Storage", () => {
    expect(opensStorage({ kind: "storage_alert" })).toBe(true);
    expect(opensStorage({ kind: "share" })).toBe(false);
    expect(opensStorage({})).toBe(false);
  });
});

describe("Free up space", () => {
  const set = (...c: FreeUpChoice[]) => new Set<FreeUpChoice>(c);

  it("sums only the chosen choices that have something", () => {
    const preview = makeFreeUp();
    expect(chosenBytes(preview, set("old_audio", "large_imports"))).toBe(Math.round(1.1 * GB) + 300 * MB);
    expect(chosenBytes(preview, set())).toBe(0);
    expect(chosenBytes(makeFreeUp({ large_imports: { count: 0, bytes: 99, frees_now: false, permanent: false } }), set("large_imports"))).toBe(0);
    expect(chosenBytes(null, set("old_audio"))).toBe(0);
  });

  it("tells what is free at once from the audio that only moves to the Trash, and the button says which", () => {
    const preview = makeFreeUp();
    const audio = Math.round(1.1 * GB);
    expect(chosenSpace(preview, set("old_audio"))).toEqual({ now: 0, later: audio });
    expect(chosenSpace(preview, set("old_audio", "empty_trash"))).toEqual({ now: 30 * MB, later: audio });
    expect(chosenSpace(null, set("old_audio"))).toEqual({ now: 0, later: 0 });
    const label = (...c: FreeUpChoice[]) => freeUpLabel(chosenSpace(preview, set(...c)), "en");
    expect(label("old_audio")).toBe("Move 1.1 GB to Trash");
    expect(label("old_audio", "large_imports")).toBe("Move 1.4 GB to Trash");
    expect(label("empty_trash")).toBe("Free 30 MB");
    expect(label("old_audio", "large_imports", "empty_trash")).toBe("Free 30 MB");
    expect(label()).toBe("Free up");
  });

  it("nothing to free when every choice is empty", () => {
    const empty = { count: 0, bytes: 0, frees_now: false, permanent: false };
    expect(nothingToFree(makeFreeUp({ old_audio: empty, large_imports: empty, empty_trash: { ...empty, permanent: true } }))).toBe(true);
    expect(nothingToFree(makeFreeUp())).toBe(false);
    expect(nothingToFree(null)).toBe(false);
  });

  it("each choice's line, items for the Trash", () => {
    const preview = makeFreeUp();
    expect(choiceLine("old_audio", preview.items.old_audio, "en")).toBe("12 recordings · 1.1 GB");
    expect(choiceLine("empty_trash", preview.items.empty_trash, "en")).toBe("4 items · 30 MB");
    expect(choiceLine("large_imports", { count: 0, bytes: 0, frees_now: false, permanent: false }, "en")).toBe("Nothing to free");
  });

  it("the request sends only the chosen ones; the preview asks for all", () => {
    // large_min_mb is left out: the server has its own default.
    expect(freeUpRequest(set("old_audio"), 60, false)).toEqual({ preview: false, old_audio_days: 60, large_imports: false, empty_trash: false });
    expect(freeUpRequest(set("large_imports", "empty_trash"), 90, false)).toEqual({ preview: false, old_audio_days: null, large_imports: true, empty_trash: true });
    expect(previewAll(30)).toEqual({ preview: true, old_audio_days: 30, large_imports: true, empty_trash: true });
    expect(OLD_AUDIO_DEFAULT).toBe(30);
  });

  it("the toast says what was freed now and what comes back when the Trash is emptied", () => {
    const done = makeFreeUp();
    expect(freedText(done, set("empty_trash"), "en")).toBe("30 MB freed");
    expect(freedText(done, set("old_audio"), "en")).toBe("Audio moved to the Trash. 1.1 GB comes back when the Trash is emptied.");
    expect(freedText(done, set("old_audio", "empty_trash"), "en")).toBe("30 MB freed. 1.1 GB comes back when the Trash is emptied.");
    expect(freedText(done, set(), "en")).toBe("Nothing was freed");
  });
});

describe("the once-a-day Storage full sheet", () => {
  const day = (iso: string) => new Date(iso);

  it("shows at full once a day, never below full or with Unlimited storage", () => {
    const full = makeSpace({ level: "full" });
    expect(fullSheetDue(full, day("2026-12-14T09:00:00"))).toBe(true);
    noteFullSheet(day("2026-12-14T09:00:00"));
    expect(fullSheetDue(full, day("2026-12-14T21:00:00"))).toBe(false);
    expect(fullSheetDue(full, day("2026-12-15T08:00:00"))).toBe(true);
    expect(fullSheetDue(makeSpace({ level: "urgent" }), day("2026-12-16T08:00:00"))).toBe(false);
    expect(fullSheetDue(makeSpace({ level: "full", total_bytes: null }), day("2026-12-16T08:00:00"))).toBe(false);
    expect(fullSheetDue(null, day("2026-12-16T08:00:00"))).toBe(false);
  });

  it("signing out forgets the closed banner and the sheet's day", () => {
    closeIt("warning", 1_800_000_000_000);
    noteFullSheet(day("2026-12-14T09:00:00"));
    forgetStorageMemory();
    expect(closedBanner()).toBeNull();
    expect(fullSheetDue(makeSpace({ level: "full" }), day("2026-12-14T10:00:00"))).toBe(true);
  });
});

describe("a held recording keeps the days it was refused with", () => {
  it("the row's days come from the recording, else from the storage", () => {
    const at = "2026-12-01T10:00:00Z";
    const start = Date.parse(at);
    // Refused with 3 days, the plan says 7 now: the recording's own 3 decide.
    expect(heldRowLine(at, 3, "en", start + 4 * DAY_MS)).toBe("Storage still full. Free up space to upload it.");
    expect(heldRowLine(at, 7, "en", start + 4 * DAY_MS)).toBe("On this computer only · storage full");
  });
});
