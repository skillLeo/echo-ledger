# Finding out, on branch ci/tray-2022 only: on Windows 11 and Server 2025 (the same family), what Windows answers for the
# app's tray icon behind the small arrow, and whether the app gets the clicks made there. Never merged.
# The packaged app, started as at login (no window, only the icon):
#   0  only where Windows' own first setup still covers the desktop and its taskbar takes no icon (the hosted Windows 11):
#      what it answers then, and whether the icon of an app started meanwhile comes once the taskbar is there;
#   1  as Windows places it by itself, clicked there;
#   2  shown with Windows' own setting for the icon, then started again and clicked.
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
function Say([string]$Line) { "[{0,6:0.0}] {1}" -f $began.Elapsed.TotalSeconds, $Line | Out-Host }
Add-Type -TypeDefinition (Get-Content (Join-Path $PSScriptRoot 'tray-look.cs') -Raw)
Add-Type -AssemblyName System.Drawing, System.Windows.Forms, UIAutomationClient, UIAutomationTypes
$app = 'EchoLedger'
$session = [System.Diagnostics.Process]::GetCurrentProcess().SessionId

$os = Get-CimInstance Win32_OperatingSystem
Say "Windows: $($os.Caption), build $([System.Environment]::OSVersion.Version), $env:PROCESSOR_ARCHITECTURE, started $($os.LastBootUpTime.ToUniversalTime().ToString('HH:mm:ss')) UTC, now $([datetime]::UtcNow.ToString('HH:mm:ss')) UTC"
function Say-Explorer { foreach ($one in @(Get-Process -Name explorer -ErrorAction SilentlyContinue | Where-Object { $_.SessionId -eq $session })) { Say "Explorer: process $($one.Id), started $('{0:0}' -f ((Get-Date) - $one.StartTime).TotalSeconds) s ago; $([TrayLook]::Taskbar())" } }
Say-Explorer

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
      [pscustomobject]@{ Name = ($now.Name -split "`r?`n")[0]; Rect = $(if ($at.IsEmpty) { [TrayLook]::Rect(0, 0, 0, 0) } else { [TrayLook]::Rect($at.X, $at.Y, $at.Width, $at.Height) }) }
    }
  } catch { Say "a list cannot be read: $($_.Exception.Message)" }
}
$bar = 'Shell_TrayWnd'; $flyout = 'TopLevelWindowForOverflowXamlIsland'
function Get-Listed([string]$WindowClass) { $all = @(Get-Buttons $WindowClass); if ($all) { ($all | ForEach-Object { "`"$($_.Name)`" $($_.Rect)" }) -join ', ' } else { 'nothing' } }
function Get-Answer { @([TrayLook]::Answers($app)) }
function Get-Said { $answers = @(Get-Answer); if ($answers) { $answers -join '; ' } else { 'it has no icon of the app' } }
function Look-Now([string]$When) {
  Say "$When  WINDOWS SAYS $(Get-Said)"
  Say "$When  in the taskbar: $(Get-Listed $bar)"
  Say "$When  in the hidden part: $(Get-Listed $flyout)"
}
function Start-App([double]$Wait = 40) {
  Get-Process -Name $app -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
  Start-Sleep -Seconds 2
  Start-Process -FilePath (Join-Path $env:LOCALAPPDATA 'Microsoft\WindowsApps\EchoLedger.exe') -ArgumentList '--autostart'
  $clock = [System.Diagnostics.Stopwatch]::StartNew()
  while ($clock.Elapsed.TotalSeconds -lt $Wait -and -not @(Get-Answer)) { Start-Sleep -Milliseconds 250 }
  Say "started as at login: $(if (@(Get-Answer)) { 'Windows has the icon after {0:0.0} s' -f $clock.Elapsed.TotalSeconds } else { "Windows has no icon of it after $Wait s; the app runs: $(@(Get-Process -Name $app -ErrorAction SilentlyContinue).Count), its icon window: 0x$('{0:X}' -f [TrayLook]::Look($app).Window)" })"
  Start-Sleep -Seconds 4
}
# As a person does it: the hidden part opened first when the icon is in there, then the click on the icon.
function Get-Own([string]$WindowClass) { Get-Buttons $WindowClass | Where-Object { $_.Name -like 'EchoLedger*' } | Select-Object -First 1 }
function Main-Open { [TrayLook]::Windows($app) -like '*"EchoLedger" (*' }
function Click-Icon([string]$When, [bool]$Right) {
  $kind = if ($Right) { 'right' } else { 'left' }
  $own = Get-Own $bar; $where = 'shown in the taskbar'
  if (-not $own) {
    $where = 'in the open hidden part'
    $own = Get-Own $flyout
    if (-not $own) {
      $arrow = Get-Buttons $bar | Where-Object { $_.Name -like 'Show Hidden Icons*' } | Select-Object -First 1
      if (-not $arrow) { Say "$When  $kind click: no small arrow found"; return }
      Say "$When  the small arrow: $([TrayLook]::ClickAt($arrow.Rect, $false))"
      Start-Sleep -Milliseconds 1800
      Look-Now "$When, hidden part open"
      if ($Right) { Save-Picture "$When-open" }
      $own = Get-Own $flyout
    }
  }
  if (-not $own) { Say "$When  $kind click: the icon is in no list"; return }
  Say "$When  the main window is open before: $(Main-Open)"
  Say "$When  the icon, $where at $($own.Rect): $([TrayLook]::ClickAt($own.Rect, $Right))"
  if ($Right) {
    Start-Sleep -Seconds 2
    Say "$When  AFTER THE RIGHT CLICK the app's menu: $([TrayLook]::Menu($app))"
    Save-Picture "$When-right-click"
    [TrayLook]::Escape(); Start-Sleep -Milliseconds 700; [TrayLook]::Escape(); Start-Sleep -Milliseconds 700
  } else {
    Start-Sleep -Seconds 6
    Say "$When  AFTER THE LEFT CLICK the main window is open: $(Main-Open)"
    Save-Picture "$When-left-click"
  }
}

try { Import-Module Appx -ErrorAction Stop } catch { Import-Module Appx -UseWindowsPowerShell -WarningAction SilentlyContinue }
Import-Certificate -FilePath $Cert -CertStoreLocation Cert:\LocalMachine\TrustedPeople | Out-Null
Add-AppxPackage -Path $Msix
if (-not (Get-AppxPackage -Name $IdentityName)) { throw "The package $IdentityName is not installed." }
$probe = [TrayProbe]::new()
Say "before the first start  $([TrayLook]::Front(512, 384))"
Say "before the first start  in the taskbar: $(Get-Listed $bar)"
Say "before the first start  a test icon: $($probe.Add()); place $($probe.Place())"

# ---- 0: the taskbar takes no icon yet. --------------------------------------------------------------------------------
# Every half second: what the taskbar shows, whether Explorer said it was made, and whether Windows has the app's icon.
function Watch-Coming([string]$When, [double]$Seconds) {
  $clock = [System.Diagnostics.Stopwatch]::StartNew(); $last = ''; $since = $null
  while ($clock.Elapsed.TotalSeconds -lt $Seconds) {
    $shows = @(Get-Buttons $bar).Count; $has = @(Get-Answer).Count
    $now = "the taskbar shows $shows icons, TaskbarCreated heard $($probe.Heard) times, WINDOWS SAYS $(Get-Said)"
    if ($now -ne $last) { $last = $now; Say "$When  t=$('{0:0.0}' -f $clock.Elapsed.TotalSeconds) s  $now" }
    if ($has -and $shows -and $null -eq $since) { $since = $clock.Elapsed.TotalSeconds }
    if ($null -ne $since -and $clock.Elapsed.TotalSeconds - $since -gt 6) { break }
    Start-Sleep -Milliseconds 500
  }
  Say "$When  $([TrayLook]::Front(512, 384))"
}
if (-not @(Get-Buttons $bar)) {
  try {
    Say "0 setup  programs with a window here: $(@(Get-Process | Where-Object { $_.SessionId -eq $session -and ($_.MainWindowHandle -ne 0 -or $_.Name -match 'OOBE|CloudExperience|WWAHost|FirstLogon') } | ForEach-Object { "$($_.Name) ($($_.Id))" }) -join ', ')"
    Start-App 20
    Look-Now '0 setup, the app started meanwhile'
    Say "0 setup  a test icon: $($probe.Add()); place $($probe.Place())"
    Save-Picture '0-setup'
    # The page is skipped by its policy, and its programs end; Explorer goes on.
    $policy = 'HKLM:\SOFTWARE\Policies\Microsoft\Windows\OOBE'
    New-Item -Path $policy -Force | Out-Null
    Set-ItemProperty -Path $policy -Name DisablePrivacyExperience -Value 1 -Type DWord
    foreach ($one in @(Get-Process | Where-Object { $_.SessionId -eq $session -and $_.Name -match 'OOBE|CloudExperience|WWAHost|FirstLogon' })) { Say "0 setup  ended: $($one.Name) ($($one.Id))"; Stop-Process -Id $one.Id -Force -ErrorAction SilentlyContinue }
    Watch-Coming '0 page ended' 45
    Save-Picture '0-page-ended'
    Say "0 page ended  a test icon: $($probe.Add()); place $($probe.Place())"
    if (@(Get-Buttons $bar) -and -not @(Get-Answer)) {
      Say "0 page ended  THE TASKBAR IS THERE AND THE APP HAS NO ICON; asked to add it again: $([TrayLook]::AddAgain($app))"
      Watch-Coming '0 asked again' 15
    }
    if (-not @(Get-Buttons $bar)) {
      Say '0 Explorer  started again, the app keeps running'
      Get-Process -Name explorer -ErrorAction SilentlyContinue | Where-Object { $_.SessionId -eq $session } | Stop-Process -Force
      Start-Sleep -Seconds 12
      if (-not (Get-Process -Name explorer -ErrorAction SilentlyContinue)) { Say '0 Explorer  did not come back by itself: started'; Start-Process explorer.exe }
      Watch-Coming '0 Explorer' 60
      Say-Explorer
      Save-Picture '0-explorer'
      Say "0 Explorer  a test icon: $($probe.Add()); place $($probe.Place())"
    }
  } catch { Say "0 stopped: $($_.Exception.Message)" }
}
Say "test icon removed: $($probe.Remove())"

# ---- 1: where Windows puts it by itself. ------------------------------------------------------------------------------
try {
  Start-App
  Look-Now '1 by itself'
  Save-Picture '1-by-itself'
  Click-Icon '1-by-itself' $true
  Click-Icon '1-by-itself' $false
} catch { Say "1 stopped: $($_.Exception.Message)" }

# ---- 2: shown, with Windows' own setting for the icon ("Other system tray icons" in the taskbar's settings). ----------
try {
  $keys = @(Get-ChildItem 'HKCU:\Control Panel\NotifyIconSettings' -ErrorAction SilentlyContinue | Where-Object { $_.GetValue('ExecutablePath') -like '*echoledger*' })
  foreach ($key in $keys) {
    Say "setting: $(Split-Path $key.GetValue('ExecutablePath') -Leaf), number $($key.GetValue('UID')): shown was '$($key.GetValue('IsPromoted'))', now 1"
    Set-ItemProperty -Path $key.PSPath -Name IsPromoted -Value 1 -Type DWord
  }
  if (-not $keys) { Say 'setting: Windows keeps none for this app' }
  Start-App
  Look-Now '2 shown'
  Click-Icon '2-shown' $true
  Click-Icon '2-shown' $false
} catch { Say "2 stopped: $($_.Exception.Message)" }
Say "the app: $(@(Get-Process -Name $app -ErrorAction SilentlyContinue).Count) running"
Get-Process -Name $app -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
