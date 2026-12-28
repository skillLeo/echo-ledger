# Who holds a program's file open: asked of Restart Manager, as Tauri's setup and uninstaller ask it before they touch
# EchoLedger's program (CheckIfAppIsRunning in its utils.nsh). Any process it names stops them, also one that is not
# EchoLedger. To be read into another script:
#   . "$PSScriptRoot/holders-windows.ps1"
Add-Type -TypeDefinition @'
using System;
using System.Runtime.InteropServices;

public static class EchoLedgerHolders {
  [StructLayout(LayoutKind.Sequential)]
  public struct Unique { public uint Id; public uint StartedLow; public uint StartedHigh; }

  [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
  public struct Found {
    public Unique Process;
    [MarshalAs(UnmanagedType.ByValTStr, SizeConst = 256)] public string Name;
    [MarshalAs(UnmanagedType.ByValTStr, SizeConst = 64)] public string Service;
    public int Kind;
    public uint Status;
    public uint Session;
    public int Restartable;
  }

  [DllImport("rstrtmgr.dll", CharSet = CharSet.Unicode)]
  static extern uint RmStartSession(out uint session, uint flags, System.Text.StringBuilder key);
  [DllImport("rstrtmgr.dll", CharSet = CharSet.Unicode)]
  static extern uint RmRegisterResources(uint session, uint files, string[] names, uint processes, IntPtr process, uint services, IntPtr service);
  [DllImport("rstrtmgr.dll")]
  static extern uint RmGetList(uint session, out uint needed, ref uint count, [In, Out] Found[] found, out uint reasons);
  [DllImport("rstrtmgr.dll")]
  static extern uint RmShutdown(uint session, uint flags, IntPtr progress);
  [DllImport("rstrtmgr.dll")]
  static extern uint RmEndSession(uint session);

  static uint Start(string file) {
    uint session;
    uint answer = RmStartSession(out session, 0, new System.Text.StringBuilder(33));
    if (answer != 0) throw new Exception("RmStartSession " + answer);
    answer = RmRegisterResources(session, 1, new[] { file }, 0, IntPtr.Zero, 0, IntPtr.Zero);
    if (answer != 0) { RmEndSession(session); throw new Exception("RmRegisterResources " + answer); }
    return session;
  }

  public static Found[] Of(string file) {
    uint session = Start(file);
    try {
      uint needed, reasons, count = 0;
      Found[] found = null;
      uint answer = RmGetList(session, out needed, ref count, found, out reasons);
      // ERROR_MORE_DATA: there are more than the list has room for.
      while (answer == 234) {
        count = needed;
        found = new Found[count];
        answer = RmGetList(session, out needed, ref count, found, out reasons);
      }
      if (answer != 0) throw new Exception("RmGetList " + answer);
      if (found == null) return new Found[0];
      Array.Resize(ref found, (int)count);
      return found;
    } finally { RmEndSession(session); }
  }

  // Has them all closed, by force after its own wait, as the uninstaller does. 0 when all are closed, else Windows' error.
  public static uint Close(string file) {
    uint session = Start(file);
    try {
      uint needed, reasons, count = 0;
      RmGetList(session, out needed, ref count, null, out reasons);
      return RmShutdown(session, 1, IntPtr.Zero);
    } finally { RmEndSession(session); }
  }
}
'@

# One line for each process that holds it: number, program, service, whose session, and what Restart Manager takes it for
# (1 and 2 a program with windows, 3 a service, 4 Explorer, 5 a console, 1000 one that must not be closed).
function Holders([string]$File) {
  if (-not (Test-Path $File)) { return @('the file is gone') }
  try { $found = [EchoLedgerHolders]::Of($File) } catch { return @("not known, $($_.Exception.InnerException.Message)") }
  @($found | ForEach-Object {
    $service = if ($_.Service) { ", service $($_.Service)" }
    $program = (Get-Process -Id $_.Process.Id -ErrorAction SilentlyContinue).ProcessName
    "$($_.Process.Id) $program ($($_.Name)$service, session $($_.Session), kind $($_.Kind), status $($_.Status))"
  })
}
