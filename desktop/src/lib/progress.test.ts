import { describe, expect, it } from "vitest";
import { CONNECTION_WORDS } from "./connection";
import { convertFailedText, convertingText, defaultViewOf, etaText, improvingView, pausedLine, rowViewsLine, shownExportView, stepOf, stepStates, stoppedLine, transcribingLine, uploadLine, viewPercent } from "./progress";
import { makeItem } from "../test/fixtures";

describe("clear progress", () => {
  it("says the time left in plain words, and nothing without a measure", () => {
    expect(etaText(20)).toBe("about 20 s left");
    expect(etaText(2)).toBe("about 5 s left");
    expect(etaText(170)).toBe("about 3 min left");
    expect(etaText(null)).toBeNull();
    expect(etaText(undefined)).toBeNull();
  });

  it("says the parts and the time left while transcribing, from an older server too", () => {
    expect(transcribingLine({ done: 1, total: 3, eta_seconds: 20 })).toBe("Transcribing… part 2 of 3 · about 20 s left");
    expect(transcribingLine({ done: 0, total: 1, eta_seconds: 40 })).toBe("Transcribing… about 40 s left");
    expect(transcribingLine({ done: 0, total: 1, eta_seconds: null })).toBe("Transcribing…");
    expect(transcribingLine({ done: 2, total: 8 })).toBe("Transcribing… part 3 of 8");
    expect(transcribingLine(null)).toBe("Transcribing…");
  });

  it("gives the views' percent of lines and the slim bar's words", () => {
    expect(viewPercent({ roman: { done: 12, total: 20 } }, "roman")).toBe(60);
    expect(viewPercent({}, "roman")).toBeNull();
    expect(viewPercent(undefined, "roman")).toBeNull();
    expect(viewPercent({ roman: { done: 0, total: 0 } }, "roman")).toBeNull();
    expect(convertingText("roman", 60)).toBe("Converting to Roman Urdu… 60%");
    expect(convertingText("english", null)).toBe("Converting to English…");
    expect(convertingText("arabic", 20)).toBe("Converting to Arabic… 20%");
    expect(convertFailedText("arabic")).toBe("Couldn't convert to Arabic");
    // No view name: the words alone.
    expect(convertingText(null, null)).toBe("Converting…");
    expect(convertingText(null, 40)).toBe("Converting… 40%");
    expect(convertFailedText(null)).toBe("Couldn't convert");
    expect(convertFailedText("roman")).toBe("Couldn't convert to Roman Urdu");
    expect(improvingView({ urdu: { done: 1, total: 2 } }, "original", "roman")).toBe("roman");
    expect(improvingView({ urdu: { done: 1, total: 2 } }, "english", "roman")).toBe("english");
    expect(improvingView({ urdu: { done: 1, total: 2 } }, "original", "original")).toBe("urdu");
    expect(improvingView({}, "original", undefined)).toBeNull();
  });

  it("says a row is converting to its default view from the moment the transcript is done, or that it could not (U19)", () => {
    // Making with no lines done yet (the job is about to start): no percent.
    expect(rowViewsLine({ status: "making", default: "roman", progress: {} })).toEqual({ state: "making", view: "roman", text: "Converting to Roman Urdu…", percent: null });
    expect(rowViewsLine({ status: "making", default: "roman", progress: { roman: { done: 6, total: 10 } } })?.text).toBe("Converting to Roman Urdu… 60%");
    expect(rowViewsLine({ status: "failed", default: "roman", progress: {} })).toEqual({ state: "failed", view: "roman", text: "Couldn't convert to Roman Urdu", percent: null });
    expect(rowViewsLine({ status: "ready", default: "roman", progress: {} })).toBeNull();
    // An English call opens in its own words: nothing to say on its row.
    expect(rowViewsLine({ status: "making", default: "original", progress: {} })).toBeNull();
    expect(rowViewsLine(null)).toBeNull();
    expect(convertFailedText("english")).toBe("Couldn't convert to English");
    expect(defaultViewOf({ default: "roman" })).toBe("roman");
    expect(defaultViewOf({ default: "original" })).toBeNull();
    expect(defaultViewOf(undefined)).toBeNull();
  });

  it("says the upload in percent of bytes", () => {
    expect(uploadLine({ state: "uploading", progress: 42.4 })).toBe("Uploading… 42%");
    expect(uploadLine({ state: "queued", progress: null })).toBe("Waiting to upload");
    expect(uploadLine(null)).toBe("Uploading…");
    expect(uploadLine({ state: "uploading", progress: null })).toBe("Uploading…");
  });

  it("says where an upload stands, never a number that isn't true: all there is being checked, one without an answer is paused", () => {
    expect(uploadLine({ state: "uploading", progress: 100 })).toBe("Checking upload…");
    expect(uploadLine({ state: "verifying", progress: 100 })).toBe("Checking upload…");
    expect(uploadLine({ state: "queued", progress: 42, lastError: "The server is busy." })).toBe("Paused. It tries again by itself.");
    expect(uploadLine({ state: "queued", progress: 42, lastError: "You're offline. Check your internet connection and try again." })).toBe("No internet. It tries again by itself.");
    expect(uploadLine({ state: "queued", progress: null, lastError: null })).toBe("Waiting to upload");
    expect(uploadLine({ state: "storage_full", progress: null })).toBe("Waiting for space");
    expect(uploadLine({ state: "failed", progress: null })).toBe("Upload stopped");
  });

  it("a pause says its real reason where the app knows it, and never asks for what goes on by itself", () => {
    const line = (why: string | null) => pausedLine(why, "en");
    expect(line(CONNECTION_WORDS[0])).toBe("No internet. It tries again by itself.");
    for (const unanswered of [CONNECTION_WORDS[1], CONNECTION_WORDS[2], CONNECTION_WORDS[4]]) expect(line(unanswered)).toBe("The server doesn't answer. It tries again by itself.");
    // Another network helps here, and only the person can take one: the whole sentence.
    expect(line(CONNECTION_WORDS[3])).toBe("The server's security certificate wasn't accepted, so EchoLedger didn't connect. Try again on another network.");
    for (const other of ["The server is busy. Try again in 20 s.", "I/O error: The process cannot access the file (os error 32)", "", null]) expect(line(other)).toBe("Paused. It tries again by itself.");
  });

  const stopped = (lastError: string | null, imported = true) => stoppedLine({ lastError, imported }, "en");
  it("one that stopped: interrupted, and that it is safe on this computer, where that is true", () => {
    // The core checks the file's sum: nobody outside knows what that is.
    for (const why of ["The server could not verify this upload.", "The server doesn't have all of its audio. Press Try again to upload it.", null]) {
      expect(stopped(why)).toEqual({ text: "Upload interrupted. Your file is safe on this computer.", again: true });
      expect(stopped(why, false), "nobody made a file of a call").toEqual({ text: "Upload interrupted. Your recording is safe on this computer.", again: true });
    }
  });

  it("one that stopped for a reason a person can use says the reason", () => {
    const here = "It is still on this computer.";
    for (const imported of [true, false]) expect(stopped("This recording was deleted. Press Try again to upload it.", imported))
      .toEqual({ text: "This recording was deleted in your account. Its audio is still on this computer. Press Try again to save it again.", again: true });
    expect(stopped("This file is too large for the server.")).toEqual({ text: `This file is too large for the server. ${here}`, again: true });
    expect(stopped("Server returned 413: Request Entity Too Large").text).toBe(`This file is too large for the server. ${here}`);
    expect(stopped("Server returned 403: <html>Forbidden</html>").text).toBe(`The server did not accept this. ${here}`);
  });

  it("one whose file can't be found here: an imported one is gone, and trying again can't help; a call may lack a side file only, so nothing is said of its sound", () => {
    for (const why of ["I/O error: No such file or directory (os error 2)", "I/O error: Das System kann die angegebene Datei nicht finden. (os error 2)"]) {
      expect(stopped(why)).toEqual({ text: "This recording isn't on this computer any more", again: false });
      expect(stopped(why, false)).toEqual({ text: "Upload interrupted.", again: true });
    }
  });

  it("a recording made here may go up in up to three files, one after the other: the core's percent is of one of them, so none is said", () => {
    const call = { imported: false, lastError: null };
    expect(uploadLine({ ...call, state: "uploading", progress: 99 })).toBe("Uploading…");
    expect(uploadLine({ ...call, state: "uploading", progress: 100 }), "the next file may follow").toBe("Uploading…");
    expect(uploadLine({ ...call, state: "uploading", progress: 1 })).toBe("Uploading…");
    expect(uploadLine({ ...call, state: "verifying", progress: 100 }), "all of them are there").toBe("Checking upload…");
    expect(uploadLine({ imported: true, lastError: null, state: "uploading", progress: 99 }), "an imported file is one file").toBe("Uploading… 99%");
  });

  it("knows a recording's step from the Library's item", () => {
    expect(stepOf(makeItem("a", { status: "uploading" })).step).toBe("upload");
    const transcribing = makeItem("b", { status: "processing", transcript: { final_status: "processing", final_transcript_id: null, live_available: false, preview: null, final_progress: { done: 0, total: 2, eta_seconds: 30 } } });
    expect(stepOf(transcribing)).toEqual({ step: "transcribe", line: "Transcribing… part 1 of 2 · about 30 s left" });
    expect(stepOf(makeItem("c", { status: "completed", transcript: { final_status: "completed", final_transcript_id: "t", live_available: false, preview: null } })).step).toBeNull();
    expect(stepOf(makeItem("d", { status: "failed" })).step).toBeNull();
  });

  it("MX-219: a recording kept as audio only is at no step: nobody asked for its text, so none is being made", () => {
    const none = { final_status: null, final_transcript_id: null, live_available: false, preview: null };
    expect(stepOf(makeItem("a", { status: "audio_only", transcript: none, facets: { status: "not_transcribed", state: "audio_only" } }))).toEqual({ step: null, line: null });
    expect(stepOf(makeItem("b", { status: "audio_only", transcript: none })), "a list from before the server said so").toEqual({ step: null, line: null });
    // While it goes up, and from the moment somebody asks, as ever.
    expect(stepOf(makeItem("c", { status: "uploading", transcript: none })).step).toBe("upload");
    expect(stepOf(makeItem("d", { status: "processing", transcript: none, facets: { status: "processing", state: "transcribing" } }))).toEqual({ step: "transcribe", line: "Transcribing…" });
  });

  it("lays the three steps out as done, running and waiting", () => {
    expect(stepStates("upload", false, false)).toEqual({ upload: "active", transcribe: "waiting", improve: "waiting" });
    expect(stepStates("transcribe", false, false)).toEqual({ upload: "done", transcribe: "active", improve: "waiting" });
    expect(stepStates(null, true, false)).toEqual({ upload: "done", transcribe: "done", improve: "active" });
    expect(stepStates(null, false, false)).toEqual({ upload: "done", transcribe: "done", improve: "done" });
    expect(stepStates(null, false, true)).toEqual({ upload: "done", transcribe: "failed", improve: "waiting" });
  });
});

describe("the view a zip of several recordings is in (U19)", () => {
  const withDefault = (id: string, def: "original" | "roman" | "english") =>
    makeItem(id, { transcript: { final_status: "completed", final_transcript_id: `tr-${id}`, live_available: false, preview: null, views: { status: "ready", default: def, progress: {} } } });

  it("is the view most of them open in, and none when they open in their original words", () => {
    expect(shownExportView([withDefault("a", "roman"), withDefault("b", "original"), withDefault("c", "roman"), withDefault("d", "english")])).toBe("roman");
    expect(shownExportView([withDefault("a", "original"), makeItem("b")])).toBeUndefined();
    expect(shownExportView([])).toBeUndefined();
  });
});
