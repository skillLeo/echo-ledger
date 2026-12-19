// The names people know apps by, never a bundle id or a file name ("com.google.Chrome" → "Google Chrome",
// "Softphone.exe" → "Softphone"): the same table as the core's (src-tauri/src/detect/names.rs, compared by
// appNames.test.ts), for what the window names from an identity alone (Settings' ignored apps, the apps using the
// microphone). The chip gets its app's name from the core, which also asks the system.

/** [identity, name]: a macOS bundle id (a prefix, at a dot: its helpers count) or a Windows image name (whole), lower case. */
export const KNOWN_APPS: readonly (readonly [string, string])[] = [
  ["com.google.chrome", "Google Chrome"],
  ["chrome.exe", "Google Chrome"],
  ["com.microsoft.edgemac", "Microsoft Edge"],
  ["msedge.exe", "Microsoft Edge"],
  ["com.apple.safari", "Safari"],
  ["company.thebrowser.browser", "Arc"],
  ["arc.exe", "Arc"],
  ["org.mozilla.firefox", "Firefox"],
  ["firefox.exe", "Firefox"],
  ["com.brave.browser", "Brave"],
  ["brave.exe", "Brave"],
  ["com.operasoftware.opera", "Opera"],
  ["opera.exe", "Opera"],
  ["com.vivaldi.vivaldi", "Vivaldi"],
  ["vivaldi.exe", "Vivaldi"],
  ["org.chromium.chromium", "Chromium"],
  ["chromium.exe", "Chromium"],
  ["net.whatsapp.whatsappsmb", "WhatsApp Business"],
  ["net.whatsapp.whatsapp", "WhatsApp"],
  ["desktop.whatsapp", "WhatsApp"],
  ["whatsapp.exe", "WhatsApp"],
  ["whatsapp.root.exe", "WhatsApp"],
  ["us.zoom.xos", "Zoom"],
  ["zoom.exe", "Zoom"],
  ["com.microsoft.teams2", "Microsoft Teams"],
  ["com.microsoft.teams", "Microsoft Teams"],
  ["ms-teams.exe", "Microsoft Teams"],
  ["teams.exe", "Microsoft Teams"],
  ["com.tinyspeck.slackmacgap", "Slack"],
  ["slack.exe", "Slack"],
  ["ru.keepcoder.telegram", "Telegram"],
  ["com.tdesktop.telegram", "Telegram"],
  ["telegram.exe", "Telegram"],
  ["com.hnc.discord", "Discord"],
  ["discord.exe", "Discord"],
  ["com.skype.skype", "Skype"],
  ["skype.exe", "Skype"],
  ["org.whispersystems.signal-desktop", "Signal"],
  ["signal.exe", "Signal"],
  ["com.facebook.archon", "Messenger"],
  ["messenger.exe", "Messenger"],
  ["com.apple.facetime", "FaceTime"],
  ["cisco-systems.spark", "Webex"],
  ["com.cisco.webexmeetingsapp", "Webex"],
  ["webex.exe", "Webex"],
  ["ciscocollabhost.exe", "Webex"],
];

/** Parts of a bundle id that name no app (`com.acme.softphone.mac` is Softphone). */
const NOT_A_NAME = new Set(["app", "desktop", "mac", "macos", "osx", "client", "helper", "application"]);

const isExe = (id: string) => /\.exe$/i.test(id);
const isBundleId = (id: string) => !isExe(id) && id.includes(".");
const capitalised = (word: string) => word.charAt(0).toUpperCase() + word.slice(1);

/** The known app's name for an identity (bundle ids by prefix, at a dot; image names whole), any case. */
export function knownAppName(identity: string): string | null {
  const id = identity.trim();
  if (!id) return null;
  if (isBundleId(id)) {
    const lower = id.toLowerCase();
    const hit = KNOWN_APPS.find(([known]) => !isExe(known) && (lower === known || lower.startsWith(`${known}.`)));
    return hit ? hit[1] : null;
  }
  const file = (id.split(/[\\/]/).pop() ?? id).toLowerCase();
  return KNOWN_APPS.find(([known]) => known === file)?.[1] ?? null;
}

/**
 * An app as people know it, never its bundle id or file name: the known name, else a readable form of its identity (a
 * file name without its folder and ".exe", a bundle id's last part that names something), the first letter in capitals.
 * "" for nothing.
 */
export function appName(identity: string): string {
  const id = identity.trim();
  if (!id) return "";
  const known = knownAppName(id);
  if (known) return known;
  const word = isBundleId(id)
    ? [...id.split(".")].reverse().find((part) => part && !NOT_A_NAME.has(part.toLowerCase())) ?? id
    : (id.split(/[\\/]/).pop() ?? id).replace(/\.exe$/i, "");
  const readable = word.replace(/[-_]/g, " ").trim();
  return readable ? capitalised(readable) : id;
}
