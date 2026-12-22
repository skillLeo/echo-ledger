// Tests only (vitest.ca-flags-on.config.ts, `npm run test:ca-flags-on`): every window reads every Call Assistant flag
// (`ca_*`) on, whatever the core says, as the owner will turn them on together (flags.ts). A module of its own with no
// imports, so the setup that turns it on loads nothing a test mocks. Nothing in the app calls it.
let on = false;
let kept: readonly string[] = [];

export function caFlagsOnForTests(value: boolean): void {
  on = value;
}

/** Whether the switch is on (this run is `npm run test:ca-flags-on`). */
export function caFlagsSwitchOn(): boolean {
  return on;
}

/** While the switch is on, `flags` stay as the test sets them (src/test/caFlags.ts keepsFlagsAsSet). */
export function keepCaFlagsForTests(flags: readonly string[]): void {
  kept = flags;
}

/** The Call Assistant flags the switch turns on now: none outside `npm run test:ca-flags-on`. */
export function caFlagsOnInTests(all: readonly string[]): readonly string[] {
  return on ? all.filter((flag) => !kept.includes(flag)) : [];
}
