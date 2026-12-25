// Tests only: which Call Assistant flags (`ca_*`) every window reads on, whatever the core says.
// - `npm run test:ca-flags-on` (vitest.ca-flags-on.config.ts): every one, as the owner will turn them on together (flags.ts);
// - `npm run test:launch-flags` (vitest.launch-flags.config.ts): exactly the launch's (LAUNCH_CA_FLAGS), the mix that ships;
//   the others stay as each test sets them.
// A module of its own with no imports, so the setup that turns it on loads nothing a test mocks and the picture scripts can
// load its list in plain Node (i18n/plainNode.test.ts). Nothing in the app calls it.

/** The flags the launch turns on for everyone, in this one place: the pictures take their mix from it (gallery/cases.mjs
 * LAUNCH_FLAGS). Pinned in flags.test.ts. */
export const LAUNCH_CA_FLAGS: readonly string[] = ["ca_card_v2", "ca_prep_v2", "ca_names", "ca_tiers", "ca_mic_prompt_v2", "ca_privacy_v2"];

export type CaFlagsSwitch = "off" | "all" | "launch";

let mode: CaFlagsSwitch = "off";
let kept: readonly string[] = [];

/** `true` is every flag (`all`), `false` none (`off`). */
export function caFlagsOnForTests(value: boolean | CaFlagsSwitch): void {
  mode = value === true ? "all" : value === false ? "off" : value;
}

/** Whether the switch is on (this run is `npm run test:ca-flags-on` or `npm run test:launch-flags`). */
export function caFlagsSwitchOn(): boolean {
  return mode !== "off";
}

/** Which flags the switch turns on: none, every one, or the launch's. */
export function caFlagsSwitchMode(): CaFlagsSwitch {
  return mode;
}

/** While the switch is on, `flags` stay as the test sets them (src/test/caFlags.ts keepsFlagsAsSet). */
export function keepCaFlagsForTests(flags: readonly string[]): void {
  kept = flags;
}

/** The Call Assistant flags the switch turns on now: none outside its two runs. */
export function caFlagsOnInTests(all: readonly string[]): readonly string[] {
  if (mode === "off") return [];
  const asked = mode === "launch" ? all.filter((flag) => LAUNCH_CA_FLAGS.includes(flag)) : all;
  return asked.filter((flag) => !kept.includes(flag));
}
