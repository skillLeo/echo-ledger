// What trial.ps1 needs from Windows: a hand on the mouse and the keyboard, the screen's scaling, a program that breaks in the
// middle, and a search for bytes that must not be left anywhere.
using System;
using System.Collections.Generic;
using System.IO;
using System.Runtime.InteropServices;
using System.Threading;

public static class Computer {
    [DllImport("user32.dll")] static extern bool SetCursorPos(int x, int y);
    [DllImport("user32.dll")] static extern void mouse_event(uint flags, int dx, int dy, uint data, UIntPtr extra);
    [DllImport("user32.dll")] static extern void keybd_event(byte key, byte scan, uint flags, UIntPtr extra);
    [DllImport("user32.dll")] static extern bool SetWindowPos(IntPtr window, IntPtr after, int x, int y, int width, int height, uint flags);
    [DllImport("user32.dll")] static extern bool ShowWindowAsync(IntPtr window, int how);
    [DllImport("user32.dll")] static extern int GetWindowLong(IntPtr window, int index);
    [DllImport("user32.dll")] static extern int GetSystemMetrics(int index);
    [DllImport("user32.dll")] static extern IntPtr SetThreadDpiAwarenessContext(IntPtr context);
    [DllImport("user32.dll")] public static extern IntPtr GetForegroundWindow();
    [DllImport("user32.dll")] public static extern bool OpenClipboard(IntPtr owner);
    [DllImport("user32.dll")] public static extern bool CloseClipboard();
    [DllImport("kernel32.dll")] static extern IntPtr CreateRemoteThread(IntPtr process, IntPtr security, UIntPtr stack, IntPtr start, IntPtr parameter, uint flags, IntPtr id);

    /// Every place on the screen in the screen's own points.
    public static void Exact() { SetThreadDpiAwarenessContext(new IntPtr(-4)); }
    public static int[] Screen() { return new[] { GetSystemMetrics(0), GetSystemMetrics(1) }; }

    public static void Click(double x, double y, int times) {
        SetCursorPos((int)x, (int)y);
        Thread.Sleep(150);
        for (int i = 0; i < times; i++) {
            mouse_event(2, 0, 0, 0, UIntPtr.Zero); Thread.Sleep(40);
            mouse_event(4, 0, 0, 0, UIntPtr.Zero); Thread.Sleep(60);
        }
    }
    public static void Key(byte key) { keybd_event(key, 0, 0, UIntPtr.Zero); Thread.Sleep(60); keybd_event(key, 0, 2, UIntPtr.Zero); }

    /// Puts a window above all others, and then among the usual ones again.
    public static void Raise(IntPtr window) { foreach (int after in new[] { -1, -2 }) SetWindowPos(window, new IntPtr(after), 0, 0, 0, 0, 0x13); }
    public static void Hide(IntPtr window) { ShowWindowAsync(window, 0); }
    public static bool AlwaysOnTop(IntPtr window) { return (GetWindowLong(window, -20) & 8) != 0; }

    /// Lets a program jump to where nothing is.
    public static bool Break(IntPtr process) { return CreateRemoteThread(process, IntPtr.Zero, UIntPtr.Zero, IntPtr.Zero, IntPtr.Zero, 0, IntPtr.Zero) != IntPtr.Zero; }

    /// How many files below a folder were written since then and could be read, and the ones that hold one of these parts.
    public static int Search(string root, DateTime since, byte[][] parts, List<string> holding, List<string> closed) {
        int looked = 0;
        var folders = new Stack<string>(new[] { root });
        while (folders.Count > 0) {
            string folder = folders.Pop();
            string[] files;
            try {
                foreach (var deeper in Directory.GetDirectories(folder)) if ((File.GetAttributes(deeper) & FileAttributes.ReparsePoint) == 0) folders.Push(deeper);
                files = Directory.GetFiles(folder);
            } catch (Exception) { continue; }
            foreach (var file in files) {
                try {
                    if (File.GetLastWriteTimeUtc(file) < since && File.GetCreationTimeUtc(file) < since) continue;
                    byte[] content;
                    using (var open = new FileStream(file, FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete)) {
                        if (open.Length > 500_000_000) { closed.Add(file + " (too large)"); continue; }
                        content = new byte[open.Length];
                        open.ReadExactly(content);
                    }
                    looked++;
                    foreach (var part in parts) if (new ReadOnlySpan<byte>(content).IndexOf(part) >= 0) { holding.Add(file); break; }
                } catch (Exception) { closed.Add(file); }
            }
        }
        return looked;
    }

    // The scaling of the screen, as the settings of Windows change it: measured from the one that Windows recommends.
    [StructLayout(LayoutKind.Sequential)] struct Id { public uint Low; public int High; }
    [StructLayout(LayoutKind.Sequential)] struct Get { public int type, size; public Id adapter; public uint id; public int min, now, max; }
    [StructLayout(LayoutKind.Sequential)] struct Set { public int type, size; public Id adapter; public uint id; public int now; }
    [DllImport("user32.dll")] static extern int GetDisplayConfigBufferSizes(uint flags, out uint paths, out uint modes);
    [DllImport("user32.dll")] static extern int QueryDisplayConfig(uint flags, ref uint paths, byte[] pathArray, ref uint modes, byte[] modeArray, IntPtr topology);
    [DllImport("user32.dll")] static extern int DisplayConfigGetDeviceInfo(ref Get packet);
    [DllImport("user32.dll")] static extern int DisplayConfigSetDeviceInfo(ref Set packet);
    static readonly int[] Steps = { 100, 125, 150, 175, 200, 225, 250 };
    static bool First(out Get found) {
        found = new Get { type = -3, size = Marshal.SizeOf(typeof(Get)) };
        uint paths, modes;
        if (GetDisplayConfigBufferSizes(2, out paths, out modes) != 0 || paths == 0) return false;
        var pathArray = new byte[paths * 72]; var modeArray = new byte[modes * 64];
        if (QueryDisplayConfig(2, ref paths, pathArray, ref modes, modeArray, IntPtr.Zero) != 0) return false;
        found.adapter.Low = BitConverter.ToUInt32(pathArray, 0); found.adapter.High = BitConverter.ToInt32(pathArray, 4); found.id = BitConverter.ToUInt32(pathArray, 8);
        return DisplayConfigGetDeviceInfo(ref found) == 0;
    }
    /// Asks for a scaling, and gives back the one that Windows then has (0: it does not say).
    public static int Scale(int percent) {
        Get get;
        if (!First(out get)) return 0;
        var set = new Set { type = -4, size = Marshal.SizeOf(typeof(Set)), adapter = get.adapter, id = get.id, now = Array.IndexOf(Steps, percent) + get.min };
        DisplayConfigSetDeviceInfo(ref set);
        Thread.Sleep(1500);
        int at = First(out get) ? get.now - get.min : -1;
        return at >= 0 && at < Steps.Length ? Steps[at] : 0;
    }
}
