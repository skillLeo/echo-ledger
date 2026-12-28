# What the real-window tests do to a Windows computer's screen, on a machine of GitHub's:
#   -Modes                      the sizes this screen can have, as [[width, height], ...]
#   -Set <width>x<height>       gives it that size
#   -Corner <process id>        puts the call window into the far corner of the screen
#   -Shared <process id>        takes a picture of the whole screen and counts
#   -Picture <process id> -To <file>   keeps a picture of the place where the call window stands, and of nothing else
#   -Bar <process id> -To <file>   the same of its small bar
# Every answer is JSON.
#
# The whole screen is counted in memory, never saved, never printed, and the test refuses to start outside GitHub (the owner's screen
# is never read). What is printed are shares of colours: of a paper of one colour behind everything, of a small window of another
# colour that anybody may see, and of what stands where the call window is.
param([switch]$Modes, [string]$Set, [int]$Corner, [int]$Shared, [int]$Picture, [int]$Bar, [string]$To)
$ErrorActionPreference = 'Stop'
if ($env:GITHUB_ACTIONS -ne 'true' -or $env:RUNNER_ENVIRONMENT -ne 'github-hosted') { throw "This reads the whole screen and changes its size: it runs on a machine of GitHub's only." }
Add-Type -ReferencedAssemblies System.Windows.Forms, System.Drawing -TypeDefinition @'
using System; using System.Collections.Generic; using System.Drawing; using System.Drawing.Imaging; using System.Globalization; using System.Runtime.InteropServices; using System.Windows.Forms;
public static class Screens {
    delegate bool Each(IntPtr window, IntPtr extra);
    [StructLayout(LayoutKind.Sequential)] struct Rect { public int Left, Top, Right, Bottom; }
    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)] struct Mode {
        [MarshalAs(UnmanagedType.ByValTStr, SizeConst = 32)] public string Device; public short SpecVersion, DriverVersion, Size, DriverExtra; public int Fields;
        public int X, Y, Orientation, FixedOutput; public short Color, Duplex, YResolution, TTOption, Collate;
        [MarshalAs(UnmanagedType.ByValTStr, SizeConst = 32)] public string Form; public short LogPixels; public int BitsPerPel, Width, Height, Flags, Frequency, a, b, c, d, e, f, g, h;
    }
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern bool EnumDisplaySettings(string device, int number, ref Mode mode);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern int ChangeDisplaySettings(ref Mode mode, int flags);
    [DllImport("user32.dll")] static extern bool EnumWindows(Each each, IntPtr extra);
    [DllImport("user32.dll")] static extern uint GetWindowThreadProcessId(IntPtr window, out uint process);
    [DllImport("user32.dll")] static extern bool IsWindowVisible(IntPtr window);
    [DllImport("user32.dll")] static extern bool GetWindowRect(IntPtr window, out Rect rect);
    [DllImport("user32.dll")] static extern int GetWindowLong(IntPtr window, int index);
    [DllImport("user32.dll")] static extern bool SetWindowPos(IntPtr window, IntPtr after, int x, int y, int width, int height, uint flags);
    [DllImport("user32.dll")] static extern bool SetProcessDPIAware();
    static Mode New() { var mode = new Mode(); mode.Size = (short)Marshal.SizeOf(typeof(Mode)); return mode; }
    public static string List() {
        var all = new List<string>(); var mode = New();
        for (int i = 0; EnumDisplaySettings(null, i, ref mode); i++) { var one = "[" + mode.Width + "," + mode.Height + "]"; if (!all.Contains(one)) all.Add(one); }
        return "[" + string.Join(",", all) + "]";
    }
    public static string Resize(int width, int height) {
        var mode = New(); EnumDisplaySettings(null, -1, ref mode); mode.Width = width; mode.Height = height; mode.Fields = 0x80000 | 0x100000;
        int said = ChangeDisplaySettings(ref mode, 0); if (said != 0) throw new Exception("The screen did not take the size " + width + "x" + height + " (" + said + ").");
        EnumDisplaySettings(null, -1, ref mode); return "[" + mode.Width + "," + mode.Height + "]";
    }
    /// The call window of this program: on top of the others and never smaller than 800 x 500 (overlay/call/place.rs).
    static IntPtr Call(int pid, out Rectangle place) { return Own(pid, false, out place); }
    /// The call window, or the small bar that stands for it: 520 x 84 there, wider than any other small window of the app.
    static IntPtr Own(int pid, bool bar, out Rectangle place) {
        SetProcessDPIAware(); IntPtr found = IntPtr.Zero; var where = Rectangle.Empty;
        EnumWindows(delegate(IntPtr window, IntPtr extra) {
            uint process; GetWindowThreadProcessId(window, out process); Rect r;
            if (process != pid || !IsWindowVisible(window) || (GetWindowLong(window, -20) & 8) == 0 || !GetWindowRect(window, out r)) return true;
            int wide = r.Right - r.Left, high = r.Bottom - r.Top; if (bar ? wide < 500 || high >= wide / 4 : wide < 800 || high < 500) return true;
            found = window; where = Rectangle.FromLTRB(r.Left, r.Top, r.Right, r.Bottom); return false;
        }, IntPtr.Zero);
        place = where; if (found == IntPtr.Zero) throw new Exception(bar ? "The small bar is not on the screen." : "The call window is not on the screen."); return found;
    }
    public static string ToCorner(int pid) {
        Rectangle place; var window = Call(pid, out place); var screen = Screen.PrimaryScreen.Bounds;
        SetWindowPos(window, IntPtr.Zero, screen.Right - place.Width, screen.Bottom - place.Height, 0, 0, 0x1 | 0x4 | 0x10); return "\"ok\"";
    }
    [DllImport("gdi32.dll")] static extern bool BitBlt(IntPtr to, int x, int y, int width, int height, IntPtr from, int left, int top, int how);
    [DllImport("user32.dll")] static extern IntPtr GetDC(IntPtr window);
    [DllImport("user32.dll")] static extern int ReleaseDC(IntPtr window, IntPtr dc);
    // SRCCOPY and CAPTUREBLT, windows that stand in layers too, as an app that shares the screen asks for it. .NET's own
    // CopyFromScreen refuses the two together.
    static void Take(Bitmap picture, Point from) {
        using (var g = Graphics.FromImage(picture)) {
            var to = g.GetHdc(); var screen = GetDC(IntPtr.Zero);
            try { if (!BitBlt(to, 0, 0, picture.Width, picture.Height, screen, from.X, from.Y, 0x00CC0020 | 0x40000000)) throw new Exception("The screen was not copied."); }
            finally { ReleaseDC(IntPtr.Zero, screen); g.ReleaseHdc(to); }
        }
    }
    public static string Keep(int pid, bool bar, string file) {
        Rectangle call; Own(pid, bar, out call);
        using (var picture = new Bitmap(call.Width, call.Height, PixelFormat.Format32bppRgb)) {
            Take(picture, call.Location);
            picture.Save(file, ImageFormat.Png);
        }
        return "\"ok\"";
    }
    static Form Plain(Rectangle place, Color colour, bool onTop) {
        var form = new Form { FormBorderStyle = FormBorderStyle.None, StartPosition = FormStartPosition.Manual, Bounds = place, BackColor = colour, ShowInTaskbar = false, TopMost = onTop };
        form.Show(); form.Bounds = place; return form;
    }
    static double[] Share(BitmapData bits, Rectangle part, Color colour, params Rectangle[] without) {
        int all = 0, hits = 0, most = 0; var kinds = new Dictionary<int, int>(); part.Intersect(new Rectangle(0, 0, bits.Width, bits.Height));
        for (int y = part.Top; y < part.Bottom; y += 3) for (int x = part.Left; x < part.Right; x += 3) {
            bool skip = false; foreach (var one in without) if (one.Contains(x, y)) skip = true; if (skip) continue;
            int dot = Marshal.ReadInt32(bits.Scan0, y * bits.Stride + x * 4), r = (dot >> 16) & 255, g = (dot >> 8) & 255, b = dot & 255; all++;
            if (Math.Abs(r - colour.R) + Math.Abs(g - colour.G) + Math.Abs(b - colour.B) < 90) hits++;
            int kind = (r / 24) << 16 | (g / 24) << 8 | (b / 24), so; kinds.TryGetValue(kind, out so); kinds[kind] = so + 1; most = Math.Max(most, so + 1);
        }
        return all == 0 ? new double[] { 0, 0 } : new double[] { (double)hits / all, (double)most / all };
    }
    static void Wait(int ms) { for (var until = DateTime.UtcNow.AddMilliseconds(ms); DateTime.UtcNow < until; System.Threading.Thread.Sleep(20)) Application.DoEvents(); }
    public static string Count(int pid) {
        Rectangle call; Call(pid, out call); var screen = Screen.PrimaryScreen.Bounds; var small = Rectangle.Empty;
        foreach (int x in new[] { 40, screen.Width - 200 }) foreach (int y in new[] { 60, screen.Height - 210 }) { var one = new Rectangle(x, y, 160, 90); if (small.IsEmpty && !one.IntersectsWith(Rectangle.Inflate(call, 10, 10))) small = one; }
        if (small.IsEmpty) throw new Exception("There is no room beside the call window.");
        Color paper = Color.FromArgb(230, 20, 160), open = Color.FromArgb(20, 200, 40);
        using (var behind = Plain(screen, paper, false)) using (var control = Plain(small, open, true)) {
            Wait(1500);
            using (var picture = new Bitmap(screen.Width, screen.Height, PixelFormat.Format32bppRgb)) {
                Take(picture, screen.Location);
                var bits = picture.LockBits(new Rectangle(Point.Empty, picture.Size), ImageLockMode.ReadOnly, PixelFormat.Format32bppRgb);
                try {
                    var there = Share(bits, Rectangle.Inflate(call, -12, -12), paper); var seen = Share(bits, Rectangle.Inflate(small, -6, -6), open);
                    var around = Share(bits, Rectangle.Inflate(screen, 0, -80), paper, Rectangle.Inflate(call, 40, 40), Rectangle.Inflate(small, 4, 4));
                    return string.Format(CultureInfo.InvariantCulture, "[{{\"way\":\"BitBlt\",\"paper\":{0:0.###},\"one\":{1:0.###},\"control\":{2:0.###},\"around\":{3:0.###}}}]", there[0], there[1], seen[0], around[0]);
                } finally { picture.UnlockBits(bits); }
            }
        }
    }
}
'@
if ($Modes) { [Screens]::List() }
if ($Set) { $size = $Set.Split('x'); [Screens]::Resize([int]$size[0], [int]$size[1]) }
if ($Corner) { [Screens]::ToCorner($Corner) }
if ($Shared) { [Screens]::Count($Shared) }
if ($Picture) { [Screens]::Keep($Picture, $false, $To) }
if ($Bar) { [Screens]::Keep($Bar, $true, $To) }
