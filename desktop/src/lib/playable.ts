// STO-E: the desktop uploads Ogg Opus (a third to a quarter of FLAC's size), as the phone always has. WebKit plays
// Ogg only from macOS 15.4, and the app runs from 14.4: there, a recording in Ogg is decoded by the app
// (`playable_audio`) and played from a FLAC blob instead. Everywhere else (Windows, newer Macs) the server's link is
// played as it is.
import { api } from "./ipc";

const OGG = ["audio/ogg", "audio/opus", "application/ogg"];

/** The primary recording's type in a session's detail ("" when unknown). */
export function primaryMime(detail: Record<string, unknown>): string {
  const recordings = Array.isArray(detail.recordings) ? (detail.recordings as Record<string, unknown>[]) : [];
  const primary = recordings.find((r) => r.role === "primary") ?? recordings[0];
  return typeof primary?.mime === "string" ? primary.mime.toLowerCase() : "";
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

/** Whether the detail's audio needs the app's playable copy here. */
export function needsPlayableCopy(detail: Record<string, unknown>, probe?: Pick<HTMLAudioElement, "canPlayType">): boolean {
  return typeof detail.playback_url === "string" && OGG.some((m) => primaryMime(detail).startsWith(m)) && cannotPlayOgg(probe);
}

let current: string | null = null;

/** A blob URL of the playable copy of [url]'s audio; the previous one is let go. Throws when it cannot be made. */
export async function playableCopy(url: string): Promise<string> {
  const bytes = await api.playableAudio(url);
  const blob = URL.createObjectURL(new Blob([bytes], { type: "audio/flac" }));
  if (current) URL.revokeObjectURL(current);
  current = blob;
  return blob;
}

/**
 * The URL to play for a session's detail, now: its playback link, or null while the playable copy is made where it is
 * needed; [later] then gets the copy (or the link, when no copy could be made, so the player says what it always said
 * when audio does not play).
 */
export function playbackUrlNow(detail: Record<string, unknown>, later: (url: string) => void): string | null {
  const url = typeof detail.playback_url === "string" ? detail.playback_url : null;
  if (!url || !needsPlayableCopy(detail)) return url;
  void playableCopy(url).catch(() => url).then(later);
  return null;
}
