// osascript -l JavaScript say-yes-mac.js <process id>: presses "Everybody said yes" in that program's call window, as a person
// does, and says "pressed" or "not there". Nobody is on this call: it is a sound file that plays on a machine of GitHub's.
function run([pid]) {
  const env = (name) => $.NSProcessInfo.processInfo.environment.objectForKey(name).js;
  if (env("GITHUB_ACTIONS") !== "true" || env("RUNNER_ENVIRONMENT") !== "github-hosted") throw new Error("This presses a button of the app: it runs on a machine of GitHub's only.");
  const program = Application("System Events").processes.whose({ unixId: Number(pid) })[0];
  const says = (one) => ["title", "description", "name"].some((what) => { try { return String(one[what]()).endsWith("Everybody said yes"); } catch { return false; } });
  const find = (of, deep) => {
    let inside = [];
    try { inside = of.uiElements(); } catch { /* It went away meanwhile. */ }
    for (const one of inside) {
      let role = "";
      try { role = one.role(); } catch { continue; }
      if (role === "AXButton" && says(one)) return one;
      const deeper = deep > 0 && role !== "AXButton" ? find(one, deep - 1) : null;
      if (deeper) return deeper;
    }
    return null;
  };
  for (const window of program.windows()) {
    const button = find(window, 24);
    if (button) { button.actions.byName("AXPress").perform(); return "pressed"; }
  }
  return "not there";
}
