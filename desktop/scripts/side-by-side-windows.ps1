# EchoLedger and EchoLedger Test on one PC (docs/DESKTOP_TEST_BUILDS.md): both are installed and run at the same time,
# neither writes into the other's folder, settings or registry, and removing either leaves the other running with
# everything it had. Only on GitHub's runners: it installs, starts and removes the released EchoLedger, which on a
# person's PC would be their own.
#   pwsh -File desktop/scripts/side-by-side-windows.ps1 -Real EchoLedger-Windows-Setup.exe -Test 'EchoLedger Test_…-setup.exe'
param(
  [Parameter(Mandatory = $true)][string]$Real,
  [Parameter(Mandatory = $true)][string]$Test
)
$ErrorActionPreference = 'Stop'
if ($env:GITHUB_ACTIONS -ne 'true') { throw "side-by-side-windows.ps1 runs on GitHub's runners only." }
. "$PSScriptRoot/holders-windows.ps1"
$uninstall = 'HKCU:\Software\Microsoft\Windows\CurrentVersion\Uninstall'

function Install([string]$Setup, [string]$Name) {
  $process = Start-Process -FilePath $Setup -ArgumentList '/S' -PassThru
  $null = $process.Handle
  if (-not $process.WaitForExit(300000)) { $process.Kill(); throw "$Name's installer was still running after 300 s." }
  if ($process.ExitCode -ne 0) { throw "$Name's installer exited with $($process.ExitCode)." }
  $entry = Get-ItemProperty "$uninstall\$Name"
  $dir = $entry.InstallLocation.Trim('"')
  $exe = Get-ChildItem $dir -Filter '*.exe' | Where-Object { $_.Name -ne 'uninstall.exe' } | Select-Object -First 1
  if (-not $exe) { throw "$Name is not in $dir." }
  [pscustomobject]@{ Name = $Name; Dir = $dir; Exe = $exe.FullName }
}

function Remove-App($App) {
  $process = Start-Process -FilePath (Join-Path $App.Dir 'uninstall.exe') -ArgumentList '/S' -PassThru
  $null = $process.Handle
  if (-not $process.WaitForExit(120000)) { throw "$($App.Name)'s uninstaller was still running after 120 s." }
  $deadline = (Get-Date).AddSeconds(120)
  while ((Test-Path $App.Exe) -or (Test-Path "$uninstall\$($App.Name)")) {
    if ((Get-Date) -gt $deadline) { throw "$($App.Name) is still installed 120 s after its uninstaller, held by: $((Holders $App.Exe) -join ' | ')" }
    Start-Sleep -Seconds 2
  }
}

# The released uninstaller gives up without a word while Windows' own holds the program, and on Windows 11 on Arm its service
# for x64 programs (XtaCache) and that one's compiler (xtac64se) do so for up to half a second after the program ended, about as long
# as the uninstaller takes to look (uninstall-trial-windows.ps1, the case held). EchoLedger Test's uninstaller waits for that
# itself (src-tauri/windows/close-first.nsh): it is started at once.
function Wait-Free($App) {
  $since = [System.Diagnostics.Stopwatch]::StartNew()
  $by = @()
  while ($held = (Holders $App.Exe) -join ' | ') {
    if ($held -notin $by) { $by += $held }
    if ($since.Elapsed.TotalSeconds -gt 60) { throw "$($App.Name)'s program is still held 60 s after it ended: $held" }
    Start-Sleep -Milliseconds 100
  }
  "$($App.Name)'s program was held for $([math]::Round($since.Elapsed.TotalSeconds, 1)) s after it ended$(if ($by) { ", by: $($by -join '; then ')" })"
}

function Wait-File([string]$Path) {
  $deadline = (Get-Date).AddSeconds(90)
  while (-not (Test-Path $Path)) {
    if ((Get-Date) -gt $deadline) { throw "$Path was not made in 90 s." }
    Start-Sleep -Seconds 1
  }
}

# Every command and name an app writes under this user's Software\Classes: its links, Open with and the right-click menu.
function Written([string]$Exe) {
  $found = foreach ($root in 'Software\Classes\echoledger', 'Software\Classes\echoledger-test', 'Software\Classes\EchoLedger.Audio', 'Software\Classes\SystemFileAssociations') {
    Get-ChildItem "HKCU:\$root" -Recurse -ErrorAction SilentlyContinue | ForEach-Object {
      $value = $_.GetValue('')
      if ("$value" -like "*$Exe*") { "$($_.Name) = $value" }
    }
  }
  @($found | Sort-Object)
}

function Same($App, $Before, [string]$When) {
  $now = Written $App.Exe
  if (Compare-Object @($Before) @($now)) { throw "$($App.Name)'s entries changed ${When}:`n$($Before -join "`n")`n--`n$($now -join "`n")" }
}

$roaming = [Environment]::GetFolderPath('ApplicationData')
$own = Join-Path $roaming 'com.echoledger.desktop'
$other = Join-Path $roaming 'com.echoledger.desktop.test'
$temp = [System.IO.Path]::GetTempPath()
# Never cleared here: a folder of EchoLedger's own that is there already is not this script's to touch.
if (Test-Path $own) { throw "EchoLedger has been used here before: $own" }
if (Test-Path $other) { Remove-Item $other -Recurse -Force }

$realApp = Install $Real 'EchoLedger'
$realRun = Start-Process -FilePath $realApp.Exe -PassThru
Wait-File (Join-Path $own 'recordings')
Start-Sleep -Seconds 20
if ($realRun.HasExited) { throw 'EchoLedger ended by itself.' }
if (Test-Path $other) { throw "EchoLedger made the other's folder." }
$realWrote = Written $realApp.Exe
if (-not ($realWrote -match 'EchoLedger\.Audio') -or -not ($realWrote -match 'Classes\\echoledger\\')) { throw "EchoLedger's Open with or link is missing:`n$($realWrote -join "`n")" }
# What EchoLedger has: a recording, and a voice note being made this moment.
Set-Content (Join-Path $own 'recordings\side-by-side.marker') 'kept'
$voice = Join-Path $temp 'echoledger-voice-sidebyside.wav'
Set-Content $voice 'kept'

$testApp = Install $Test 'EchoLedger Test'
if ($testApp.Dir -eq $realApp.Dir) { throw 'Both are in one folder.' }
if ($realRun.HasExited) { throw 'Installing EchoLedger Test closed EchoLedger.' }
$testRun = Start-Process -FilePath $testApp.Exe -PassThru
Wait-File (Join-Path $other 'recordings')
Set-Content (Join-Path $other 'recordings\side-by-side-test.marker') 'kept'
Start-Sleep -Seconds 20
if ($realRun.HasExited) { throw 'EchoLedger ended when EchoLedger Test started.' }
if ($testRun.HasExited) { throw 'EchoLedger Test ended by itself.' }
if (Test-Path (Join-Path $other 'recordings\side-by-side.marker')) { throw "EchoLedger Test has EchoLedger's recording." }
if (Test-Path (Join-Path $own 'recordings\side-by-side-test.marker')) { throw "EchoLedger has EchoLedger Test's recording." }
if (-not (Test-Path $voice)) { throw "EchoLedger Test deleted EchoLedger's voice note." }
Same $realApp $realWrote 'while EchoLedger Test ran'
$testWrote = Written $testApp.Exe
if (-not ($testWrote -match 'Classes\\echoledger-test\\')) { throw "EchoLedger Test's link is missing:`n$($testWrote -join "`n")" }
if ($testWrote -match 'EchoLedger\.Audio|SystemFileAssociations|Classes\\echoledger\\') { throw "EchoLedger Test wrote an entry of EchoLedger's:`n$($testWrote -join "`n")" }
"Both run: EchoLedger ($($realRun.Id)) and EchoLedger Test ($($testRun.Id)), each with its own folder and entries."

$testRun.Kill()
$testRun.WaitForExit()
Remove-App $testApp
if ($realRun.HasExited) { throw 'Removing EchoLedger Test closed EchoLedger.' }
if (-not (Test-Path $realApp.Exe) -or -not (Test-Path (Join-Path $own 'recordings\side-by-side.marker'))) { throw "Removing EchoLedger Test took something of EchoLedger's." }
Same $realApp $realWrote 'when EchoLedger Test was removed'
'EchoLedger Test is removed; EchoLedger still runs and has everything it had.'

# And the other way round.
$testApp = Install $Test 'EchoLedger Test'
$testRun = Start-Process -FilePath $testApp.Exe -PassThru
Start-Sleep -Seconds 20
$testWrote = Written $testApp.Exe
$realRun.Kill()
$realRun.WaitForExit()
Wait-Free $realApp
Remove-App $realApp
if ($testRun.HasExited) { throw 'Removing EchoLedger closed EchoLedger Test.' }
if (-not (Test-Path $testApp.Exe) -or -not (Test-Path (Join-Path $other 'recordings\side-by-side-test.marker'))) { throw "Removing EchoLedger took something of EchoLedger Test's." }
Same $testApp $testWrote 'when EchoLedger was removed'
$testRun.Kill()
$testRun.WaitForExit()
Remove-App $testApp
Remove-Item $voice -ErrorAction SilentlyContinue
'EchoLedger is removed; EchoLedger Test still ran and had everything it had.'
"Side by side on build $([Environment]::OSVersion.Version.Build): passed" >> $env:GITHUB_STEP_SUMMARY
