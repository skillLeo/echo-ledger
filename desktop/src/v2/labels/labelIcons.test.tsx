// The shared label and project icons in this app (LABELS.md LB5/LB6, contract 2.0.0-ce "Icons and colours"):
// iconList.json is tokens/icons/labels.json as it is, every icon is drawn from it on the app's icon base, the drawings
// stay in that file, a directional icon mirrors in right to left and no other does, and projects take only their 30.
import { describe, expect, it } from "vitest";
import { render } from "@testing-library/react";
import { readdirSync, readFileSync, statSync } from "node:fs";
import { join, relative } from "node:path";
import { ICON_STROKE } from "../../components/Icons";
import { Icon } from "../components";
import list from "./iconList.json";
import { ICON_GROUPS, PROJECT_ICONS, drawnIcons, labelIcon, projectIcon } from "./labelIcons";

const src = join(__dirname, "../..");
type Drawing = { name: string; paths: string[]; fills?: string[]; directional?: boolean };
const drawings = list.groups.flatMap((g) => g.icons) as Drawing[];

describe("the shared icon list", () => {
  it("is tokens/icons/labels.json as it is (npm run build in tokens/ copies it)", () => {
    expect(readFileSync(join(__dirname, "iconList.json"), "utf8")).toBe(readFileSync(join(src, "../../tokens/icons/labels.json"), "utf8"));
  });

  it("draws every icon of the list on the app's icon base: the grid, the one stroke, round ends, the current colour", () => {
    expect(drawnIcons().map((i) => i.name)).toEqual(ICON_GROUPS.flatMap((g) => g.icons).map((i) => i.name));
    expect(drawings).toHaveLength(201);
    for (const icon of drawings) {
      const Glyph = labelIcon(icon.name)!;
      const svg = render(<Glyph />).container.querySelector("svg")!;
      expect(svg.getAttribute("viewBox"), icon.name).toBe("0 0 24 24");
      expect(svg.getAttribute("stroke-width")).toBe(String(ICON_STROKE));
      expect(svg.getAttribute("stroke-linecap")).toBe("round");
      expect(svg.getAttribute("stroke")).toBe("currentColor");
      expect(svg.getAttribute("aria-hidden")).toBe("true");
      const parts = [...svg.children];
      expect(parts.map((p) => p.tagName.toLowerCase()), icon.name).toEqual([...icon.paths, ...(icon.fills ?? [])].map(() => "path"));
      expect(parts.map((p) => p.getAttribute("d"))).toEqual([...icon.paths, ...(icon.fills ?? [])]);
      // Its dots are filled shapes in the current colour, never another stroke.
      expect(parts.slice(icon.paths.length).every((p) => p.getAttribute("fill") === "currentColor" && p.getAttribute("stroke") === "none")).toBe(true);
    }
    expect(labelIcon("not-in-the-list")).toBeNull();
    expect(labelIcon(null)).toBeNull();
  });

  it("keeps the drawings in that file: no source carries one, and none is put in as markup", () => {
    const files = (dir: string): string[] => readdirSync(dir).flatMap((f) => (statSync(join(dir, f)).isDirectory() ? files(join(dir, f)) : [join(dir, f)]));
    // Long enough that only a copy would match (short strokes like "M12 8v4" are shared by any icon set).
    const long = drawings.flatMap((i) => i.paths).filter((d) => d.length >= 40);
    const offenders: string[] = [];
    for (const file of files(src)) {
      const name = relative(src, file).split("\\").join("/");
      if (!/\.(tsx?|jsx?|css|json)$/.test(name) || name === "v2/labels/iconList.json" || name.startsWith("test/")) continue;
      const text = readFileSync(file, "utf8");
      if (long.some((d) => text.includes(d))) offenders.push(name);
      if (/\.(tsx?|jsx?)$/.test(name) && !/\.test\.tsx?$/.test(name) && /dangerouslySetInnerHTML|\.innerHTML\s*=/.test(text) && /iconList|labelIcon|SharedListIcon/.test(text)) offenders.push(`${name}: markup`);
    }
    expect(offenders).toEqual([]);
  });

  it("mirrors a directional icon in right to left (an arrow, a chat bubble, a question mark) and no other", () => {
    const mirrored = (name: string) => render(<Icon icon={labelIcon(name)!} />).container.querySelector(".el-icon")!.classList.contains("el-icon--directional");
    for (const icon of drawings) expect(mirrored(icon.name), icon.name).toBe(icon.directional === true);
    expect(mirrored("send")).toBe(true);
    expect(mirrored("clock-hour-4")).toBe(false);
    const css = readFileSync(join(src, "v2/styles/v2.css"), "utf8");
    expect(css).toContain('[dir="rtl"] .el-icon--directional > svg { transform: scaleX(-1); }');
  });

  it("gives projects only their 30, as the core checks them", () => {
    const core = readFileSync(join(src, "../src-tauri/src/commands.rs"), "utf8").match(/PROJECT_ICONS: \[&str; 30\] = \[([\s\S]*?)\];/)![1];
    expect([...core.matchAll(/"([a-z0-9-]+)"/g)].map((m) => m[1])).toEqual([...PROJECT_ICONS]);
    for (const name of PROJECT_ICONS) expect(projectIcon(name), name).toBe(labelIcon(name));
    // A label's icon that isn't one of the 30 draws the project's initials.
    expect(projectIcon("flame")).toBeNull();
    expect(projectIcon(null)).toBeNull();
  });
});
