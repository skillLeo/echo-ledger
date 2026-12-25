// The looking part of tray-look.ps1 (branch ci/tray-2022 only, never merged): reads the notification area from outside.
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Runtime.InteropServices;
using System.Text;
using System.Threading;

[StructLayout(LayoutKind.Sequential)]
public struct TrayRect {
    public int Left, Top, Right, Bottom;
    public override string ToString() { return "(" + Left + ", " + Top + ") " + (Right - Left) + "x" + (Bottom - Top); }
}

/// What one look saw.
public sealed class TraySeen {
    public long Window;
    public string Owner = "", Place = "-", Where = "-", Arrow = "", Tray = "", Overflow = "", Open = "";
    /// Everything that tells whether something changed since the last look.
    public string Change { get { return "place: " + Place + "; listed: " + Where + "; small arrow: " + Arrow + "; hidden part: " + Open; } }
}

/// What Windows answers for one of the app's icons, by its number.
public sealed class TrayAnswer {
    public uint Id; public int Answer; public TrayRect Rect;
    public bool Shown { get { return Answer == 0; } }
    public bool Empty { get { return Rect.Right <= Rect.Left || Rect.Bottom <= Rect.Top; } }
    public override string ToString() { return "id " + Id + " " + (Answer == 0 ? "S_OK" : Answer == 1 ? "S_FALSE" : "HRESULT") + " 0x" + Answer.ToString("X8") + " " + Rect; }
}

public static class TrayLook {
    [StructLayout(LayoutKind.Sequential)]
    struct NOTIFYICONIDENTIFIER { public uint cbSize; public IntPtr hWnd; public uint uID; public Guid guidItem; }

    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
    internal struct NOTIFYICONDATA {
        public uint cbSize; public IntPtr hWnd; public uint uID; public uint uFlags; public uint uCallbackMessage; public IntPtr hIcon;
        [MarshalAs(UnmanagedType.ByValTStr, SizeConst = 128)] public string szTip;
        public uint dwState; public uint dwStateMask;
        [MarshalAs(UnmanagedType.ByValTStr, SizeConst = 256)] public string szInfo;
        public uint uVersion;
        [MarshalAs(UnmanagedType.ByValTStr, SizeConst = 64)] public string szInfoTitle;
        public uint dwInfoFlags; public Guid guidItem; public IntPtr hBalloonIcon;
    }

    [StructLayout(LayoutKind.Sequential)]
    struct MOUSEINPUT { public int dx, dy; public uint mouseData, dwFlags, time; public IntPtr dwExtraInfo; }
    [StructLayout(LayoutKind.Sequential)]
    struct INPUT { public uint type; public MOUSEINPUT mi; }

    delegate bool EnumProc(IntPtr hwnd, IntPtr lParam);
    [DllImport("shell32.dll")] static extern int Shell_NotifyIconGetRect(ref NOTIFYICONIDENTIFIER identifier, out TrayRect rect);
    [DllImport("shell32.dll", CharSet = CharSet.Unicode, SetLastError = true)] internal static extern bool Shell_NotifyIconW(uint message, ref NOTIFYICONDATA data);
    [DllImport("kernel32.dll")] internal static extern void SetLastError(uint error);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern IntPtr FindWindowExW(IntPtr parent, IntPtr after, string className, string name);
    [DllImport("user32.dll")] static extern uint GetWindowThreadProcessId(IntPtr hwnd, out uint process);
    [DllImport("user32.dll")] static extern bool EnumChildWindows(IntPtr parent, EnumProc each, IntPtr lParam);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern int GetClassNameW(IntPtr hwnd, StringBuilder text, int size);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern int InternalGetWindowText(IntPtr hwnd, StringBuilder text, int size);
    [DllImport("user32.dll")] static extern bool IsWindowVisible(IntPtr hwnd);
    [DllImport("user32.dll")] static extern bool IsWindow(IntPtr hwnd);
    [DllImport("user32.dll")] static extern bool IsHungAppWindow(IntPtr hwnd);
    [DllImport("user32.dll")] static extern bool GetWindowRect(IntPtr hwnd, out TrayRect rect);
    [DllImport("user32.dll")] static extern int MapWindowPoints(IntPtr from, IntPtr to, ref TrayRect rect, uint points);
    [DllImport("user32.dll", SetLastError = true)] static extern IntPtr SendMessageTimeoutW(IntPtr hwnd, uint message, IntPtr wParam, IntPtr lParam, uint flags, uint timeout, out IntPtr result);
    [DllImport("user32.dll")] static extern bool SetCursorPos(int x, int y);
    [DllImport("user32.dll", SetLastError = true)] static extern uint SendInput(uint count, INPUT[] inputs, int size);
    [DllImport("user32.dll")] static extern void keybd_event(byte key, byte scan, uint flags, UIntPtr extra);
    [DllImport("kernel32.dll", SetLastError = true)] static extern IntPtr OpenProcess(uint access, bool inherit, uint process);
    [DllImport("kernel32.dll", SetLastError = true)] static extern IntPtr VirtualAllocEx(IntPtr process, IntPtr address, UIntPtr size, uint type, uint protect);
    [DllImport("kernel32.dll")] static extern bool VirtualFreeEx(IntPtr process, IntPtr address, UIntPtr size, uint type);
    [DllImport("kernel32.dll", SetLastError = true)] static extern bool ReadProcessMemory(IntPtr process, IntPtr address, byte[] buffer, UIntPtr size, out UIntPtr read);
    [DllImport("kernel32.dll")] static extern bool CloseHandle(IntPtr handle);

    const uint TB_GETBUTTON = 0x417, TB_BUTTONCOUNT = 0x418, TB_GETITEMRECT = 0x41D, TB_GETBUTTONTEXTW = 0x44B;

    sealed class Icon { public string Name = "", Owner = ""; public long Window; public uint Id; public bool Hidden; public TrayRect Rect; public bool HasRect; }

    static string ClassOf(IntPtr hwnd) { var text = new StringBuilder(256); GetClassNameW(hwnd, text, 256); return text.ToString(); }
    static string TextOf(IntPtr hwnd) { var text = new StringBuilder(256); InternalGetWindowText(hwnd, text, 256); return text.ToString(); }
    static string NameOf(uint process) {
        if (process == 0) return "no process";
        try { return Process.GetProcessById((int)process).ProcessName; } catch (Exception) { return "ended process " + process; }
    }
    static IntPtr Taskbar_() { return FindWindowExW(IntPtr.Zero, IntPtr.Zero, "Shell_TrayWnd", null); }
    static IntPtr Overflow_() { return FindWindowExW(IntPtr.Zero, IntPtr.Zero, "NotifyIconOverflowWindow", null); }
    static IntPtr Notify_() { var bar = Taskbar_(); return bar == IntPtr.Zero ? bar : FindWindowExW(bar, IntPtr.Zero, "TrayNotifyWnd", null); }

    static bool Send(IntPtr hwnd, uint message, IntPtr wParam, IntPtr lParam, out IntPtr answer) {
        return SendMessageTimeoutW(hwnd, message, wParam, lParam, 0x2 /* SMTO_ABORTIFHUNG */, 3000, out answer) != IntPtr.Zero;
    }

    /// Whether the taskbar answers, how fast, and whether Windows takes it for hung.
    public static string Taskbar() {
        IntPtr bar = Taskbar_(), answer;
        if (bar == IntPtr.Zero) return "no taskbar";
        var clock = Stopwatch.StartNew();
        bool answered = Send(bar, 0, IntPtr.Zero, IntPtr.Zero, out answer);
        uint process; GetWindowThreadProcessId(bar, out process);
        return (answered ? "taskbar answers in " + clock.ElapsedMilliseconds + " ms" : "taskbar gives no answer (error " + Marshal.GetLastWin32Error() + ")") + ", hung: " + IsHungAppWindow(bar) + ", process " + process;
    }

    static string Meaning(int answer) {
        switch (answer) { case 0: return "S_OK"; case 1: return "S_FALSE"; case unchecked((int)0x80004005): return "E_FAIL"; default: return "HRESULT"; }
    }

    /// Shell_NotifyIconGetRect for an icon of any window: its answer and the place.
    public static string Place(long window, uint id) {
        var identifier = new NOTIFYICONIDENTIFIER { cbSize = (uint)Marshal.SizeOf(typeof(NOTIFYICONIDENTIFIER)), hWnd = (IntPtr)window, uID = id };
        TrayRect rect;
        int answer = Shell_NotifyIconGetRect(ref identifier, out rect);
        return Meaning(answer) + " 0x" + answer.ToString("X8") + " " + rect;
    }

    /// Whether Windows has this icon: a change of nothing (NIM_MODIFY without flags), which it refuses for one it lacks.
    public static string Known(long window, uint id) {
        var data = new NOTIFYICONDATA { cbSize = (uint)Marshal.SizeOf(typeof(NOTIFYICONDATA)), hWnd = (IntPtr)window, uID = id };
        SetLastError(0);
        bool answer = Shell_NotifyIconW(1, ref data);
        return answer + " (last error " + Marshal.GetLastWin32Error() + ")";
    }

    static List<IntPtr> Toolbars(IntPtr root) {
        var found = new List<IntPtr>();
        if (root != IntPtr.Zero) EnumChildWindows(root, (hwnd, _) => { if (ClassOf(hwnd) == "ToolbarWindow32") found.Add(hwnd); return true; }, IntPtr.Zero);
        return found;
    }

    static byte[] Read(IntPtr process, IntPtr address, int size) {
        var buffer = new byte[size]; UIntPtr read;
        return ReadProcessMemory(process, address, buffer, (UIntPtr)(uint)size, out read) ? buffer : null;
    }

    /// The icons of one toolbar of the notification area, read out of Explorer: each button's data starts with the
    /// window the icon belongs to and the icon's number.
    static List<Icon> Icons(IntPtr toolbar, out string trouble) {
        var icons = new List<Icon>(); trouble = null;
        uint explorer; GetWindowThreadProcessId(toolbar, out explorer);
        IntPtr process = OpenProcess(0x0438, false, explorer);
        if (process == IntPtr.Zero) { trouble = "Explorer cannot be read, error " + Marshal.GetLastWin32Error(); return icons; }
        IntPtr remote = VirtualAllocEx(process, IntPtr.Zero, (UIntPtr)8192u, 0x3000, 0x04);
        try {
            if (remote == IntPtr.Zero) { trouble = "no memory in Explorer, error " + Marshal.GetLastWin32Error(); return icons; }
            IntPtr count, answer;
            if (!Send(toolbar, TB_BUTTONCOUNT, IntPtr.Zero, IntPtr.Zero, out count)) { trouble = "no answer"; return icons; }
            for (int i = 0; i < count.ToInt64(); i++) {
                if (!Send(toolbar, TB_GETBUTTON, (IntPtr)i, remote, out answer) || answer == IntPtr.Zero) continue;
                byte[] button = Read(process, remote, 32);
                if (button == null) continue;
                var icon = new Icon { Hidden = (button[8] & 0x08) != 0 };
                byte[] data = Read(process, (IntPtr)BitConverter.ToInt64(button, 16), 32);
                if (data != null) {
                    icon.Window = BitConverter.ToInt64(data, 0); icon.Id = BitConverter.ToUInt32(data, 8);
                    uint owner = 0;
                    if (IsWindow((IntPtr)icon.Window)) { GetWindowThreadProcessId((IntPtr)icon.Window, out owner); icon.Owner = NameOf(owner); }
                    else icon.Owner = "no window: " + BitConverter.ToString(data, 0, 16);
                }
                if (Send(toolbar, TB_GETITEMRECT, (IntPtr)i, remote, out answer) && answer != IntPtr.Zero) {
                    byte[] rect = Read(process, remote, 16);
                    if (rect != null) {
                        icon.Rect = new TrayRect { Left = BitConverter.ToInt32(rect, 0), Top = BitConverter.ToInt32(rect, 4), Right = BitConverter.ToInt32(rect, 8), Bottom = BitConverter.ToInt32(rect, 12) };
                        MapWindowPoints(toolbar, IntPtr.Zero, ref icon.Rect, 2); icon.HasRect = true;
                    }
                }
                IntPtr text = (IntPtr)(remote.ToInt64() + 64);
                if (Send(toolbar, TB_GETBUTTONTEXTW, (IntPtr)BitConverter.ToInt32(button, 4), IntPtr.Zero, out answer) && answer.ToInt64() > 0 && answer.ToInt64() < 2000
                    && Send(toolbar, TB_GETBUTTONTEXTW, (IntPtr)BitConverter.ToInt32(button, 4), text, out answer) && answer.ToInt64() > 0) {
                    byte[] name = Read(process, text, (int)answer.ToInt64() * 2);
                    if (name != null) icon.Name = Encoding.Unicode.GetString(name).Split('\n')[0].Trim();
                }
                icons.Add(icon);
            }
        } finally {
            if (remote != IntPtr.Zero) VirtualFreeEx(process, remote, UIntPtr.Zero, 0x8000);
            CloseHandle(process);
        }
        return icons;
    }

    static string Listed(List<Icon> icons, string trouble) {
        var words = new List<string>();
        foreach (var icon in icons) words.Add("\"" + (icon.Name.Length > 48 ? icon.Name.Substring(0, 48) : icon.Name) + "\" of " + icon.Owner + " id " + icon.Id + (icon.Hidden ? " (hidden)" : "") + (icon.HasRect ? " at " + icon.Rect : ""));
        return (trouble != null ? trouble + "; " : "") + icons.Count + (icons.Count == 1 ? " icon" : " icons") + (words.Count > 0 ? ": " + string.Join(", ", words) : "");
    }

    static bool Find(long window, uint id, out string where, out Icon icon, out string tray, out string overflow) {
        where = "in no list"; icon = null; tray = ""; overflow = "";
        IntPtr hidden = Overflow_();
        foreach (var part in new[] { Notify_(), hidden }) {
            foreach (var toolbar in Toolbars(part)) {
                string trouble; var icons = Icons(toolbar, out trouble);
                string line = "[" + TextOf(toolbar) + (IsWindowVisible(toolbar) ? "" : ", not shown") + "] " + Listed(icons, trouble);
                if (part == hidden) overflow += (overflow == "" ? "" : " | ") + line; else tray += (tray == "" ? "" : " | ") + line;
                foreach (var one in icons) {
                    if (one.Window != window || window == 0 || (id != 0 && one.Id != id)) continue;
                    icon = one;
                    where = (part == hidden ? "hidden part" : "visible tray") + " (" + TextOf(toolbar) + ")" + (one.Hidden ? ", button hidden" : "");
                }
            }
        }
        return icon != null;
    }

    /// Where Explorer lists the icon `id` of `window`.
    public static string Where(long window, uint id) {
        string where, tray, overflow; Icon icon;
        Find(window, id, out where, out icon, out tray, out overflow);
        return where + (icon != null && icon.HasRect ? " at " + icon.Rect : "");
    }

    static IntPtr Arrow() {
        IntPtr notify = Notify_();
        return notify == IntPtr.Zero ? notify : FindWindowExW(notify, IntPtr.Zero, "Button", null);
    }

    /// The tray window of the app `process`: the hidden window its icon belongs to.
    static IntPtr AppWindow(string process, out uint owner) {
        IntPtr window = IntPtr.Zero; owner = 0;
        while ((window = FindWindowExW(IntPtr.Zero, window, "tray_icon_app", null)) != IntPtr.Zero) {
            GetWindowThreadProcessId(window, out owner);
            if (string.Equals(NameOf(owner), process, StringComparison.OrdinalIgnoreCase)) return window;
        }
        return IntPtr.Zero;
    }

    public static TraySeen Look(string process) {
        var seen = new TraySeen(); uint owner; Icon icon; TrayRect rect;
        IntPtr window = AppWindow(process, out owner);
        seen.Window = window.ToInt64();
        Find(seen.Window, 0, out seen.Where, out icon, out seen.Tray, out seen.Overflow);
        if (window != IntPtr.Zero) {
            seen.Owner = NameOf(owner) + ", process " + owner + ", window 0x" + seen.Window.ToString("X");
            seen.Place = Place(seen.Window, icon != null ? icon.Id : 1);
            if (icon != null) seen.Where += ", id " + icon.Id + (icon.HasRect ? ", button at " + icon.Rect : "");
        } else { seen.Where = "-"; }
        IntPtr arrow = Arrow();
        seen.Arrow = arrow == IntPtr.Zero ? "none" : (IsWindowVisible(arrow) ? "shown" : "not shown") + (GetWindowRect(arrow, out rect) ? " at " + rect : "");
        IntPtr hidden = Overflow_();
        seen.Open = hidden == IntPtr.Zero ? "none" : IsWindowVisible(hidden) ? "open" + (GetWindowRect(hidden, out rect) ? " at " + rect : "") : "closed";
        return seen;
    }

    /// The windows of the notification area, with their places.
    public static List<string> Tree() {
        var lines = new List<string>();
        foreach (var root in new[] { Notify_(), Overflow_() }) {
            if (root == IntPtr.Zero) continue;
            TrayRect rect; GetWindowRect(root, out rect);
            lines.Add(ClassOf(root) + " \"" + TextOf(root) + "\" " + (IsWindowVisible(root) ? "shown" : "not shown") + " " + rect);
            EnumChildWindows(root, (hwnd, _) => {
                TrayRect at; GetWindowRect(hwnd, out at);
                lines.Add("  " + ClassOf(hwnd) + " \"" + TextOf(hwnd) + "\" " + (IsWindowVisible(hwnd) ? "shown" : "not shown") + " " + at);
                return true;
            }, IntPtr.Zero);
        }
        return lines;
    }

    /// The app's icons Windows has, asked for every number from 1 to 16 (a refused one is left out).
    public static List<TrayAnswer> Answers(string process) {
        uint owner; IntPtr window = AppWindow(process, out owner); var found = new List<TrayAnswer>();
        for (uint id = 1; id <= 16 && window != IntPtr.Zero; id++) {
            var identifier = new NOTIFYICONIDENTIFIER { cbSize = (uint)Marshal.SizeOf(typeof(NOTIFYICONIDENTIFIER)), hWnd = window, uID = id };
            TrayRect rect; int answer = Shell_NotifyIconGetRect(ref identifier, out rect);
            if (answer >= 0) found.Add(new TrayAnswer { Id = id, Answer = answer, Rect = rect });
        }
        return found;
    }
    public static TrayRect Rect(double left, double top, double width, double height) {
        return new TrayRect { Left = (int)left, Top = (int)top, Right = (int)(left + width), Bottom = (int)(top + height) };
    }
    public static string ClickAt(TrayRect rect, bool right) { return Click(rect, right); }

    [StructLayout(LayoutKind.Sequential)] struct POINT { public int X, Y; }
    [DllImport("user32.dll")] static extern IntPtr GetForegroundWindow();
    [DllImport("user32.dll")] static extern IntPtr WindowFromPoint(POINT point);
    [DllImport("user32.dll")] static extern IntPtr GetAncestor(IntPtr hwnd, uint flags);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] internal static extern uint RegisterWindowMessageW(string name);
    [DllImport("user32.dll")] static extern bool PostMessageW(IntPtr hwnd, uint message, IntPtr wParam, IntPtr lParam);
    static string Told(IntPtr hwnd) {
        if (hwnd == IntPtr.Zero) return "none";
        uint owner; GetWindowThreadProcessId(hwnd, out owner); TrayRect rect; GetWindowRect(hwnd, out rect);
        return NameOf(owner) + " \"" + TextOf(hwnd) + "\" (" + ClassOf(hwnd) + ") at " + rect;
    }
    /// The window in front, and the one a click at this place would go to.
    public static string Front(int x, int y) {
        return "in front: " + Told(GetForegroundWindow()) + "; under a click at (" + x + ", " + y + "): " + Told(GetAncestor(WindowFromPoint(new POINT { X = x, Y = y }), 2));
    }
    /// Tells the app's icon window alone that the taskbar was made: its crate then adds the icon once more, as a retry would.
    public static bool AddAgain(string process) {
        uint owner; IntPtr window = AppWindow(process, out owner);
        return window != IntPtr.Zero && PostMessageW(window, RegisterWindowMessageW("TaskbarCreated"), IntPtr.Zero, IntPtr.Zero);
    }

    static uint Mouse(uint flags) {
        var input = new[] { new INPUT { type = 0, mi = new MOUSEINPUT { dwFlags = flags } } };
        return SendInput(1, input, Marshal.SizeOf(typeof(INPUT)));
    }
    static string Click(TrayRect rect, bool right) {
        int x = (rect.Left + rect.Right) / 2, y = (rect.Top + rect.Bottom) / 2;
        bool moved = SetCursorPos(x, y); Thread.Sleep(250);
        uint sent = Mouse(right ? 0x8u : 0x2u); Thread.Sleep(60); sent += Mouse(right ? 0x10u : 0x4u);
        return (right ? "right" : "left") + " click at (" + x + ", " + y + "), moved " + moved + ", " + sent + " of 2 taken";
    }

    /// Opens (or closes) the hidden part as a person does.
    public static string ClickArrow() {
        IntPtr arrow = Arrow(); TrayRect rect;
        if (arrow == IntPtr.Zero || !GetWindowRect(arrow, out rect)) return "there is none";
        return (IsWindowVisible(arrow) ? "" : "it is not shown; ") + Click(rect, false);
    }

    /// Clicks on the icon where Explorer's list has it.
    public static string ClickIcon(long window, uint id, bool right) {
        string where, tray, overflow; Icon icon;
        if (!Find(window, 0, out where, out icon, out tray, out overflow)) return "in no list: nothing to click";
        if (!icon.HasRect) return where + ", without a place in its list";
        return where + ", " + Click(icon.Rect, right);
    }

    /// The menu the app has open now (a window of class #32768), if any.
    public static string Menu(string process) {
        IntPtr menu = IntPtr.Zero; var others = new List<string>();
        while ((menu = FindWindowExW(IntPtr.Zero, menu, "#32768", null)) != IntPtr.Zero) {
            if (!IsWindowVisible(menu)) continue;
            uint owner; GetWindowThreadProcessId(menu, out owner); TrayRect rect; GetWindowRect(menu, out rect);
            if (string.Equals(NameOf(owner), process, StringComparison.OrdinalIgnoreCase)) return "open at " + rect;
            others.Add(NameOf(owner) + " " + rect);
        }
        return "not open" + (others.Count > 0 ? " (open menus of others: " + string.Join(", ", others) + ")" : "");
    }

    [DllImport("kernel32.dll", SetLastError = true)] static extern IntPtr OpenThread(uint access, bool inherit, uint thread);
    [DllImport("kernel32.dll", SetLastError = true)] static extern bool QueryThreadCycleTime(IntPtr thread, out ulong cycles);

    /// The thread that owns the app's tray window: its main thread, which every wake-up here is about.
    public static uint MainThread(string process) {
        uint owner; IntPtr window = AppWindow(process, out owner);
        return window == IntPtr.Zero ? 0 : GetWindowThreadProcessId(window, out owner);
    }
    /// The processor cycles a thread has used so far.
    public static ulong Cycles(uint thread) {
        IntPtr handle = OpenThread(0x0800, false, thread); ulong cycles = 0;
        if (handle == IntPtr.Zero) return 0;
        QueryThreadCycleTime(handle, out cycles); CloseHandle(handle);
        return cycles;
    }
    /// The pointer moved over the app's icon as a hand does it: in from above, a few small moves on the icon, and out again.
    public static string Hover(string process) {
        uint owner; IntPtr window = AppWindow(process, out owner);
        string where, tray, overflow; Icon icon;
        if (!Find(window.ToInt64(), 0, out where, out icon, out tray, out overflow) || !icon.HasRect) return "no place to move to: " + where;
        return where + ", " + HoverAt(icon.Rect);
    }
    public static string HoverAt(TrayRect rect) {
        int x = (rect.Left + rect.Right) / 2, y = (rect.Top + rect.Bottom) / 2;
        for (int i = 12; i > 0; i--) { SetCursorPos(x, y - i * 6); Thread.Sleep(8); }
        for (int i = 0; i < 20; i++) { SetCursorPos(x + i % 5, y + i % 3); Thread.Sleep(8); }
        for (int i = 1; i <= 40; i++) { SetCursorPos(x, y - i * 6); Thread.Sleep(8); }
        return "over it at (" + x + ", " + y + ") and away";
    }

    /// The windows of the app a person can see: their titles and places.
    public static string Windows(string process) {
        IntPtr window = IntPtr.Zero; var found = new List<string>();
        while ((window = FindWindowExW(IntPtr.Zero, window, null, null)) != IntPtr.Zero) {
            if (!IsWindowVisible(window)) continue;
            uint owner; GetWindowThreadProcessId(window, out owner);
            if (!string.Equals(NameOf(owner), process, StringComparison.OrdinalIgnoreCase)) continue;
            TrayRect rect; GetWindowRect(window, out rect);
            if (rect.Right - rect.Left < 2 || rect.Bottom - rect.Top < 2) continue;
            found.Add("\"" + TextOf(window) + "\" (" + ClassOf(window) + ") at " + rect);
        }
        return found.Count == 0 ? "none" : string.Join(", ", found);
    }

    public static void Escape() { keybd_event(0x1B, 0, 0, UIntPtr.Zero); Thread.Sleep(40); keybd_event(0x1B, 0, 2, UIntPtr.Zero); }
}

/// A test icon added the way the app adds its own: a hidden tool window, a callback message, an icon and a tip.
public sealed class TrayProbe {
    delegate IntPtr WndProc(IntPtr hwnd, uint message, IntPtr wParam, IntPtr lParam);
    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
    struct WNDCLASS { public uint style; public WndProc lpfnWndProc; public int cbClsExtra, cbWndExtra; public IntPtr hInstance, hIcon, hCursor, hbrBackground; public string lpszMenuName, lpszClassName; }
    [StructLayout(LayoutKind.Sequential)]
    struct MSG { public IntPtr hwnd; public uint message; public IntPtr wParam, lParam; public uint time; public int x, y; }
    [DllImport("user32.dll", CharSet = CharSet.Unicode, SetLastError = true)] static extern ushort RegisterClassW(ref WNDCLASS wndClass);
    [DllImport("user32.dll", CharSet = CharSet.Unicode, SetLastError = true)] static extern IntPtr CreateWindowExW(uint exStyle, string className, string name, uint style, int x, int y, int width, int height, IntPtr parent, IntPtr menu, IntPtr instance, IntPtr param);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern IntPtr DefWindowProcW(IntPtr hwnd, uint message, IntPtr wParam, IntPtr lParam);
    [DllImport("user32.dll")] static extern bool DestroyWindow(IntPtr hwnd);
    [DllImport("user32.dll")] static extern int GetMessageW(out MSG message, IntPtr hwnd, uint min, uint max);
    [DllImport("user32.dll")] static extern IntPtr DispatchMessageW(ref MSG message);
    [DllImport("user32.dll")] static extern bool PostThreadMessageW(uint thread, uint message, IntPtr wParam, IntPtr lParam);
    [DllImport("user32.dll")] static extern IntPtr LoadIconW(IntPtr instance, IntPtr name);
    [DllImport("kernel32.dll")] static extern uint GetCurrentThreadId();
    [DllImport("kernel32.dll")] static extern IntPtr GetModuleHandleW(IntPtr name);

    const uint Id = 9;
    [DllImport("user32.dll")] static extern bool ChangeWindowMessageFilterEx(IntPtr hwnd, uint message, uint action, IntPtr result);
    readonly uint made = TrayLook.RegisterWindowMessageW("TaskbarCreated");
    int heard;
    /// How often Explorer has said since then that the taskbar was made (TaskbarCreated, to every top window).
    public int Heard { get { return heard; } }
    readonly WndProc proc;
    uint thread;
    public long Window { get; private set; }

    public TrayProbe() {
        proc = (hwnd, message, wParam, lParam) => { if (message == made) Interlocked.Increment(ref heard); return DefWindowProcW(hwnd, message, wParam, lParam); };
        var ready = new ManualResetEvent(false);
        var pump = new Thread(() => {
            var wndClass = new WNDCLASS { lpfnWndProc = proc, hInstance = GetModuleHandleW(IntPtr.Zero), lpszClassName = "tray_look_probe" };
            RegisterClassW(ref wndClass);
            IntPtr window = CreateWindowExW(0x08000000 | 0x20 | 0x80000 | 0x80, "tray_look_probe", null, 0, unchecked((int)0x80000000), 0, unchecked((int)0x80000000), 0, IntPtr.Zero, IntPtr.Zero, wndClass.hInstance, IntPtr.Zero);
            ChangeWindowMessageFilterEx(window, made, 1, IntPtr.Zero);
            Window = window.ToInt64(); thread = GetCurrentThreadId(); ready.Set();
            MSG message;
            while (GetMessageW(out message, IntPtr.Zero, 0, 0) > 0) DispatchMessageW(ref message);
            DestroyWindow(window);
        });
        pump.IsBackground = true; pump.Start();
        ready.WaitOne(5000);
    }

    TrayLook.NOTIFYICONDATA Data(uint flags) {
        return new TrayLook.NOTIFYICONDATA { cbSize = (uint)Marshal.SizeOf(typeof(TrayLook.NOTIFYICONDATA)), hWnd = (IntPtr)Window, uID = Id, uFlags = flags, uCallbackMessage = 6002, hIcon = LoadIconW(IntPtr.Zero, (IntPtr)32516), szTip = "Test icon" };
    }
    static string Call(uint message, TrayLook.NOTIFYICONDATA data) {
        TrayLook.SetLastError(0);
        var clock = Stopwatch.StartNew();
        bool answer = TrayLook.Shell_NotifyIconW(message, ref data);
        int error = Marshal.GetLastWin32Error();
        return "answered " + answer + ", last error " + error + ", in " + clock.ElapsedMilliseconds + " ms";
    }
    public string Add() { return "NIM_ADD " + Call(0, Data(0x1 | 0x2 | 0x4)); }
    public string Place() { return TrayLook.Place(Window, Id); }
    public string Known() { return TrayLook.Known(Window, Id); }
    public string Remove() { string said = "NIM_DELETE " + Call(2, Data(0)); PostThreadMessageW(thread, 0x12, IntPtr.Zero, IntPtr.Zero); return said; }
}
