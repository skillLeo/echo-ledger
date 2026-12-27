// osascript -l JavaScript pick-mac.js <process id> <name>: says in that program's call window who the call is with, as a person
// does: "Pick a person or project", then the name in the list. It says "picked", or what was not there. The names are the made-up
// ones of docs/api-samples.
function run([pid, name]) {
  const env = (key) => $.NSProcessInfo.processInfo.environment.objectForKey(key).js;
  if (env("GITHUB_ACTIONS") !== "true" || env("RUNNER_ENVIRONMENT") !== "github-hosted") throw new Error("This presses buttons of the app: it runs on a machine of GitHub's only.");
  const system = Application("System Events");
  const program = system.processes.whose({ unixId: Number(pid) })[0];
  const says = (one, text) => ["title", "description", "name", "value"].some((what) => { try { return String(one[what]()).includes(text); } catch { return false; } });
  const find = (of, text, deep) => {
    let inside = [];
    try { inside = of.uiElements(); } catch { /* It went away meanwhile. */ }
    for (const one of inside) {
      const deeper = deep > 0 ? find(one, text, deep - 1) : null;
      if (deeper) return deeper;
      if (says(one, text)) return one;
    }
    return null;
  };
  const inAnyWindow = (text) => {
    for (const window of program.windows()) {
      const one = find(window, text, 24);
      if (one) return one;
    }
    return null;
  };
  // The words of a button lie inside it: whoever around them can be pressed is pressed, else the place on the screen is clicked.
  const press = (one) => {
    for (let at = one, up = 0; at && up < 4; up += 1) {
      try {
        const action = at.actions.byName("AXPress");
        if (action.exists()) { action.perform(); return; }
        at = at.attributes.byName("AXParent").value();
      } catch { break; }
    }
    const [x, y] = one.position();
    const [wide, high] = one.size();
    system.click({ at: [Math.round(x + wide / 2), Math.round(y + high / 2)] });
  };
  const wait = (text, seconds) => {
    for (let i = 0; i < seconds * 2; i += 1) {
      const one = inAnyWindow(text);
      if (one) return one;
      delay(0.5);
    }
    return null;
  };
  const button = wait("Pick a person or project", 5);
  if (!button) return "no button";
  press(button);
  const person = wait(name, 8);
  if (!person) return "not in the list";
  press(person);
  // The list closes once the app has the choice.
  for (let i = 0; i < 16; i += 1) {
    if (!inAnyWindow("Search a person or project") && inAnyWindow(name)) return "picked";
    delay(0.5);
  }
  return "the list stayed open";
}
