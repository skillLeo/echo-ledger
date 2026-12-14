import "@testing-library/jest-dom/vitest";
import { configure } from "@testing-library/react";

// The suite often runs beside other heavy jobs on this laptop. A findBy / waitFor gave up after 1 s (the default), so
// under load the main window's start-up and pairing tests failed now and then while passing on their own. A wait that
// succeeds still ends at once; only a failing one now takes 3 s.
configure({ asyncUtilTimeout: 3000 });

// Banners closed in one test (v1.6.1 Notices) stay closed for the rest of a run in the app; every test is a fresh start.
import { beforeEach } from "vitest";
import { resetClosedBanners } from "./src/components/StateBanner";
beforeEach(() => resetClosedBanners());

// The app's confirm dialog answers nothing unless a test says so (src/test/confirm.ts).
import { answerConfirmForTests } from "./src/lib/confirm";
beforeEach(() => answerConfirmForTests(null));

// No first-run tip (UX-19) unless a test turns them on (src/v2/shell/firstRunTips.test.tsx): the app's opens are kept
// in the window's storage, so any test could otherwise meet one.
import { firstRunTipsForTests } from "./src/v2/shell/FirstRunTips";
beforeEach(() => firstRunTipsForTests(false));
