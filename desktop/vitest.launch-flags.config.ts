// The whole suite with exactly the launch's Call Assistant flags on in every window (the mix that ships:
// src/v2/caFlagsSwitch.ts LAUNCH_CA_FLAGS), the other ca_* flags as each test sets them:
//   npm run test:launch-flags [-- <files>]
import { defineConfig, mergeConfig } from "vitest/config";
import base from "./vitest.config.ts";

export default mergeConfig(base, defineConfig({ test: { setupFiles: ["./vitest.launch-flags.setup.ts"] } }));
