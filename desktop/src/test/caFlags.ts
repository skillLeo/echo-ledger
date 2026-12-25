// The Call Assistant flags in tests (src/v2/caFlagsSwitch.ts): `npm run test:ca-flags-on` runs the suite with every
// ca_* flag on in every window, `npm run test:launch-flags` with exactly the launch's. The ordinary run is the same either way.
// - A line a test pins with the old name goes through oldNameNow: it says the name the app says now, as the core's
//   tests do (src-tauri/src/words.rs old_name_now).
// - A test really about one flag's off state (the old name itself, the card before v2) says so with keepsFlagsAsSet:
//   in those runs `flags` stay as its tests set them, and every other Call Assistant flag is still on.
// - A test whose subject is there on both sides of a flag asks runHas(flag) and says both, so each run holds the app to
//   its own side.
import { afterAll, beforeAll } from "vitest";
import { RENAMED, newNames, setNewNames } from "../i18n/names";
import { caFlagsOnInTests, keepCaFlagsForTests } from "../v2/caFlagsSwitch";
import type { UiFlagName } from "../v2/flags";

/** Call in a describe (or a file's top level): its tests set `flags` themselves. */
export function keepsFlagsAsSet(flags: readonly UiFlagName[]): void {
  beforeAll(() => {
    keepCaFlagsForTests(flags);
    // The names a window took from an earlier test of the file (every flag on) are not this one's.
    if (flags.includes("ca_names")) setNewNames(false);
  });
  afterAll(() => keepCaFlagsForTests([]));
}

/** Whether this run has `flag` on (the launch's flags, or every one) and the tests don't keep it as they set it. */
export function runHas(flag: UiFlagName): boolean {
  return caFlagsOnInTests([flag]).length > 0;
}

/** The rail's places renamed with it (NavRail placeName), as whole lines only: "Live" is "Tools", Coach "Assistant". */
const PLACES: Readonly<Record<string, string>> = { "Live": "Tools", "لائیو": "ٹولز", "کوچ": "اسسٹنٹ" };

/** The old name in a drawn line, and the new one (English and Urdu, ur.json's words for each). */
const OLD_IN_LINE: readonly (readonly [string, string])[] = [
  ["Live Assist", "Call Assistant"],
  ["لائیو اسسٹ", "کال اسسٹنٹ"],
  ["of assist left this month", "of Call Assistant left this month"],
  ["اس مہینے اسسٹ ک", "اس مہینے کال اسسٹنٹ ک"],
  ["to stay within your assist hours.", "to stay within your Call Assistant time."],
  ["اسسٹ کے گھنٹوں میں رہنے", "اپنے کال اسسٹنٹ کے وقت میں رہنے"],
];

/**
 * A line pinned with the old name, as an ordinary run draws it, as the app says it now: while the names are on
 * (ca_names, names.ts newNames) a renamed line is its new line (RENAMED: "Coach" is "Assistant"; the rail's "Live" is
 * "Tools") and the old name in a longer one is the new name; while off, the line as it is. Read it after the window
 * drew (it set the names).
 */
export function oldNameNow(line: string): string {
  if (!newNames()) return line;
  if (Object.prototype.hasOwnProperty.call(RENAMED, line)) return RENAMED[line];
  if (Object.prototype.hasOwnProperty.call(PLACES, line)) return PLACES[line];
  return OLD_IN_LINE.reduce((said, [old, now]) => said.split(old).join(now), line);
}
