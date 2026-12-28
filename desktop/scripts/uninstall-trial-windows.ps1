# What the published EchoLedger's uninstaller and setup do on this Windows, measured (.github/workflows/
# desktop-uninstall-trial.yml): who holds the program's file, second by second, and what is left. One case a machine,
# because Windows keeps things of a program that ran once. Only on GitHub's runners: it installs, starts and removes the
# released EchoLedger, which on a person's PC would be their own.
#   pwsh -File desktop/scripts/uninstall-trial-windows.ps1 -Setup EchoLedger-Windows-Setup.exe -Case killed
# The cases, each after the app ran for 20 seconds:
#   killed    ended by force, and the uninstaller at once
#   running   the uninstaller while it runs
#   closed    ended by force, and the uninstaller two minutes later
#   shutdown  ended by force, then whoever holds the file is closed as the uninstaller does it, and what Windows answers
#   update    ended by force, and the setup once more at once, as an update does it
param(
  [Parameter(Mandatory = $true)][string]$Setup,
  [Parameter(Mandatory = $true)][ValidateSet('killed', 'running', 'closed', 'shutdown', 'update')][string]$Case
)
$ErrorActionPreference = 'Stop'
if ($env:GITHUB_ACTIONS -ne 'true') { throw "uninstall-trial-windows.ps1 runs on GitHub's runners only." }
. "$PSScriptRoot/holders-windows.ps1"

$key = 'HKCU:\Software\Microsoft\Windows\CurrentVersion\Uninstall\EchoLedger'
$own = Join-Path ([Environment]::GetFolderPath('ApplicationData')) 'com.echoledger.desktop'
$clock = [System.Diagnostics.Stopwatch]::StartNew()
function Say([string]$Text) { '{0,7:n1} s  {1}' -f $clock.Elapsed.TotalSeconds, $Text | Out-Host }

function Run-Setup([string[]]$With) {
  $process = Start-Process -FilePath $Setup -ArgumentList $With -PassThru
  $null = $process.Handle
  if (-not $process.WaitForExit(300000)) { $process.Kill(); throw "The setup was still running after 300 s." }
  Say "the setup ($With) ended with $($process.ExitCode)"
  $process.ExitCode
}

# What is there now, in one line. The uninstaller copies itself to a folder ~nsu… of the temp folder and works from there.
function Look {
  $copies = @(Get-Process | Where-Object { $_.Path -like '*~nsu*' } | ForEach-Object { "$($_.Id) $($_.ProcessName)" })
  "program $(if (Test-Path $exe) { 'there' } else { 'gone' }), entry $(if (Test-Path $key) { 'there' } else { 'gone' }), " +
    "uninstaller $(if ($copies) { $copies -join ' + ' } else { 'not running' }), held by: $((Holders $exe) -join ' | ')"
}

# Says each change for this long, or until $Until is true.
function Watch-It([int]$Seconds, [scriptblock]$Until) {
  $end = $clock.Elapsed.TotalSeconds + $Seconds
  $last = ''
  while ($true) {
    $now = Look
    if ($now -ne $last) { Say $now; $last = $now }
    if (& $Until) { return $true }
    if ($clock.Elapsed.TotalSeconds -gt $end) { return $false }
    Start-Sleep -Milliseconds 500
  }
}

function Uninstall-It {
  $process = Start-Process -FilePath (Join-Path $dir 'uninstall.exe') -ArgumentList '/S' -PassThru
  $null = $process.Handle
  if (-not $process.WaitForExit(120000)) { throw 'The uninstaller was still running after 120 s.' }
  Say "the uninstaller's first process ended with $($process.ExitCode)"
  Watch-It 120 { -not (Test-Path $exe) -and -not (Test-Path $key) }
}

if (Test-Path $own) { throw "EchoLedger has been used here before: $own" }
if ((Run-Setup '/S') -ne 0) { throw 'The setup failed.' }
$entry = Get-ItemProperty $key
$dir = $entry.InstallLocation.Trim('"')
$exe = (Get-ChildItem $dir -Filter '*.exe' | Where-Object { $_.Name -ne 'uninstall.exe' } | Select-Object -First 1).FullName
$bytes = [System.IO.File]::ReadAllBytes($exe)
$chip = '{0:x4}' -f [System.BitConverter]::ToUInt16($bytes, [System.BitConverter]::ToInt32($bytes, 0x3c) + 4)
Say "EchoLedger $($entry.DisplayVersion), chip $chip, on Windows build $([Environment]::OSVersion.Version.Build) $([System.Runtime.InteropServices.RuntimeInformation]::OSArchitecture)"
Say "installed, never started: $(Look)"

$run = Start-Process -FilePath $exe -PassThru
$null = $run.Handle
$null = Watch-It 90 { Test-Path (Join-Path $own 'recordings') }
$null = Watch-It 20 { $false }
if ($run.HasExited) { throw 'EchoLedger ended by itself.' }
$kept = Join-Path $own 'recordings\uninstall-trial.marker'
Set-Content $kept 'kept'

if ($Case -ne 'running') {
  $run.Kill()
  $run.WaitForExit()
  Say "ended by force: $(Look)"
}
$ok = switch ($Case) {
  'closed' {
    $null = Watch-It 120 { $false }
    Uninstall-It
  }
  'shutdown' {
    $asked = $clock.Elapsed.TotalSeconds
    $answer = [EchoLedgerHolders]::Close($exe)
    Say "Restart Manager, asked to close them all, answered $answer after $([math]::Round($clock.Elapsed.TotalSeconds - $asked, 1)) s: $(Look)"
    $answer -eq 0
  }
  'update' {
    $before = (Get-Item $exe).CreationTimeUtc
    $code = Run-Setup '/S', '/UPDATE'
    Say "after the setup: $(Look), its file made $((Get-Item $exe).CreationTimeUtc.ToString('o')), before $($before.ToString('o'))"
    $code -eq 0
  }
  default { Uninstall-It }
}
if (-not (Test-Path $kept)) { throw "A recording's folder is gone." }
Say "the recordings are still there"

if (-not $ok) {
  # What a repair could do, and what helps a person today.
  Get-Service | Where-Object { $_.Name -match 'xta|wow|emul' } | ForEach-Object { Say "service $($_.Name) ($($_.DisplayName)): $($_.Status)" }
  $aside = "$exe.aside"
  try { Move-Item $exe $aside; Say 'the program can be renamed while it is held'; Move-Item $aside $exe } catch { Say "it cannot be renamed: $($_.Exception.Message)" }
  $free = Watch-It 600 { @(Holders $exe).Count -eq 0 }
  Say "nobody holds it any more: $free"
  Say "the uninstaller a second time, the app is gone: $(Uninstall-It)"
}
$words = "$Case, EchoLedger $($entry.DisplayVersion) ($chip) on build $([Environment]::OSVersion.Version.Build): $(if ($ok) { 'done' } else { 'NOT DONE' })"
$words >> $env:GITHUB_STEP_SUMMARY
if (-not $ok) { throw $words }
$words
