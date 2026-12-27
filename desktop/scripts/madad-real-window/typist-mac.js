// osascript -l JavaScript typist-mac.js <file for the times> <file that ends it>
// Types numbers into the program in front, as fast as the system takes them, until the second file is there. Then it saves
// that program's document. The caller has opened a text file in TextEdit before.
ObjC.import("Foundation");

function run([times, stop]) {
  const given = (name) => ObjC.unwrap($.NSProcessInfo.processInfo.environment.objectForKey(name));
  if (given("GITHUB_ACTIONS") !== "true" || given("RUNNER_ENVIRONMENT") !== "github-hosted") throw new Error("This types into whatever is in front: it runs on a machine of GitHub's only.");
  const keys = Application("System Events");
  const files = $.NSFileManager.defaultManager;
  const at = [];
  while (!files.fileExistsAtPath(stop)) {
    keys.keystroke(`${10000 + at.length} `);
    at.push(Date.now());
    // A line now and then: TextEdit draws one line of a thousand numbers slowly.
    if (at.length % 12 === 0) keys.keystroke("\r");
  }
  $(JSON.stringify(at)).writeToFileAtomicallyEncodingError(times, true, $.NSUTF8StringEncoding, null);
}
