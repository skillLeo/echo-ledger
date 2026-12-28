# What the real-window tests ask of a Windows computer:
#   -Windows <process id>            the windows of that program that are on the screen
#   -Hold <process id>, -Let <id>    a program and all it started stand still, and go on
#   -Microphone off|on               the virtual cable's microphone is pulled out, and plugged in again
#   -KillPages <process id>          the processes that draw that program's pages are ended: {"ended": which, "family": how many
#                                    processes the program and all it started are, "there": whether it still ran, "at": when, in ms}
#   -Reference <file> -Seconds <n>   the microphone is recorded beside the app, by Windows' own recorder: {"from": when, in ms}
#   -Ranks <process id> -Other <process id> -Seconds <n>   Windows' word for the priority of both, the priorities of the first one's
#                                    threads (how many have which), and its share of the whole processor for so long
#   -Memory <process id>             MB of that program alone, and of all it started (its pages): {"app": …, "page": …}
#   -SayYes <process id>             "Everybody said yes" is pressed in its call window, as a person does: "pressed" or "not there"
param([int]$SayYes, [int]$Memory, [int]$Windows, [int]$Hold, [int]$Let, [string]$Microphone, [int]$KillPages, [string]$Reference, [int]$Seconds, [int]$Ranks, [int]$Other)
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
if ($SayYes) {
  # Nobody is on this call: it is a sound file that plays on a machine of GitHub's.
  Add-Type -AssemblyName UIAutomationClient, UIAutomationTypes
  $element = [System.Windows.Automation.AutomationElement]
  $mine = New-Object System.Windows.Automation.PropertyCondition($element::ProcessIdProperty, $SayYes)
  $button = New-Object System.Windows.Automation.PropertyCondition($element::ControlTypeProperty, [System.Windows.Automation.ControlType]::Button)
  $answer = 'not there'
  # A page tells what stands in it only once somebody asked: the first look may find nothing.
  for ($i = 0; $i -lt 10 -and $answer -ne 'pressed'; $i++) {
    foreach ($window in $element::RootElement.FindAll([System.Windows.Automation.TreeScope]::Children, $mine)) {
      $yes = $window.FindAll([System.Windows.Automation.TreeScope]::Descendants, $button) | Where-Object { $_.Current.Name -like '*Everybody said yes' } | Select-Object -First 1
      if ($yes) { $yes.GetCurrentPattern([System.Windows.Automation.InvokePattern]::Pattern).Invoke(); $answer = 'pressed'; break }
    }
    if ($answer -ne 'pressed') { Start-Sleep -Milliseconds 500 }
  }
  $answer
}
if ($Memory) {
  $mb = @{}
  foreach ($id in Family $Memory) { $mb[$id] = (Get-Process -Id $id -ErrorAction SilentlyContinue).PrivateMemorySize64 / 1MB }
  $page = ($mb.GetEnumerator() | Where-Object { $_.Key -ne $Memory } | Measure-Object -Property Value -Sum).Sum
  # Not "}}}": Windows PowerShell reads its first two as a brace that belongs to the number's format, and writes "F1}".
  [string]::Format([cultureinfo]::InvariantCulture, '{{"app":{0:F1},"page":{1:F1} }}', $mb[$Memory], [double]$page)
}
if ($Hold) { foreach ($id in Family $Hold) { $null = [Computer]::NtSuspendProcess((Get-Process -Id $id).Handle) }; 'ok' }
if ($Let) { foreach ($id in Family $Let) { $null = [Computer]::NtResumeProcess((Get-Process -Id $id).Handle) }; 'ok' }
if ($Microphone) {
  $ends = @(Get-PnpDevice -Class AudioEndpoint | Where-Object { $_.FriendlyName -like 'CABLE Output*' })
  if (-not $ends) { throw 'There is no microphone of the virtual cable.' }
  if ($Microphone -eq 'off') { $ends | Disable-PnpDevice -Confirm:$false } else { $ends | Enable-PnpDevice -Confirm:$false }
  'ok'
}
if ($Reference) {
  # Windows' own recorder, with a priority above every other program: what is missing here was missing in the sound itself.
  (Get-Process -Id $PID).PriorityClass = 'High'
  Add-Type -Namespace El -Name Mci -MemberDefinition '[DllImport("winmm.dll", CharSet = CharSet.Unicode)] public static extern int mciSendString(string command, System.Text.StringBuilder answer, int length, IntPtr window);'
  function Mci([string]$command) { $wrong = [El.Mci]::mciSendString($command, $null, 0, [IntPtr]::Zero); if ($wrong) { throw "$($command.Split(' ')[0]): error $wrong" } }
  Mci 'open new type waveaudio alias reference'
  Mci 'set reference bitspersample 16 channels 1 samplespersec 16000 bytespersec 32000 alignment 2'
  Mci 'record reference'
  "{""from"":$([DateTimeOffset]::UtcNow.ToUnixTimeMilliseconds())}"
  Start-Sleep -Seconds $Seconds
  Mci 'stop reference'
  Mci "save reference ""$Reference"""
  Mci 'close reference'
}
if ($Ranks) {
  (Get-Process -Id $PID).PriorityClass = 'High'
  $one = Get-Process -Id $Ranks
  $threads = $one.Threads | Group-Object BasePriority | Sort-Object { [int]$_.Name } | ForEach-Object { "$($_.Name): $($_.Count)" }
  $answer = [ordered]@{ app = "$($one.PriorityClass)"; load = "$((Get-Process -Id $Other).PriorityClass)"; threads = $threads -join ', ' }
  $clock = [Diagnostics.Stopwatch]::StartNew(); $before = $one.TotalProcessorTime.TotalMilliseconds
  Start-Sleep -Seconds $Seconds
  $one.Refresh()
  $answer.percent = [Math]::Round(($one.TotalProcessorTime.TotalMilliseconds - $before) / $clock.ElapsedMilliseconds / [Environment]::ProcessorCount * 100, 2)
  $answer | ConvertTo-Json -Compress
}
if ($KillPages) {
  $family = Family $KillPages
  $pages = @(Get-CimInstance Win32_Process -Filter "Name = 'msedgewebview2.exe'" | Where-Object { [int]$_.ProcessId -in $family -and $_.CommandLine -like '*--type=renderer*' })
  # Finding them took a second or two: the time is the one right before they end.
  $at = [DateTimeOffset]::UtcNow.ToUnixTimeMilliseconds()
  $there = if (Get-Process -Id $KillPages -ErrorAction SilentlyContinue) { 'true' } else { 'false' }
  if ($pages) { Stop-Process -Id @($pages.ProcessId) -Force }
  "{""ended"":[$(@($pages | ForEach-Object { $_.ProcessId }) -join ',')],""family"":$($family.Count),""there"":$there,""at"":$at}"
}
