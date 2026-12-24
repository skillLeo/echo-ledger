// The release steps download the CI builds that get the updater signature: only this repository's own green run at the
// tag's commit may be the one (never a pull request's run), as the workflows that install a build do (CI-OWN-RUNS).
import { describe, expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { resolve } from "node:path";

const DOCS = ["desktop/RELEASE.md", "docs/runbooks/LAUNCH_DAY.md", "mobile/RELEASE.md"];
const read = (path: string) => readFileSync(resolve(__dirname, "../..", path), "utf8");
const OWN_RUN = `select(.head_repository.full_name == .repository.full_name and (.event == "push" or .event == "workflow_dispatch"))`;

describe("the release steps take only the tag's own build (CI-OWN-RUNS)", () => {
  it("no release document looks a run up by its branch name", () => {
    for (const path of DOCS) expect(read(path), path).not.toMatch(/gh run list[^\n]*--branch/);
  });

  it("every download of a run in desktop/RELEASE.md comes after a lookup of this repository's run at the tag's commit", () => {
    const doc = read("desktop/RELEASE.md");
    const downloads = [...doc.matchAll(/gh run download/g)].map((m) => m.index ?? 0);
    expect(downloads.length).toBeGreaterThan(0);
    for (const at of downloads) {
      const before = doc.slice(0, at);
      const lookup = before.lastIndexOf("-f head_sha=");
      expect(lookup, `download at ${at}`).toBeGreaterThan(0);
      const block = before.slice(lookup);
      expect(block).toContain(OWN_RUN);
      expect(block).toContain("-f status=success");
      // Nothing but this lookup's commands between it and the download (the same code block).
      expect(block).not.toContain("```\n");
    }
  });
});
