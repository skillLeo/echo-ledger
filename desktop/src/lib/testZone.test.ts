import { expect, it } from "vitest";

// vitest.config.ts sets the zone, so a test's dates read the same on a computer in any country.
it("runs the tests in UTC, in winter and in summer", () => {
  expect(Intl.DateTimeFormat().resolvedOptions().timeZone).toBe("UTC");
  expect([new Date(2026, 0, 1), new Date(2026, 6, 1)].map((d) => d.toISOString())).toEqual(["2026-01-01T00:00:00.000Z", "2026-07-01T00:00:00.000Z"]);
});
