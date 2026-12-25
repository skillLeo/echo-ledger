// osascript -l JavaScript windows-mac.js <process id>: the windows of that program that are on the screen, as the system lists them.
ObjC.import("CoreGraphics");
ObjC.import("Foundation");

function run([pid]) {
  const all = ObjC.deepUnwrap(ObjC.castRefToObject($.CGWindowListCopyWindowInfo($.kCGWindowListOptionOnScreenOnly, 0)));
  return JSON.stringify(all.filter((w) => w.kCGWindowOwnerPID === Number(pid)).map((w) => ({
    x: w.kCGWindowBounds.X, y: w.kCGWindowBounds.Y, width: w.kCGWindowBounds.Width, height: w.kCGWindowBounds.Height, onTop: w.kCGWindowLayer > 0
  })));
}
