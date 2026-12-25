# Installs the Microsoft Store's MSIX of EchoLedger (desktop/scripts/make-msix.ps1) and proves, in the packaged app,
# each thing a package changes, with real checks: the app's own package check from inside the package
# (src-tauri/src/package_check.rs: identity, updater off, start at login, a global shortcut heard, the tray icon's place,
# sound with -Sound), then from outside: Windows' record of start at login, an echoledger:// link and the right-click
# "Transcribe with EchoLedger" each starting the packaged app with what they carry, Open with listing it, the smoke test
# and the Share Check (a protected window measured in a real capture) run as the packaged app, and the uninstall.
# The package check starts once this session's taskbar answers (Explorer started when none runs here): a session with
# no taskbar at all makes the tray icon's row info; an icon that is neither in the notification area nor in its hidden
# part, behind the small arrow, fails it.
# Writes a table of pass and FAIL rows to the job's summary and to -Report, and fails when any required row failed.
#   pwsh -File desktop/scripts/msix-check.ps1 -Msix EchoLedger-x64.msix -Cert EchoLedger-test.cer -IdentityName EchoLedger.Test [-Sound]
param(
  [Parameter(Mandatory = $true)][string]$Msix,
  [Parameter(Mandatory = $true)][string]$Cert,
  [Parameter(Mandatory = $true)][string]$IdentityName,
  # A virtual sound card is in place (install-test-audio.ps1): the sound rows must pass. Without it they are unproven.
  [switch]$Sound,
  # The build's PDB folder (the -pdb artifact): a crash's stack is read with function names.
  [string]$Pdb,
  [string]$Report = (Join-Path $(if ($env:RUNNER_TEMP) { $env:RUNNER_TEMP } else { [System.IO.Path]::GetTempPath() }) 'msix-check')
)
$ErrorActionPreference = 'Stop'
New-Item -ItemType Directory -Path $Report -Force | Out-Null
$build = [System.Environment]::OSVersion.Version.Build
$caption = (Get-CimInstance Win32_OperatingSystem).Caption
"Windows: $caption, build $build"

$rows = [System.Collections.Generic.List[object]]::new()
function Add-Row([string]$Feature, [string]$Result, [string]$Detail) {
  $rows.Add([pscustomobject]@{ Feature = $Feature; Result = $Result; Detail = ($Detail -replace '\|', '/' -replace '\r?\n', ' ') })
  "$Result  ${Feature}: $Detail"
}
function Pass-Or-Fail([bool]$ok) { if ($ok) { 'pass' } else { 'FAIL' } }

function Stop-EchoLedger {
  Get-Process -Name EchoLedger -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
  Start-Sleep -Seconds 2
}
# The packaged app started with `$Pattern` in its command line, within `$Seconds`: its process, or none.
function Wait-Started([string]$Pattern, [int]$Seconds = 60) {
  $deadline = (Get-Date).AddSeconds($Seconds)
  do {
    $found = Get-CimInstance Win32_Process -Filter "Name = 'EchoLedger.exe'" | Where-Object { $_.CommandLine -like "*$Pattern*" } | Select-Object -First 1
    if ($found) { return $found }
    Start-Sleep -Seconds 1
  } while ((Get-Date) -lt $deadline)
  $null
}
function In-Package($process) { $process -and $process.ExecutablePath -like '*\WindowsApps\*' }

# ---- Install, as the Store's package would be (its test certificate trusted first, as a sideload needs). ----------
# PowerShell 7 on Server 2022 cannot load the Appx module itself: then it runs in Windows PowerShell's compatibility session.
try { Import-Module Appx -ErrorAction Stop } catch { Import-Module Appx -UseWindowsPowerShell -WarningAction SilentlyContinue }
Import-Certificate -FilePath $Cert -CertStoreLocation Cert:\LocalMachine\TrustedPeople | Out-Null
Add-AppxPackage -Path $Msix
$package = Get-AppxPackage -Name $IdentityName
if (-not $package) { throw "The package $IdentityName is not installed." }
$family = $package.PackageFamilyName
Add-Row 'MSIX installs' 'pass' "$($package.PackageFullName), signed by the test certificate"
$alias = Join-Path $env:LOCALAPPDATA 'Microsoft\WindowsApps\EchoLedger.exe'
Add-Row 'execution alias' (Pass-Or-Fail (Test-Path $alias)) $alias

# ---- Sound: the tone, and the microphone answer a person gives once. -----------------------------------------------
$player = $null
if ($Sound) {
  # Windows asks the person once whether EchoLedger may use the microphone; this answers yes as they would.
  $consent = "HKCU:\Software\Microsoft\Windows\CurrentVersion\CapabilityAccessManager\ConsentStore\microphone\$family"
  $before = (Get-ItemProperty -Path $consent -Name Value -ErrorAction SilentlyContinue).Value
  New-Item -Path $consent -Force | Out-Null
  Set-ItemProperty -Path $consent -Name Value -Value 'Allow'
  # Settings' "Let apps access your microphone" for this person: a packaged app needs it too (run 51445620280: the
  # app's own row said Allow on Server 2022, and the microphone was still refused, "Access is denied").
  $user = 'HKCU:\Software\Microsoft\Windows\CurrentVersion\CapabilityAccessManager\ConsentStore\microphone'
  $userBefore = (Get-ItemProperty -Path $user -Name Value -ErrorAction SilentlyContinue).Value
  if ($userBefore -ne 'Allow') { Set-ItemProperty -Path $user -Name Value -Value 'Allow' }
  $machine = 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\CapabilityAccessManager\ConsentStore\microphone'
  $machineBefore = (Get-ItemProperty -Path $machine -Name Value -ErrorAction SilentlyContinue).Value
  if ($machineBefore -ne 'Allow') { New-Item -Path $machine -Force | Out-Null; Set-ItemProperty -Path $machine -Name Value -Value 'Allow' }
  Add-Row 'microphone consent' 'info' "was '$before' for the app, '$userBefore' for apps of this person and '$machineBefore' for the machine; answered Allow, as a person's yes would"

  # A 440 Hz tone, half loud, played over and over by a process of its own: "one app's sound".
  $rate = 48000; $count = $rate * 5
  $stream = [IO.MemoryStream]::new(); $writer = [IO.BinaryWriter]::new($stream)
  $writer.Write([Text.Encoding]::ASCII.GetBytes('RIFF')); $writer.Write([int](36 + $count * 2))
  $writer.Write([Text.Encoding]::ASCII.GetBytes('WAVEfmt ')); $writer.Write([int]16); $writer.Write([int16]1); $writer.Write([int16]1)
  $writer.Write([int]$rate); $writer.Write([int]($rate * 2)); $writer.Write([int16]2); $writer.Write([int16]16)
  $writer.Write([Text.Encoding]::ASCII.GetBytes('data')); $writer.Write([int]($count * 2))
  for ($i = 0; $i -lt $count; $i++) { $writer.Write([int16]([math]::Sin(2 * [math]::PI * 440 * $i / $rate) * 16000)) }
  $writer.Flush()
  $wav = Join-Path $Report 'tone.wav'
  [IO.File]::WriteAllBytes($wav, $stream.ToArray())
  $player = Start-Process -FilePath powershell.exe -ArgumentList '-NoProfile', '-Command', "`$p = New-Object System.Media.SoundPlayer '$wav'; `$p.PlayLooping(); Start-Sleep -Seconds 900" -PassThru -WindowStyle Hidden
  Start-Sleep -Seconds 3
  $env:ECHOLEDGER_PACKAGE_CHECK_TONE_PID = "$($player.Id)"
}

# ---- The taskbar, where the tray icon goes. -------------------------------------------------------------------------
# The app adds its tray icon to the taskbar's notification area as it starts, so there must be one: the check starts once
# the taskbar answers, within 60 s, Explorer started first when none runs in this session. Windows then shows the icon or
# puts it behind the small arrow, as it likes: the app's row says which.
Add-Type -TypeDefinition @'
using System;
using System.Runtime.InteropServices;
public static class TrayHost {
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern IntPtr FindWindow(string className, string windowName);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern IntPtr FindWindowEx(IntPtr parent, IntPtr after, string className, string windowName);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern IntPtr SendMessageTimeout(IntPtr hwnd, uint msg, UIntPtr wParam, IntPtr lParam, uint flags, uint timeout, out UIntPtr result);
    /// This session's taskbar (Shell_TrayWnd): "none", "busy" (no answer within `ms`), or "ready" once it answers, said
    /// with "(no TrayNotifyWnd)" when it has no notification area.
    public static string State(uint ms) {
        IntPtr taskbar = FindWindow("Shell_TrayWnd", null);
        if (taskbar == IntPtr.Zero) return "none";
        UIntPtr answer;
        if (SendMessageTimeout(taskbar, 0 /* WM_NULL */, UIntPtr.Zero, IntPtr.Zero, 0x2 /* SMTO_ABORTIFHUNG */, ms, out answer) == IntPtr.Zero) return "busy";
        return FindWindowEx(taskbar, IntPtr.Zero, "TrayNotifyWnd", null) == IntPtr.Zero ? "ready (no TrayNotifyWnd)" : "ready";
    }
}
'@
$session = [System.Diagnostics.Process]::GetCurrentProcess().SessionId
$shell = "Explorer runs in session $session"
if (-not (Get-Process -Name explorer -ErrorAction SilentlyContinue | Where-Object { $_.SessionId -eq $session })) {
  try { Start-Process explorer.exe; $shell = "no Explorer ran in session ${session}: started it" }
  catch { $shell = "no Explorer ran in session $session, and it did not start: $($_.Exception.Message)" }
}
$clock = [System.Diagnostics.Stopwatch]::StartNew()
do {
  $taskbar = [TrayHost]::State(1000)
  if ($taskbar -like 'ready*') { break }
  Start-Sleep -Milliseconds 500
} while ($clock.Elapsed.TotalSeconds -lt 60)
$trayHost = "$shell; taskbar: $taskbar after $('{0:0.0}' -f $clock.Elapsed.TotalSeconds) s"
"Tray host: $trayHost"

# ---- The app's own check, inside the package. -----------------------------------------------------------------------
$json = Join-Path $Report 'package-check.json'
# The results file goes in the environment (never on the command line) and must not exist yet.
Remove-Item $json -ErrorAction SilentlyContinue
$env:ECHOLEDGER_PACKAGE_CHECK_OUT = $json
$checkStarted = Get-Date
# A crash leaves a dump here (Windows Error Reporting's LocalDumps for EchoLedger.exe), read below with the debugger.
$dumps = Join-Path $Report 'dumps'
New-Item -ItemType Directory -Path $dumps -Force | Out-Null
$wer = 'HKLM:\SOFTWARE\Microsoft\Windows\Windows Error Reporting\LocalDumps\EchoLedger.exe'
New-Item -Path $wer -Force | Out-Null
Set-ItemProperty -Path $wer -Name DumpFolder -Value $dumps -Type ExpandString
Set-ItemProperty -Path $wer -Name DumpType -Value 1 -Type DWord
Set-ItemProperty -Path $wer -Name DumpCount -Value 3 -Type DWord
$process = Start-Process -FilePath $alias -ArgumentList '--smoke-test', '--package-check' -PassThru -RedirectStandardOutput (Join-Path $Report 'package-check-out.txt') -RedirectStandardError (Join-Path $Report 'package-check-err.txt')
$null = $process.Handle
if (-not $process.WaitForExit(180000)) { $process.Kill(); Add-Row 'package check' 'FAIL' 'still running after 180 s' }
$said = @(Get-Content (Join-Path $Report 'package-check-err.txt') -ErrorAction SilentlyContinue)
$said
# The results: from the file, or, when the process ended before writing it, from what it said as each check ended.
$results = $null
if (Test-Path $json) { $results = (Get-Content $json -Raw | ConvertFrom-Json).checks }
else {
  $results = @($said | ForEach-Object {
      if ($_ -match '^\[echoledger\] package check: (PASS|FAIL) (.+?): (.*)$') { [pscustomobject]@{ name = $Matches[2]; pass = ($Matches[1] -eq 'PASS'); detail = $Matches[3] } }
    })
  $last = @($said | Where-Object { $_ -match '^\[echoledger\] package check: checking ' } | ForEach-Object { $_ -replace '^\[echoledger\] package check: checking ', '' }) | Select-Object -Last 1
  # What Windows recorded of the end (Application Error, event 1000): the faulting module and offset.
  $crash = Get-WinEvent -FilterHashtable @{ LogName = 'Application'; Id = 1000; StartTime = $checkStarted } -ErrorAction SilentlyContinue |
    Where-Object { $_.Message -match 'EchoLedger' } | Select-Object -First 1
  $why = if ($crash) { (($crash.Message -split "`r?`n") | Where-Object { $_ -match 'Faulting module name|Exception code|Fault offset' }) -join '; ' } else { 'no crash record' }
  $step = @($said | Where-Object { $_ -match '^\[echoledger\] package check: step ' } | ForEach-Object { $_ -replace '^\[echoledger\] package check: step ', '' }) | Select-Object -Last 1
  # The crashing thread's stack, from the dump, with the build's PDB and Microsoft's symbols.
  Start-Sleep -Seconds 5
  $dump = Get-ChildItem $dumps -Filter '*.dmp' -ErrorAction SilentlyContinue | Sort-Object LastWriteTime | Select-Object -Last 1
  $cdb = @("${env:ProgramFiles(x86)}\Windows Kits\10\Debuggers\x64\cdb.exe", "$env:ProgramFiles\Windows Kits\10\Debuggers\x64\cdb.exe") | Where-Object { Test-Path $_ } | Select-Object -First 1
  $stack = 'no dump'
  if ($dump -and $cdb) {
    $symbols = "$(if ($Pdb) { "$Pdb;" })srv*$env:RUNNER_TEMP\symbols*https://msdl.microsoft.com/download/symbols"
    $read = & $cdb -z $dump.FullName -y $symbols -c '.ecxr; kn 25; q' 2>&1
    $read | Set-Content (Join-Path $Report 'crash-stack.txt')
    $frames = @($read | Where-Object { $_ -match '^[0-9a-f]{2} [0-9a-f`]+ [0-9a-f`]+ ' } | ForEach-Object { ($_ -split '\s+', 4)[3] } | Select-Object -First 8)
    $stack = if ($frames) { $frames -join ' < ' } else { 'dump read, no frames (crash-stack.txt)' }
  } elseif ($dump) { $stack = "a dump ($($dump.Name)) but no debugger" }
  Add-Row 'package check' 'FAIL' "ended with exit $($process.ExitCode) during '$last' (last step '$step') before writing its results; $why; stack: $stack"
}
$checked = @{}
if ($results) {
  foreach ($check in $results) {
    $checked[$check.name] = $check.pass
    $outcome = Pass-Or-Fail $check.pass
    $detail = $check.detail
    if ($check.name -eq 'notification') {
      # Not on the Store list: said, never failing the run.
      $outcome = if ($check.pass) { 'pass' } else { 'info' }
    } elseif ($check.name -match 'sound|microphone') {
      if (-not $Sound) { $outcome = 'unproven' }
      elseif ($check.name -like "one app's sound*" -and $build -lt 20348) { $outcome = 'info' }
    } elseif ($check.name -eq 'tray icon' -and -not $check.pass) {
      # No taskbar in the app's session through its own wait, none here before the check (after the wait above, which
      # starts Explorer when none runs) and none after it: the runner has nothing an icon could be placed in, which the
      # row says. A taskbar that is there without the icon, shown or behind the small arrow, fails, as does any other mix.
      $after = [TrayHost]::State(1000)
      $seen = "before the check: $trayHost; after it, taskbar: $after"
      if ($check.detail -like 'no tray host*' -and $taskbar -eq 'none' -and $after -eq 'none') {
        $outcome = 'info'
        $detail = "no tray host on this runner: $($check.detail -replace '^no tray host in this session: ', ''); $seen"
      } else { $detail = "$($check.detail); $seen" }
    }
    Add-Row $check.name $outcome $detail
  }
} elseif (Test-Path $json) {
  Add-Row 'package check' 'FAIL' "an empty results file (exit $($process.ExitCode))"
}

# Windows' own record of the StartupTask the check left on (2 = on).
$record = "HKCU:\Software\Classes\Local Settings\Software\Microsoft\Windows\CurrentVersion\AppModel\SystemAppData\$family\EchoLedgerStartup"
$state = (Get-ItemProperty -Path $record -Name State -ErrorAction SilentlyContinue).State
if (-not $checked['start at login']) { Add-Row "start at login, Windows' record" 'info' "State ${state}: the package check did not turn it on (see its row)" }
elseif ($null -eq $state) { Add-Row "start at login, Windows' record" 'info' "no record at $record" }
else { Add-Row "start at login, Windows' record" (Pass-Or-Fail ($state -eq 2)) "State $state (2 = on)" }

# ---- Links and files, as a person opens them. ---------------------------------------------------------------------
Stop-EchoLedger
$link = 'echoledger://open?link=https%3A%2F%2Fexample.test%2Fs%2Fmsixcheck'
Start-Process $link
$opened = Wait-Started 'echoledger://open'
Add-Row 'deep link (echoledger://)' (Pass-Or-Fail (In-Package $opened)) $(if ($opened) { "started $($opened.ExecutablePath) with $($opened.CommandLine)" } else { 'the packaged app did not start with the link' })
Stop-EchoLedger

$audio = Join-Path $Report 'msix check.m4a'
[IO.File]::WriteAllBytes($audio, [byte[]](0..255))
$item = (New-Object -ComObject Shell.Application).Namespace($Report).ParseName((Split-Path $audio -Leaf))
$verbs = @($item.Verbs())
$verb = $verbs | Where-Object { ($_.Name -replace '&', '') -eq 'Transcribe with EchoLedger' } | Select-Object -First 1
# Windows shows a packaged app's verbs on the menu only while it is the type's default app (which a script cannot set):
# the verb is proven as registered for the package and run as the menu runs it, through the package's own class.
$progIds = @(Get-Item 'Registry::HKEY_CLASSES_ROOT\.m4a\OpenWithProgids' -ErrorAction SilentlyContinue | ForEach-Object { $_.GetValueNames() } | Where-Object { $_ -like 'AppX*' })
$ours = $progIds | Where-Object { (Get-ItemProperty "Registry::HKEY_CLASSES_ROOT\$_\Application" -Name AppUserModelID -ErrorAction SilentlyContinue).AppUserModelID -like "$family!*" } | Select-Object -First 1
if ($ours -and (Test-Path "Registry::HKEY_CLASSES_ROOT\$ours\Shell\transcribe")) {
  Add-Type -TypeDefinition @'
using System;
using System.Runtime.InteropServices;
public static class ElVerb {
    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
    struct SHELLEXECUTEINFO {
        public int cbSize; public uint fMask; public IntPtr hwnd; public string lpVerb; public string lpFile; public string lpParameters;
        public string lpDirectory; public int nShow; public IntPtr hInstApp; public IntPtr lpIDList; public string lpClass; public IntPtr hkeyClass;
        public uint dwHotKey; public IntPtr hIcon; public IntPtr hProcess;
    }
    [DllImport("shell32.dll", CharSet = CharSet.Unicode, SetLastError = true)] static extern bool ShellExecuteEx(ref SHELLEXECUTEINFO info);
    /// The verb of the class `progId` on `file`, as Explorer's menu runs it (SEE_MASK_CLASSNAME | SEE_MASK_NOASYNC).
    public static int Run(string progId, string verb, string file) {
        var info = new SHELLEXECUTEINFO { cbSize = Marshal.SizeOf(typeof(SHELLEXECUTEINFO)), fMask = 0x1 | 0x100, lpVerb = verb, lpFile = file, lpClass = progId, nShow = 1 };
        return ShellExecuteEx(ref info) ? 0 : Marshal.GetLastWin32Error();
    }
}
'@
  $error32 = [ElVerb]::Run($ours, 'transcribe', $audio)
  $started = Wait-Started 'msix check.m4a'
  Add-Row 'file types: Transcribe with EchoLedger verb' (Pass-Or-Fail (In-Package $started)) $(if ($started) { "registered as $ours, started with $($started.CommandLine)" } else { "registered as $ours; ShellExecuteEx error $error32, the packaged app did not start with the file" })
} else {
  Add-Row 'file types: Transcribe with EchoLedger verb' 'FAIL' "not registered: .m4a's AppX classes $($progIds -join ', '), ours $ours"
}
Add-Row 'file types: Transcribe with EchoLedger on the menu' $(if ($verb) { 'pass' } else { 'gap' }) $(if ($verb) { 'on the right-click menu' } else { "shown only while EchoLedger is the type's default app (Windows' rule for packaged apps); the menu has: $(($verbs | ForEach-Object { $_.Name -replace '&', '' } | Where-Object { $_ }) -join ', ')" })
Stop-EchoLedger

Add-Type -TypeDefinition @'
using System;
using System.Collections.Generic;
using System.Runtime.InteropServices;
public static class OpenWithList {
  [ComImport, Guid("F04061AC-1659-4a3f-A954-775AA57FC083"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
  interface IAssocHandler {
    [PreserveSig] int GetName([MarshalAs(UnmanagedType.LPWStr)] out string name);
    [PreserveSig] int GetUIName([MarshalAs(UnmanagedType.LPWStr)] out string name);
  }
  [ComImport, Guid("973810ae-9599-4b88-9e4d-6ee98c9552da"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
  interface IEnumAssocHandlers {
    [PreserveSig] int Next(uint count, [MarshalAs(UnmanagedType.Interface)] out IAssocHandler handler, out uint fetched);
  }
  [DllImport("shell32.dll", CharSet = CharSet.Unicode)]
  static extern int SHAssocEnumHandlers(string extension, int filter, out IEnumAssocHandlers handlers);
  public static List<string> Of(string extension) {
    var names = new List<string>();
    IEnumAssocHandlers all;
    if (SHAssocEnumHandlers(extension, 0, out all) != 0 || all == null) return names;
    IAssocHandler handler;
    uint fetched;
    while (all.Next(1, out handler, out fetched) == 0 && fetched == 1) {
      string ui, path;
      handler.GetUIName(out ui);
      handler.GetName(out path);
      names.Add(ui + " (" + path + ")");
    }
    return names;
  }
}
'@
$handlers = [OpenWithList]::Of('.m4a')
$ours = $handlers | Where-Object { $_ -like '*EchoLedger*' }
Add-Row 'file types: Open with lists EchoLedger' (Pass-Or-Fail ([bool]$ours)) $(if ($ours) { "$ours" } else { "Open with for .m4a: $($handlers -join '; ')" })

# ---- The windows and the capture rule, run as the packaged app. ---------------------------------------------------
foreach ($run in @(
    @{ Feature = 'smoke test in the package (windows open, capture affinity as the policy says)'; Script = 'smoke-windows.ps1' },
    @{ Feature = 'windows hidden from capture (Share Check: a protected window in a real WGC and DXGI capture)'; Script = 'share-check-windows.ps1' })) {
  try {
    & (Join-Path $PSScriptRoot $run.Script) -Exe $alias | Out-Host
    Add-Row $run.Feature 'pass' "$($run.Script) through the execution alias"
  } catch {
    Add-Row $run.Feature 'FAIL' "$($run.Script): $($_.Exception.Message)"
  }
}

# ---- Uninstall: the app, its alias and its start at login go. -----------------------------------------------------
Stop-EchoLedger
if ($player) { Stop-Process -Id $player.Id -Force -ErrorAction SilentlyContinue }
Remove-AppxPackage -Package $package.PackageFullName
$gone = -not (Get-AppxPackage -Name $IdentityName) -and -not (Test-Path $alias)
Add-Row 'uninstall' (Pass-Or-Fail $gone) 'the package and its alias are gone'
Add-Row "uninstall: start at login's record" 'info' $(if (Test-Path $record) { "still at $record" } else { 'gone' })

# ---- The table. -------------------------------------------------------------------------------------------------
$table = @("### MSIX check: $caption, build $build$(if (-not $Sound) { ' (no sound card: sound rows unproven)' })", '', '| Feature | Result | Detail |', '|---|---|---|')
$table += $rows | ForEach-Object { "| $($_.Feature) | $($_.Result) | $($_.Detail) |" }
$table | Set-Content -Path (Join-Path $Report 'msix-check.md') -Encoding utf8NoBOM
if ($env:GITHUB_STEP_SUMMARY) { $table | Add-Content -Path $env:GITHUB_STEP_SUMMARY -Encoding utf8NoBOM }
$table
$failed = @($rows | Where-Object { $_.Result -eq 'FAIL' })
if ($failed.Count) { throw "MSIX check: $($failed.Count) required row(s) failed: $(($failed | ForEach-Object { $_.Feature }) -join '; ')" }
