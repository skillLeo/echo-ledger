// DES-08 (PLAN_V2_1_POLISH): one avatar everywhere. No photo: the initials on a solid circle in one of the tokens' 8
// colours (the server's avatar_color, else one worked out from who it is), never grey or white, never a bare letter.
// A photo fills the circle; a photo that fails shows the initials. Every avatar has a 1 px inner ring.
import { describe, expect, it } from "vitest";
import { fireEvent, render } from "@testing-library/react";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { AVATAR_COLOURS, Avatar, avatarColour, forgetBrokenPhotos } from "./layout";
import { initials } from "../settings/initials";

const css = readFileSync(join(__dirname, "../styles/v2.css"), "utf8");

describe("the avatar (DES-08)", () => {
  it("initials: the first letters of the first and last name, one letter for one word, else the email's", () => {
    expect(initials("Saif Hassam", "s@x.com")).toBe("SH");
    expect(initials("Saif", "s@x.com")).toBe("S");
    expect(initials("", "zara@x.com")).toBe("Z");
  });

  it("without a photo: the initials on one of the 8 colours, the server's when it gives one", () => {
    expect(AVATAR_COLOURS).toBe(8);
    const { container, rerender } = render(<Avatar initials="SH" color={5} />);
    const circle = container.querySelector(".el-avatar")!;
    expect(circle.textContent).toBe("SH");
    expect(circle.getAttribute("data-colour")).toBe("5");
    // No colour from the server: one from who it is, the same every time and always one of the 8.
    rerender(<Avatar initials="SH" seed="saif@example.com" />);
    const first = container.querySelector(".el-avatar")!.getAttribute("data-colour");
    rerender(<Avatar initials="SH" seed="saif@example.com" />);
    expect(container.querySelector(".el-avatar")!.getAttribute("data-colour")).toBe(first);
    for (const seed of ["a", "bb", "ccc", "Ayesha Siddiqui", "عائشہ", ""]) expect(avatarColour(null, seed)).toBeGreaterThanOrEqual(0);
    expect(new Set(["a", "b", "c", "d", "e", "f", "g", "h", "i", "j", "k", "l"].map((s) => avatarColour(undefined, s))).size).toBeGreaterThan(4);
    // Out of range from the server: worked out instead.
    expect(avatarColour(9, "x")).toBe(avatarColour(null, "x"));
    expect(avatarColour(-1, "x")).toBe(avatarColour(null, "x"));
  });

  it("in the three levels and the account menu each colour is a token, with white initials and the inner ring; classic keeps its circle", () => {
    const where = ":is(.el-shell--nav, .el-account-head) .el-avatar";
    for (let n = 0; n < AVATAR_COLOURS; n++) {
      expect(css).toContain(`${where}[data-colour="${n}"] { background: var(--el-role-avatar-${n}); }`);
    }
    expect(css).toContain(`${where} { color: var(--el-role-avatar-text); background: var(--el-role-avatar-0); }`);
    // The inner ring, over a photo too.
    expect(css).toMatch(/:is\(\.el-shell--nav, \.el-account-head\) \.el-avatar::after \{[^}]*box-shadow: inset 0 0 0 var\(--el-desktop-avatar-ring\) var\(--el-role-avatar-ring\)/);
    // Classic (the sidebar shell, the old views): as it was.
    expect(css).toMatch(/\n\.el-avatar \{[^}]*background: var\(--el-role-bg-subtle\);[^}]*color: var\(--el-role-text-primary\)/);
    expect(css).toContain(".el-sidebar .el-avatar { background: var(--el-role-border-default); }");
    // Nothing coloured outside those two.
    expect(css.match(/[^\n]*\.el-avatar\[data-colour[^\n]*/g)!.every((line) => line.startsWith(where))).toBe(true);
  });

  it("no name (D-251): the person icon on the colour, drawn or written, at about half the circle", () => {
    const { container, rerender } = render(<Avatar initials="" seed="someone" />);
    const circle = () => container.querySelector(".el-avatar")!;
    expect(circle()).toHaveAttribute("data-person");
    expect(circle().querySelector(".el-icon svg")).not.toBeNull();
    expect(circle().textContent).toBe("");
    expect(circle().getAttribute("data-colour")).toMatch(/^[0-7]$/);
    // The rail's drawn initials: the icon, never an empty drawing.
    rerender(<Avatar initials="" size="rail" drawn />);
    expect(circle()).not.toHaveAttribute("data-initials");
    expect(circle().querySelector(".el-icon svg")).not.toBeNull();
    // A photo still wins; initials, no icon.
    rerender(<Avatar initials="" photo="data:image/png;base64,AA==" />);
    expect(circle().querySelector("img")).not.toBeNull();
    expect(circle()).not.toHaveAttribute("data-person");
    rerender(<Avatar initials="SH" />);
    expect(circle().querySelector(".el-icon")).toBeNull();
    expect(css).toContain(".el-avatar[data-person] > .el-icon { inline-size: 55%; block-size: 55%; }");
  });

  it("a photo fills the circle; one that fails to load shows the initials, never a broken image", () => {
    const { container } = render(<Avatar initials="SH" photo="data:image/png;base64,AAAA" color={1} />);
    const img = container.querySelector(".el-avatar img")!;
    expect(img).toBeInTheDocument();
    expect(img.getAttribute("alt")).toBe("");
    expect(container.querySelector(".el-avatar")!.textContent).toBe("");
    fireEvent.error(img);
    expect(container.querySelector(".el-avatar img")).toBeNull();
    expect(container.querySelector(".el-avatar")!.textContent).toBe("SH");
  });

  it("a photo that failed is not asked for again while the app runs, also from a new signed address; a new photo is", () => {
    const first = render(<Avatar initials="SH" photo="https://echoledger.test/api/avatars/7/3?expires=1&signature=a" />);
    fireEvent.error(first.container.querySelector(".el-avatar img")!);
    first.unmount();
    // The account menu opens again, with the account read again (a new signature): the initials at once, no request.
    const again = render(<Avatar initials="SH" photo="https://echoledger.test/api/avatars/7/3?expires=2&signature=b" />);
    expect(again.container.querySelector(".el-avatar img")).toBeNull();
    expect(again.container.querySelector(".el-avatar")!.textContent).toBe("SH");
    again.unmount();
    const changed = render(<Avatar initials="SH" photo="https://echoledger.test/api/avatars/7/4?expires=2&signature=c" />);
    expect(changed.container.querySelector(".el-avatar img")).toBeInTheDocument();
    forgetBrokenPhotos();
  });

  it("comes in the plan's sizes: rail 28, lists 32, the account menu 40, the profile 96", () => {
    for (const size of ["rail", "list", "menu", "profile"] as const) {
      const { container, unmount } = render(<Avatar initials="SH" size={size} />);
      expect(container.querySelector(".el-avatar")).toHaveClass(`el-avatar--${size}`);
      unmount();
    }
    expect(css).toContain(".el-avatar--rail { inline-size: var(--el-desktop-avatar-rail); block-size: var(--el-desktop-avatar-rail);");
    expect(css).toContain(".el-avatar--menu { inline-size: var(--el-desktop-avatar-menu); block-size: var(--el-desktop-avatar-menu);");
    expect(css).toContain(".el-avatar--profile { inline-size: var(--el-desktop-avatar-profile); block-size: var(--el-desktop-avatar-profile);");
  });

  it("is hidden from assistive tools: the name is said by what holds it", () => {
    const { container } = render(<Avatar initials="SH" />);
    expect(container.querySelector(".el-avatar")).toHaveAttribute("aria-hidden", "true");
  });
});
