// vitest.ca-flags-on.config.ts: every window reads every Call Assistant flag on (src/v2/caFlagsSwitch.ts).
import { caFlagsOnForTests } from "./src/v2/caFlagsSwitch";

caFlagsOnForTests(true);
