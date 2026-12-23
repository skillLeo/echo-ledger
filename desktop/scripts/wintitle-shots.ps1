# Pictures of the installed Windows app's own title row (UX-20, the `v21_win_titlebar` flag; src-tauri/src/wintitle.rs,
# src/v2/shell/TitleRow.tsx and WindowButtons.tsx) before the flag is turned on, for desktop-wintitle-shots.yml.
#
# The app is signed in against a stand-in server on 127.0.0.1 (wintitle-stand-in.mjs: the real server's answers from
# docs/api-samples, with the launch's look and the new title row on), with a throwaway device token made here: the
# token goes into Windows' Credential Manager where the app's keyring looks (net/keychain.rs: a generic credential
# `device-token.com.echoledger.desktop`, user `device-token`, its blob the token in UTF-16LE) and into the stand-in's
# environment, and nowhere else (never printed, never written to a file). settings.json gets the server and this device,
# with the first-run screens, tips and notices already done so the Library shows; share-check.json says the automatic
# Share Check ran for this app and system, so its test windows don't open over the pictures 90 s after the start.
#
# Every picture is of EchoLedger's main window only: the rectangle Windows draws it in (DWMWA_EXTENDED_FRAME_BOUNDS),
# copied from the screen after it is brought to the front, never the whole screen. Where another window lies over that
# rectangle (Windows 11 on Arm's image has one), the window is also drawn alone with PrintWindow (PW_RENDERFULLCONTENT)
# beside it. The pictures, at 1920 x 1080, in the three ways the main window opens:
#   01-first-frame, 02-cold-start   a cold start: the window is built while the config answer is on its way (every flag
#                                   off), so with Windows' title bar, and the answer then turns the row on (wintitle.rs
#                                   follow); the first frame, and once the answer is in
#   03-reopened-first-frame         closed with the page's own Close, then opened again by a second start: built with
#                                   the flags known (on_builder), its own row from the first frame; the pictures below
#                                   are of this window
#   04-light                        light theme, as it opens again
#   05-maximized                    after a click on the page's own Maximize button (not ShowWindow)
#   06-restored                     after a click on the same button again (Restore Down)
#   07-snapped-left                 after Win+Left
#   08-hover-maximize               the pointer resting on Maximize: Windows 11's Snap Layouts, where the system has them
#   09-dark                         dark theme (Windows' app theme, which the app follows by default)
#   10-scale-150                    150 % display scaling, changed while the app runs (DisplayConfigSetDeviceInfo, no
#                                   sign-out)
#   11-scale-200                    200 %, at a display mode that offers it (Windows offers up to 175 % at 1920 x 1080)
#   12-slow-server-first-frame,     a cold start with the config answer 15 s late (the stand-in's config-delay): the
#   13-slow-server                  window is open when the answer turns the row on
# The job's summary lists each picture with the window's rectangle, the scaling, the theme and whether the window had
# its own row (no system caption above its page) when it was taken; what a runner refused is said there, and the other
# pictures are still taken. It fails when the app's window never showed, or when a way of opening it left Windows'
# title bar above the page.
#   pwsh -File desktop/scripts/wintitle-shots.ps1 -Exe path\to\echoledger-desktop.exe [-Out folder] [-Runner name]
param(
  [Parameter(Mandatory = $true)][string]$Exe,
  [string]$Out = '',
  [string]$Runner = '',
  [int]$Limit = 120
)
$ErrorActionPreference = 'Stop'
$temp = if ($env:RUNNER_TEMP) { $env:RUNNER_TEMP } else { [System.IO.Path]::GetTempPath() }
if (-not $Out) { $Out = Join-Path $temp 'wintitle-shots' }
if (-not $Runner) { $Runner = if ($env:ImageOS) { $env:ImageOS } else { $env:COMPUTERNAME } }
$null = New-Item -ItemType Directory -Force -Path $Out
$Out = (Resolve-Path $Out).Path
$standIn = Join-Path $PSScriptRoot 'wintitle-stand-in.mjs'
$samples = [System.IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..' '..' 'docs' 'api-samples'))

$version = [System.Environment]::OSVersion.Version
$caption = (Get-CimInstance Win32_OperatingSystem).Caption
"Windows: $caption, build $($version.Build), $env:PROCESSOR_ARCHITECTURE"

Add-Type -TypeDefinition @'
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.IO.Compression;
using System.Linq;
using System.Runtime.InteropServices;
using System.Text;
using System.Threading;

/// What one picture measured.
public class ElShot {
    public string Method = "screen";
    public int X, Y, W, H;
    public double Luma, TopLuma;
    public string Covered = "";
    public string PrintError = "";
}

/// The Win32 calls the pictures need, each made per-monitor DPI aware, so every rectangle is in the screen's pixels.
public static class ElShots {
    [StructLayout(LayoutKind.Sequential)] public struct RECT { public int Left, Top, Right, Bottom; }
    [StructLayout(LayoutKind.Sequential)] public struct POINT { public int X, Y; }
    [StructLayout(LayoutKind.Sequential)] struct MONITORINFO { public int cbSize; public RECT rcMonitor; public RECT rcWork; public int dwFlags; }
    [StructLayout(LayoutKind.Sequential)] struct BITMAPINFOHEADER {
        public int biSize, biWidth, biHeight; public short biPlanes, biBitCount;
        public int biCompression, biSizeImage, biXPelsPerMeter, biYPelsPerMeter, biClrUsed, biClrImportant;
    }
    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)] public struct DEVMODE {
        [MarshalAs(UnmanagedType.ByValTStr, SizeConst = 32)] public string dmDeviceName;
        public short dmSpecVersion, dmDriverVersion, dmSize, dmDriverExtra; public int dmFields;
        public int dmPositionX, dmPositionY, dmDisplayOrientation, dmDisplayFixedOutput;
        public short dmColor, dmDuplex, dmYResolution, dmTTOption, dmCollate;
        [MarshalAs(UnmanagedType.ByValTStr, SizeConst = 32)] public string dmFormName;
        public short dmLogPixels; public int dmBitsPerPel, dmPelsWidth, dmPelsHeight, dmDisplayFlags, dmDisplayFrequency;
        public int dmICMMethod, dmICMIntent, dmMediaType, dmDitherType, dmReserved1, dmReserved2, dmPanningWidth, dmPanningHeight;
    }
    [StructLayout(LayoutKind.Sequential)] struct LUID { public uint Low; public int High; }
    // DISPLAYCONFIG_DEVICE_INFO_HEADER followed by the DPI scale's fields (the "get" and "set" packets).
    [StructLayout(LayoutKind.Sequential)] struct DpiGet { public int type, size; public LUID adapter; public uint id; public int min, cur, max; }
    [StructLayout(LayoutKind.Sequential)] struct DpiSet { public int type, size; public LUID adapter; public uint id; public int rel; }
    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)] struct CREDENTIAL {
        public uint Flags, Type; public IntPtr TargetName, Comment; public uint WrittenLow, WrittenHigh;
        public uint CredentialBlobSize; public IntPtr CredentialBlob; public uint Persist, AttributeCount;
        public IntPtr Attributes, TargetAlias, UserName;
    }

    delegate bool EnumProc(IntPtr hwnd, IntPtr lParam);
    [DllImport("user32.dll")] static extern bool EnumWindows(EnumProc proc, IntPtr lParam);
    [DllImport("user32.dll")] static extern uint GetWindowThreadProcessId(IntPtr hwnd, out uint pid);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern int GetWindowText(IntPtr hwnd, StringBuilder text, int max);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern int GetClassName(IntPtr hwnd, StringBuilder text, int max);
    [DllImport("user32.dll")] static extern bool IsWindowVisible(IntPtr hwnd);
    [DllImport("user32.dll")] static extern bool IsZoomed(IntPtr hwnd);
    [DllImport("user32.dll")] static extern bool IsIconic(IntPtr hwnd);
    [DllImport("user32.dll")] static extern bool GetWindowRect(IntPtr hwnd, out RECT rect);
    [DllImport("user32.dll")] static extern bool GetClientRect(IntPtr hwnd, out RECT rect);
    [DllImport("user32.dll")] static extern bool ClientToScreen(IntPtr hwnd, ref POINT point);
    [DllImport("dwmapi.dll")] static extern int DwmGetWindowAttribute(IntPtr hwnd, int attribute, out RECT rect, int size);
    [DllImport("user32.dll")] static extern int GetSystemMetrics(int index);
    [DllImport("user32.dll")] static extern IntPtr SetThreadDpiAwarenessContext(IntPtr context);
    [DllImport("user32.dll")] static extern bool SetProcessDpiAwarenessContext(IntPtr context);
    [DllImport("user32.dll")] static extern uint GetDpiForWindow(IntPtr hwnd);
    [DllImport("user32.dll")] static extern IntPtr GetDC(IntPtr hwnd);
    [DllImport("user32.dll")] static extern int ReleaseDC(IntPtr hwnd, IntPtr dc);
    [DllImport("gdi32.dll")] static extern IntPtr CreateCompatibleDC(IntPtr dc);
    [DllImport("gdi32.dll")] static extern IntPtr CreateCompatibleBitmap(IntPtr dc, int width, int height);
    [DllImport("gdi32.dll")] static extern IntPtr SelectObject(IntPtr dc, IntPtr obj);
    [DllImport("gdi32.dll")] static extern bool BitBlt(IntPtr dst, int x, int y, int w, int h, IntPtr src, int sx, int sy, uint rop);
    [DllImport("gdi32.dll")] static extern int GetDIBits(IntPtr dc, IntPtr bitmap, uint start, uint lines, [Out] int[] bits, ref BITMAPINFOHEADER info, uint usage);
    [DllImport("gdi32.dll")] static extern bool DeleteObject(IntPtr obj);
    [DllImport("gdi32.dll")] static extern bool DeleteDC(IntPtr dc);
    [DllImport("user32.dll")] static extern bool PrintWindow(IntPtr hwnd, IntPtr dc, uint flags);
    [DllImport("user32.dll")] static extern IntPtr WindowFromPoint(POINT point);
    [DllImport("user32.dll")] static extern IntPtr GetAncestor(IntPtr hwnd, uint flags);
    [DllImport("user32.dll")] static extern IntPtr GetForegroundWindow();
    [DllImport("user32.dll")] static extern bool SetForegroundWindow(IntPtr hwnd);
    [DllImport("user32.dll")] static extern bool BringWindowToTop(IntPtr hwnd);
    [DllImport("user32.dll")] static extern void SwitchToThisWindow(IntPtr hwnd, bool altTab);
    [DllImport("user32.dll")] static extern bool ShowWindow(IntPtr hwnd, int command);
    [DllImport("user32.dll")] static extern bool SetWindowPos(IntPtr hwnd, IntPtr after, int x, int y, int w, int h, uint flags);
    [DllImport("user32.dll")] static extern bool AttachThreadInput(uint attach, uint to, bool on);
    [DllImport("kernel32.dll")] static extern uint GetCurrentThreadId();
    [DllImport("user32.dll")] static extern bool SetCursorPos(int x, int y);
    [DllImport("user32.dll")] static extern void mouse_event(uint flags, int dx, int dy, uint data, UIntPtr extra);
    [DllImport("user32.dll")] static extern void keybd_event(byte vk, byte scan, uint flags, UIntPtr extra);
    [DllImport("user32.dll")] static extern IntPtr MonitorFromWindow(IntPtr hwnd, uint flags);
    [DllImport("user32.dll")] static extern bool GetMonitorInfo(IntPtr monitor, ref MONITORINFO info);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern IntPtr SendMessageTimeout(IntPtr hwnd, uint msg, UIntPtr w, string l, uint flags, uint timeout, out UIntPtr result);
    [DllImport("user32.dll")] static extern bool SystemParametersInfo(uint action, uint param, IntPtr value, uint ini);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern bool EnumDisplaySettings(string device, int mode, ref DEVMODE devmode);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern int ChangeDisplaySettingsEx(string device, ref DEVMODE devmode, IntPtr hwnd, uint flags, IntPtr param);
    [DllImport("user32.dll")] static extern int GetDisplayConfigBufferSizes(uint flags, out uint paths, out uint modes);
    [DllImport("user32.dll")] static extern int QueryDisplayConfig(uint flags, ref uint paths, byte[] pathArray, ref uint modes, byte[] modeArray, IntPtr topology);
    [DllImport("user32.dll")] static extern int DisplayConfigGetDeviceInfo(ref DpiGet packet);
    [DllImport("user32.dll")] static extern int DisplayConfigSetDeviceInfo(ref DpiSet packet);
    [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)] static extern bool CredRead(string target, uint type, uint flags, out IntPtr credential);
    [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)] static extern bool CredWrite(ref CREDENTIAL credential, uint flags);
    [DllImport("advapi32.dll")] static extern void CredFree(IntPtr buffer);

    static readonly IntPtr PerMonitorV2 = new IntPtr(-4);
    static void Aware() { SetThreadDpiAwarenessContext(PerMonitorV2); }
    public static bool AwareProcess() { return SetProcessDpiAwarenessContext(PerMonitorV2); }

    static string Text(IntPtr hwnd) { var s = new StringBuilder(256); GetWindowText(hwnd, s, 256); return s.ToString(); }
    static string Class(IntPtr hwnd) { var s = new StringBuilder(256); GetClassName(hwnd, s, 256); return s.ToString(); }
    static uint Pid(IntPtr hwnd) { uint pid; GetWindowThreadProcessId(hwnd, out pid); return pid; }
    static string ProcessName(uint pid) { try { return Process.GetProcessById((int)pid).ProcessName; } catch { return "pid " + pid; } }

    static List<IntPtr> TopLevel() {
        var all = new List<IntPtr>();
        EnumWindows((h, l) => { all.Add(h); return true; }, IntPtr.Zero);
        return all;
    }

    /// The app's main window: its top-level window titled EchoLedger, the largest visible one first, else a hidden one.
    public static IntPtr FindMain(uint pid) {
        Aware();
        IntPtr best = IntPtr.Zero; long bestArea = -1;
        foreach (var h in TopLevel()) {
            if (Pid(h) != pid || Text(h) != "EchoLedger") continue;
            RECT r; GetWindowRect(h, out r);
            long area = IsWindowVisible(h) ? (long)(r.Right - r.Left) * (r.Bottom - r.Top) : 0;
            if (area > bestArea) { best = h; bestArea = area; }
        }
        return best;
    }

    public static bool Visible(IntPtr hwnd) { return IsWindowVisible(hwnd) && !IsIconic(hwnd); }
    public static bool Maximized(IntPtr hwnd) { return IsZoomed(hwnd); }
    public static uint Dpi(IntPtr hwnd) { return GetDpiForWindow(hwnd); }

    static RECT FrameRect(IntPtr hwnd) {
        RECT r;
        if (DwmGetWindowAttribute(hwnd, 9 /* DWMWA_EXTENDED_FRAME_BOUNDS */, out r, Marshal.SizeOf(typeof(RECT))) != 0) GetWindowRect(hwnd, out r);
        return r;
    }

    /// Where Windows draws the window: x, y, width, height.
    public static int[] Frame(IntPtr hwnd) { Aware(); var r = FrameRect(hwnd); return new[] { r.Left, r.Top, r.Right - r.Left, r.Bottom - r.Top }; }
    /// GetWindowRect (with the invisible resize borders), for the summary.
    public static int[] WindowRect(IntPtr hwnd) { Aware(); RECT r; GetWindowRect(hwnd, out r); return new[] { r.Left, r.Top, r.Right - r.Left, r.Bottom - r.Top }; }
    /// The page's area on the screen: x, y, width, height.
    public static int[] Client(IntPtr hwnd) {
        Aware();
        RECT c; GetClientRect(hwnd, out c);
        var p = new POINT(); ClientToScreen(hwnd, ref p);
        return new[] { p.X, p.Y, c.Right - c.Left, c.Bottom - c.Top };
    }
    /// How far the page starts below the window's visible top: Windows' caption (about 30 px at 100 %) or nothing.
    public static int Caption(IntPtr hwnd) { Aware(); var f = FrameRect(hwnd); var p = new POINT(); ClientToScreen(hwnd, ref p); return p.Y - f.Top; }

    static RECT MonitorPart(IntPtr hwnd, bool work) {
        var info = new MONITORINFO(); info.cbSize = Marshal.SizeOf(typeof(MONITORINFO));
        GetMonitorInfo(MonitorFromWindow(hwnd, 2 /* nearest */), ref info);
        return work ? info.rcWork : info.rcMonitor;
    }
    public static int[] Work(IntPtr hwnd) { Aware(); var r = MonitorPart(hwnd, true); return new[] { r.Left, r.Top, r.Right - r.Left, r.Bottom - r.Top }; }
    public static int[] Monitor(IntPtr hwnd) { Aware(); var r = MonitorPart(hwnd, false); return new[] { r.Left, r.Top, r.Right - r.Left, r.Bottom - r.Top }; }

    /// Moves and sizes the window (its GetWindowRect), without activating it.
    public static bool Place(IntPtr hwnd, int x, int y, int w, int h) { Aware(); return SetWindowPos(hwnd, IntPtr.Zero, x, y, w, h, 0x0014 /* NOZORDER | NOACTIVATE */); }
    public static bool Show(IntPtr hwnd, int command) { return ShowWindow(hwnd, command); }

    /// Brings the window to the front and gives it the keyboard; true when it is the foreground window then.
    public static bool Front(IntPtr hwnd) {
        if (IsIconic(hwnd)) ShowWindow(hwnd, 9 /* SW_RESTORE */);
        // Above every other window without activating it, then back among the normal ones (still on top of them).
        SetWindowPos(hwnd, new IntPtr(-1), 0, 0, 0, 0, 0x0013);
        SetWindowPos(hwnd, new IntPtr(-2), 0, 0, 0, 0, 0x0013);
        if (GetForegroundWindow() == hwnd) return true;
        // Input from this process lets it hand the foreground over (F24: a key nothing answers).
        keybd_event(0x87, 0, 0, UIntPtr.Zero); keybd_event(0x87, 0, 2, UIntPtr.Zero);
        uint ignored; uint foreground = GetWindowThreadProcessId(GetForegroundWindow(), out ignored); uint me = GetCurrentThreadId();
        bool attached = foreground != 0 && foreground != me && AttachThreadInput(me, foreground, true);
        BringWindowToTop(hwnd); SetForegroundWindow(hwnd);
        if (attached) AttachThreadInput(me, foreground, false);
        Thread.Sleep(150);
        if (GetForegroundWindow() != hwnd) { SwitchToThisWindow(hwnd, true); Thread.Sleep(250); }
        return GetForegroundWindow() == hwnd;
    }
    public static bool IsForeground(IntPtr hwnd) { return GetForegroundWindow() == hwnd; }

    public static void Move(int x, int y) { Aware(); SetCursorPos(x, y); }
    public static void Click(int x, int y) {
        Aware(); SetCursorPos(x, y); Thread.Sleep(120);
        mouse_event(0x0002, 0, 0, 0, UIntPtr.Zero); Thread.Sleep(60); mouse_event(0x0004, 0, 0, 0, UIntPtr.Zero);
    }
    /// Presses the keys in order and lets them go in reverse (the Windows key and the arrows are extended keys).
    public static void Keys(byte[] keys) {
        for (int i = 0; i < keys.Length; i++) { keybd_event(keys[i], 0, Extended(keys[i]), UIntPtr.Zero); Thread.Sleep(40); }
        for (int i = keys.Length - 1; i >= 0; i--) { keybd_event(keys[i], 0, Extended(keys[i]) | 2, UIntPtr.Zero); Thread.Sleep(40); }
    }
    static uint Extended(byte k) { return (k == 0x5B || (k >= 0x25 && k <= 0x28)) ? 1u : 0u; }

    /// Tells every window a system setting changed (the app theme: "ImmersiveColorSet").
    public static void SettingChanged(string area) { UIntPtr r; SendMessageTimeout(new IntPtr(0xffff), 0x001A, UIntPtr.Zero, area, 2, 3000, out r); }
    /// Window snapping on (SPI_SETWINARRANGING), as Windows has it by default.
    public static bool SnapOn() { return SystemParametersInfo(0x0083, 1, IntPtr.Zero, 3); }

    /// The shell's menus that show (the Start menu, search, the action centre), or "": what lies at points across the
    /// screen. They sit in the shell's own z-order band, which EnumWindows doesn't list.
    public static string ShellOpen() {
        Aware();
        int w = GetSystemMetrics(0 /* SM_CXSCREEN */), h = GetSystemMetrics(1 /* SM_CYSCREEN */);
        var found = new List<string>();
        for (int i = 0; i < 9; i++) for (int j = 0; j < 7; j++) {
            var at = WindowFromPoint(new POINT { X = 8 + (w - 16) * i / 8, Y = 8 + (h - 16) * j / 6 });
            if (at == IntPtr.Zero) continue;
            var root = GetAncestor(at, 3 /* GA_ROOTOWNER */);
            string name = ProcessName(Pid(root == IntPtr.Zero ? at : root));
            if (name == "StartMenuExperienceHost" || name == "SearchHost" || name == "SearchApp" || name == "ShellExperienceHost")
                found.Add(Class(root == IntPtr.Zero ? at : root) + " (" + name + ")");
        }
        return string.Join("; ", found.Distinct());
    }

    /// The app's top-level windows, for the log.
    public static string Windows(uint pid) {
        Aware();
        var lines = new List<string>();
        foreach (var h in TopLevel()) {
            if (Pid(h) != pid) continue;
            RECT r; GetWindowRect(h, out r);
            lines.Add(string.Format("0x{0:x} '{1}' {2} visible={3} {4},{5} {6}x{7}", h.ToInt64(), Text(h), Class(h), IsWindowVisible(h), r.Left, r.Top, r.Right - r.Left, r.Bottom - r.Top));
        }
        return string.Join("\n", lines);
    }

    /// Other processes' visible windows above the window (before it in the z-order) that overlap it: class (process).
    public static string Over(IntPtr main) {
        Aware();
        uint pid = Pid(main);
        var f = FrameRect(main);
        var found = new List<string>();
        foreach (var hwnd in TopLevel()) {
            if (hwnd == main) break;
            if (!IsWindowVisible(hwnd) || Pid(hwnd) == pid) continue;
            RECT r; GetWindowRect(hwnd, out r);
            if (r.Right <= f.Left || r.Left >= f.Right || r.Bottom <= f.Top || r.Top >= f.Bottom || r.Right - r.Left <= 1 || r.Bottom - r.Top <= 1) continue;
            found.Add(Class(hwnd) + " (" + ProcessName(Pid(hwnd)) + ") " + r.Left + "," + r.Top + " " + (r.Right - r.Left) + "x" + (r.Bottom - r.Top));
        }
        return string.Join("; ", found.Distinct());
    }

    /// What lies over the window's rectangle (another process's window at points across it), or "".
    static string Covering(IntPtr hwnd, RECT f) {
        uint pid = Pid(hwnd);
        var found = new List<string>();
        for (int i = 0; i < 7; i++) for (int j = 0; j < 5; j++) {
            var p = new POINT { X = f.Left + 6 + (f.Right - f.Left - 12) * i / 6, Y = f.Top + 6 + (f.Bottom - f.Top - 12) * j / 4 };
            var at = WindowFromPoint(p);
            if (at == IntPtr.Zero) continue;
            var root = GetAncestor(at, 3 /* GA_ROOTOWNER */);
            if (root == hwnd || at == hwnd || Pid(at) == pid || Pid(root) == pid) continue;
            found.Add(Class(root) + " (" + ProcessName(Pid(root)) + ")");
        }
        return string.Join("; ", found.Distinct());
    }

    static int[] Pixels(IntPtr dc, IntPtr bitmap, int w, int h) {
        var info = new BITMAPINFOHEADER { biSize = Marshal.SizeOf(typeof(BITMAPINFOHEADER)), biWidth = w, biHeight = -h, biPlanes = 1, biBitCount = 32 };
        var px = new int[w * h];
        GetDIBits(dc, bitmap, 0, (uint)h, px, ref info, 0);
        return px;
    }

    /// The screen's pixels in a rectangle (what a person sees there), never more than it.
    static int[] FromScreen(RECT f) {
        int w = f.Right - f.Left, h = f.Bottom - f.Top;
        var screen = GetDC(IntPtr.Zero); var dc = CreateCompatibleDC(screen); var bitmap = CreateCompatibleBitmap(screen, w, h);
        var old = SelectObject(dc, bitmap);
        BitBlt(dc, 0, 0, w, h, screen, f.Left, f.Top, 0x00CC0020 | 0x40000000 /* SRCCOPY | CAPTUREBLT */);
        SelectObject(dc, old);
        var px = Pixels(dc, bitmap, w, h);
        DeleteObject(bitmap); DeleteDC(dc); ReleaseDC(IntPtr.Zero, screen);
        return px;
    }

    /// The window drawn alone (PrintWindow, PW_RENDERFULLCONTENT for the web view), cut to the same rectangle.
    static int[] Printed(IntPtr hwnd, RECT f) {
        RECT wr; GetWindowRect(hwnd, out wr);
        int ww = wr.Right - wr.Left, wh = wr.Bottom - wr.Top, w = f.Right - f.Left, h = f.Bottom - f.Top;
        var screen = GetDC(IntPtr.Zero); var dc = CreateCompatibleDC(screen); var bitmap = CreateCompatibleBitmap(screen, ww, wh);
        var old = SelectObject(dc, bitmap);
        bool ok = PrintWindow(hwnd, dc, 2);
        SelectObject(dc, old);
        var all = Pixels(dc, bitmap, ww, wh);
        DeleteObject(bitmap); DeleteDC(dc); ReleaseDC(IntPtr.Zero, screen);
        if (!ok) throw new InvalidOperationException("PrintWindow failed");
        var px = new int[w * h];
        int dx = f.Left - wr.Left, dy = f.Top - wr.Top;
        for (int y = 0; y < h; y++) for (int x = 0; x < w; x++) {
            int sx = x + dx, sy = y + dy;
            if (sx >= 0 && sy >= 0 && sx < ww && sy < wh) px[y * w + x] = all[sy * ww + sx];
        }
        return px;
    }

    static double Luma(int[] px, int w, int rows) {
        double sum = 0; long n = 0;
        int limit = Math.Min(px.Length, w * rows);
        for (int i = 0; i < limit; i += 7) { int p = px[i]; sum += 0.2126 * ((p >> 16) & 255) + 0.7152 * ((p >> 8) & 255) + 0.0722 * (p & 255); n++; }
        return n == 0 ? 0 : Math.Round(sum / n, 1);
    }

    /// One picture of the window: its rectangle from the screen (the part on its display: a maximized window's frame
    /// reaches past the screen's edges); with another window over it, also the window drawn alone into `alonePath`.
    public static ElShot Capture(IntPtr hwnd, string path, string alonePath) {
        Aware();
        var f = FrameRect(hwnd);
        var m = MonitorPart(hwnd, false);
        f.Left = Math.Max(f.Left, m.Left); f.Top = Math.Max(f.Top, m.Top); f.Right = Math.Min(f.Right, m.Right); f.Bottom = Math.Min(f.Bottom, m.Bottom);
        var shot = new ElShot { X = f.Left, Y = f.Top, W = f.Right - f.Left, H = f.Bottom - f.Top };
        if (shot.W <= 0 || shot.H <= 0) throw new InvalidOperationException("the window has no size");
        shot.Covered = Covering(hwnd, f);
        var px = FromScreen(f);
        Png(path, px, shot.W, shot.H);
        shot.Luma = Luma(px, shot.W, shot.H);
        uint dpi = GetDpiForWindow(hwnd); if (dpi == 0) dpi = 96;
        shot.TopLuma = Luma(px, shot.W, (int)(48 * dpi / 96));
        if (shot.Covered != "" && !string.IsNullOrEmpty(alonePath)) {
            try {
                var alone = Printed(hwnd, f);
                Png(alonePath, alone, shot.W, shot.H);
                shot.Method = "screen, and PrintWindow (covered)";
                // The window's own brightness, not the cover's.
                shot.Luma = Luma(alone, shot.W, shot.H);
                shot.TopLuma = Luma(alone, shot.W, (int)(48 * dpi / 96));
            }
            catch (Exception e) { shot.PrintError = e.Message; }
        }
        return shot;
    }

    // ---- PNG (RGB, the Sub filter, zlib) ------------------------------------------------------------------------
    static uint[] crcTable;
    static uint Crc(byte[] type, byte[] data) {
        if (crcTable == null) {
            crcTable = new uint[256];
            for (uint n = 0; n < 256; n++) { uint c = n; for (int k = 0; k < 8; k++) c = (c & 1) != 0 ? 0xEDB88320u ^ (c >> 1) : c >> 1; crcTable[n] = c; }
        }
        uint crc = 0xFFFFFFFFu;
        foreach (var b in type) crc = crcTable[(crc ^ b) & 0xFF] ^ (crc >> 8);
        foreach (var b in data) crc = crcTable[(crc ^ b) & 0xFF] ^ (crc >> 8);
        return crc ^ 0xFFFFFFFFu;
    }
    static void BigEndian(Stream s, uint v) { s.WriteByte((byte)(v >> 24)); s.WriteByte((byte)(v >> 16)); s.WriteByte((byte)(v >> 8)); s.WriteByte((byte)v); }
    static void Chunk(Stream s, string name, byte[] data) {
        var type = Encoding.ASCII.GetBytes(name);
        BigEndian(s, (uint)data.Length); s.Write(type, 0, 4); s.Write(data, 0, data.Length); BigEndian(s, Crc(type, data));
    }
    public static void Png(string path, int[] px, int w, int h) {
        var raw = new byte[(w * 3 + 1) * h];
        int o = 0;
        for (int y = 0; y < h; y++) {
            raw[o++] = 1;
            int pr = 0, pg = 0, pb = 0;
            for (int x = 0; x < w; x++) {
                int p = px[y * w + x], r = (p >> 16) & 255, g = (p >> 8) & 255, b = p & 255;
                raw[o++] = (byte)(r - pr); raw[o++] = (byte)(g - pg); raw[o++] = (byte)(b - pb);
                pr = r; pg = g; pb = b;
            }
        }
        uint a = 1, bsum = 0;
        foreach (var v in raw) { a = (a + v) % 65521; bsum = (bsum + a) % 65521; }
        byte[] zlib;
        using (var ms = new MemoryStream()) {
            ms.WriteByte(0x78); ms.WriteByte(0x9C);
            using (var deflate = new DeflateStream(ms, CompressionLevel.Optimal, true)) deflate.Write(raw, 0, raw.Length);
            BigEndian(ms, (bsum << 16) | a);
            zlib = ms.ToArray();
        }
        var header = new byte[13];
        using (var ms = new MemoryStream(header)) { BigEndian(ms, (uint)w); BigEndian(ms, (uint)h); ms.WriteByte(8); ms.WriteByte(2); }
        using (var file = File.Create(path)) {
            file.Write(new byte[] { 137, 80, 78, 71, 13, 10, 26, 10 }, 0, 8);
            Chunk(file, "IHDR", header); Chunk(file, "IDAT", zlib); Chunk(file, "IEND", new byte[0]);
        }
    }

    // ---- The display -----------------------------------------------------------------------------------------
    /// The primary display's modes, smallest first: "1024x768 1280x720 …".
    public static string Modes() {
        var seen = new SortedSet<long>();
        var dm = new DEVMODE(); dm.dmSize = (short)Marshal.SizeOf(typeof(DEVMODE));
        for (int i = 0; EnumDisplaySettings(null, i, ref dm); i++) seen.Add((long)dm.dmPelsWidth * 100000 + dm.dmPelsHeight);
        return string.Join(" ", seen.OrderBy(v => (v / 100000) * (v % 100000)).Select(v => (v / 100000) + "x" + (v % 100000)));
    }
    public static int[] Mode() {
        var dm = new DEVMODE(); dm.dmSize = (short)Marshal.SizeOf(typeof(DEVMODE));
        EnumDisplaySettings(null, -1 /* ENUM_CURRENT_SETTINGS */, ref dm);
        return new[] { dm.dmPelsWidth, dm.dmPelsHeight };
    }
    /// Changes the primary display's resolution for this session; 0 when it did (DISP_CHANGE_SUCCESSFUL).
    public static int SetMode(int w, int h) {
        var dm = new DEVMODE(); dm.dmSize = (short)Marshal.SizeOf(typeof(DEVMODE));
        EnumDisplaySettings(null, -1, ref dm);
        dm.dmPelsWidth = w; dm.dmPelsHeight = h; dm.dmFields = 0x00080000 | 0x00100000; /* DM_PELSWIDTH | DM_PELSHEIGHT */
        return ChangeDisplaySettingsEx(null, ref dm, IntPtr.Zero, 0, IntPtr.Zero);
    }

    // Display scaling as Settings › Display sets it, without signing out: the DPI scale relative to the display's
    // recommended one (DISPLAYCONFIG_DEVICE_INFO_GET_DPI_SCALE -3 and SET_DPI_SCALE -4, as the public SetDpi tools use).
    static readonly int[] Steps = { 100, 125, 150, 175, 200, 225, 250, 300, 350, 400, 450, 500 };
    static List<DpiGet> Sources() {
        var list = new List<DpiGet>();
        uint paths, modes;
        if (GetDisplayConfigBufferSizes(2 /* QDC_ONLY_ACTIVE_PATHS */, out paths, out modes) != 0) return list;
        var pathArray = new byte[paths * 72]; var modeArray = new byte[modes * 64];
        if (QueryDisplayConfig(2, ref paths, pathArray, ref modes, modeArray, IntPtr.Zero) != 0) return list;
        for (int i = 0; i < paths; i++) {
            var get = new DpiGet { type = -3, size = Marshal.SizeOf(typeof(DpiGet)) };
            get.adapter.Low = BitConverter.ToUInt32(pathArray, i * 72); get.adapter.High = BitConverter.ToInt32(pathArray, i * 72 + 4);
            get.id = BitConverter.ToUInt32(pathArray, i * 72 + 8);
            if (DisplayConfigGetDeviceInfo(ref get) == 0) list.Add(get);
        }
        return list;
    }
    /// The first display's scaling: current, recommended, highest and lowest offered, in percent (none: empty).
    public static int[] Scale() {
        var s = Sources();
        if (s.Count == 0) return new int[0];
        var g = s[0]; int rec = -g.min;
        Func<int, int> at = rel => Steps[Math.Max(0, Math.Min(Steps.Length - 1, rec + rel))];
        return new[] { at(g.cur), at(0), at(g.max), at(g.min) };
    }
    /// Sets every display's scaling; 0 when Windows took it (read it back: it may keep it within what it offers).
    public static int SetScale(int percent) {
        int index = Array.IndexOf(Steps, percent);
        if (index < 0) return -1;
        var s = Sources();
        if (s.Count == 0) return -2;
        int result = 0;
        foreach (var g in s) {
            var set = new DpiSet { type = -4, size = Marshal.SizeOf(typeof(DpiSet)), adapter = g.adapter, id = g.id, rel = index + g.min };
            int r = DisplayConfigSetDeviceInfo(ref set);
            if (r != 0) result = r;
        }
        return result;
    }

    // ---- The device token in Credential Manager -----------------------------------------------------------------
    /// Whether the generic credential holds exactly `secret` as UTF-16LE for `user` ("ok"), else why not (never the value).
    public static string CheckCredential(string target, string user, string secret) {
        IntPtr p;
        if (!CredRead(target, 1 /* CRED_TYPE_GENERIC */, 0, out p)) return "missing (error " + Marshal.GetLastWin32Error() + ")";
        try {
            var c = (CREDENTIAL)Marshal.PtrToStructure(p, typeof(CREDENTIAL));
            var name = Marshal.PtrToStringUni(c.UserName);
            if (name != user) return "user is '" + name + "'";
            var want = Encoding.Unicode.GetBytes(secret);
            if (c.CredentialBlobSize != want.Length) return "blob is " + c.CredentialBlobSize + " bytes, not " + want.Length;
            var blob = new byte[c.CredentialBlobSize];
            Marshal.Copy(c.CredentialBlob, blob, 0, blob.Length);
            return blob.SequenceEqual(want) ? "ok" : "blob differs";
        } finally { CredFree(p); }
    }
    /// Writes the generic credential as the keyring does (UTF-16LE blob, the user name, kept on this computer).
    public static bool WriteCredential(string target, string user, string secret) {
        var blob = Encoding.Unicode.GetBytes(secret);
        var mem = Marshal.AllocHGlobal(blob.Length);
        var t = Marshal.StringToHGlobalUni(target); var u = Marshal.StringToHGlobalUni(user);
        try {
            Marshal.Copy(blob, 0, mem, blob.Length);
            var c = new CREDENTIAL { Type = 1, TargetName = t, UserName = u, CredentialBlobSize = (uint)blob.Length, CredentialBlob = mem, Persist = 2 };
            return CredWrite(ref c, 0);
        } finally { Marshal.FreeHGlobal(mem); Marshal.FreeHGlobal(t); Marshal.FreeHGlobal(u); }
    }
}
'@

$null = [ElShots]::AwareProcess()

# ---- What the run found -------------------------------------------------------------------------------------------
$shots = [System.Collections.Generic.List[object]]::new()
$notes = [System.Collections.Generic.List[string]]::new()
$failures = [System.Collections.Generic.List[string]]::new()
$facts = [ordered]@{
  runner = $Runner; windows = "$caption, build $($version.Build), $env:PROCESSOR_ARCHITECTURE"; credential = 'not stored'
  coldStart = 'not seen'; reopened = 'not seen'; slowServer = 'not seen'; close = 'not tried'
}
$target = 'device-token.com.echoledger.desktop'
$requests = Join-Path $temp 'wintitle-requests.jsonl'
$readyFile = Join-Path $temp 'wintitle-ready.json'
$server = $null
$app = $null
$scale = @()
$startMode = [ElShots]::Mode()
$modes = [ElShots]::Modes()
$facts.modes = $modes
$light = $true
$runs = 0

# Lines for the log only (Write-Host: never part of a function's answer).
function Say([string]$text) { Write-Host $text }
function Note([string]$text) {
  $notes.Add($text)
  Write-Host "::warning title=Title row pictures::$text"
}
function Set-AppTheme([bool]$isLight) {
  $key = 'HKCU:\Software\Microsoft\Windows\CurrentVersion\Themes\Personalize'
  if (-not (Test-Path $key)) { $null = New-Item -Path $key -Force }
  $value = if ($isLight) { 1 } else { 0 }
  Set-ItemProperty -Path $key -Name AppsUseLightTheme -Value $value -Type DWord
  Set-ItemProperty -Path $key -Name SystemUsesLightTheme -Value $value -Type DWord
  [ElShots]::SettingChanged('ImmersiveColorSet')
  $script:light = $isLight
}
function Set-Resolution([int]$w, [int]$h) {
  $now = [ElShots]::Mode()
  if ($now[0] -eq $w -and $now[1] -eq $h) { return $true }
  $result = [ElShots]::SetMode($w, $h)
  Start-Sleep -Seconds 2
  $now = [ElShots]::Mode()
  Say "Resolution ${w}x${h}: ChangeDisplaySettingsEx $result, now $($now[0])x$($now[1])"
  return ($now[0] -eq $w -and $now[1] -eq $h)
}
function Mode-List { $modes -split ' ' | Where-Object { $_ } | ForEach-Object { $p = $_ -split 'x'; [pscustomobject]@{ W = [int]$p[0]; H = [int]$p[1] } } }

function Start-App {
  $null = Clear-PrivacyScreen
  $null = Close-ShellMenus
  $script:runs++
  $log = Join-Path $temp "wintitle-app-$($script:runs)"
  $process = Start-Process -FilePath $Exe -PassThru -RedirectStandardOutput "$log-out.txt" -RedirectStandardError "$log-err.txt"
  $null = $process.Handle
  return $process
}
function Stop-App($process) {
  if ($process -and -not $process.HasExited) { $process.Kill(); $null = $process.WaitForExit(15000) }
  Get-Process -Name ([System.IO.Path]::GetFileNameWithoutExtension($Exe)) -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
  Start-Sleep -Seconds 1
}
# The main window once it shows (none after the limit).
function Wait-Main($process, [int]$seconds) {
  $deadline = (Get-Date).AddSeconds($seconds)
  while ((Get-Date) -lt $deadline) {
    if ($process.HasExited) { throw "The app exited with $($process.ExitCode) before its window showed." }
    $hwnd = [ElShots]::FindMain([uint32]$process.Id)
    if ($hwnd -ne [IntPtr]::Zero -and [ElShots]::Visible($hwnd)) { return $hwnd }
    Start-Sleep -Milliseconds 25
  }
  return [IntPtr]::Zero
}
function Scale-Of($hwnd) { $dpi = [ElShots]::Dpi($hwnd); if ($dpi -le 0) { 1.0 } else { $dpi / 96.0 } }
# Windows' caption is at least 23 px at 100 %; a window with its own row starts its page at its top (a maximized one
# within its border).
function Is-OwnRow($hwnd, [int]$captionPx) { $captionPx -lt [math]::Ceiling(14 * (Scale-Of $hwnd)) }
# Waits until the window draws its own row: seconds taken, or -1.
function Wait-OwnRow($hwnd, [int]$seconds) {
  $started = Get-Date
  while (((Get-Date) - $started).TotalSeconds -lt $seconds) {
    if (Is-OwnRow $hwnd ([ElShots]::Caption($hwnd))) { return [math]::Round(((Get-Date) - $started).TotalSeconds, 1) }
    Start-Sleep -Milliseconds 100
  }
  return -1
}
# Waits until the stand-in has answered the Library (or the limit), then a moment for the page to draw it.
function Wait-Library([int]$seconds) {
  $deadline = (Get-Date).AddSeconds($seconds)
  while ((Get-Date) -lt $deadline) {
    if ((Get-Content $requests -ErrorAction SilentlyContinue) -match '"path":"/api/library"') { break }
    Start-Sleep -Milliseconds 250
  }
  Start-Sleep -Seconds 4
}
# The centre of one of the page's window buttons, counted from the window's end (1 Close, 2 Maximize, 3 Minimize):
# each 46 CSS px wide, the row 48 tall, flush with the window's end in English (WindowButtons.tsx).
function Button-Point($hwnd, [int]$fromEnd) {
  $c = [ElShots]::Client($hwnd)
  $s = Scale-Of $hwnd
  return @([int]($c[0] + $c[2] - (46 * $fromEnd - 23) * $s), [int]($c[1] + 24 * $s))
}
# The pointer where nothing answers it: the desktop beside the window, or else the row's empty middle.
function Park-Pointer($hwnd) {
  $f = [ElShots]::Frame($hwnd)
  $w = [ElShots]::Work($hwnd)
  if ($f[0] + $f[2] + 40 -lt $w[0] + $w[2]) { [ElShots]::Move($f[0] + $f[2] + 30, $w[1] + [int]($w[3] / 2)) }
  elseif ($f[0] - 40 -gt $w[0]) { [ElShots]::Move($f[0] - 30, $w[1] + [int]($w[3] / 2)) }
  else { [ElShots]::Move($f[0] + [int]($f[2] / 2), $f[1] + [int](24 * (Scale-Of $hwnd))) }
}
# The window in front with the keyboard: Windows' own way first, else a click on the row's empty middle (a drag region:
# a single click only activates it).
function Focus-Window($hwnd) {
  if ([ElShots]::Front($hwnd)) { return $true }
  $f = [ElShots]::Frame($hwnd)
  [ElShots]::Click($f[0] + [int]($f[2] / 2), $f[1] + [int](24 * (Scale-Of $hwnd)))
  Start-Sleep -Milliseconds 700
  return [ElShots]::IsForeground($hwnd)
}
# The window centred on its display at a size in CSS px, kept inside the work area.
function Fit($hwnd, [int]$cssW, [int]$cssH) {
  if ([ElShots]::Maximized($hwnd)) { $null = [ElShots]::Show($hwnd, 9); Start-Sleep -Milliseconds 600 }
  $s = Scale-Of $hwnd
  $w = [ElShots]::Work($hwnd)
  $width = [int][math]::Min($cssW * $s, $w[2] * 0.94)
  $height = [int][math]::Min($cssH * $s, $w[3] * 0.94)
  $null = [ElShots]::Place($hwnd, $w[0] + [int](($w[2] - $width) / 2), $w[1] + [int](($w[3] - $height) / 2), $width, $height)
  Start-Sleep -Milliseconds 800
}
# One picture of the window, and its line in the summary.
function Shot([string]$name, $hwnd, [string]$state, [string]$note = '', [switch]$AsIs) {
  $cleared = ''
  if (-not $AsIs) {
    if (Clear-PrivacyScreen) { $cleared = 'the first sign-in privacy screen came back and was closed before it' }
    $menu = Close-ShellMenus
    if ($menu) { $cleared = (@($cleared, "the shell's $menu was open and was closed before it") | Where-Object { $_ }) -join '; ' }
    $null = Focus-Window $hwnd
    Start-Sleep -Milliseconds 700
  }
  $file = "$name.png"
  $alone = Join-Path $Out "$name-printwindow.png"
  Remove-Item $alone -ErrorAction SilentlyContinue
  # The caption is read on both sides of the capture: the picture is of the first, and a switch while it was taken is
  # said (the window can change within milliseconds of showing).
  $captionPx = [ElShots]::Caption($hwnd)
  $shot = [ElShots]::Capture($hwnd, (Join-Path $Out $file), $alone)
  $s = Scale-Of $hwnd
  $captionAfter = [ElShots]::Caption($hwnd)
  $also = @($note, $cleared)
  if ($captionAfter -ne $captionPx) { $also += "the caption went from $captionPx to $captionAfter px while the picture was taken" }
  if ($shot.Covered -match 'WWAHost' -and (Clear-PrivacyScreen)) { $also += 'the first sign-in privacy screen lay over it and was closed after it' }
  $note = ($also | Where-Object { $_ }) -join '; '
  $entry = [pscustomobject][ordered]@{
    name = $name; file = $file
    printwindow = if (Test-Path $alone) { "$name-printwindow.png" } else { '' }
    rect = "$($shot.X), $($shot.Y), $($shot.W) x $($shot.H)"
    windowRect = ([ElShots]::WindowRect($hwnd) -join ', ')
    scale = "$([int]($s * 100)) %"
    theme = if ($script:light) { 'light' } else { 'dark' }
    ownRow = (Is-OwnRow $hwnd $captionPx); captionPx = $captionPx; captionAfterPx = $captionAfter
    state = $state; maximized = [ElShots]::Maximized($hwnd); foreground = [ElShots]::IsForeground($hwnd)
    method = $shot.Method; covered = $shot.Covered; printError = $shot.PrintError
    luma = $shot.Luma; topLuma = $shot.TopLuma; note = $note
  }
  $shots.Add($entry)
  Say "Shot $name`: $($entry.rect) at $($entry.scale), $($entry.theme), own row $($entry.ownRow) (caption $captionPx px), $state, foreground $($entry.foreground)$(if ($shot.Covered) { ", covered by $($shot.Covered)" })$(if ($note) { "; $note" })"
  return $entry
}
# Windows 11's image may show its first sign-in screen ("Choose privacy settings for your device", a CoreWindow of
# WWAHost, which has no main window for Get-Process) over every window, taking the clicks and the keys: closed, and kept
# from coming back. True if one was running.
function Clear-PrivacyScreen {
  $hosts = @(Get-Process -Name WWAHost -ErrorAction SilentlyContinue)
  if (-not $hosts.Count) { return $false }
  try {
    $oobe = 'HKLM:\SOFTWARE\Policies\Microsoft\Windows\OOBE'
    if (-not (Test-Path $oobe)) { $null = New-Item -Path $oobe -Force }
    Set-ItemProperty -Path $oobe -Name DisablePrivacyExperience -Value 1 -Type DWord
  } catch { Say "The privacy screen's policy could not be set: $($_.Exception.Message)" }
  $hosts | Stop-Process -Force -ErrorAction SilentlyContinue
  Say "Closed WWAHost ($($hosts.Count) process(es))."
  # The Start menu may open a moment later, as after a first sign-in: waited for a little, and closed.
  for ($i = 0; $i -lt 8; $i++) {
    Start-Sleep -Milliseconds 750
    if (Close-ShellMenus) { break }
  }
  return $true
}
# The Start menu (or search) open over everything, as Windows 11's image may leave it after its first sign-in: closed
# with Escape. What was open, or ''.
function Close-ShellMenus {
  $open = [ElShots]::ShellOpen()
  if (-not $open) { return '' }
  for ($i = 0; $i -lt 3 -and [ElShots]::ShellOpen(); $i++) {
    [ElShots]::Keys([byte[]]@(0x1B))
    Start-Sleep -Milliseconds 800
  }
  $left = [ElShots]::ShellOpen()
  Say "The shell's $open was open: Escape$(if ($left) { " did not close it ($left)" } else { ' closed it' })."
  return $open
}
# The app started again (a theme it doesn't follow while running): its window once it has its row and the Library.
function Restart-App {
  Stop-App $script:app
  $script:app = Start-App
  $hwnd = Wait-Main $script:app $Limit
  if ($hwnd -eq [IntPtr]::Zero) { throw "The main window did not show within $Limit s after a restart." }
  $null = Wait-OwnRow $hwnd 90
  Wait-Library 45
  Fit $hwnd 1100 740
  return $hwnd
}

# How one way of opening the window went: its own row from the first frame, after a switch, or never (a failure).
function Path-Result([string]$path, $firstShot, $hwnd, [int]$seconds) {
  if ($firstShot.ownRow) { $result = 'its own row from the first frame' }
  else {
    $switched = Wait-OwnRow $hwnd $seconds
    if ($switched -ge 0) { $result = "Windows' title bar first, its own row $switched s later" }
    else {
      $result = "Windows' title bar stayed: no own row $seconds s after the window showed"
      $failures.Add("$path`: Windows' title bar stayed above the page ($seconds s after the window showed).")
    }
  }
  Say "Title row, $path`: $result"
  return $result
}
# A display mode that offers `percent` scaling (the largest first), set; the offers seen, kept for the summary.
$offers = ''
function Mode-For([int]$percent) {
  $seen = @()
  foreach ($m in (Mode-List | Where-Object { $_.W * $_.H -ge 1280 * 1024 } | Sort-Object { $_.W * $_.H } -Descending)) {
    if (-not (Set-Resolution $m.W $m.H)) { continue }
    $offer = [ElShots]::Scale()
    if ($offer.Count -eq 0) { continue }
    $seen += "$($m.W)x$($m.H) up to $($offer[2]) %"
    if ($offer[2] -ge $percent) { $script:offers = $seen -join ', '; return $true }
  }
  $script:offers = $seen -join ', '
  $null = Set-Resolution 1920 1080
  return $false
}

try {
  # ---- The display: 1920 x 1080 at 100 % --------------------------------------------------------------------------
  Say "Display: $($startMode[0])x$($startMode[1]); modes: $modes"
  if (-not (Set-Resolution 1920 1080)) {
    $fallback = Mode-List | Where-Object { $_.W -le 1920 -and $_.H -le 1200 } | Sort-Object { $_.W * $_.H } | Select-Object -Last 1
    if ($fallback -and (Set-Resolution $fallback.W $fallback.H)) { Note "This runner has no 1920x1080: the pictures are at $($fallback.W)x$($fallback.H)." }
    else { $now = [ElShots]::Mode(); Note "The resolution could not be changed: the pictures are at $($now[0])x$($now[1])." }
  }
  $scale = [ElShots]::Scale()
  if ($scale.Count -eq 0) { Note 'Windows did not say the display scaling (DisplayConfigGetDeviceInfo): 150 % and 200 % are not tried.' }
  else {
    Say "Scaling: $($scale[0]) % (recommended $($scale[1]) %, offered $($scale[3])-$($scale[2]) %)"
    if ($scale[0] -ne 100) { $null = [ElShots]::SetScale(100); Start-Sleep -Seconds 2 }
  }
  $null = [ElShots]::SnapOn()
  # Windows 11: Snap Layouts when the pointer rests on Maximize (its default, said again). No toasts over the pictures.
  $advanced = 'HKCU:\Software\Microsoft\Windows\CurrentVersion\Explorer\Advanced'
  if (Test-Path $advanced) { Set-ItemProperty -Path $advanced -Name EnableSnapAssistFlyout -Value 1 -Type DWord }
  $push = 'HKCU:\Software\Microsoft\Windows\CurrentVersion\PushNotifications'
  if (-not (Test-Path $push)) { $null = New-Item -Path $push -Force }
  Set-ItemProperty -Path $push -Name ToastEnabled -Value 0 -Type DWord
  Set-AppTheme $true

  # ---- The stand-in server and the signed-in device ---------------------------------------------------------------
  $bytes = [byte[]]::new(24)
  [System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
  $token = -join ($bytes | ForEach-Object { $_.ToString('x2') })
  if ($env:GITHUB_ACTIONS -eq 'true') { Write-Host "::add-mask::$token" }
  Remove-Item $requests, $readyFile -ErrorAction SilentlyContinue
  $start = [System.Diagnostics.ProcessStartInfo]::new((Get-Command node).Source)
  foreach ($arg in @($standIn, '--samples', $samples, '--log', $requests, '--ready', $readyFile)) { $start.ArgumentList.Add($arg) }
  $start.UseShellExecute = $false
  $start.CreateNoWindow = $true
  $start.RedirectStandardOutput = $true
  $start.RedirectStandardError = $true
  # The token reaches the stand-in in its own environment only.
  $start.Environment['SHOTS_TOKEN'] = $token
  $server = [System.Diagnostics.Process]::Start($start)
  $deadline = (Get-Date).AddSeconds(30)
  while (-not (Test-Path $readyFile)) {
    if ($server.HasExited) { throw "The stand-in server stopped: $($server.StandardError.ReadToEnd()) $(Get-Content $requests -Raw -ErrorAction SilentlyContinue)" }
    if ((Get-Date) -gt $deadline) { throw 'The stand-in server did not start within 30 s.' }
    Start-Sleep -Milliseconds 200
  }
  $port = (Get-Content $readyFile -Raw | ConvertFrom-Json).port
  $serverUrl = "http://127.0.0.1:$port"
  Say "Stand-in server: $serverUrl"

  $null = & cmdkey "/generic:$target" '/user:device-token' "/pass:$token"
  $stored = [ElShots]::CheckCredential($target, 'device-token', $token)
  $facts.credential = "cmdkey: $stored"
  if ($stored -ne 'ok') {
    if (-not [ElShots]::WriteCredential($target, 'device-token', $token)) { throw 'The device token could not be stored in Credential Manager.' }
    $stored = [ElShots]::CheckCredential($target, 'device-token', $token)
    if ($stored -ne 'ok') { throw "The device token does not read back from Credential Manager: $stored" }
    $facts.credential += ', CredWrite: ok'
  }
  Say "Device token in Credential Manager: $($facts.credential)"

  $dataDir = Join-Path $env:APPDATA 'com.echoledger.desktop'
  $null = New-Item -ItemType Directory -Force -Path $dataDir
  $settings = [ordered]@{
    serverUrl = $serverUrl
    pins = @()
    deviceId = '01shotswindowsrunner0000'
    deviceName = 'Windows runner'
    signInId = [guid]::NewGuid().ToString()
    onboardingDone = $true
    consentAcknowledged = $true
    closeTipShown = $true
    trayTipShown = $true
    shareNotice = $false
    privateCallsMigrated = $true
    privateCallsNotice = $false
    afterCallNotice = $false
    autoMode = $false
    autostart = $false
    appLock = $false
    screenMoments = $false
    sendDiagnostics = $false
    activityNotifications = $false
  }
  $settings | ConvertTo-Json -Depth 5 | Set-Content -Path (Join-Path $dataDir 'settings.json') -Encoding utf8NoBOM
  $appVersion = ((Get-Item $Exe).VersionInfo.ProductVersion -split '[ +]')[0]
  $check = [ordered]@{
    checks = @([ordered]@{ at = [DateTime]::UtcNow.ToString('o'); osBuild = "10.0.$($version.Build)"; appVersion = $appVersion; result = 'pass'; reason = $null; methods = @(); why = 'first' })
    guided = @()
  }
  $check | ConvertTo-Json -Depth 5 | Set-Content -Path (Join-Path $dataDir 'share-check.json') -Encoding utf8NoBOM
  $facts.app = "$([System.IO.Path]::GetFileName($Exe)) $appVersion"

  if (Clear-PrivacyScreen) { Note "This runner's first sign-in privacy screen (WWAHost) was running: it was closed before the app started." }

  # ---- A. A cold start: the window is built before the config answer (all flags off), which then turns the row on --
  $app = Start-App
  $hwnd = Wait-Main $app $Limit
  if ($hwnd -eq [IntPtr]::Zero) { throw "The main window did not show within $Limit s." }
  $first = Shot '01-first-frame' $hwnd 'a cold start: as it first shows' -AsIs
  $facts.coldStart = Path-Result 'cold start' $first $hwnd 20
  Wait-Library 45
  Say ([ElShots]::Windows([uint32]$app.Id))
  Park-Pointer $hwnd
  $null = Shot '02-cold-start' $hwnd 'a cold start, once the config answer is in'

  # ---- B. Closed with the page's own Close, and opened again: built with the flags known (wintitle.rs on_builder) ----
  $null = Focus-Window $hwnd
  $point = Button-Point $hwnd 1
  [ElShots]::Click($point[0], $point[1])
  $deadline = (Get-Date).AddSeconds(10)
  while ((Get-Date) -lt $deadline -and [ElShots]::FindMain([uint32]$app.Id) -ne [IntPtr]::Zero -and [ElShots]::Visible([ElShots]::FindMain([uint32]$app.Id))) { Start-Sleep -Milliseconds 100 }
  $gone = [ElShots]::FindMain([uint32]$app.Id)
  if ($gone -ne [IntPtr]::Zero -and [ElShots]::Visible($gone)) {
    Note "A click on the page's Close button (at $($point -join ', ')) did not close the window: Alt+F4 instead."
    $null = Focus-Window $gone
    [ElShots]::Keys([byte[]](0x12, 0x73))
    Start-Sleep -Seconds 2
  } else { $facts.close = "the page's Close button closed the window" }
  Start-Sleep -Seconds 2
  # As a person opens it again from the Start menu: a second start hands over to the running app (single instance).
  $again = Start-Process -FilePath $Exe -PassThru
  $hwnd = Wait-Main $app $Limit
  if ($hwnd -eq [IntPtr]::Zero) { throw "The main window did not show again within $Limit s after a second start." }
  $reopened = Shot '03-reopened-first-frame' $hwnd 'opened again: as it first shows' -AsIs
  $facts.reopened = Path-Result 'opened again' $reopened $hwnd 20
  if (-not $again.WaitForExit(20000)) { Note 'The second start was still running after 20 s (it hands over to the running app and ends).' }
  Start-Sleep -Seconds 4

  # ---- Light, as it opens again --------------------------------------------------------------------------------------
  Park-Pointer $hwnd
  $lightShot = Shot '04-light' $hwnd 'opened again, restored'

  # ---- The page's own Maximize button, then Restore Down ------------------------------------------------------------
  $null = Focus-Window $hwnd
  $point = Button-Point $hwnd 2
  [ElShots]::Click($point[0], $point[1])
  $deadline = (Get-Date).AddSeconds(5)
  while (-not [ElShots]::Maximized($hwnd) -and (Get-Date) -lt $deadline) { Start-Sleep -Milliseconds 100 }
  $how = "maximized by a click on the page's Maximize button"
  if (-not [ElShots]::Maximized($hwnd)) {
    Note "A click on the page's Maximize button (at $($point -join ', ')) did not maximize the window: ShowWindow was used for the picture."
    $null = [ElShots]::Show($hwnd, 3)
    $how = 'maximized by ShowWindow (the button click did nothing)'
  }
  Park-Pointer $hwnd
  Start-Sleep -Milliseconds 900
  $null = Shot '05-maximized' $hwnd $how
  $point = Button-Point $hwnd 2
  [ElShots]::Click($point[0], $point[1])
  $deadline = (Get-Date).AddSeconds(5)
  while ([ElShots]::Maximized($hwnd) -and (Get-Date) -lt $deadline) { Start-Sleep -Milliseconds 100 }
  $how = "restored by a click on the page's Restore Down button"
  if ([ElShots]::Maximized($hwnd)) {
    Note "A click on the page's Restore Down button (at $($point -join ', ')) did not restore the window: ShowWindow was used for the picture."
    $null = [ElShots]::Show($hwnd, 9)
    $how = 'restored by ShowWindow (the button click did nothing)'
  }
  Park-Pointer $hwnd
  Start-Sleep -Milliseconds 900
  $null = Shot '06-restored' $hwnd $how

  # ---- Win+Left -----------------------------------------------------------------------------------------------------
  $focused = Focus-Window $hwnd
  [ElShots]::Keys([byte[]](0x5B, 0x25))
  Start-Sleep -Seconds 2
  $after = [ElShots]::Frame($hwnd)
  $work = [ElShots]::Work($hwnd)
  $snapped = [math]::Abs($after[0] - $work[0]) -le 12 -and [math]::Abs($after[2] - $work[2] / 2) -le 24 -and [math]::Abs($after[3] - $work[3]) -le 24
  $how = if ($snapped) { 'snapped to the left half by Win+Left' } else { "Win+Left did not snap it (frame $($after -join ', '), work area $($work -join ', '), foreground $focused)" }
  if (-not $snapped) { Note "Win+Left did not snap the window to the left half on this runner (the window had the keyboard: $focused)." }
  Park-Pointer $hwnd
  $null = Shot '07-snapped-left' $hwnd $how -AsIs
  Say "Windows over it after Win+Left: $([ElShots]::Over($hwnd))"
  Fit $hwnd 1100 740

  # ---- The pointer resting on Maximize (Snap Layouts on Windows 11) -------------------------------------------------
  $null = Focus-Window $hwnd
  $point = Button-Point $hwnd 2
  [ElShots]::Move($point[0] - 40, $point[1] + 30)
  Start-Sleep -Milliseconds 300
  [ElShots]::Move($point[0] - 4, $point[1])
  Start-Sleep -Milliseconds 200
  [ElShots]::Move($point[0], $point[1])
  Start-Sleep -Milliseconds 2500
  $flyout = [ElShots]::Over($hwnd)
  $null = Shot '08-hover-maximize' $hwnd 'restored, the pointer resting on Maximize' $(if ($flyout) { "windows over it: $flyout" } else { 'no other window over it (no Snap Layouts flyout)' }) -AsIs
  Park-Pointer $hwnd
  Start-Sleep -Milliseconds 800

  # ---- Dark: Windows' app theme, which the app follows; opened again if the running page doesn't ------------------
  Set-AppTheme $false
  Start-Sleep -Seconds 3
  Park-Pointer $hwnd
  $dark = Shot '09-dark' $hwnd 'restored'
  $live = $dark.luma -lt $lightShot.luma - 30
  if (-not $live) {
    Say "The running page did not turn dark (mean brightness $($dark.luma) against $($lightShot.luma) in light): the app is started again."
    $shots.RemoveAt($shots.Count - 1)
    $hwnd = Restart-App
    Park-Pointer $hwnd
    $null = Shot '09-dark' $hwnd 'restored, the app started again in dark'
  }
  Set-AppTheme $true
  Start-Sleep -Seconds 3
  if (-not $live) { $hwnd = Restart-App }

  # ---- 150 % and 200 % display scaling, changed while the app runs --------------------------------------------------
  foreach ($percent in 150, 200) {
    if ($scale.Count -eq 0) { break }
    $name = if ($percent -eq 150) { '10-scale-150' } else { '11-scale-200' }
    if ($percent -eq 200) {
      $null = [ElShots]::SetScale(100); Start-Sleep -Seconds 2
      $null = Mode-For $percent
    }
    $result = [ElShots]::SetScale($percent)
    Start-Sleep -Seconds 3
    $now = [ElShots]::Scale()
    $dpi = [ElShots]::Dpi($hwnd)
    $mode = [ElShots]::Mode()
    if ($now.Count -eq 0 -or $dpi -ne [int](96 * $percent / 100)) {
      Note "$percent % was refused at $($mode[0])x$($mode[1]) (DisplayConfigSetDeviceInfo $result; the window at $dpi dpi; Windows offers up to $(if ($now.Count) { $now[2] } else { '?' }) % there$(if ($percent -eq 200) { ", and no more at any of this display's modes: $($script:offers)" })). No $percent % picture."
      continue
    }
    Fit $hwnd 1100 740
    Park-Pointer $hwnd
    $null = Shot $name $hwnd "restored, $($mode[0])x$($mode[1]), changed while the app ran"
  }
  if ($scale.Count) { $null = [ElShots]::SetScale(100); Start-Sleep -Seconds 2 }
  $null = Set-Resolution 1920 1080

  # ---- C. A cold start with a slow server: the window is open when the config answer turns the row on (every config
  # answer is held until 15 s from now) -----------------------------------------------------------------------------
  Stop-App $app
  $null = Invoke-RestMethod -Method Post -Uri "$serverUrl/__shots/config-delay?ms=15000" -Headers @{ Authorization = "Bearer $token" }
  $app = Start-App
  $hwnd = Wait-Main $app $Limit
  if ($hwnd -eq [IntPtr]::Zero) { throw "The main window did not show within $Limit s (slow server)." }
  $slow = Shot '12-slow-server-first-frame' $hwnd 'a cold start, the config answer 15 s late: as it first shows' -AsIs
  $facts.slowServer = Path-Result 'cold start, slow server' $slow $hwnd 45
  Start-Sleep -Seconds 3
  Park-Pointer $hwnd
  $null = Shot '13-slow-server' $hwnd 'a cold start, once the late config answer is in'
} catch {
  $failures.Add("$($_.Exception.Message)")
  Write-Host "::error title=Title row pictures::$($_.Exception.Message)"
  Write-Host $_.ScriptStackTrace
} finally {
  if ($app) { try { Say ([ElShots]::Windows([uint32]$app.Id)) } catch { } }
  Stop-App $app
  if ($scale.Count) { $null = [ElShots]::SetScale(100) }
  $null = Set-Resolution $startMode[0] $startMode[1]
  if ($server -and -not $server.HasExited) { $server.Kill() }
  $null = & cmdkey "/delete:$target"
  Set-AppTheme $true

  # The app's own lines, for the log only.
  Get-ChildItem $temp -Filter 'wintitle-app-*-err.txt' -ErrorAction SilentlyContinue | ForEach-Object {
    Say "---- $($_.Name) (its last 80 lines)"
    Get-Content $_.FullName -Tail 80 | ForEach-Object { Say $_ }
  }

  # What the app asked the stand-in.
  $asked = @(Get-Content $requests -ErrorAction SilentlyContinue | ForEach-Object { try { $_ | ConvertFrom-Json } catch { } } | Where-Object { $_.PSObject.Properties['method'] -and $_.path -notlike '/__shots/*' })
  $errors = @(Get-Content $requests -ErrorAction SilentlyContinue | Where-Object { $_ -match '"error"' })
  foreach ($e in $errors) { Note "The stand-in server: $e" }
  $byPath = @($asked | Group-Object { "$($_.method) $($_.path -replace '/[0-9A-Za-z_-]{16,}(?=/|$)', '/{id}')" } | Sort-Object Name)
  $unknown = @($asked | Where-Object { $_.status -eq 404 } | ForEach-Object { "$($_.method) $($_.path)" } | Sort-Object -Unique)
  $refused = @($asked | Where-Object { $_.status -eq 401 } | ForEach-Object { "$($_.method) $($_.path)" } | Sort-Object -Unique)
  if ($refused.Count) { Note "The stand-in refused the app's token for: $($refused -join ', ')" }

  $report = [ordered]@{
    facts = $facts; shots = $shots; notes = $notes; failures = $failures
    requests = @($byPath | ForEach-Object { [ordered]@{ request = $_.Name; count = $_.Count; status = (@($_.Group.status | Sort-Object -Unique) -join '/') } })
    unknown = $unknown
  }
  $report | ConvertTo-Json -Depth 6 | Set-Content -Path (Join-Path $Out 'shots.json') -Encoding utf8NoBOM
  if (Test-Path $requests) { Copy-Item $requests (Join-Path $Out 'requests.jsonl') }

  $md = [System.Text.StringBuilder]::new()
  $null = $md.AppendLine("### Title row pictures: $Runner")
  $null = $md.AppendLine()
  $null = $md.AppendLine("$($facts.windows); $($facts.app). Display modes: $($facts.modes).")
  $null = $md.AppendLine()
  $null = $md.AppendLine("Device token: $($facts.credential). Close: $($facts.close).")
  $null = $md.AppendLine()
  $null = $md.AppendLine('The title row:')
  $null = $md.AppendLine("- a cold start (the config answered at once): $($facts.coldStart)")
  $null = $md.AppendLine("- closed and opened again (built with the flags known): $($facts.reopened)")
  $null = $md.AppendLine("- a cold start with a slow server (the config answer 15 s late): $($facts.slowServer)")
  $null = $md.AppendLine()
  $null = $md.AppendLine('| Picture | Window (x, y, w x h px) | Scale | Theme | Own row | State | Capture | Note |')
  $null = $md.AppendLine('| --- | --- | --- | --- | --- | --- | --- | --- |')
  foreach ($s in $shots) {
    $own = if ($s.ownRow) { 'yes' } else { "no (caption $($s.captionPx) px)" }
    $capture = $s.method + $(if ($s.covered) { ": $($s.covered)" } else { '' }) + $(if ($s.printError) { " ($($s.printError))" } else { '' })
    $null = $md.AppendLine("| ``$($s.file)`` | $($s.rect) | $($s.scale) | $($s.theme) | $own | $($s.state) | $capture | $($s.note) |")
  }
  $null = $md.AppendLine()
  if ($notes.Count) {
    $null = $md.AppendLine('What did not work here:')
    foreach ($n in $notes) { $null = $md.AppendLine("- $n") }
    $null = $md.AppendLine()
  }
  if ($failures.Count) {
    $null = $md.AppendLine('Failed:')
    foreach ($n in $failures) { $null = $md.AppendLine("- $n") }
    $null = $md.AppendLine()
  }
  $unknownText = if ($unknown.Count) { ($unknown | ForEach-Object { '`' + $_ + '`' }) -join ', ' } else { 'none' }
  $null = $md.AppendLine("Paths the app asked for that have no sample (answered 404): $unknownText.")
  $null = $md.AppendLine()
  $null = $md.AppendLine("<details><summary>Every request ($($asked.Count))</summary>")
  $null = $md.AppendLine()
  foreach ($g in $byPath) { $null = $md.AppendLine("- ``$($g.Name)`` x$($g.Count): $(@($g.Group.status | Sort-Object -Unique) -join '/')") }
  $null = $md.AppendLine()
  $null = $md.AppendLine('</details>')
  $summary = $md.ToString()
  Say $summary
  if ($env:GITHUB_STEP_SUMMARY) { Add-Content -Path $env:GITHUB_STEP_SUMMARY -Value $summary -Encoding utf8NoBOM }
}
if ($failures.Count) { exit 1 }
