# Finding out, on branch ci/tray-2022 only: does the tray icon's crate leave a timer running after the pointer was on the
# icon? The packaged app, started as at login (no window), its main thread's wake-ups counted before and after. Never merged.
param(
  [Parameter(Mandatory = $true)][string]$Msix,
  [Parameter(Mandatory = $true)][string]$Cert,
  [Parameter(Mandatory = $true)][string]$IdentityName
)
$ErrorActionPreference = 'Stop'
$began = [System.Diagnostics.Stopwatch]::StartNew()
function Say([string]$Line) { "[{0,6:0.0}] {1}" -f $began.Elapsed.TotalSeconds, $Line }
Add-Type -TypeDefinition (Get-Content (Join-Path $PSScriptRoot 'tray-look.cs') -Raw)
try { Import-Module Appx -ErrorAction Stop } catch { Import-Module Appx -UseWindowsPowerShell -WarningAction SilentlyContinue }
Import-Certificate -FilePath $Cert -CertStoreLocation Cert:\LocalMachine\TrustedPeople | Out-Null
Add-AppxPackage -Path $Msix
if (-not (Get-AppxPackage -Name $IdentityName)) { throw "The package $IdentityName is not installed." }

function Measure-Main([string]$When) {
  $thread = [TrayLook]::MainThread('EchoLedger')
  $before = [TrayLook]::Cycles($thread)
  $rate = '?'
  try {
    $samples = (Get-Counter -Counter '\Thread(echoledger*)\ID Thread', '\Thread(echoledger*)\Context Switches/sec' -SampleInterval 5 -MaxSamples 1).CounterSamples
    $own = @($samples | Where-Object { $_.Path -like '*\id thread' -and $_.CookedValue -eq $thread })[0]
    $rate = '{0:0.0}' -f @($samples | Where-Object { $_.Path -like '*\context switches/sec' -and $_.InstanceName -eq $own.InstanceName })[0].CookedValue
  } catch { Say "$When  counters: $($_.Exception.Message)"; Start-Sleep -Seconds 5 }
  $cycles = [TrayLook]::Cycles($thread) - $before
  Say "$When  main thread: $rate wake-ups a second, $('{0:0.00}' -f ($cycles / 1e6)) million cycles in 5 s; icon: $([TrayLook]::Look('EchoLedger').Where)"
}

Start-Process -FilePath (Join-Path $env:LOCALAPPDATA 'Microsoft\WindowsApps\EchoLedger.exe') -ArgumentList '--autostart'
Start-Sleep -Seconds 20
Measure-Main 'at rest, never touched'
Measure-Main 'at rest, once more'
foreach ($turn in 1, 2, 3) {
  $look = [TrayLook]::Look('EchoLedger')
  if ($look.Where -like 'hidden part*') { Say "turn $turn  the small arrow: $([TrayLook]::ClickArrow())"; Start-Sleep -Milliseconds 1200 }
  Say "turn $turn  $([TrayLook]::Hover('EchoLedger'))"
  Start-Sleep -Milliseconds 800
  Measure-Main "turn $turn, pointer gone, hidden part $([TrayLook]::Look('EchoLedger').Open)"
  if ([TrayLook]::Look('EchoLedger').Open -like 'open*') { Say "turn $turn  the small arrow again: $([TrayLook]::ClickArrow())"; Start-Sleep -Milliseconds 800; Measure-Main "turn $turn, hidden part closed" }
}
Start-Sleep -Seconds 30
Measure-Main '30 s later, nothing touched'
Say "the app: $(@(Get-Process -Name EchoLedger -ErrorAction SilentlyContinue).Count) running"
