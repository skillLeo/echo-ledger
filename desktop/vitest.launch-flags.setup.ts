// vitest.launch-flags.config.ts: every window reads the launch's Call Assistant flags on (src/v2/caFlagsSwitch.ts).
import { caFlagsOnForTests } from "./src/v2/caFlagsSwitch";

caFlagsOnForTests("launch");
