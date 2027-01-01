// The window's one sync (syncClock.ts) belongs to one sign-in.
import { beforeEach, expect, it, vi } from "vitest";
import { callsOf, resetTauriMock, respondWith } from "../../test/tauri";
import { makeItem } from "../../test/fixtures";
import { resetSyncClock, syncedNow, syncLibrary } from "./syncClock";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

beforeEach(() => {
  resetTauriMock();
  resetSyncClock();
});

it.each([
  ["comes", (ask: { yes: (v: unknown) => void }) => ask.yes([makeItem("a")])],
  ["fails", (ask: { no: (e: unknown) => void }) => ask.no("You're offline.")],
] as const)("a list asked for before another sign-in, which %s after it, says nothing of the next one's, who has asked for their own", async (_, ends) => {
  const asked: { yes: (v: unknown) => void; no: (e: unknown) => void }[] = [];
  respondWith("library_refresh", () => new Promise((yes, no) => asked.push({ yes, no })));
  const before = syncLibrary().catch(() => undefined);
  resetSyncClock();
  const own = syncLibrary();
  expect(callsOf("library_refresh"), "not the one on its way").toHaveLength(2);
  ends(asked[0]!);
  await before;
  expect(syncedNow()).toMatchObject({ at: null, error: null, syncing: true });
  expect(syncLibrary(), "still one at a time").toBe(own);
  asked[1]!.yes([makeItem("b")]);
  expect(await own).toMatchObject([{ id: "b" }]);
  expect(syncedNow()).toMatchObject({ error: null, syncing: false, at: expect.any(Number) as number });
});
