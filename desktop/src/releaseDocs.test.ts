// The release steps download the CI builds that get the updater signature: only this repository's own green run at the
// tag's commit may be the one (never a pull request's run), as the workflows that install a build do (CI-OWN-RUNS).
import { describe, expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { resolve } from "node:path";

const DOCS = ["desktop/RELEASE.md", "docs/runbooks/LAUNCH_DAY.md", "mobile/RELEASE.md", "docs/DEVICE_BATCHES.md"];
const read = (path: string) => readFileSync(resolve(__dirname, "../..", path), "utf8");
// This repository's run (GH_REPO), of the tag itself (another branch can sit at the same commit), pushed or started by hand.
const OWN_RUN = `select(.head_repository.full_name == env.GH_REPO and .head_branch == env.TAG and (.event == "push" or .event == "workflow_dispatch"))`;

describe("the release steps take only the tag's own build (CI-OWN-RUNS)", () => {
  it("no release document looks a run up by its branch name alone", () => {
    for (const path of DOCS) {
      expect(read(path), path).not.toMatch(/gh run list[^\n]*--branch/);
      // The Actions page: a branch's runs include pull requests' unless the filter asks for pushes.
      for (const [line] of read(path).matchAll(/^.*Actions →.*$/gm)) if (/Artifacts/.test(line)) expect(line, path).toMatch(/event:push/);
    }
  });

  it.each(["desktop/RELEASE.md", "mobile/RELEASE.md"])("every download of a run in %s comes after a lookup of this repository's run of the tag at its commit", (path) => {
    const doc = read(path);
    const downloads = [...doc.matchAll(/gh run download/g)].map((m) => m.index ?? 0);
    expect(downloads.length).toBeGreaterThan(0);
    for (const at of downloads) {
      const before = doc.slice(0, at);
      const lookup = before.lastIndexOf("-f head_sha=");
      expect(lookup, `download at ${at}`).toBeGreaterThan(0);
      const block = before.slice(lookup);
      expect(block).toContain(OWN_RUN);
      expect(block).toContain("-f status=success");
      const exported = before.slice(before.lastIndexOf("```bash"));
      expect(exported).toMatch(/export GH_REPO=skillLeo\/echo-ledger TAG=/);
      // Nothing but this lookup's commands between it and the download (the same code block).
      expect(block).not.toContain("```\n");
    }
  });

  it("the Store package carries the three identity values Partner Center gives, each from a repository variable", () => {
    const workflow = read(".github/workflows/desktop-windows.yml");
    for (const name of ["MSIX_IDENTITY_NAME", "MSIX_PUBLISHER", "MSIX_PUBLISHER_DISPLAY_NAME"]) {
      expect(workflow).toContain(`\${{ vars.${name} }}`);
      expect(read("docs/store/microsoft-store.md")).toContain(`repository variable \`${name}\``);
    }
    expect(workflow).toMatch(/-Out "msix\/store\/EchoLedger-\$env:ARCH\.msix" -IdentityName \$env:STORE_IDENTITY_NAME -Publisher \$env:STORE_PUBLISHER @display/);
  });

  it("the Windows installer is signed only when it is a file of the tag's GitHub Release", () => {
    const doc = read("desktop/RELEASE.md");
    const sign = doc.indexOf('tauri signer sign --app-version "$v" "$setup"');
    expect(sign).toBeGreaterThan(0);
    const block = doc.slice(doc.lastIndexOf("```bash", sign), sign);
    expect(block).toContain(`sum=$(shasum -a 256 "$setup" | cut -d' ' -f1)`);
    expect(block).toMatch(/if gh release view "\$TAG" --json assets --jq '\.assets\[\]\.digest' \| grep -qx "sha256:\$sum"; then\s*$/m);
  });

  it("the phone build is published with the version and code read from the signed APK, never typed", () => {
    const doc = read("mobile/RELEASE.md");
    const publish = doc.indexOf("php artisan echoledger:publish-release app-full-release.apk");
    expect(publish).toBeGreaterThan(0);
    expect(doc.slice(publish, doc.indexOf("\n", publish))).toContain('--platform=android --app-version="$v" --code="$code"');
    const block = doc.slice(doc.lastIndexOf("```bash", publish), publish);
    expect(block).toContain("badging=$(aapt2 dump badging app-full-release.apk | head -1)");
    expect(block).toMatch(/^if \[ "\$name" = "\$v" \]; then\s*$/m);
  });
});
