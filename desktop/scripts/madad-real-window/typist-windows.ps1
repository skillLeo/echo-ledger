# Another program with a text field, and somebody who types into it: a window of its own (this process), and numbers sent as
# key presses to whatever is in front, until the file -Stop is there. Writes what was typed when, what the field holds, and
# each moment another program came to the front.
#   powershell -File typist-windows.ps1 -Out typed.json -Ready ready -Stop stop
param([Parameter(Mandatory = $true)][string]$Out, [Parameter(Mandatory = $true)][string]$Ready, [Parameter(Mandatory = $true)][string]$Stop)
$ErrorActionPreference = 'Stop'
if ($env:GITHUB_ACTIONS -ne 'true' -or $env:RUNNER_ENVIRONMENT -ne 'github-hosted') { throw "This types into whatever is in front: it runs on a machine of GitHub's only." }
Add-Type -ReferencedAssemblies System.Windows.Forms, System.Drawing -TypeDefinition @'
using System; using System.Collections.Generic; using System.Diagnostics; using System.Drawing; using System.IO; using System.Runtime.InteropServices; using System.Text; using System.Threading; using System.Windows.Forms;
public class Typist : Form {
    [DllImport("user32.dll")] static extern void keybd_event(byte vk, byte scan, uint flags, UIntPtr extra);
    [DllImport("user32.dll")] static extern byte MapVirtualKey(uint code, uint type);
    [DllImport("user32.dll")] static extern IntPtr GetForegroundWindow();
    [DllImport("user32.dll")] static extern bool SetForegroundWindow(IntPtr window);
    [DllImport("user32.dll")] static extern uint GetWindowThreadProcessId(IntPtr window, out uint process);
    [DllImport("user32.dll")] static extern bool SetCursorPos(int x, int y);
    [DllImport("user32.dll")] static extern void mouse_event(uint flags, uint x, uint y, uint data, UIntPtr extra);
    readonly TextBox field = new TextBox { Multiline = true, Dock = DockStyle.Fill, MaxLength = 0, Font = new Font("Consolas", 14) };
    readonly List<long> times = new List<long>(); readonly List<string> lost = new List<string>();
    readonly string outFile, ready, stop; IntPtr me; volatile bool done;
    static long Now() { return (long)(DateTime.UtcNow - new DateTime(1970, 1, 1, 0, 0, 0, DateTimeKind.Utc)).TotalMilliseconds; }
    static void Press(byte vk) { byte scan = MapVirtualKey(vk, 0); keybd_event(vk, scan, 0, UIntPtr.Zero); keybd_event(vk, scan, 2, UIntPtr.Zero); }
    static string Front() {
        uint process; GetWindowThreadProcessId(GetForegroundWindow(), out process);
        try { return Process.GetProcessById((int)process).ProcessName; } catch { return "no window"; }
    }
    public Typist(string outFile, string ready, string stop) {
        this.outFile = outFile; this.ready = ready; this.stop = stop;
        Text = "Somebody types here"; Size = new Size(700, 400); StartPosition = FormStartPosition.Manual; Location = new Point(40, 40); Controls.Add(field);
        Shown += delegate { me = Handle; field.Focus(); new Thread(Type) { IsBackground = true }.Start(); };
        FormClosing += delegate { done = true; };
    }
    void Type() {
        // Windows gives the front to a program that was just used: an Alt press makes this one it.
        for (int i = 0; i < 50 && GetForegroundWindow() != me; i++) {
            Press(0x12); SetForegroundWindow(me); Thread.Sleep(100);
            // The search of Windows 11 keeps the front all the same. A person closes it with Esc and clicks into their own program.
            if (i % 5 == 4 && GetForegroundWindow() != me) { Press(0x1B); Thread.Sleep(200); SetCursorPos(390, 240); mouse_event(2, 0, 0, 0, UIntPtr.Zero); mouse_event(4, 0, 0, 0, UIntPtr.Zero); Thread.Sleep(200); }
        }
        File.WriteAllText(ready, GetForegroundWindow() == me ? "in front" : "behind " + Front());
        new Thread(Watch) { IsBackground = true }.Start();
        while (!File.Exists(stop)) {
            foreach (char c in (10000 + times.Count).ToString()) { Press((byte)c); Thread.Sleep(12); }
            Press(0x20); times.Add(Now()); Thread.Sleep(12);
        }
        done = true; Thread.Sleep(500);
        string text = (string)Invoke(new Func<string>(delegate { return field.Text; }));
        File.WriteAllText(outFile, "{\"times\":[" + string.Join(",", times) + "],\"text\":\"" + text.Replace("\\", "\\\\").Replace("\"", "\\\"").Replace("\r", "").Replace("\n", " ").Replace("\t", " ") + "\",\"lostFront\":[" + string.Join(",", lost) + "]}");
        Invoke(new Action(Close));
    }
    void Watch() {
        bool was = true;
        while (!done) {
            bool now = GetForegroundWindow() == me;
            if (was && !now) lost.Add("{\"at\":" + Now() + ",\"to\":\"" + Front() + "\"}");
            was = now; Thread.Sleep(2);
        }
    }
}
'@
[System.Windows.Forms.Application]::EnableVisualStyles()
[System.Windows.Forms.Application]::Run((New-Object Typist($Out, $Ready, $Stop)))
