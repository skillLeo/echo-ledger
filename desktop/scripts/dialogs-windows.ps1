# The windows of a setup or an uninstaller: read, and their marked button pressed, as a person does it. For
# uninstall-trial-windows.ps1 and setup-watch-windows.ps1, on GitHub's runners only. To be read into another script:
#   . "$PSScriptRoot/dialogs-windows.ps1"
Add-Type -TypeDefinition @'
using System;
using System.Collections.Generic;
using System.Runtime.InteropServices;
using System.Text;

public static class EchoLedgerDialogs {
  delegate bool Each(IntPtr window, IntPtr data);
  [DllImport("user32.dll")] static extern bool EnumWindows(Each each, IntPtr data);
  [DllImport("user32.dll")] static extern bool EnumChildWindows(IntPtr parent, Each each, IntPtr data);
  [DllImport("user32.dll")] static extern uint GetWindowThreadProcessId(IntPtr window, out uint process);
  [DllImport("user32.dll")] static extern bool IsWindowVisible(IntPtr window);
  [DllImport("user32.dll")] static extern bool IsWindowEnabled(IntPtr window);
  [DllImport("user32.dll")] static extern int GetDlgCtrlID(IntPtr window);
  [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern int GetClassNameW(IntPtr window, StringBuilder name, int room);
  [DllImport("user32.dll", CharSet = CharSet.Unicode)]
  static extern IntPtr SendMessageTimeoutW(IntPtr window, uint message, IntPtr room, StringBuilder text, uint flags, uint wait, out IntPtr answer);
  [DllImport("user32.dll")] static extern bool PostMessageW(IntPtr window, uint message, IntPtr first, IntPtr second);

  static string Class(IntPtr window) {
    var name = new StringBuilder(64);
    GetClassNameW(window, name, name.Capacity);
    return name.ToString();
  }

  // WM_GETTEXT, given up after a second when the program does not answer.
  static string Text(IntPtr window) {
    var text = new StringBuilder(1024);
    IntPtr answer;
    SendMessageTimeoutW(window, 0x000D, (IntPtr)text.Capacity, text, 2, 1000, out answer);
    return text.ToString().Replace("\r", "").Replace("\n", " ").Trim();
  }

  // The dialogs that these processes show now. A window that is switched off waits for its own message box: left out.
  public static IntPtr[] Of(int[] processes) {
    var found = new List<IntPtr>();
    EnumWindows((window, data) => {
      uint process;
      GetWindowThreadProcessId(window, out process);
      if (Array.IndexOf(processes, (int)process) >= 0 && IsWindowVisible(window) && IsWindowEnabled(window) && Class(window) == "#32770") found.Add(window);
      return true;
    }, IntPtr.Zero);
    return found.ToArray();
  }

  static List<IntPtr> Inside(IntPtr dialog) {
    var found = new List<IntPtr>();
    EnumChildWindows(dialog, (window, data) => { if (IsWindowVisible(window)) found.Add(window); return true; }, IntPtr.Zero);
    return found;
  }

  public static string Read(IntPtr dialog) {
    var words = new List<string> { "[" + Text(dialog) + "]" };
    foreach (IntPtr window in Inside(dialog)) {
      string kind = Class(window), text = Text(window);
      if (text != "" && (kind == "Static" || kind == "Button" || kind.StartsWith("RichEdit"))) words.Add(kind == "Button" ? "<" + text + ">" : text);
    }
    return string.Join(" / ", words);
  }

  // Takes the tick out of the box with these words (BM_SETCHECK), when the dialog shows it.
  public static void Untick(IntPtr dialog, string words) {
    IntPtr answer;
    foreach (IntPtr box in Inside(dialog).FindAll(window => Class(window) == "Button" && Text(window).Replace("&", "") == words)) {
      SendMessageTimeoutW(box, 0x00F1, IntPtr.Zero, null, 2, 1000, out answer);
    }
  }

  // Next, Install, OK and Finish are number 1; a message box with OK alone has number 2 and nothing else to press, and a page
  // that was given up has only Cancel (2) left. The dialog is told that the button was pressed (WM_COMMAND), as the button
  // itself tells it: a button that is sent BM_CLICK takes no second one while its first still runs, and the last page of a
  // setup is shown from inside the press on the page before it.
  public static string Press(IntPtr dialog) {
    var buttons = Inside(dialog).FindAll(window => Class(window) == "Button" && IsWindowEnabled(window));
    IntPtr button = buttons.Find(window => GetDlgCtrlID(window) == 1);
    if (button == IntPtr.Zero && (Read(dialog).Contains("Aborted") || (buttons.Count == 1 && Inside(dialog).Count <= 3))) {
      button = buttons.Find(window => GetDlgCtrlID(window) == 2);
    }
    if (button == IntPtr.Zero) return "";
    string name = Text(button);
    PostMessageW(dialog, 0x0111, (IntPtr)GetDlgCtrlID(button), button);
    return name == "" ? "a button" : name;
  }
}
'@
