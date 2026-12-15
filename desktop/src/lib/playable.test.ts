// STO-E: where the web view cannot play Ogg Opus (WebKit before macOS 15.4), a recording in Ogg plays from the app's
// FLAC copy in its cache, read through the asset protocol; everywhere else the server's link plays as it is.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const playableAudio = vi.fn<(id: string, url: string) => Promise<string>>();
vi.mock("./ipc", () => ({ api: { playableAudio: (id: string, url: string) => playableAudio(id, url) } }));
vi.mock("@tauri-apps/api/core", () => ({ convertFileSrc: (path: string) => `asset://localhost${path}` }));

import { cannotPlayOgg, needsPlayableCopy, playbackUrlNow, primaryMime, retryPlayback } from "./playable";

const oldWebKit = { canPlayType: (type: string) => (type.startsWith("audio/ogg") ? "" : "maybe") } as Pick<HTMLAudioElement, "canPlayType">;
const newWebKit = { canPlayType: () => "probably" } as Pick<HTMLAudioElement, "canPlayType">;
const ogg = { playback_url: "https://server/audio/1", recordings: [{ id: "rec1", role: "primary", mime: "audio/ogg" }] };
const flac = { playback_url: "https://server/audio/2", recordings: [{ id: "rec2", role: "primary", mime: "audio/flac" }] };

function onOldMac() {
  const audio = document.createElement("audio");
  vi.spyOn(document, "createElement").mockReturnValue(Object.assign(audio, { canPlayType: oldWebKit.canPlayType }));
}

describe("the playable copy", () => {
  beforeEach(() => playableAudio.mockReset());
  afterEach(() => vi.restoreAllMocks());

  it("is needed only for Ogg audio on a web view that cannot play Ogg", () => {
    expect(primaryMime(ogg)).toBe("audio/ogg");
    expect(needsPlayableCopy(ogg, oldWebKit)).toBe(true);
    expect(needsPlayableCopy({ ...ogg, recordings: [{ id: "r", role: "primary", mime: "audio/ogg; codecs=opus" }] }, oldWebKit)).toBe(true);
    expect(needsPlayableCopy(ogg, newWebKit)).toBe(false);
    expect(needsPlayableCopy(flac, oldWebKit)).toBe(false);
    expect(needsPlayableCopy({ ...ogg, playback_url: null }, oldWebKit)).toBe(false);
    expect(needsPlayableCopy({ ...ogg, recordings: [{ role: "primary", mime: "audio/ogg" }] }, oldWebKit)).toBe(false);
  });

  it("is not asked for by a view that cannot tell (it plays nothing it names)", () => {
    expect(cannotPlayOgg({ canPlayType: () => "" } as Pick<HTMLAudioElement, "canPlayType">)).toBe(false);
    expect(cannotPlayOgg(oldWebKit)).toBe(true);
  });

  it("plays the link at once where no copy is needed", () => {
    const later = vi.fn();
    expect(playbackUrlNow(flac, later)).toBe("https://server/audio/2");
    expect(later).not.toHaveBeenCalled();
    expect(playableAudio).not.toHaveBeenCalled();
  });

  it("gives the recording's copy in the app's cache a moment later on an old Mac, and the link when none can be made", async () => {
    onOldMac();
    playableAudio.mockResolvedValueOnce("/cache/playback/rec1.flac");
    const later = vi.fn();
    expect(playbackUrlNow(ogg, later)).toBeNull();
    await vi.waitFor(() => expect(later).toHaveBeenCalledWith("asset://localhost/cache/playback/rec1.flac"));
    expect(playableAudio).toHaveBeenCalledWith("rec1", "https://server/audio/1");

    playableAudio.mockRejectedValueOnce(new Error("offline"));
    const fallback = vi.fn();
    expect(playbackUrlNow(ogg, fallback)).toBeNull();
    await vi.waitFor(() => expect(fallback).toHaveBeenCalledWith("https://server/audio/1"));
  });

  it("tries again with a fresh link, or its copy, and says the link expired when nothing new comes", async () => {
    const use = vi.fn();
    const expired = vi.fn();
    retryPlayback({ ...flac, playback_url: "https://server/audio/2?fresh" }, "https://server/audio/2", use, expired);
    expect(use).toHaveBeenCalledWith("https://server/audio/2?fresh");
    retryPlayback(flac, "https://server/audio/2", use, expired);
    retryPlayback({ ...flac, playback_url: null }, "https://server/audio/2", use, expired);
    expect(expired).toHaveBeenCalledTimes(2);

    // On an old Mac the copy is made again from the fresh link; the same copy that failed is not played again.
    onOldMac();
    playableAudio.mockResolvedValue("/cache/playback/rec1.flac");
    const copy = vi.fn();
    const gone = vi.fn();
    retryPlayback(ogg, "https://server/audio/1", copy, gone);
    await vi.waitFor(() => expect(copy).toHaveBeenCalledWith("asset://localhost/cache/playback/rec1.flac"));
    retryPlayback(ogg, "asset://localhost/cache/playback/rec1.flac", copy, gone);
    await vi.waitFor(() => expect(gone).toHaveBeenCalledTimes(1));
  });
});
