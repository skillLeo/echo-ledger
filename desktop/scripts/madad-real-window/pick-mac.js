// osascript -l JavaScript pick-mac.js <process id> <name>: says in that program's call window who the call is with, as a person
// does: the button "Pick a person or project", then the name in the list that opens. It says "picked", or what was not there. The
// names are the made-up ones of docs/api-samples, and they stand in the main window too: only the call window is looked at.
ObjC.import("CoreGraphics");
ObjC.import("Foundation");

function run([pid, name]) {
  const env = (key) => $.NSProcessInfo.processInfo.environment.objectForKey(key).js;
  if (env("GITHUB_ACTIONS") !== "true" || env("RUNNER_ENVIRONMENT") !== "github-hosted") throw new Error("This presses buttons of the app: it runs on a machine of GitHub's only.");
  const system = Application("System Events");
  const program = system.processes.whose({ unixId: Number(pid) })[0];
  const role = (one) => { try { return String(one.role()); } catch { return ""; } };
  const says = (one) => ["title", "description", "name", "value"].map((what) => { try { return String(one[what]() ?? "").trim(); } catch { return ""; } });
  const isButton = (text) => (one) => role(one) === "AXButton" && says(one).some((words) => words.endsWith(text));
  const isSearch = (one) => /^AX(TextField|SearchField|ComboBox)$/.test(role(one)) && says(one).includes("Search a person or project");
  const isName = (one) => role(one) !== "AXButton" && says(one).includes(name);
  // The deepest one: whatever is around a name has other words too.
  const find = (of, is, deep = 24) => {
    let inside = [];
    try { inside = of.uiElements(); } catch { /* It went away meanwhile. */ }
    for (const one of inside) {
      const found = (deep > 0 ? find(one, is, deep - 1) : null) ?? (is(one) ? one : null);
      if (found) return found;
    }
    return null;
  };
  const until = (look, seconds) => {
    for (const end = Date.now() + seconds * 1000; ;) {
      const found = look();
      if (found || Date.now() > end) return found;
      delay(0.3);
    }
  };
  const click = (one) => {
    const [[x, y], [wide, high]] = [one.position(), one.size()];
    const at = { x: Math.round(x + wide / 2), y: Math.round(y + high / 2) };
    for (const what of [$.kCGEventMouseMoved, $.kCGEventLeftMouseDown, $.kCGEventLeftMouseUp]) {
      $.CGEventPost($.kCGHIDEventTap, $.CGEventCreateMouseEvent(null, what, at, $.kCGMouseButtonLeft));
      delay(0.1);
    }
  };

  // The call window is the one that asks whether everybody said yes.
  const callWindow = until(() => program.windows().find((window) => find(window, isButton("Everybody said yes"))) ?? null, 10);
  if (!callWindow) return "there is no call window that asks for the yes";
  const button = until(() => find(callWindow, isButton("Pick a person or project")), 5);
  if (!button) return "the button is not there";
  button.actions.byName("AXPress").perform();
  if (!until(() => find(callWindow, isSearch), 8)) return "the list did not open";
  const person = until(() => find(callWindow, isName), 10);
  if (!person) return "the name is not in the list";
  click(person);
  if (!until(() => !find(callWindow, isSearch), 6)) {
    // A person can also type the name, and Return takes the first one of the list.
    system.keystroke(name);
    delay(0.5);
    system.keyCode(36);
    if (!until(() => !find(callWindow, isSearch), 6)) return "the list stayed open";
  }
  // The window names who the call is with now.
  return until(() => find(callWindow, (one) => says(one).some((words) => words.includes(name))), 5) ? "picked" : "the list closed, and the window names nobody";
}
