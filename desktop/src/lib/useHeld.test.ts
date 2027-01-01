import { describe, expect, it } from "vitest";
import { renderHook } from "@testing-library/react";
import { useHeld } from "./useHeld";

describe("a value that waits while it is held", () => {
  it("stays as it was, and the newest one follows once it is let go; what belongs to another recording never waits", () => {
    const seen = renderHook(({ now, held, of }: { now: string | null; held: boolean; of: string }) => useHeld(now, held, of), { initialProps: { now: "tr-1", held: false, of: "s1" } });
    const then = (now: string | null, held: boolean, of = "s1") => {
      seen.rerender({ now: now as string, held, of });
      return seen.result.current;
    };
    expect(seen.result.current).toBe("tr-1");
    expect(then("tr-1", true)).toBe("tr-1");
    expect(then("tr-2", true)).toBe("tr-1");
    expect(then("tr-3", true)).toBe("tr-1");
    expect(then("tr-3", false)).toBe("tr-3");
    expect(then(null, false)).toBeNull();
    expect(then("tr-4", true)).toBeNull();
    expect(then("tr-9", true, "s2")).toBe("tr-9");
  });
});
