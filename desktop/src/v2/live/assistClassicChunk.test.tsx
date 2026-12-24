// Classic's Record page loads only the Live Assist section, never the whole new design (src/v2/app, every redesigned
// screen): that took seconds to load on a busy computer, and the section came late (its test went red under load).
import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import { RecordView } from "../../views/main/RecordView";
import { resetTauriMock, respond } from "../../test/tauri";
import { makeStatus } from "../../test/fixtures";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);
vi.mock("../app", () => {
  throw new Error("classic's Record page loaded the whole new design (src/v2/app)");
});

beforeEach(() => {
  resetTauriMock();
  respond("assist_preps_list", []);
});

describe("Live Assist on classic's Record page", () => {
  it("shows its section without loading the whole new design", async () => {
    render(<RecordView status={makeStatus()} run={(fn) => fn().catch(() => undefined)} assistOn />);
    // The section is loaded when first shown, and the test compiles it then: on a busy computer (the combined build, the
    // Call Assistant flags on) that takes longer than the suite's 3 s wait. A section that comes at once still passes at once.
    expect(await screen.findByRole("region", { name: "Live Assist" }, { timeout: 20_000 })).toBeInTheDocument();
  });
});
