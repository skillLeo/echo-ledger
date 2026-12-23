import { fireEvent, render, screen } from "@testing-library/react";
import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { describe, expect, it, vi } from "vitest";
import type { WindowShareView } from "../../lib/ipc";
import { FloatingBody, FloatingTab } from "./FloatingTab";

const share = (shown: boolean): WindowShareView => ({
  which: "overlay",
  shown,
  inCall: true,
  chosen: false,
  toggle: true,
  v2: true,
  state: shown ? "visible" : "hidden",
  line: shown ? "visible" : "private",
  lineWords: shown ? "Visible in screen shares" : "Private: not in screen shares",
  badge: "",
  switchLabel: "Show in screen shares",
} as unknown as WindowShareView);

describe("the toolbar tab", () => {
  it("names the window and offers S, M and L, the chosen one pressed", () => {
    render(<FloatingTab name="Captions" size="S" onSize={() => {}} shown />);
    const bar = screen.getByRole("toolbar", { name: "Captions" });
    expect(bar.dataset.shown).toBe("true");
    expect(screen.getByRole("button", { name: "Small" })).toHaveAttribute("aria-pressed", "true");
    expect(screen.getByRole("button", { name: "Medium" })).toHaveAttribute("aria-pressed", "false");
    expect(screen.getByRole("button", { name: "Large" })).toHaveTextContent("L");
  });

  it("asks for a size only when another one is clicked", () => {
    const onSize = vi.fn();
    render(<FloatingTab name="Assistant" size="M" onSize={onSize} shown />);
    fireEvent.click(screen.getByRole("button", { name: "Medium" }));
    expect(onSize).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole("button", { name: "Large" }));
    expect(onSize).toHaveBeenCalledWith("L");
  });

  it("presses none of the three after a corner was dragged", () => {
    render(<FloatingTab name="Captions" size={null} onSize={() => {}} shown={false} />);
    for (const name of ["Small", "Medium", "Large"]) expect(screen.getByRole("button", { name })).toHaveAttribute("aria-pressed", "false");
    expect(screen.getByTestId("floating-tab").dataset.shown).toBe("false");
  });

  it("gives each size its shortcut in the tip, in the system's own way of writing keys", () => {
    const keys = { S: "CommandOrControl+Alt+Shift+1", M: "CommandOrControl+Alt+Shift+2", L: "CommandOrControl+Alt+Shift+3" };
    const { unmount } = render(<FloatingTab name="Captions" size="S" onSize={() => {}} shown keys={keys} platform="macos" />);
    expect(screen.getByRole("button", { name: "Large" })).toHaveAttribute("title", "Large · ⌥⇧⌘3");
    unmount();
    render(<FloatingTab name="Captions" size="S" onSize={() => {}} shown keys={keys} platform="windows" />);
    expect(screen.getByRole("button", { name: "Small" })).toHaveAttribute("title", "Small · Ctrl + Alt + Shift + 1");
  });

  it("carries the window's lock when it has one, and none without it", () => {
    const onShare = vi.fn();
    const { rerender } = render(<FloatingTab name="Captions" size="S" onSize={() => {}} shown share={share(false)} onShare={onShare} />);
    const lock = screen.getByTestId("floating-tab-share");
    expect(lock).toHaveAttribute("aria-checked", "true");
    expect(lock.className).toContain("share-toggle--private");
    fireEvent.click(lock);
    expect(onShare).toHaveBeenCalledOnce();
    rerender(<FloatingTab name="Captions" size="S" onSize={() => {}} shown />);
    expect(screen.queryByTestId("floating-tab-share")).toBeNull();
  });

  it("keeps every size button at least 24 by 24 to click", () => {
    const css = readFileSync(resolve(__dirname, "floating.css"), "utf8");
    const rule = css.match(/\.el-ftab__size \{([^}]*)\}/)?.[1] ?? "";
    expect(rule).toContain("width: var(--el-desktop-floating-size-button-width)");
    expect(rule).toContain("height: var(--el-desktop-floating-size-button-hit)");
    const tokens = JSON.parse(readFileSync(resolve(__dirname, "../../../../tokens/component/desktop.json"), "utf8")).desktop.floating["size-button"];
    expect(Number.parseFloat(tokens.width.$value)).toBeGreaterThanOrEqual(24);
    expect(Number.parseFloat(tokens.hit.$value)).toBeGreaterThanOrEqual(24);
  });
});

describe("the body", () => {
  it("switches between S and M on a double-click, and goes back to S from L or a dragged size", () => {
    const onSize = vi.fn();
    const { rerender } = render(<FloatingBody size="S" onSize={onSize}><p>Ahmed: Is the payment page ready?</p></FloatingBody>);
    fireEvent.doubleClick(screen.getByText(/payment page/));
    expect(onSize).toHaveBeenLastCalledWith("M");
    rerender(<FloatingBody size="L" onSize={onSize}><p>Ahmed: Is the payment page ready?</p></FloatingBody>);
    fireEvent.doubleClick(screen.getByTestId("floating-body"));
    expect(onSize).toHaveBeenLastCalledWith("S");
    rerender(<FloatingBody size={null} onSize={onSize}><p>words</p></FloatingBody>);
    expect(screen.getByTestId("floating-body").dataset.size).toBe("custom");
    fireEvent.doubleClick(screen.getByTestId("floating-body"));
    expect(onSize).toHaveBeenLastCalledWith("S");
  });

  it("leaves a double-click on its own buttons and fields alone", () => {
    const onSize = vi.fn();
    render(
      <FloatingBody size="S" onSize={onSize}>
        <button type="button">Shorter</button>
        <textarea aria-label="Ask" />
      </FloatingBody>,
    );
    fireEvent.doubleClick(screen.getByRole("button", { name: "Shorter" }));
    fireEvent.doubleClick(screen.getByRole("textbox", { name: "Ask" }));
    expect(onSize).not.toHaveBeenCalled();
  });

  it("marks private, dimmed and solid for its look", () => {
    const { rerender } = render(<FloatingBody size="S" onSize={() => {}} private dimmed><p>x</p></FloatingBody>);
    const body = screen.getByTestId("floating-body");
    expect(body.dataset).toMatchObject({ share: "private", dim: "true", solid: "false" });
    rerender(<FloatingBody size="S" onSize={() => {}} solid><p>x</p></FloatingBody>);
    expect(body.dataset).toMatchObject({ share: "visible", dim: "false", solid: "true" });
  });

  it("draws a private window's edge dashed green at 40%, a visible one's solid, and dims to the token's strength", () => {
    const css = readFileSync(resolve(__dirname, "floating.css"), "utf8");
    expect(css).toMatch(/\[data-share="private"\]::after \{\s*border: var\(--el-desktop-floating-body-private-border\) dashed color-mix\(in srgb, var\(--el-role-success-default\) 40%, transparent\);/);
    expect(css).toMatch(/\[data-share="visible"\]::after \{\s*border: var\(--el-border-hairline\) solid var\(--el-role-border-default\);/);
    expect(css).toMatch(/\[data-dim="true"\] \{\s*opacity: var\(--el-desktop-floating-idle-opacity\);/);
  });
});

describe("the frame's design values", () => {
  it("uses only variables tokens.css defines", () => {
    const css = readFileSync(resolve(__dirname, "floating.css"), "utf8");
    const tokens = readFileSync(resolve(__dirname, "../../tokens.css"), "utf8");
    const used = [...new Set([...css.matchAll(/var\((--el-[a-z0-9-]+)\)/g)].map((m) => m[1]))];
    expect(used.length).toBeGreaterThan(20);
    expect(used.filter((name) => !tokens.includes(`${name}:`))).toEqual([]);
  });
});
