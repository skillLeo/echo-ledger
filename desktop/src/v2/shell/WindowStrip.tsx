// The window's buttons on the screens drawn before the app's own shell (Starting…, sign-in, the setup wizard, the lock
// screen) while the page draws Windows' title row (UX-20, <html data-titlebar="win">). Windows' own title bar is gone
// then, so without this strip those screens could not be moved, minimised or closed with the pointer. The strip drags
// the window (its own empty space only); its buttons are Windows' three, as in the shell's title row.
import { useWinTitlebar } from "../../lib/titlebar";
import { WindowButtons } from "./WindowButtons";

export function WindowStrip() {
  const on = useWinTitlebar();
  if (!on) return null;
  return (
    <div className="el-window-strip" data-tauri-drag-region="" data-testid="window-strip">
      <WindowButtons />
    </div>
  );
}
