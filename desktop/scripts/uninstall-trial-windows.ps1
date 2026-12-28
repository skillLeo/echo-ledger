# What EchoLedger's uninstaller and setup do on this Windows while it runs or right after it ran, measured
# (.github/workflows/desktop-uninstall-trial.yml): who holds the program's file, what a person reads, and what is left. One
# case a machine, because Windows keeps things of a program that ran once. Only on GitHub's runners: it installs, starts
# and removes the released EchoLedger, which on a person's PC would be their own.
#   pwsh -File desktop/scripts/uninstall-trial-windows.ps1 -Released EchoLedger-Windows-Setup.exe -Case running
# With -Repaired (the same program in a setup with this branch's hooks, src-tauri/windows/close-first.nsh) that one is
# what is measured, and it has to do its work: without it the released one is only looked at, as nobody can change it any more.
# The cases:
#   held            ended by force after 20 s and after 75 s: how long its file stays held
#   killed          ended by force after 75 s, and the uninstaller in the same moment
#   running         the uninstaller while it runs
#   update-silent   the setup while it runs, without a window
#   update-passive  the setup as our updater starts it: it runs, then EchoLedger ends at once
#   update-window   the setup while it runs, as a person who presses the marked button on every page: it is done only when
#                   they never read that something failed
param(
  [Parameter(Mandatory = $true)][string]$Released,
  [string]$Repaired = '',
  [Parameter(Mandatory = $true)][ValidateSet('held', 'killed', 'running', 'update-silent', 'update-passive', 'update-window')][string]$Case
)
$ErrorActionPreference = 'Stop'
if ($env:GITHUB_ACTIONS -ne 'true') { throw "uninstall-trial-windows.ps1 runs on GitHub's runners only." }
. "$PSScriptRoot/holders-windows.ps1"
. "$PSScriptRoot/dialogs-windows.ps1"

$key = 'HKCU:\Software\Microsoft\Windows\CurrentVersion\Uninstall\EchoLedger'
$own = Join-Path ([Environment]::GetFolderPath('ApplicationData')) 'com.echoledger.desktop'
$clock = [System.Diagnostics.Stopwatch]::StartNew()
$failed = $false
function Say([string]$Text) { '{0,7:n1} s  {1}' -f $clock.Elapsed.TotalSeconds, $Text | Out-Host }

# The uninstaller copies itself to a folder ~nsu… of the temp folder and works from there; the setup starts it where it is.
function Installers { @(Get-Process | Where-Object { $_.Path -and ($_.Path -like '*~nsu*' -or $_.Path -like '*\uninstall.exe' -or $_.Path -in $Released, $Repaired) }) }

function Look {
  $running = @(Installers | ForEach-Object { "$($_.Id) $($_.ProcessName)" })
  "program $(if (Test-Path $exe) { 'there' } else { 'gone' }), entry $(if (Test-Path $key) { (Get-ItemProperty $key).DisplayVersion } else { 'gone' }), " +
    "at work $(if ($running) { $running -join ' + ' } else { 'nobody' }), held by: $((Holders $exe) -join ' | ')"
}

# Says each change until $Done is true (true), or until no setup and no uninstaller ran for 15 s, or after two minutes (false).
# Every window of theirs is read out; $Press presses the marked button in it, as a person does.
function Watch-It([scriptblock]$Done, [switch]$Press) {
  $end = $clock.Elapsed.TotalSeconds + 120
  $worked = $clock.Elapsed.TotalSeconds
  $last = ''; $read = ''; $pressed = 0
  while ($true) {
    $now = Look
    if ($now -ne $last) { Say $now; $last = $now }
    $installers = Installers
    foreach ($window in [EchoLedgerDialogs]::Of([int[]]@($installers.Id))) {
      $words = [EchoLedgerDialogs]::Read($window)
      $new = $words -ne $read
      if ($new) { Say "it says: $words"; $read = $words }
      if ($words -match 'Aborted|Failed|Unable') { $script:failed = $true }
      if ($Press -and ($new -or $clock.Elapsed.TotalSeconds - $pressed -gt 5)) {
        $button = [EchoLedgerDialogs]::Press($window)
        if ($button) { Say "pressed: $button"; $pressed = $clock.Elapsed.TotalSeconds }
      }
    }
    if ($installers) { $worked = $clock.Elapsed.TotalSeconds }
    if (& $Done) { return $true }
    if ($clock.Elapsed.TotalSeconds -gt [math]::Min($end, $worked + 15)) { return $false }
    Start-Sleep -Milliseconds 500
  }
}

function Install-It([string]$Setup) {
  $process = Start-Process -FilePath $Setup -ArgumentList '/S' -PassThru
  $null = $process.Handle
  if (-not $process.WaitForExit(300000)) { $process.Kill(); throw 'The setup was still running after 300 s.' }
  if ($process.ExitCode -ne 0) { throw "The setup ended with $($process.ExitCode)." }
}

function Start-It([int]$Seconds) {
  $run = Start-Process -FilePath $exe -PassThru
  $null = $run.Handle
  $end = $clock.Elapsed.TotalSeconds + 90
  while (-not (Test-Path (Join-Path $own 'recordings'))) {
    if ($clock.Elapsed.TotalSeconds -gt $end) { throw 'EchoLedger made no folder for recordings in 90 s.' }
    Start-Sleep -Milliseconds 500
  }
  Start-Sleep -Seconds $Seconds
  if ($run.HasExited) { throw 'EchoLedger ended by itself.' }
  $run
}

$gone = { -not (Test-Path $exe) -and -not (Test-Path $key) }
function Uninstall-It {
  $null = Start-Process -FilePath (Join-Path $dir 'uninstall.exe') -ArgumentList '/S' -PassThru
  Watch-It $gone
}

# Set up anew: the entry has a version again that a setup wrote, and with -Repaired the program is that setup's own (it is
# a few bytes longer than the released one).
$old = '0.0.1'
$renewed = {
  (Test-Path $key) -and (Get-ItemProperty $key).DisplayVersion -ne $old -and (Test-Path $exe) -and
    (-not $Repaired -or (Get-Item $exe).Length -ne $length) -and -not (Installers)
}
function Update-It([string[]]$With, [switch]$Press, [scriptblock]$Meanwhile = {}) {
  $setup = if ($Repaired) { $Repaired } else { $Released }
  $process = if ($With) { Start-Process -FilePath $setup -ArgumentList $With -PassThru } else { Start-Process -FilePath $setup -PassThru }
  $null = $process.Handle
  & $Meanwhile
  $done = Watch-It $renewed -Press:$Press
  Say "the setup ($With) $(if ($process.HasExited) { "ended with $($process.ExitCode)" } else { 'is still open' })"
  $done
}

if (Test-Path $own) { throw "EchoLedger has been used here before: $own" }
# An update goes over what customers have; the uninstaller is the one of the setup that is measured.
Install-It $(if ($Repaired -and $Case -notlike 'update-*') { $Repaired } else { $Released })
$entry = Get-ItemProperty $key
$dir = $entry.InstallLocation.Trim('"')
$exe = (Get-ChildItem $dir -Filter '*.exe' | Where-Object { $_.Name -ne 'uninstall.exe' } | Select-Object -First 1).FullName
$length = (Get-Item $exe).Length
$bytes = [System.IO.File]::ReadAllBytes($exe)
$chip = '{0:x4}' -f [System.BitConverter]::ToUInt16($bytes, [System.BitConverter]::ToInt32($bytes, 0x3c) + 4)
Say "EchoLedger $($entry.DisplayVersion), chip $chip, on Windows build $([Environment]::OSVersion.Version.Build) $([System.Runtime.InteropServices.RuntimeInformation]::OSArchitecture)"

$run = Start-It $(if ($Case -eq 'killed') { 75 } else { 20 })
$kept = Join-Path $own 'recordings\uninstall-trial.marker'
Set-Content $kept 'kept'
Say "it runs: $(Look)"
if ($Case -like 'update-*') { Set-ItemProperty $key DisplayVersion $old }

$ok = switch ($Case) {
  'held' {
    foreach ($seconds in 20, 75) {
      if ($run.HasExited) { $run = Start-It $seconds }
      $run.Kill()
      $run.WaitForExit()
      $since = [System.Diagnostics.Stopwatch]::StartNew()
      $last = $null; $free = $null
      while ($since.Elapsed.TotalSeconds -lt 60 -and ($null -eq $free -or $since.Elapsed.TotalSeconds - $free -lt 5)) {
        $now = (Holders $exe) -join ' | '
        if ($now -ne $last) { Say ('ran {0} s, ended {1:n2} s ago, held by: {2}' -f $seconds, $since.Elapsed.TotalSeconds, $now); $last = $now }
        $free = if ($now) { $null } elseif ($null -eq $free) { $since.Elapsed.TotalSeconds } else { $free }
      }
    }
    $null -ne $free
  }
  'killed' {
    $run.Kill()
    $run.WaitForExit()
    Uninstall-It
  }
  'running' { Uninstall-It }
  'update-silent' { Update-It '/S', '/UPDATE' }
  'update-passive' {
    # tauri-plugin-updater: the setup is started, and the process ends in the next line.
    (Update-It '/P', '/UPDATE', '/R', '/ARGS' -Meanwhile { $run.Kill() }) -and $(
      Start-Sleep -Seconds 5
      $again = @(Get-Process | Where-Object { $_.Path -eq $exe })
      Say "EchoLedger was started again: $($again.Count -gt 0)"
      $again.Count -gt 0
    )
  }
  'update-window' { (Update-It -Press) -and -not $failed }
}
if (-not (Test-Path $kept)) { throw "A recording's folder is gone." }
Say 'the recordings are still there'

if (-not $ok) {
  # What helps a person today: the same once more, now that EchoLedger is closed.
  Say "EchoLedger still runs: $(@(Get-Process | Where-Object { $_.Path -eq $exe }).Count -gt 0)"
  Installers | ForEach-Object { $_.Kill(); $_.WaitForExit() }
  Say "they read that something failed: $failed"
  $again = if ($Case -like 'update-*') { Update-It '/S', '/UPDATE' } else { Uninstall-It }
  Say "a second time, done: $again"
}
$which = if ($Repaired) { 'with this branch''s setup' } else { "as released, $($entry.DisplayVersion)" }
$words = "$Case, $which ($chip) on build $([Environment]::OSVersion.Version.Build): $(if ($ok) { 'done' } else { 'NOT DONE' })"
"- $words" >> $env:GITHUB_STEP_SUMMARY
if ($Repaired -and -not $ok) { throw $words }
$words
