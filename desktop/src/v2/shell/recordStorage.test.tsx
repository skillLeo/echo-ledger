// The Record button and the account's storage (STO-C, plan §3): almost full (urgent) and full say so under the button and
// in its name, while recording is still allowed; nothing below urgent, with Unlimited storage, or before it is known.
import { afterEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, render, screen } from "@testing-library/react";
import { RecordButton } from "./RecordButton";
import { noteStorage } from "../../lib/storage";
import { makeSpace } from "../../test/storageFixtures";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const show = () => render(<RecordButton state="idle" menu={[]} ctx={{ platform: "windows" } as never} />);

afterEach(() => {
  cleanup();
  act(() => noteStorage(null));
});

describe("the Record button and the storage", () => {
  it("says Storage almost full at urgent and Storage full at full", () => {
    show();
    expect(screen.queryByTestId("record-storage")).toBeNull();
    act(() => noteStorage(makeSpace({ level: "urgent" })));
    expect(screen.getByTestId("record-storage")).toHaveTextContent("Storage almost full");
    expect(screen.getByRole("button", { name: "Record · storage almost full" })).toBeInTheDocument();
    act(() => noteStorage(makeSpace({ level: "full" })));
    expect(screen.getByTestId("record-storage")).toHaveTextContent("Storage full");
    expect(screen.getByRole("button", { name: "Record · storage full" })).toBeInTheDocument();
  });

  it("nothing at warning or with Unlimited storage", () => {
    show();
    act(() => noteStorage(makeSpace({ level: "warning" })));
    expect(screen.queryByTestId("record-storage")).toBeNull();
    act(() => noteStorage(makeSpace({ level: "full", total_bytes: null })));
    expect(screen.queryByTestId("record-storage")).toBeNull();
  });
});
