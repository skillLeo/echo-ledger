# What the real-window tests ask of a Windows computer:
#   -Windows <process id>            the windows of that program that are on the screen
#   -Hold <process id>, -Let <id>    a program and all it started stand still, and go on
#   -Microphone off|on               the virtual cable's microphone is pulled out, and plugged in again
#   -KillPages <process id>          the processes that draw that program's pages are ended: {"pages": how many, "at": when, in ms}
param([int]$Windows, [int]$Hold, [int]$Let, [string]$Microphone, [int]$KillPages)
$ErrorActionPreference = 'Stop'
if ($env:GITHUB_ACTIONS -ne 'true' -or $env:RUNNER_ENVIRONMENT -ne 'github-hosted') { throw "This changes the computer's sound and ends programs: it runs on a machine of GitHub's only." }
Add-Type -TypeDefinition @'
using System; using System.Collections.Generic; using System.Runtime.InteropServices;
public static class Computer {
    delegate bool Each(IntPtr window, IntPtr extra);
    [StructLayout(LayoutKind.Sequential)] struct Rect { public int Left, Top, Right, Bottom; }
    [DllImport("user32.dll")] static extern bool EnumWindows(Each each, IntPtr extra);
    [DllImport("user32.dll")] static extern uint GetWindowThreadProcessId(IntPtr window, out uint process);
    [DllImport("user32.dll")] static extern bool IsWindowVisible(IntPtr window);
    [DllImport("user32.dll")] static extern bool GetWindowRect(IntPtr window, out Rect rect);
    [DllImport("user32.dll")] static extern int GetWindowLong(IntPtr window, int index);
    [DllImport("user32.dll")] static extern bool SetProcessDPIAware();
    [DllImport("dwmapi.dll")] static extern int DwmGetWindowAttribute(IntPtr window, int attribute, out int value, int size);
    [DllImport("ntdll.dll")] public static extern int NtSuspendProcess(IntPtr process);
    [DllImport("ntdll.dll")] public static extern int NtResumeProcess(IntPtr process);
    public static string List(int pid) {
        SetProcessDPIAware(); var found = new List<string>();
        EnumWindows(delegate(IntPtr window, IntPtr extra) {
            uint process; GetWindowThreadProcessId(window, out process); int cloaked;
            if (process != pid || !IsWindowVisible(window) || (DwmGetWindowAttribute(window, 14, out cloaked, 4) == 0 && cloaked != 0)) return true;
            Rect r; GetWindowRect(window, out r);
            found.Add(string.Format("{{\"x\":{0},\"y\":{1},\"width\":{2},\"height\":{3},\"onTop\":{4}}}", r.Left, r.Top, r.Right - r.Left, r.Bottom - r.Top, (GetWindowLong(window, -20) & 8) != 0 ? "true" : "false"));
            return true;
        }, IntPtr.Zero);
        return "[" + string.Join(",", found) + "]";
    }
}
'@
function Family([int]$root) {
  $all = Get-CimInstance Win32_Process
  $family = @($root)
  for ($i = 0; $i -lt $family.Count; $i++) { $family += @($all | Where-Object { $_.ParentProcessId -eq $family[$i] -and $_.ProcessId -notin $family } | ForEach-Object { [int]$_.ProcessId }) }
  $family
}
if ($Windows) { [Computer]::List($Windows) }
if ($Hold) { foreach ($id in Family $Hold) { $null = [Computer]::NtSuspendProcess((Get-Process -Id $id).Handle) }; 'ok' }
if ($Let) { foreach ($id in Family $Let) { $null = [Computer]::NtResumeProcess((Get-Process -Id $id).Handle) }; 'ok' }
if ($Microphone) {
  $ends = @(Get-PnpDevice -Class AudioEndpoint | Where-Object { $_.FriendlyName -like 'CABLE Output*' })
  if (-not $ends) { throw 'There is no microphone of the virtual cable.' }
  if ($Microphone -eq 'off') { $ends | Disable-PnpDevice -Confirm:$false } else { $ends | Enable-PnpDevice -Confirm:$false }
  'ok'
}
if ($KillPages) {
  $family = Family $KillPages
  $pages = @(Get-CimInstance Win32_Process -Filter "Name = 'msedgewebview2.exe'" | Where-Object { [int]$_.ProcessId -in $family -and $_.CommandLine -like '*--type=renderer*' })
  # Finding them took a second or two: the time is the one right before they end.
  $at = [DateTimeOffset]::UtcNow.ToUnixTimeMilliseconds()
  if ($pages) { Stop-Process -Id @($pages.ProcessId) -Force }
  "{""pages"":$($pages.Count),""at"":$at}"
}
