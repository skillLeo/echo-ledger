// STO-E: the desktop uploads Ogg Opus (a third to a quarter of FLAC's size), as the phone always has. WebKit plays
// Ogg only from macOS 15.4, and the app runs from 14.4: there, a recording in Ogg is decoded by the app once into a
// FLAC in its cache (`playable_audio`, one copy per recording, kept within a size cap) and played from that file
// through the asset protocol. Everywhere else (Windows, newer Macs) the server's link is played as it is.
import { convertFileSrc } from "@tauri-apps/api/core";
import { api } from "./ipc";

const OGG = ["audio/ogg", "audio/opus", "application/ogg"];

function primary(detail: Record<string, unknown>): Record<string, unknown> | undefined {
  const recordings = Array.isArray(detail.recordings) ? (detail.recordings as Record<string, unknown>[]) : [];
  return recordings.find((r) => r.role === "primary") ?? recordings[0];
}

/**
 * Where a session's sound is when its detail has no address to play it from: kept on the server, in the Trash, gone with the Trash
 * (its day stays, its file does not), or not there (yet).
 */
export function soundKept(detail: Record<string, unknown>): "stored" | "trash" | "gone" | "none" {
  if (detail.audio_deleted_at) return primary(detail) ? "trash" : "gone";
  return primary(detail)?.status === "ready" ? "stored" : "none";
}

/** The primary recording's type in a session's detail ("" when unknown). */
export function primaryMime(detail: Record<string, unknown>): string {
  const mime = primary(detail)?.mime;
  return typeof mime === "string" ? mime.toLowerCase() : "";
}

/**
 * Whether this web view says it cannot play Ogg Opus. A view that answers "" for FLAC too cannot tell (a test page):
 * it counts as able, so nothing changes there.
 */
export function cannotPlayOgg(probe: Pick<HTMLAudioElement, "canPlayType"> = document.createElement("audio")): boolean {
  try {
    return probe.canPlayType('audio/ogg; codecs="opus"') === "" && probe.canPlayType("audio/flac") !== "";
  } catch {
    return false;
  }
}

/** Whether the detail's audio needs the app's playable copy here: while it is made, the player says "Preparing audio…". */
export function needsPlayableCopy(detail: Record<string, unknown>, probe?: Pick<HTMLAudioElement, "canPlayType">): boolean {
  return typeof detail.playback_url === "string" && typeof detail.id === "string" && typeof primary(detail)?.id === "string" && OGG.some((m) => primaryMime(detail).startsWith(m)) && cannotPlayOgg(probe);
}

/**
 * The player's URL of the playable copy of session [session]'s recording [id], audio at [url]. [fresh]: the copy failed
 * in the player, so it is thrown away and made again, and its URL is new so the player loads it anew. Throws when it
 * cannot be made.
 */
export async function playableCopy(session: string, id: string, url: string, fresh = false): Promise<string> {
  const src = convertFileSrc(await api.playableAudio(session, id, url, fresh));
  return fresh ? `${src}?v=${Date.now()}` : src;
}

/**
 * The URL to play for a session's detail, now: its playback link, or null while the playable copy is made where it is
 * needed (needsPlayableCopy: the view says "Preparing audio…"); [later] then gets the copy (or the link, when no copy
 * could be made, so the player says what it always said when audio does not play). A view that has closed or moved on
 * ignores [later]: the copy stays in the app's cache for the next time.
 */
export function playbackUrlNow(detail: Record<string, unknown>, later: (url: string) => void): string | null {
  const url = typeof detail.playback_url === "string" ? detail.playback_url : null;
  if (!url || !needsPlayableCopy(detail)) return url;
  // The copy is the recording's: its audio never changes once uploaded.
  void playableCopy(String(detail.id), String(primary(detail)?.id), url).catch(() => url).then(later);
  return null;
}

/**
 * After the player failed on [failed]: the session's detail read again gives a fresh link to [use] when it differs
 * from the one that failed; otherwise [expired]. Where the app's copy is played, the copy that failed is made again
 * from the fresh link (a copy damaged on this computer is no expired link), and [expired] only when it cannot be.
 */
export function retryPlayback(detail: Record<string, unknown>, failed: string | null, use: (url: string) => void, expired: () => void): void {
  if (typeof detail.playback_url !== "string" || !detail.playback_url) return expired();
  if (needsPlayableCopy(detail)) {
    void playableCopy(String(detail.id), String(primary(detail)?.id), detail.playback_url, true).then(use, expired);
    return;
  }
  const settle = (url: string) => (url !== failed ? use(url) : expired());
  const now = playbackUrlNow(detail, settle);
  if (now !== null) settle(now);
}
