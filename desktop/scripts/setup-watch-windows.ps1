# One end of the close trial by a setup or an uninstaller (close-trial.mjs, which starts this once and gives it one order a
# line): it starts that program over the running app and writes down when it asked the app to end, when Windows let go of the
# app's file and who held it, and when it was done. Times are in ms since 1970, as JavaScript's are.
#   { "file": "C:\\...\\setup.exe", "arguments": "/S", "app": 1234, "program": "C:\\...\\echoledger-desktop.exe", "still": false }
# Without arguments it has a window, and every marked button in it is pressed, as a person does. "still": the app is made to
# stand still first, so that it cannot end by itself.
param([Parameter(Mandatory = $true)][string]$Log)
$ErrorActionPreference = 'Stop'
if ($env:GITHUB_ACTIONS -ne 'true') { throw "setup-watch-windows.ps1 runs on GitHub's runners only." }
. "$PSScriptRoot/holders-windows.ps1"
. "$PSScriptRoot/dialogs-windows.ps1"
Add-Type -Namespace El -Name Still -MemberDefinition '[DllImport("ntdll.dll")] public static extern int NtSuspendProcess(IntPtr process);'

$key = 'HKCU:\Software\Microsoft\Windows\CurrentVersion\Uninstall\EchoLedger'
function Now { [DateTimeOffset]::UtcNow.ToUnixTimeMilliseconds() }
function Version { (Get-ItemProperty $key -ErrorAction SilentlyContinue).DisplayVersion }

# The uninstaller copies itself to a folder ~nsu… of the temp folder and works from there; the setup starts it where it is.
# Only processes that are there since the setup was started are asked for their path: asking all of them takes almost a second
# on Windows 11 on Arm. They are asked at every look, because one that starts just now can have no path or a wrong one yet.
# The others are known by number and name: Windows gives the number of a program that ended to the next one.
$strangers = [System.Collections.Generic.HashSet[string]]::new()
function Known($One) { "$($One.Id) $($One.ProcessName)" }
function Workers([string]$File, $Started) {
  $all = [System.Diagnostics.Process]::GetProcesses()
  $strangers.IntersectWith([string[]]@($all | ForEach-Object { Known $_ }))
  @(foreach ($one in $all) {
    if ($one.Id -eq $Started.Id -and -not $Started.HasExited) { $one; continue }
    if ($strangers.Contains((Known $one)) -or -not $one.Path) { continue }
    if ($one.Path -eq $File -or $one.Path -like '*~nsu*' -or $one.Path -like '*\uninstall.exe') { $one }
  })
}

# Restart Manager's library is in a setup from the moment it looks who holds the app.
function Asks($Workers) {
  foreach ($worker in $Workers) {
    try { $worker.Refresh(); if (@($worker.Modules.ModuleName) -contains 'rstrtmgr.dll') { return $true } } catch { } # It ends or starts just now.
  }
  $false
}

function Run-It($Order) {
  $app = [System.Diagnostics.Process]::GetProcessById($Order.app)
  $null = $app.Handle
  $silent = [bool]$Order.arguments
  $before = Version
  $removes = $Order.file -like '*uninstall.exe'
  # As over an older EchoLedger: the setup has something to do, and with a window it starts the uninstaller that is there.
  if (-not $removes) { Set-ItemProperty $key DisplayVersion '0.0.1' }
  if ($Order.still) { $code = [El.Still]::NtSuspendProcess($app.Handle); if ($code -ne 0) { throw "The app could not be made to stand still: $code." } }
  $strangers.Clear()
  $strangers.UnionWith([string[]]@([System.Diagnostics.Process]::GetProcesses() | ForEach-Object { Known $_ }))

  $begun = Now
  function Did-It { if ($removes) { -not (Test-Path $Order.program) -and $null -eq (Version) } else { (Test-Path $Order.program) -and (Version) -ne '0.0.1' } }
  function Say([string]$Text) { Add-Content $Log ('  {0,6} ms  {1}' -f ((Now) - $begun), $Text) }
  Add-Content $Log "$(Split-Path $Order.file -Leaf) $($Order.arguments), app $($Order.app)$(if ($Order.still) { ', which stands still' })"
  $process = if ($silent) { Start-Process -FilePath $Order.file -ArgumentList $Order.arguments -PassThru } else { Start-Process -FilePath $Order.file -PassThru }
  $null = $process.Handle

  $asked = $null; $notYet = $begun; $free = $null; $ended = $null; $empty = $null; $quiet = $null
  $questioned = $false; $failed = $false; $gone = $false
  $held = [System.Collections.Generic.List[string]]::new()
  $lastHeld = $null; $atWork = ''; $read = ''; $pressed = 0; $looked = $begun; $workers = @($process)
  while ((Now) - $begun -lt 180000) {
    $now = Now
    if ($now - $looked -ge 200) { $workers = Workers $Order.file $process; $looked = $now }
    $names = @($workers | ForEach-Object { try { $_.ProcessName } catch { 'one that just ended' } }) -join ' and '
    if ($names -ne $atWork) { Say "at work: $(if ($names) { $names } else { 'nobody' })"; $atWork = $names }

    # Until it asks, this looks as often as it can: what counts for the app is the last look before that.
    if ($null -eq $asked) {
      if (Asks $workers) { $asked = $notYet; Say 'it looks who holds the app' } else { $notYet = $now }
    }
    foreach ($window in [EchoLedgerDialogs]::Of([int[]]@($workers.Id))) {
      $words = [EchoLedgerDialogs]::Read($window)
      $new = $words -ne $read
      if ($new) { Say "it says: $words"; $read = $words }
      if ($words -match 'Aborted|Failed|Unable') { $failed = $true }
      if (-not $silent -and ($new -or (Now) - $pressed -gt 5000)) {
        # Only a person's OK asks the app to end.
        if (-not $questioned -and $words -match 'is running!') { $questioned = $true; $asked = Now }
        # Its last page would start EchoLedger again: the next round does that itself.
        [EchoLedgerDialogs]::Untick($window, 'Run EchoLedger')
        $button = [EchoLedgerDialogs]::Press($window)
        if ($button) { Say "pressed: $button"; $pressed = Now }
      }
    }

    if (-not $gone -and $app.HasExited) { $gone = $true; Say 'the app is gone' }
    if ($gone -and $null -eq $free) {
      $others = @(Holders $Order.program | Where-Object { $_ -ne 'the file is gone' -and -not ($_ -match '^\d+' -and [int]$Matches[0] -in $workers.Id) })
      $words = $others -join ' | '
      if ($words -and $words -ne $lastHeld) { Say "held by: $words"; $held.Add($words) }
      if (-not $words) { $free = Now; Say 'nobody else holds its file' }
      $lastHeld = $words
    }

    # An uninstaller starts its copy and ends, and for a moment nobody is at work. So it is done when its work is done and a
    # look half a second later still finds nobody, or when nobody was at work for 15 s: then it gave up.
    if ($workers -or -not $process.HasExited) { $empty = $null; $quiet = $null }
    else {
      if ($null -eq $quiet) { $quiet = $now }
      if ($null -eq $empty -and (Did-It)) { $empty = $now }
      if ($null -ne $empty -and $looked - $empty -gt 500) { $ended = $empty; break }
      if ($null -eq $empty -and $now - $quiet -gt 15000) { $ended = $quiet; Say 'it gave up'; break }
    }
    Start-Sleep -Milliseconds 20
  }
  if ($null -eq $ended) { Workers $Order.file $process | ForEach-Object { $_.Kill(); $_.WaitForExit() } }
  Say "done: $($null -ne $ended), exit $(if ($process.HasExited) { $process.ExitCode })"
  [ordered]@{
    begun = $begun; asked = $asked; free = $free; ended = $ended; held = @($held); questioned = $questioned; failed = $failed
    exit = $(if ($process.HasExited) { $process.ExitCode }); before = $before; version = Version; program = Test-Path $Order.program
  }
}

[Console]::Out.WriteLine('ready')
while ($null -ne ($line = [Console]::In.ReadLine())) {
  $answer = try { Run-It ($line | ConvertFrom-Json) } catch { @{ error = "$_" } }
  [Console]::Out.WriteLine(($answer | ConvertTo-Json -Compress))
}
