// The whole suite with every Call Assistant flag (ca_*) on in every window, as the owner will turn them on together:
//   npm run test:ca-flags-on [-- <files>]
// The core's tests have their own switch: ECHOLEDGER_TEST_CA_FLAGS_ON=1 cargo test --lib (src-tauri/src/ui_flags.rs).
import { defineConfig, mergeConfig } from "vitest/config";
import base from "./vitest.config.ts";

export default mergeConfig(base, defineConfig({ test: { setupFiles: ["./vitest.ca-flags-on.setup.ts"] } }));
