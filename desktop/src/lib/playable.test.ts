// STO-E: where the web view cannot play Ogg Opus (WebKit before macOS 15.4), a recording in Ogg plays from the app's
// FLAC copy; everywhere else the server's link plays as it is.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const playableAudio = vi.fn<(url: string) => Promise<ArrayBuffer>>();
vi.mock("./ipc", () => ({ api: { playableAudio: (url: string) => playableAudio(url) } }));

import { cannotPlayOgg, needsPlayableCopy, playbackUrlNow, primaryMime } from "./playable";

const oldWebKit = { canPlayType: (type: string) => (type.startsWith("audio/ogg") ? "" : "maybe") } as Pick<HTMLAudioElement, "canPlayType">;
const newWebKit = { canPlayType: () => "probably" } as Pick<HTMLAudioElement, "canPlayType">;
const ogg = { playback_url: "https://server/audio/1", recordings: [{ role: "primary", mime: "audio/ogg" }] };
const flac = { playback_url: "https://server/audio/2", recordings: [{ role: "primary", mime: "audio/flac" }] };

describe("the playable copy", () => {
  beforeEach(() => {
    playableAudio.mockReset();
    URL.createObjectURL = vi.fn(() => "blob:copy");
    URL.revokeObjectURL = vi.fn();
  });
  afterEach(() => vi.restoreAllMocks());

  it("is needed only for Ogg audio on a web view that cannot play Ogg", () => {
    expect(primaryMime(ogg)).toBe("audio/ogg");
    expect(needsPlayableCopy(ogg, oldWebKit)).toBe(true);
    expect(needsPlayableCopy({ ...ogg, recordings: [{ role: "primary", mime: "audio/ogg; codecs=opus" }] }, oldWebKit)).toBe(true);
    expect(needsPlayableCopy(ogg, newWebKit)).toBe(false);
    expect(needsPlayableCopy(flac, oldWebKit)).toBe(false);
    expect(needsPlayableCopy({ ...ogg, playback_url: null }, oldWebKit)).toBe(false);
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

  it("gives the copy a moment later on an old Mac, and the link when no copy can be made", async () => {
    const audio = document.createElement("audio");
    vi.spyOn(document, "createElement").mockReturnValue(Object.assign(audio, { canPlayType: oldWebKit.canPlayType }));
    playableAudio.mockResolvedValueOnce(new ArrayBuffer(8));
    const later = vi.fn();
    expect(playbackUrlNow(ogg, later)).toBeNull();
    await vi.waitFor(() => expect(later).toHaveBeenCalledWith("blob:copy"));
    expect(playableAudio).toHaveBeenCalledWith("https://server/audio/1");

    playableAudio.mockRejectedValueOnce(new Error("offline"));
    const fallback = vi.fn();
    expect(playbackUrlNow(ogg, fallback)).toBeNull();
    await vi.waitFor(() => expect(fallback).toHaveBeenCalledWith("https://server/audio/1"));
  });
});
