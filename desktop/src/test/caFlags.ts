// `npm run test:ca-flags-on` runs the suite with every Call Assistant flag (ca_*) on in every window (src/v2/caFlagsSwitch.ts).
// A test about one flag's off state says so here: in that run `flags` stay as its tests set them, and every other
// Call Assistant flag is still on. The ordinary run is the same either way.
import { afterAll, beforeAll } from "vitest";
import { setNewNames } from "../i18n/names";
import { keepCaFlagsForTests } from "../v2/caFlagsSwitch";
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
