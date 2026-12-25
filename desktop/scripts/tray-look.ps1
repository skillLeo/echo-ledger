# Finding out, on branch ci/tray-2022 only: why the MSIX check on Server 2022 says on some machines "Windows knows no
# place for" the tray icon. Never merged, never part of a build.
# The packaged app is installed and started exactly as msix-check.ps1 does it, and looked at from outside:
#   A  the first start, as the check does it (only looked at, nothing touched);
#   C  the app under a debugger, which writes down what Windows answered to every call about the icon: packaged, then the
#      same program unpacked (as the installer's app runs);
#   B  a second start, the same way as the first;
#   D  a start as at login (--autostart: no window, only the icon), kept running: the place for 60 s, a small test icon
#      added the same way, the hidden part opened, a right and a left click on the icon, the app started once more;
#   E  Explorer started again while the app runs;
#   F  a start after that.
#   pwsh -File desktop/scripts/tray-look.ps1 -Msix EchoLedger-test-x64.msix -Cert EchoLedger-test.cer -IdentityName EchoLedger.Test [-Sound]
param(
  [Parameter(Mandatory = $true)][string]$Msix,
  [Parameter(Mandatory = $true)][string]$Cert,
  [Parameter(Mandatory = $true)][string]$IdentityName,
  [switch]$Sound,
  [string]$Report = (Join-Path $(if ($env:RUNNER_TEMP) { $env:RUNNER_TEMP } else { [System.IO.Path]::GetTempPath() }) 'tray-look')
)
$ErrorActionPreference = 'Stop'
New-Item -ItemType Directory -Path $Report -Force | Out-Null
$began = [System.Diagnostics.Stopwatch]::StartNew()
function Say([string]$Line) { "[{0,6:0.0}] {1}" -f $began.Elapsed.TotalSeconds, $Line }

# ---- What looks: compiled first, so nothing of it falls between the check's own steps. ------------------------------
Add-Type -TypeDefinition (Get-Content (Join-Path $PSScriptRoot 'tray-look.cs') -Raw)
Add-Type -AssemblyName System.Drawing, System.Windows.Forms

$os = Get-CimInstance Win32_OperatingSystem
Say "Windows: $($os.Caption), build $([System.Environment]::OSVersion.Version), started $($os.LastBootUpTime.ToUniversalTime().ToString('HH:mm:ss')) UTC, now $([datetime]::UtcNow.ToString('HH:mm:ss')) UTC"
$session = [System.Diagnostics.Process]::GetCurrentProcess().SessionId
function Say-Explorer {
  $all = @(Get-Process -Name explorer -ErrorAction SilentlyContinue | Where-Object { $_.SessionId -eq $session })
  if (-not $all) { Say "Explorer: none in session $session" }
  foreach ($one in $all) { Say "Explorer: process $($one.Id), started $($one.StartTime.ToUniversalTime().ToString('HH:mm:ss')) UTC, $('{0:0}' -f ((Get-Date) - $one.StartTime).TotalSeconds) s ago, session $($one.SessionId); $([TrayLook]::Taskbar())" }
}
Say-Explorer
foreach ($key in 'HKCU:\Software\Microsoft\Windows\CurrentVersion\Explorer', 'HKCU:\Software\Microsoft\Windows\CurrentVersion\Policies\Explorer', 'HKLM:\Software\Microsoft\Windows\CurrentVersion\Policies\Explorer') {
  $all = Get-ItemProperty -Path $key -ErrorAction SilentlyContinue
  $told = @(if ($all) { $all.PSObject.Properties | Where-Object { $_.Name -match 'Tray|Notif|HideSCA' } | ForEach-Object { "$($_.Name)=$($_.Value)" } })
  Say "settings: $key $(if ($told) { $told -join ', ' } else { 'says nothing about the tray' })"
}
$streams = Get-ItemProperty -Path 'HKCU:\Software\Classes\Local Settings\Software\Microsoft\Windows\CurrentVersion\TrayNotify' -ErrorAction SilentlyContinue
Say "settings: TrayNotify IconStreams $(@($streams.IconStreams).Count) bytes, PastIconsStream $(@($streams.PastIconsStream).Count) bytes"

function Save-Picture([string]$Name) {
  # The hosted machine's own screen, bottom right: the notification area and what opens above it.
  try {
    $screen = [System.Windows.Forms.Screen]::PrimaryScreen.Bounds
    $width = [math]::Min(560, $screen.Width); $height = [math]::Min(460, $screen.Height)
    $bitmap = [System.Drawing.Bitmap]::new($width, $height)
    $canvas = [System.Drawing.Graphics]::FromImage($bitmap)
    $canvas.CopyFromScreen($screen.Right - $width, $screen.Bottom - $height, 0, 0, $bitmap.Size)
    $bitmap.Save((Join-Path $Report "$Name.png"), [System.Drawing.Imaging.ImageFormat]::Png)
    $canvas.Dispose(); $bitmap.Dispose()
    Say "picture: $Name.png (screen $($screen.Width)x$($screen.Height))"
  } catch { Say "picture: $Name failed: $($_.Exception.Message)" }
}

$table = [System.Collections.Generic.List[object]]::new()
$marks = 1, 5, 15, 30, 60
# Looks every half second, says each change, and everything at 1, 5, 15, 30 and 60 s after the icon's window was there.
# Ends after `$Seconds`, or when `$Process` has ended. What it saw goes in the table under `$Phase`.
function Watch-Icon([string]$Phase, [double]$Seconds, $Process, [switch]$Full) {
  $clock = [System.Diagnostics.Stopwatch]::StartNew(); $since = $null; $last = ''; $next = 0
  $row = [ordered]@{ Phase = $Phase; Window = '-'; Places = [System.Collections.Generic.List[string]]::new(); Listed = '-'; Own = '-' }
  while ($clock.Elapsed.TotalSeconds -lt $Seconds) {
    if ($Process -and $Process.HasExited) { Say "$Phase  the app ended with $($Process.ExitCode) after $('{0:0.0}' -f $clock.Elapsed.TotalSeconds) s"; break }
    $look = [TrayLook]::Look('EchoLedger')
    if ($look.Window -ne 0 -and $null -eq $since) {
      $since = $clock.Elapsed.TotalSeconds; $row['Window'] = '{0:0.0} s' -f $since
      Say "$Phase  the icon's window is there after $('{0:0.0}' -f $since) s: $($look.Owner)"
    }
    if ($look.Window -ne 0) { $row['Listed'] = $look.Where }
    if ($look.Change -ne $last) {
      $last = $look.Change
      Say "$Phase  $(if ($null -ne $since) { 't={0:0.0} s' -f ($clock.Elapsed.TotalSeconds - $since) } else { 'before the icon' })  $last"
    }
    if ($null -ne $since -and $next -lt $marks.Count -and ($clock.Elapsed.TotalSeconds - $since) -ge $marks[$next]) {
      $row['Places'].Add("$($marks[$next]) s: $($look.Place)")
      Say "$Phase  AT $($marks[$next]) s  place: $($look.Place); listed: $($look.Where); Explorer: $([TrayLook]::Taskbar())"
      Say "$Phase  AT $($marks[$next]) s  visible tray: $($look.Tray)"
      Say "$Phase  AT $($marks[$next]) s  hidden part: $($look.Overflow)"
      if ($Full -and $next -eq 1) { [TrayLook]::Tree() | ForEach-Object { Say "$Phase  windows: $_" } }
      $next++
    }
    Start-Sleep -Milliseconds 400
  }
  $table.Add($row)
  $script:row = $row
}
# Starts `$Exe` as the check does (or `$Debugger` with it) and looks until it has ended; says the app's own tray row.
function Start-Check([string]$Phase, [string]$Exe, [string]$Debugger, [switch]$Full) {
  $json = Join-Path $Report "$Phase.json"; $out = Join-Path $Report "$Phase-out.txt"; $err = Join-Path $Report "$Phase-err.txt"
  Remove-Item $json -ErrorAction SilentlyContinue
  $env:ECHOLEDGER_PACKAGE_CHECK_OUT = $json
  if ($Debugger) {
    $info = [System.Diagnostics.ProcessStartInfo]::new($Debugger, "-hd -G -y `"$Report\none`" -logo `"$(Join-Path $Report "$Phase-debugger.txt")`" -c `"`$`$<$commands`" `"$Exe`" --smoke-test --package-check")
    $info.UseShellExecute = $false; $info.RedirectStandardInput = $true; $info.RedirectStandardOutput = $true; $info.RedirectStandardError = $true
    $process = [System.Diagnostics.Process]::Start($info)
    $process.BeginOutputReadLine(); $process.BeginErrorReadLine()
    # A debugger that could not start the app has ended already: its log says why.
    try { 1..100 | ForEach-Object { $process.StandardInput.WriteLine('gh') }; $process.StandardInput.Flush() } catch { Say "$Phase  the debugger took no input: $($_.Exception.Message)" }
  } else {
    $process = Start-Process -FilePath $Exe -ArgumentList '--smoke-test', '--package-check' -PassThru -RedirectStandardOutput $out -RedirectStandardError $err
  }
  $null = $process.Handle
  Watch-Icon $Phase 100 $process -Full:$Full
  if (-not $process.HasExited) { $process.Kill(); Say "$Phase  still running after 100 s: ended" }
  Get-Process -Name EchoLedger -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
  $own = $null
  if (Test-Path $json) { $own = (Get-Content $json -Raw | ConvertFrom-Json).checks | Where-Object { $_.name -eq 'tray icon' } }
  $said = if ($own) { "$(if ($own.pass) { 'pass' } else { 'FAIL' }): $($own.detail)" } else { 'no results file' }
  $script:row['Own'] = $said
  Say "$Phase  the app's own row, tray icon: $said"
  if ($Debugger) {
    $lines = @(Get-Content (Join-Path $Report "$Phase-debugger.txt") -ErrorAction SilentlyContinue)
    Say "$Phase  the debugger wrote $($lines.Count) lines"
    $calls = @($lines | Where-Object { $_ -match 'ICON CALL|ICON PLACE' })
    # The place is asked four times a second: the same answer is said once, with how often it came.
    foreach ($group in ($calls | Group-Object)) { Say "$Phase  $($group.Name) (x$($group.Count))" }
    if (-not $calls) { $lines | Select-Object -Last 15 | ForEach-Object { Say "$Phase  debugger: $_" } }
  }
  Start-Sleep -Seconds 2
}

# ---- Installed and prepared as msix-check.ps1 does it, step by step. ------------------------------------------------
try { Import-Module Appx -ErrorAction Stop } catch { Import-Module Appx -UseWindowsPowerShell -WarningAction SilentlyContinue }
Import-Certificate -FilePath $Cert -CertStoreLocation Cert:\LocalMachine\TrustedPeople | Out-Null
Add-AppxPackage -Path $Msix
$package = Get-AppxPackage -Name $IdentityName
if (-not $package) { throw "The package $IdentityName is not installed." }
$family = $package.PackageFamilyName
Say "installed: $($package.PackageFullName)"
$alias = Join-Path $env:LOCALAPPDATA 'Microsoft\WindowsApps\EchoLedger.exe'
$player = $null
if ($Sound) {
  $consent = "HKCU:\Software\Microsoft\Windows\CurrentVersion\CapabilityAccessManager\ConsentStore\microphone\$family"
  New-Item -Path $consent -Force | Out-Null
  Set-ItemProperty -Path $consent -Name Value -Value 'Allow'
  $user = 'HKCU:\Software\Microsoft\Windows\CurrentVersion\CapabilityAccessManager\ConsentStore\microphone'
  if ((Get-ItemProperty -Path $user -Name Value -ErrorAction SilentlyContinue).Value -ne 'Allow') { Set-ItemProperty -Path $user -Name Value -Value 'Allow' }
  $machine = 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\CapabilityAccessManager\ConsentStore\microphone'
  if ((Get-ItemProperty -Path $machine -Name Value -ErrorAction SilentlyContinue).Value -ne 'Allow') { New-Item -Path $machine -Force | Out-Null; Set-ItemProperty -Path $machine -Name Value -Value 'Allow' }
  $rate = 48000; $count = $rate * 5
  $stream = [IO.MemoryStream]::new(); $writer = [IO.BinaryWriter]::new($stream)
  $writer.Write([Text.Encoding]::ASCII.GetBytes('RIFF')); $writer.Write([int](36 + $count * 2))
  $writer.Write([Text.Encoding]::ASCII.GetBytes('WAVEfmt ')); $writer.Write([int]16); $writer.Write([int16]1); $writer.Write([int16]1)
  $writer.Write([int]$rate); $writer.Write([int]($rate * 2)); $writer.Write([int16]2); $writer.Write([int16]16)
  $writer.Write([Text.Encoding]::ASCII.GetBytes('data')); $writer.Write([int]($count * 2))
  for ($i = 0; $i -lt $count; $i++) { $writer.Write([int16]([math]::Sin(2 * [math]::PI * 440 * $i / $rate) * 16000)) }
  $writer.Flush()
  $wav = Join-Path $env:RUNNER_TEMP 'tone.wav'
  [IO.File]::WriteAllBytes($wav, $stream.ToArray())
  $player = Start-Process -FilePath powershell.exe -ArgumentList '-NoProfile', '-Command', "`$p = New-Object System.Media.SoundPlayer '$wav'; `$p.PlayLooping(); Start-Sleep -Seconds 1500" -PassThru -WindowStyle Hidden
  Start-Sleep -Seconds 3
  $env:ECHOLEDGER_PACKAGE_CHECK_TONE_PID = "$($player.Id)"
}

$cdb = @("${env:ProgramFiles(x86)}\Windows Kits\10\Debuggers\x64\cdb.exe", "$env:ProgramFiles\Windows Kits\10\Debuggers\x64\cdb.exe") | Where-Object { Test-Path $_ } | Select-Object -First 1
$commands = Join-Path $Report 'debugger-commands.txt'
@'
sxd av
sxd eh
bu shell32!Shell_NotifyIconW "r $t0=@ecx; r $t2=dwo(@rdx+0x10); r $t3=dwo(@rdx+0x14); .echotime; gu; .printf \"ICON CALL %d (0 add, 1 change, 2 delete) id %d flags 0x%x: answered %d, last error %d\\n\", @$t0, @$t2, @$t3, @eax, dwo(@$teb+0x68); .echotime; g"
bu shell32!Shell_NotifyIconGetRect "r $t5=dwo(@rcx+0x10); r $t6=@rdx; gu; .printf \"ICON PLACE id %d: answered 0x%08x, rect %d %d %d %d\\n\", @$t5, @eax, dwo(@$t6), dwo(@$t6+0x4), dwo(@$t6+0x8), dwo(@$t6+0xc); g"
g
'@ | Set-Content -Path $commands -Encoding ascii

# ---- A: the first start, exactly the check's. -----------------------------------------------------------------------
Say-Explorer
$look = [TrayLook]::Look('EchoLedger')
Say "before the first start  visible tray: $($look.Tray)"
Say "before the first start  hidden part: $($look.Overflow)"
Say "before the first start  $($look.Change)"
[TrayLook]::Tree() | ForEach-Object { Say "before the first start  windows: $_" }
try { Start-Check 'A' $alias -Full } catch { Say "A stopped: $($_.Exception.Message)" }
Save-Picture 'A-after'

# ---- C: what Windows answered the app itself, read with a debugger, while the machine is as it was in A. ---------------
Say "debugger: $(if ($cdb) { $cdb } else { 'none' })"
if ($cdb) {
  try { Start-Check 'C-packaged' $alias $cdb } catch { Say "C-packaged stopped: $($_.Exception.Message)" }
  try {
    $zip = Join-Path $env:RUNNER_TEMP 'unpacked.zip'; $unpacked = Join-Path $env:RUNNER_TEMP 'unpacked'
    Copy-Item $Msix $zip -Force
    Expand-Archive -Path $zip -DestinationPath $unpacked -Force
    $exe = Get-ChildItem $unpacked -Recurse -Filter 'EchoLedger.exe' | Select-Object -First 1
    Say "unpacked: $($exe.FullName)"
    Start-Check 'C-unpacked' $exe.FullName $cdb
  } catch { Say "C-unpacked stopped: $($_.Exception.Message)" }
}

# ---- B: once more, as the first. --------------------------------------------------------------------------------------
Say-Explorer
try { Start-Check 'B' $alias } catch { Say "B stopped: $($_.Exception.Message)" }

# ---- D: a start as at login, kept running. ----------------------------------------------------------------------------
try {
  Say-Explorer
  Start-Process -FilePath $alias -ArgumentList '--autostart'
  Watch-Icon 'D' 70 $null -Full
  Save-Picture 'D-60s'
  $look = [TrayLook]::Look('EchoLedger')
  Say "D  asked from outside whether Windows has the app's icon (a change of nothing): $([TrayLook]::Known($look.Window, 1))"
  Say "D  and an icon that was never added: $([TrayLook]::Known($look.Window, 77)), place $([TrayLook]::Place($look.Window, 77))"
  Say "D  after asking  $([TrayLook]::Look('EchoLedger').Change)"

  # A small test icon, added the way the app adds its own.
  $probe = [TrayProbe]::new()
  Say "D  test icon before it is added: place $($probe.Place()), known $($probe.Known())"
  Say "D  test icon added: $($probe.Add())"
  foreach ($wait in 0, 1, 4) {
    Start-Sleep -Seconds $wait
    Say "D  test icon +$wait s: place $($probe.Place()), known $($probe.Known()), listed: $([TrayLook]::Where($probe.Window, 9))"
  }
  $look = [TrayLook]::Look('EchoLedger')
  Say "D  with the test icon  visible tray: $($look.Tray)"
  Say "D  with the test icon  hidden part: $($look.Overflow)"
  Say "D  with the test icon  the app's: $($look.Change)"
  Save-Picture 'D-test-icon'
  Say "D  test icon removed: $($probe.Remove())"
  Start-Sleep -Seconds 1
  Say "D  without the test icon  the app's: $([TrayLook]::Look('EchoLedger').Change)"

  # As a person reaches it: the hidden part opened with the small arrow when the icon is in there, then the clicks.
  foreach ($right in $true, $false) {
    $look = [TrayLook]::Look('EchoLedger')
    if ($look.Where -like 'hidden part*' -and $look.Open -notlike 'open*') {
      Say "D  the small arrow clicked: $([TrayLook]::ClickArrow())"
      Start-Sleep -Milliseconds 1500
      $look = [TrayLook]::Look('EchoLedger')
      Say "D  hidden part open  $($look.Change)"
      if ($right) { Save-Picture 'D-hidden-part-open' }
    }
    Say "D  $([TrayLook]::ClickIcon($look.Window, 1, $right))"
    Start-Sleep -Seconds $(if ($right) { 2 } else { 6 })
    if ($right) { Say "D  after the right click, the app's menu: $([TrayLook]::Menu('EchoLedger'))"; Save-Picture 'D-right-click'; [TrayLook]::Escape(); Start-Sleep -Milliseconds 700; [TrayLook]::Escape(); Start-Sleep -Milliseconds 700 }
    else { Say "D  after the left click, the app's windows: $([TrayLook]::Windows('EchoLedger'))"; Save-Picture 'D-left-click' }
  }
  # The app started once more while it runs: it opens the window of the one that runs. Does the icon come with it?
  Start-Process -FilePath $alias
  Start-Sleep -Seconds 8
  Say "D  the app started once more while it runs: its windows: $([TrayLook]::Windows('EchoLedger'))"
  Say "D  the app started once more while it runs: $([TrayLook]::Look('EchoLedger').Change)"
} catch { Say "D stopped: $($_.Exception.Message)" }

# ---- E: Explorer started again while the app runs. --------------------------------------------------------------------
try {
  if (-not (Get-Process -Name EchoLedger -ErrorAction SilentlyContinue)) { Say 'E  the app was gone: started again'; Start-Process -FilePath $alias -ArgumentList '--autostart'; Start-Sleep -Seconds 8 }
  Say "E  before Explorer ends  $([TrayLook]::Look('EchoLedger').Change)"
  Get-Process -Name explorer -ErrorAction SilentlyContinue | Where-Object { $_.SessionId -eq $session } | Stop-Process -Force
  $clock = [System.Diagnostics.Stopwatch]::StartNew()
  while ($clock.Elapsed.TotalSeconds -lt 40 -and [TrayLook]::Taskbar() -notlike 'taskbar answers*') {
    if ($clock.Elapsed.TotalSeconds -gt 12 -and -not (Get-Process -Name explorer -ErrorAction SilentlyContinue)) { Say 'E  Explorer did not come back by itself: started'; Start-Process explorer.exe; Start-Sleep -Seconds 2 }
    Start-Sleep -Milliseconds 250
  }
  Say "E  Explorer ended and started again: taskbar after $('{0:0.0}' -f $clock.Elapsed.TotalSeconds) s"
  Say-Explorer
  Watch-Icon 'E' 34 $null -Full
  Save-Picture 'E-30s'
} catch { Say "E stopped: $($_.Exception.Message)" }
Get-Process -Name EchoLedger -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
Start-Sleep -Seconds 2

# ---- F: a start after that. -------------------------------------------------------------------------------------------
try { Start-Check 'F' $alias } catch { Say "F stopped: $($_.Exception.Message)" }

# ---- What Windows wrote down about Explorer, and the table. -----------------------------------------------------------
$events = @(Get-WinEvent -FilterHashtable @{ LogName = 'Application'; Id = 1000, 1001, 1002; StartTime = $os.LastBootUpTime } -ErrorAction SilentlyContinue | Where-Object { $_.Message -match 'explorer|EchoLedger' })
Say "crash or hang records about Explorer or the app since the machine started: $($events.Count)"
$events | Select-Object -First 5 | ForEach-Object { Say "  $($_.TimeCreated.ToUniversalTime().ToString('HH:mm:ss')) UTC, $($_.Id): $(($_.Message -split "`r?`n")[0])" }
if ($player) { Stop-Process -Id $player.Id -Force -ErrorAction SilentlyContinue }
$lines = @("### Tray icon, $($os.Caption)", '', '| Start | Icon window after | Place (outside look) | Listed | The app''s own row |', '|---|---|---|---|---|')
$lines += $table | ForEach-Object { "| $($_['Phase']) | $($_['Window']) | $($_['Places'] -join '<br>') | $($_['Listed']) | $($_['Own']) |" }
$lines
$lines | Set-Content -Path (Join-Path $Report 'tray-look.md') -Encoding utf8NoBOM
if ($env:GITHUB_STEP_SUMMARY) { $lines | Add-Content -Path $env:GITHUB_STEP_SUMMARY -Encoding utf8NoBOM }
