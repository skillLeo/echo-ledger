// Settings read as the system's own: a stray drag over a page selects none of its labels, values or notes ("Recording
// consent", "Acknowledged" and "Export my data" turned blue); what can be typed in stays selectable.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { describe, expect, it } from "vitest";

const here = dirname(fileURLToPath(import.meta.url));
const css = readFileSync(join(here, "..", "..", "styles", "v2.css"), "utf8");

describe("Settings pages select no words on a drag", () => {
  it("every Settings page (a group's, a sub-page, the home, Setup & health) is not selectable, in WebKit too", () => {
    expect(css).toContain('\n:is(.el-settings-v2, [data-v2="settings"], [data-v2="setup-health"]) { -webkit-user-select: none; user-select: none; }');
  });

  it("its fields keep their selection", () => {
    expect(css).toContain('\n:is(.el-settings-v2, [data-v2="settings"], [data-v2="setup-health"]) :is(input, textarea, [contenteditable="true"]) { -webkit-user-select: text; user-select: text; }');
  });
});
