import { beforeEach, describe, expect, it } from "vitest";
import { act, renderHook } from "@testing-library/react";
import { makeUploadItem } from "../test/fixtures";
import { importingDone, keepImporting, resetImporting, useImporting } from "./importing";

const file = (sessionId: string | null, more = {}) => makeUploadItem(`u-${sessionId}`, { imported: true, title: "Interview", sessionId, ...more });
const saved = () => JSON.parse(window.localStorage.getItem("echoledger-importing") ?? "null") as string[] | null;

beforeEach(() => {
  window.localStorage.clear();
  resetImporting();
});

describe("the files this computer brought in, until they are ready", () => {
  it("are kept by their ids on the server, in the order they went up, and never by a name", () => {
    const { result } = renderHook(() => useImporting());
    act(() => keepImporting([file("s1"), file(null)]));
    act(() => keepImporting([file("s1"), file("s2")]));
    expect(result.current).toEqual(["s1", "s2"]);
    expect(saved()).toEqual(["s1", "s2"]);
    expect(window.localStorage.getItem("echoledger-importing")).not.toContain("Interview");
  });

  it("are neither a recording made here nor another account's", () => {
    keepImporting([file("s1", { imported: false }), file("s2", { heldFor: "sara@example.test" })]);
    expect(saved()).toBeNull();
  });

  it("the same ones change nothing: nobody is drawn again for it", () => {
    keepImporting([file("s1")]);
    const { result } = renderHook(() => useImporting());
    const before = result.current;
    act(() => keepImporting([file("s1", { progress: 50 })]));
    act(() => importingDone(["s9"]));
    expect(result.current).toBe(before);
  });

  it("go when they are ready, outlive a restart, and live with a broken store", () => {
    keepImporting([file("s1"), file("s2")]);
    importingDone(["s1"]);
    resetImporting();
    expect(renderHook(() => useImporting()).result.current).toEqual(["s2"]);
    window.localStorage.setItem("echoledger-importing", "not json");
    resetImporting();
    expect(renderHook(() => useImporting()).result.current).toEqual([]);
  });
});
