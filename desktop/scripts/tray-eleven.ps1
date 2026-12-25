# Finding out, on branch ci/tray-2022 only: on Windows 11 and Server 2025 (the same family), what Windows answers for the
# app's tray icon behind the small arrow, and whether the app gets the clicks made there. Never merged.
# The packaged app, started as at login (no window, only the icon):
#   1  as Windows places it by itself;
#   2  put behind the small arrow with Windows' own setting for the icon, then started again: closed, opened, clicked;
#   3  shown again with that setting, then started again: clicked, and the pointer moved over it with the main thread's
#      wake-ups counted before and after.
#   pwsh -File desktop/scripts/tray-eleven.ps1 -Msix EchoLedger-test-x64.msix -Cert EchoLedger-test.cer -IdentityName EchoLedger.Test
param(
  [Parameter(Mandatory = $true)][string]$Msix,
  [Parameter(Mandatory = $true)][string]$Cert,
  [Parameter(Mandatory = $true)][string]$IdentityName,
  [string]$Report = (Join-Path $(if ($env:RUNNER_TEMP) { $env:RUNNER_TEMP } else { [System.IO.Path]::GetTempPath() }) 'tray-look')
)
$ErrorActionPreference = 'Stop'
New-Item -ItemType Directory -Path $Report -Force | Out-Null
$began = [System.Diagnostics.Stopwatch]::StartNew()
function Say([string]$Line) { "[{0,6:0.0}] {1}" -f $began.Elapsed.TotalSeconds, $Line }
Add-Type -TypeDefinition (Get-Content (Join-Path $PSScriptRoot 'tray-look.cs') -Raw)
Add-Type -AssemblyName System.Drawing, System.Windows.Forms, UIAutomationClient, UIAutomationTypes
$app = 'EchoLedger'
$session = [System.Diagnostics.Process]::GetCurrentProcess().SessionId

$os = Get-CimInstance Win32_OperatingSystem
Say "Windows: $($os.Caption), build $([System.Environment]::OSVersion.Version), $env:PROCESSOR_ARCHITECTURE, started $($os.LastBootUpTime.ToUniversalTime().ToString('HH:mm:ss')) UTC, now $([datetime]::UtcNow.ToString('HH:mm:ss')) UTC"
foreach ($one in @(Get-Process -Name explorer -ErrorAction SilentlyContinue | Where-Object { $_.SessionId -eq $session })) { Say "Explorer: started $('{0:0}' -f ((Get-Date) - $one.StartTime).TotalSeconds) s ago; $([TrayLook]::Taskbar())" }
$explorer = Get-ItemProperty -Path 'HKCU:\Software\Microsoft\Windows\CurrentVersion\Explorer' -ErrorAction SilentlyContinue
Say "settings: $(@(if ($explorer) { $explorer.PSObject.Properties | Where-Object { $_.Name -match 'Tray|Notif|Chevron' } | ForEach-Object { "$($_.Name)=$($_.Value)" } }) -join ', ')"

function Save-Picture([string]$Name) {
  # The hosted machine's own screen, bottom right: the notification area and what opens above it.
  try {
    $screen = [System.Windows.Forms.Screen]::PrimaryScreen.Bounds
    $width = [math]::Min(640, $screen.Width); $height = [math]::Min(520, $screen.Height)
    $bitmap = [System.Drawing.Bitmap]::new($width, $height)
    $canvas = [System.Drawing.Graphics]::FromImage($bitmap)
    $canvas.CopyFromScreen($screen.Right - $width, $screen.Bottom - $height, 0, 0, $bitmap.Size)
    $bitmap.Save((Join-Path $Report "$Name.png"), [System.Drawing.Imaging.ImageFormat]::Png)
    $canvas.Dispose(); $bitmap.Dispose()
    Say "picture: $Name.png (screen $($screen.Width)x$($screen.Height))"
  } catch { Say "picture: $Name failed: $($_.Exception.Message)" }
}

# The icons as Windows describes them to screen readers: in the taskbar, and in the hidden part while it is open.
function Get-Buttons([string]$WindowClass) {
  try {
    $root = [System.Windows.Automation.AutomationElement]::RootElement
    $of = [System.Windows.Automation.PropertyCondition]::new([System.Windows.Automation.AutomationElement]::ClassNameProperty, $WindowClass)
    $window = $root.FindFirst([System.Windows.Automation.TreeScope]::Children, $of)
    if (-not $window) { return }
    foreach ($one in $window.FindAll([System.Windows.Automation.TreeScope]::Descendants, [System.Windows.Automation.Condition]::TrueCondition)) {
      $now = $one.Current
      if ($now.ClassName -notlike 'SystemTray.*' -and $now.AutomationId -notin 'NotifyItemIcon', 'SystemTrayIcon') { continue }
      $at = $now.BoundingRectangle
      [pscustomobject]@{ Name = ($now.Name -split "`r?`n")[0]; Id = $now.AutomationId; Rect = $(if ($at.IsEmpty) { [TrayLook]::Rect(0, 0, 0, 0) } else { [TrayLook]::Rect($at.X, $at.Y, $at.Width, $at.Height) }) }
    }
  } catch { [pscustomobject]@{ Name = "cannot be read: $($_.Exception.Message)"; Id = 'none'; Rect = [TrayLook]::Rect(0, 0, 0, 0) } }
}
$bar = 'Shell_TrayWnd'; $flyout = 'TopLevelWindowForOverflowXamlIsland'
function Get-Listed([string]$WindowClass) { $all = @(Get-Buttons $WindowClass); if ($all) { ($all | ForEach-Object { "`"$($_.Name)`" $($_.Rect)" }) -join ', ' } else { 'nothing' } }
function Get-Answer { @([TrayLook]::Answers($app)) }
function Look-Now([string]$When) {
  $answers = @(Get-Answer)
  Say "$When  WINDOWS SAYS $(if ($answers) { $answers -join '; ' } else { 'it has no icon of the app' })"
  Say "$When  in the taskbar: $(Get-Listed $bar)"
  Say "$When  in the hidden part: $(Get-Listed $flyout)"
}
function Wait-Answer([scriptblock]$Right, [double]$Seconds) {
  $clock = [System.Diagnostics.Stopwatch]::StartNew()
  while ($clock.Elapsed.TotalSeconds -lt $Seconds) { if (@(Get-Answer | Where-Object $Right)) { return $clock.Elapsed.TotalSeconds }; Start-Sleep -Milliseconds 250 }
  return -1
}
# Windows' own setting for the icon: "Other system tray icons" in the taskbar's settings, one switch for each program.
function Set-Shown([int]$Shown) {
  $keys = @(Get-ChildItem 'HKCU:\Control Panel\NotifyIconSettings' -ErrorAction SilentlyContinue | Where-Object { $_.GetValue('ExecutablePath') -like '*echoledger*' })
  foreach ($key in $keys) {
    Say "setting: $($key.PSChildName), $(Split-Path $key.GetValue('ExecutablePath') -Leaf), number $($key.GetValue('UID')): shown was '$($key.GetValue('IsPromoted'))', now $Shown"
    Set-ItemProperty -Path $key.PSPath -Name IsPromoted -Value $Shown -Type DWord
  }
  if (-not $keys) { Say 'setting: Windows keeps none for this app' }
}
function Start-App {
  Get-Process -Name $app -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
  Start-Sleep -Seconds 2
  Start-Process -FilePath (Join-Path $env:LOCALAPPDATA 'Microsoft\WindowsApps\EchoLedger.exe') -ArgumentList '--autostart'
  $after = Wait-Answer { $true } 40
  Say "started as at login: $(if ($after -ge 0) { 'Windows has the icon after {0:0.0} s' -f $after } else { 'Windows has no icon of it after 40 s' })"
  Start-Sleep -Seconds 4
}
# As a person does it: the hidden part opened first when the icon is in there, then the click on the icon.
function Click-Icon([string]$When, [bool]$Right) {
  $kind = if ($Right) { 'right' } else { 'left' }
  $answer = @(Get-Answer)[0]
  if (-not $answer) { Say "$When  $kind click: no icon to click"; return }
  if (-not $answer.Shown) {
    $arrow = if (-not $answer.Empty) { $answer.Rect } else { @(Get-Buttons $bar | Where-Object { $_.Name -like '*idden*con*' } | Select-Object -First 1).Rect }
    if (-not $arrow) { Say "$When  $kind click: no small arrow found"; return }
    Say "$When  the small arrow: $([TrayLook]::ClickAt($arrow, $false))"
    Start-Sleep -Milliseconds 1800
    Look-Now "$When, hidden part open"
    if ($Right) { Save-Picture "$When-open" }
    $answer = @(Get-Answer)[0]
  }
  $place = if ($answer -and $answer.Shown) { $answer.Rect } else { @(Get-Buttons $flyout | Where-Object { $_.Name -like '*EchoLedger*' } | Select-Object -First 1).Rect }
  if (-not $place) { Say "$When  $kind click: the icon has no place to click"; return }
  Say "$When  the app's windows before: $([TrayLook]::Windows($app))"
  Say "$When  $([TrayLook]::ClickAt($place, $Right))"
  if ($Right) {
    Start-Sleep -Seconds 2
    Say "$When  AFTER THE RIGHT CLICK the app's menu: $([TrayLook]::Menu($app))"
    Save-Picture "$When-right-click"
    [TrayLook]::Escape(); Start-Sleep -Milliseconds 700; [TrayLook]::Escape(); Start-Sleep -Milliseconds 700
  } else {
    Start-Sleep -Seconds 6
    Say "$When  AFTER THE LEFT CLICK the app's windows: $([TrayLook]::Windows($app))"
    Save-Picture "$When-left-click"
  }
}
function Measure-Main([string]$When) {
  $thread = [TrayLook]::MainThread($app)
  $before = [TrayLook]::Cycles($thread)
  $rate = '?'
  try {
    $samples = (Get-Counter -Counter '\Thread(echoledger*)\ID Thread', '\Thread(echoledger*)\Context Switches/sec' -SampleInterval 5 -MaxSamples 1).CounterSamples
    $own = @($samples | Where-Object { $_.Path -like '*\id thread' -and $_.CookedValue -eq $thread })[0]
    $rate = '{0:0.0}' -f @($samples | Where-Object { $_.Path -like '*\context switches/sec' -and $_.InstanceName -eq $own.InstanceName })[0].CookedValue
  } catch { Say "$When  counters: $($_.Exception.Message)"; Start-Sleep -Seconds 5 }
  $cycles = [TrayLook]::Cycles($thread) - $before
  Say "$When  main thread: $rate wake-ups a second, $('{0:0.00}' -f ($cycles / 1e6)) million cycles in 5 s"
}

try { Import-Module Appx -ErrorAction Stop } catch { Import-Module Appx -UseWindowsPowerShell -WarningAction SilentlyContinue }
Import-Certificate -FilePath $Cert -CertStoreLocation Cert:\LocalMachine\TrustedPeople | Out-Null
Add-AppxPackage -Path $Msix
if (-not (Get-AppxPackage -Name $IdentityName)) { throw "The package $IdentityName is not installed." }
Say "before the first start  in the taskbar: $(Get-Listed $bar)"

# ---- 1: where Windows puts it by itself. ------------------------------------------------------------------------------
Start-App
Look-Now '1 by itself'
Save-Picture '1-by-itself'

# ---- 2: behind the small arrow. ---------------------------------------------------------------------------------------
try {
  Set-Shown 0
  $after = Wait-Answer { -not $_.Shown } 15
  Say "2 behind the arrow  $(if ($after -ge 0) { 'moved while the app runs, after {0:0.0} s' -f $after } else { 'not moved while the app runs' })"
  Look-Now '2 behind the arrow'
  Start-App
  Look-Now '2 behind the arrow, started again'
  Save-Picture '2-closed'
  Click-Icon '2-behind-the-arrow' $true
  Click-Icon '2-behind-the-arrow' $false
} catch { Say "2 stopped: $($_.Exception.Message)" }

# ---- 3: shown. --------------------------------------------------------------------------------------------------------
try {
  Set-Shown 1
  $after = Wait-Answer { $_.Shown } 15
  Say "3 shown  $(if ($after -ge 0) { 'moved while the app runs, after {0:0.0} s' -f $after } else { 'not moved while the app runs' })"
  Start-App
  Look-Now '3 shown, started again'
  Start-Sleep -Seconds 10
  Measure-Main '3 at rest, never touched'
  foreach ($turn in 1, 2, 3) {
    $answer = @(Get-Answer)[0]
    if (-not $answer -or -not $answer.Shown) { Say "3 turn $turn  not shown: $answer"; continue }
    Say "3 turn $turn  $([TrayLook]::HoverAt($answer.Rect))"
    Start-Sleep -Milliseconds 800
    Measure-Main "3 turn $turn, pointer gone"
  }
  Start-Sleep -Seconds 20
  Measure-Main '3 20 s later, nothing touched'
  Click-Icon '3-shown' $true
  Click-Icon '3-shown' $false
} catch { Say "3 stopped: $($_.Exception.Message)" }
Say "the app: $(@(Get-Process -Name $app -ErrorAction SilentlyContinue).Count) running"
Get-Process -Name $app -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
