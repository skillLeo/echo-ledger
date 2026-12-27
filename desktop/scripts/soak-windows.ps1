# The long-recording soak test, for desktop-soak.yml: the installed Windows app records a two-sided call for an hour
# (or -Minutes) on a GitHub runner with VB-Cable (install-test-audio.ps1), and this script watches it every minute.
#
# The call: soak-audio.mjs's minute of two voices taking turns, played over and over by a hidden process of its own
# into VB-Cable, whose recording side is the microphone, so the app hears it on both sides (the computer's sound and the
# microphone carry the same voices: one cable). The app is signed in against a stand-in server on 127.0.0.1
# (soak-stand-in.mjs: the real server's answers from docs/api-samples, and uploads taken and checked as the server takes
# them), with a throwaway device token made here: it goes into Windows' Credential Manager where the app's keyring looks
# (net/keychain.rs) and into the stand-in's environment, and nowhere else (never printed, never written to a file).
# settings.json says each call is transcribed when it ends (no card to answer), with live captions off (they need a real
# speech service).
#
# The recording starts as a person starts one, with the shortcut Ctrl+Alt+Shift+R (Start or stop recording), and stops
# with it again after -Minutes. Every minute, from the start, one row of soak.csv: the app's private and working memory,
# handles, threads, GDI and USER objects and CPU; the same for its WebView2 processes (all of the app's child processes);
# how far mic.wav and system.wav have grown and how loud their last 10 s are. Then the recording is finished (recording.ogg), uploaded to the stand-in in
# chunks, put together there and checked: its size and SHA-256 against what the app declared, and every Ogg page
# (ogg-check.mjs); its length against the time it recorded for.
#
# It passes when, after -Warmup minutes, the app's private memory grew less than -AppGrowthMb, its WebView2 processes'
# less than -WebViewGrowthMb, handles and GDI/USER objects less than their bounds; both files grew every minute and
# held sound (not silence); the app
# never stopped, panicked or left a crash dump; the stand-in never answered an upload with an error; the upload is
# whole; and its length is right to within -LengthToleranceS seconds. What it finds goes to -Out: soak.csv,
# summary.md (also the job's summary), summary.json, the app's own output, the stand-in's request log (method, path,
# status) and its upload summary. Never any audio: the uploaded file stays in the runner's temp folder.
#   pwsh -File desktop/scripts/soak-windows.ps1 -Exe <installed EchoLedger exe> [-Minutes 60] [-Out <folder>] [-Identifier com.echoledger.desktop]
# -Identifier: another build of the app, EchoLedger Test, which keeps its sign-in and its data under a name of its own.
# -Captions: with live captions, made up by the stand-in server (madad-window/captions.mjs).
# -Steady: one tone without a pause instead of the two voices, from a player that goes before the other programs, so that a
# hole in the recording is no hole of the sound (madad-real-window/call.mjs, "full").
# -AppPriority: the app gets this priority as soon as it starts. GitHub's own programs may stand below the normal one, and
# what they start stands there too, while a person's double-click gives the normal one.
param(
  [Parameter(Mandatory = $true)][string]$Exe,
  [string]$Out = '',
  [ValidateRange(3, 240)][int]$Minutes = 60,
  [int]$Warmup = 10,
  [double]$AppGrowthMb = 48,
  [double]$WebViewGrowthMb = 96,
  [int]$HandleGrowth = 300,
  [int]$GuiGrowth = 100,
  [double]$LengthToleranceS = 10,
  # 50: 49 short calls come first, one after the other in the same run of the app; each has to start, end and be sent.
  [ValidateRange(1, 200)][int]$Calls = 1,
  [ValidateRange(5, 300)][int]$CallSeconds = 20,
  [ValidatePattern('^[a-z.]+$')][string]$Identifier = 'com.echoledger.desktop',
  [switch]$Captions,
  [switch]$Steady,
  [ValidateSet('', 'Normal', 'BelowNormal', 'High')][string]$AppPriority = ''
)
# A GitHub Windows runner only, before anything else: it puts a throwaway sign-in in Credential Manager where the app
# keeps its own (and deletes it afterwards), writes the app's settings and data, and sets the microphone, crash-dump
# and first-run keys. On a person's PC those are their sign-in, settings and recordings.
if (-not $IsWindows -or $env:GITHUB_ACTIONS -ne 'true' -or -not $env:RUNNER_TEMP) {
  throw 'soak-windows.ps1 runs on a GitHub Windows runner only: it replaces the app''s sign-in, settings and data.'
}
$ErrorActionPreference = 'Stop'
$temp = $env:RUNNER_TEMP
if (-not $Out) { $Out = Join-Path $temp 'soak' }
$null = New-Item -ItemType Directory -Force -Path $Out
$Out = (Resolve-Path $Out).Path
$work = Join-Path $temp 'soak-work' # the call's sound and the uploaded file: never kept
$null = New-Item -ItemType Directory -Force -Path $work
# A short trial run keeps a third of its minutes for the warm-up.
if ($Warmup -gt [math]::Floor($Minutes / 3)) { $Warmup = [math]::Max(1, [math]::Floor($Minutes / 3)) }

$version = [System.Environment]::OSVersion.Version
$caption = (Get-CimInstance Win32_OperatingSystem).Caption
$cores = [System.Environment]::ProcessorCount
Write-Host "Windows: $caption, build $($version.Build), $env:PROCESSOR_ARCHITECTURE, $cores cores"

Add-Type -TypeDefinition @'
using System;
using System.Linq;
using System.Runtime.InteropServices;
using System.Text;
using System.Threading;

public static class ElSoak {
    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)] struct CREDENTIAL {
        public uint Flags, Type; public IntPtr TargetName, Comment; public uint WrittenLow, WrittenHigh;
        public uint CredentialBlobSize; public IntPtr CredentialBlob; public uint Persist, AttributeCount;
        public IntPtr Attributes, TargetAlias, UserName;
    }
    [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)] static extern bool CredRead(string target, uint type, uint flags, out IntPtr credential);
    [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)] static extern bool CredWrite(ref CREDENTIAL credential, uint flags);
    [DllImport("advapi32.dll")] static extern void CredFree(IntPtr buffer);
    [DllImport("user32.dll")] static extern void keybd_event(byte vk, byte scan, uint flags, UIntPtr extra);
    [DllImport("user32.dll")] static extern uint GetGuiResources(IntPtr process, uint flags);

    /// Presses the keys together, as a person does, and lets them go in the other order.
    public static void Keys(byte[] keys) {
        for (int i = 0; i < keys.Length; i++) { keybd_event(keys[i], 0, 0, UIntPtr.Zero); Thread.Sleep(40); }
        for (int i = keys.Length - 1; i >= 0; i--) { keybd_event(keys[i], 0, 2, UIntPtr.Zero); Thread.Sleep(40); }
    }
    /// A process's GDI objects (0) or USER objects (1).
    public static uint Gui(IntPtr process, uint which) { return GetGuiResources(process, which); }

    /// The level, in dB below full scale, of the last `seconds` of a 16-bit mono WAV still being written (read without
    /// locking it); -120 for silence or a file too short.
    public static double Level(string path, int seconds) {
        try {
            using (var f = new System.IO.FileStream(path, System.IO.FileMode.Open, System.IO.FileAccess.Read, System.IO.FileShare.ReadWrite | System.IO.FileShare.Delete)) {
                long want = 32000L * seconds, from = Math.Max(44, f.Length - want);
                from -= (from - 44) % 2;
                var bytes = new byte[f.Length - from];
                f.Seek(from, System.IO.SeekOrigin.Begin);
                int read = 0, n;
                while (read < bytes.Length && (n = f.Read(bytes, read, bytes.Length - read)) > 0) read += n;
                double sum = 0; int count = read / 2;
                for (int i = 0; i < count; i++) { double v = BitConverter.ToInt16(bytes, i * 2) / 32768.0; sum += v * v; }
                if (count == 0 || sum == 0) return -120;
                return Math.Round(10 * Math.Log10(sum / count), 1);
            }
        } catch { return -120; }
    }

    /// Whether the generic credential holds exactly `secret` as UTF-16LE for `user` ("ok"), else why not (never the value).
    public static string CheckCredential(string target, string user, string secret) {
        IntPtr p;
        if (!CredRead(target, 1 /* CRED_TYPE_GENERIC */, 0, out p)) return "missing (error " + Marshal.GetLastWin32Error() + ")";
        try {
            var c = (CREDENTIAL)Marshal.PtrToStructure(p, typeof(CREDENTIAL));
            var name = Marshal.PtrToStringUni(c.UserName);
            if (name != user) return "user is '" + name + "'";
            var want = Encoding.Unicode.GetBytes(secret);
            if (c.CredentialBlobSize != want.Length) return "blob is " + c.CredentialBlobSize + " bytes, not " + want.Length;
            var blob = new byte[c.CredentialBlobSize];
            Marshal.Copy(c.CredentialBlob, blob, 0, blob.Length);
            return blob.SequenceEqual(want) ? "ok" : "blob differs";
        } finally { CredFree(p); }
    }
    /// Writes the generic credential as the keyring does (UTF-16LE blob, the user name, kept on this computer).
    public static bool WriteCredential(string target, string user, string secret) {
        var blob = Encoding.Unicode.GetBytes(secret);
        var mem = Marshal.AllocHGlobal(blob.Length);
        var t = Marshal.StringToHGlobalUni(target); var u = Marshal.StringToHGlobalUni(user);
        try {
            Marshal.Copy(blob, 0, mem, blob.Length);
            var c = new CREDENTIAL { Type = 1, TargetName = t, UserName = u, CredentialBlobSize = (uint)blob.Length, CredentialBlob = mem, Persist = 2 };
            return CredWrite(ref c, 0);
        } finally { Marshal.FreeHGlobal(mem); Marshal.FreeHGlobal(t); Marshal.FreeHGlobal(u); }
    }
}
'@

# ---- What the run found -------------------------------------------------------------------------------------------
$failures = [System.Collections.Generic.List[string]]::new()
$notes = [System.Collections.Generic.List[string]]::new()
$facts = [ordered]@{ windows = "$caption, build $($version.Build), $env:PROCESSOR_ARCHITECTURE, $cores cores"; minutes = $Minutes; warmup = $Warmup }
$target = "device-token.$Identifier"
$requests = Join-Path $Out 'requests.jsonl'
$uploadsLog = Join-Path $Out 'uploads.jsonl'
$captionsLog = Join-Path $Out 'captions.jsonl'
$csv = Join-Path $Out 'soak.csv'
$appOut = Join-Path $Out 'app-out.txt'
$appErr = Join-Path $Out 'app-err.txt'
$readyFile = Join-Path $work 'ready.json'
$files = Join-Path $work 'uploads'
$dumps = Join-Path $work 'dumps'
$dataDir = Join-Path $env:APPDATA $Identifier
$recordings = Join-Path $dataDir 'recordings'
$server = $null; $player = $null; $app = $null
$rows = [System.Collections.Generic.List[object]]::new()

function Say([string]$text) { Write-Host "[$([DateTime]::UtcNow.ToString('HH:mm:ss'))] $text" }
function Fail([string]$text) { $failures.Add($text); Write-Host "::error title=Soak test::$text" }
function Note([string]$text) { $notes.Add($text); Write-Host "::warning title=Soak test::$text" }
function Mb([double]$bytes) { [math]::Round($bytes / 1MB, 1) }
# The stand-in's requests so far, one object each.
function Requests { @(Get-Content $requests -ErrorAction SilentlyContinue | ForEach-Object { try { $_ | ConvertFrom-Json } catch { $null } } | Where-Object { $_ -and $_.method }) }
# What has reached the stand-in: one object for each recording's file.
function Sent { @(Get-Content $uploadsLog -ErrorAction SilentlyContinue | ForEach-Object { $_ | ConvertFrom-Json } | Where-Object { $_.role -eq 'primary' }) }
# Starts a recording as a person starts one: its folder, once its sound is being written, or nothing.
# How often the app said that a recording waits for everybody's yes: the call window came with its question (only where it is on).
function WaitsForYes { @(Get-Content $appErr -ErrorAction SilentlyContinue | Where-Object { $_ -like '*asks first whether everybody said yes*' }).Count }
function StartOne {
  $asked = WaitsForYes; $answered = $false
  $before = @(Get-ChildItem $recordings -Directory -ErrorAction SilentlyContinue | ForEach-Object FullName)
  foreach ($try in 1, 2) {
    [ElSoak]::Keys([byte[]](0x11, 0x12, 0x10, 0x52)) # Ctrl+Alt+Shift+R
    $deadline = (Get-Date).AddSeconds(20)
    while ((Get-Date) -lt $deadline) {
      $new = Get-ChildItem $recordings -Directory -ErrorAction SilentlyContinue | Where-Object { $before -notcontains $_.FullName -and (Test-Path (Join-Path $_.FullName 'mic.wav')) } | Select-Object -First 1
      if ($new) { return $new.FullName }
      if (-not $answered -and (WaitsForYes) -gt $asked) {
        $answered = (& powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $PSScriptRoot 'madad-real-window/computer-windows.ps1') -SayYes $app.Id) -contains 'pressed'
        if ($answered) { Say 'The call window asked whether everybody said yes: pressed.' }
      }
      Start-Sleep -Milliseconds 250
    }
    Note "Ctrl+Alt+Shift+R (try $try) started no recording within 20 s."
  }
}
# mic.wav stops growing once the recording stops (it grows every quarter second while it records). A press that didn't reach the
# app: the Jump List's Stop recording, as a second start hands it over.
function MakeSureItStopped([string]$mic) {
  $still = $true
  $deadline = (Get-Date).AddSeconds(20)
  while ($still -and (Get-Date) -lt $deadline) {
    $a = Size $mic; Start-Sleep -Seconds 3
    $still = (Size $mic) -gt $a
  }
  if ($still) {
    Note 'The second Ctrl+Alt+Shift+R did not stop the recording: stopped with the Jump List task instead.'
    $null = Start-Process -FilePath $Exe -ArgumentList '--action=stop-recording' -PassThru
  }
}
# Every process started by the app, and theirs (its WebView2 processes).
function Descendants([int]$root) {
  $all = @(Get-CimInstance Win32_Process -Property ProcessId, ParentProcessId, Name)
  $found = [System.Collections.Generic.List[object]]::new()
  $queue = [System.Collections.Generic.Queue[int]]::new()
  $queue.Enqueue($root)
  while ($queue.Count) {
    $parent = $queue.Dequeue()
    foreach ($p in $all) {
      if ($p.ParentProcessId -eq $parent -and $p.ProcessId -ne $root -and -not ($found | Where-Object ProcessId -EQ $p.ProcessId)) {
        $found.Add($p); $queue.Enqueue([int]$p.ProcessId)
      }
    }
  }
  $found
}
# The size of a file still being written (it is opened for writing by the app: read without locking it).
function Size([string]$path) {
  try { $s = [System.IO.File]::Open($path, 'Open', 'Read', 'ReadWrite'); try { $s.Length } finally { $s.Dispose() } } catch { -1 }
}
# Seconds of 16 kHz mono 16-bit audio in a WAV of this size (its 44-byte header aside).
function Seconds([long]$bytes) { if ($bytes -lt 44) { 0 } else { [math]::Round(($bytes - 44) / 32000, 1) } }
# A least-squares slope, per hour, of the values against their minutes.
function Slope($points) {
  $n = $points.Count
  if ($n -lt 2) { return 0 }
  $mx = ($points | Measure-Object -Property X -Average).Average
  $my = ($points | Measure-Object -Property Y -Average).Average
  $num = 0.0; $den = 0.0
  foreach ($p in $points) { $num += ($p.X - $mx) * ($p.Y - $my); $den += ($p.X - $mx) * ($p.X - $mx) }
  if ($den -eq 0) { 0 } else { [math]::Round($num / $den * 60, 1) }
}

$lastCpu = $null; $lastKids = $null; $lastAt = $null
# One row: the app, its child processes, the two files.
function Sample([int]$minute, [string]$phase, [string]$folder) {
  $now = Get-Date
  $app.Refresh()
  $kids = @(Descendants $app.Id | ForEach-Object { Get-Process -Id $_.ProcessId -ErrorAction SilentlyContinue } | Where-Object { $_ })
  $kidsCpu = ($kids | ForEach-Object { try { $_.TotalProcessorTime.TotalSeconds } catch { 0 } } | Measure-Object -Sum).Sum
  $appCpu = $app.TotalProcessorTime.TotalSeconds
  $wall = if ($script:lastAt) { ($now - $script:lastAt).TotalSeconds } else { 0 }
  $mic = if ($folder) { Size (Join-Path $folder 'mic.wav') } else { -1 }
  $system = if ($folder) { Size (Join-Path $folder 'system.wav') } else { -1 }
  $seen = Requests
  $row = [pscustomobject][ordered]@{
    minute            = $minute
    phase             = $phase
    at_utc            = $now.ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ssZ')
    app_private_mb    = Mb $app.PrivateMemorySize64
    app_working_mb    = Mb $app.WorkingSet64
    app_handles       = $app.HandleCount
    app_threads       = $app.Threads.Count
    app_gdi           = [ElSoak]::Gui($app.Handle, 0)
    app_user          = [ElSoak]::Gui($app.Handle, 1)
    app_cpu_pct       = if ($wall -gt 0) { [math]::Round(($appCpu - $script:lastCpu) / $wall * 100, 1) } else { '' }
    webview_processes = $kids.Count
    webview_private_mb = Mb (($kids | Measure-Object -Property PrivateMemorySize64 -Sum).Sum)
    webview_working_mb = Mb (($kids | Measure-Object -Property WorkingSet64 -Sum).Sum)
    webview_handles   = [int](($kids | Measure-Object -Property HandleCount -Sum).Sum)
    webview_cpu_pct   = if ($wall -gt 0) { [math]::Round([math]::Max(0, $kidsCpu - $script:lastKids) / $wall * 100, 1) } else { '' }
    mic_wav_bytes     = $mic
    system_wav_bytes  = $system
    mic_seconds       = Seconds $mic
    system_seconds    = Seconds $system
    mic_db            = if ($folder) { [ElSoak]::Level((Join-Path $folder 'mic.wav'), 10) } else { '' }
    system_db         = if ($folder) { [ElSoak]::Level((Join-Path $folder 'system.wav'), 10) } else { '' }
    requests          = $seen.Count
    server_errors     = @($seen | Where-Object { $_.status -ge 500 }).Count
  }
  $script:lastCpu = $appCpu; $script:lastKids = $kidsCpu; $script:lastAt = $now
  $rows.Add($row)
  $row | Export-Csv -Path $csv -Append -NoTypeInformation -Encoding utf8NoBOM
  Say ("minute {0,3} {1}: app {2} MB private, {3} handles, {4}% CPU; WebView2 {5} MB in {6} processes, {7} handles; mic {8} s ({10} dB), system {9} s ({11} dB)" -f `
      $minute, $phase, $row.app_private_mb, $row.app_handles, $row.app_cpu_pct, $row.webview_private_mb, $row.webview_processes, $row.webview_handles, $row.mic_seconds, $row.system_seconds, $row.mic_db, $row.system_db)
  $row
}

try {
  if (-not (Test-Path $Exe)) { throw "No app at $Exe." }
  $exeName = [System.IO.Path]::GetFileName($Exe)
  $appVersion = ((Get-Item $Exe).VersionInfo.ProductVersion -split '[ +]')[0]
  $facts.app = "$exeName $appVersion"
  Say "App: $Exe ($appVersion)"

  # ---- The microphone, as a person's yes to Windows' question answers it; a crash leaves a dump -----------------------
  foreach ($key in 'HKCU:\Software\Microsoft\Windows\CurrentVersion\CapabilityAccessManager\ConsentStore\microphone',
    'HKCU:\Software\Microsoft\Windows\CurrentVersion\CapabilityAccessManager\ConsentStore\microphone\NonPackaged',
    'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\CapabilityAccessManager\ConsentStore\microphone') {
    if (-not (Test-Path $key)) { $null = New-Item -Path $key -Force }
    Set-ItemProperty -Path $key -Name Value -Value 'Allow'
  }
  $null = New-Item -ItemType Directory -Force -Path $dumps
  $wer = "HKLM:\SOFTWARE\Microsoft\Windows\Windows Error Reporting\LocalDumps\$exeName"
  $null = New-Item -Path $wer -Force
  Set-ItemProperty -Path $wer -Name DumpFolder -Value $dumps -Type ExpandString
  Set-ItemProperty -Path $wer -Name DumpType -Value 1 -Type DWord
  Set-ItemProperty -Path $wer -Name DumpCount -Value 3 -Type DWord
  # Windows Server's first sign-in privacy screen, which some images leave open, is closed and kept from coming back.
  $privacy = @(Get-Process -Name WWAHost -ErrorAction SilentlyContinue)
  if ($privacy.Count) {
    $oobe = 'HKLM:\SOFTWARE\Policies\Microsoft\Windows\OOBE'
    if (-not (Test-Path $oobe)) { $null = New-Item -Path $oobe -Force }
    Set-ItemProperty -Path $oobe -Name DisablePrivacyExperience -Value 1 -Type DWord
    $privacy | Stop-Process -Force -ErrorAction SilentlyContinue
    Say "Closed the first sign-in privacy screen (WWAHost)."
  }
  Say ('Sound devices: ' + ((Get-PnpDevice -Class AudioEndpoint -PresentOnly -ErrorAction SilentlyContinue | ForEach-Object FriendlyName) -join '; '))

  # ---- The stand-in server and the signed-in device -----------------------------------------------------------------
  $bytes = [byte[]]::new(24)
  [System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
  $token = -join ($bytes | ForEach-Object { $_.ToString('x2') })
  if ($env:GITHUB_ACTIONS -eq 'true') { Write-Host "::add-mask::$token" }
  Remove-Item $requests, $uploadsLog, $captionsLog, $readyFile, $csv -ErrorAction SilentlyContinue
  $start = [System.Diagnostics.ProcessStartInfo]::new((Get-Command node).Source)
  foreach ($arg in @((Join-Path $PSScriptRoot 'soak-stand-in.mjs'), '--samples', [System.IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..' '..' 'docs' 'api-samples')),
      '--log', $requests, '--ready', $readyFile, '--files', $files, '--summary', $uploadsLog)) { $start.ArgumentList.Add($arg) }
  if ($Captions) { foreach ($arg in '--captions', $captionsLog) { $start.ArgumentList.Add($arg) } }
  $start.UseShellExecute = $false
  $start.CreateNoWindow = $true
  # The token reaches the stand-in in its own environment only.
  $start.Environment['SOAK_TOKEN'] = $token
  $server = [System.Diagnostics.Process]::Start($start)
  $deadline = (Get-Date).AddSeconds(30)
  while (-not (Test-Path $readyFile)) {
    if ($server.HasExited) { throw "The stand-in server stopped: $(Get-Content $requests -Raw -ErrorAction SilentlyContinue)" }
    if ((Get-Date) -gt $deadline) { throw 'The stand-in server did not start within 30 s.' }
    Start-Sleep -Milliseconds 200
  }
  $serverUrl = "http://127.0.0.1:$((Get-Content $readyFile -Raw | ConvertFrom-Json).port)"
  Say "Stand-in server: $serverUrl"

  $null = & cmdkey "/generic:$target" '/user:device-token' "/pass:$token"
  $stored = [ElSoak]::CheckCredential($target, 'device-token', $token)
  if ($stored -ne 'ok') {
    if (-not [ElSoak]::WriteCredential($target, 'device-token', $token)) { throw 'The device token could not be stored in Credential Manager.' }
    $stored = [ElSoak]::CheckCredential($target, 'device-token', $token)
    if ($stored -ne 'ok') { throw "The device token does not read back from Credential Manager: $stored" }
  }
  Say 'Device token in Credential Manager.'

  $null = New-Item -ItemType Directory -Force -Path $dataDir
  [ordered]@{
    serverUrl = $serverUrl; pins = @(); deviceId = '01soakwindowsrunner00000'; deviceName = 'Windows runner'
    signInId = [guid]::NewGuid().ToString(); onboardingDone = $true; consentAcknowledged = $true
    closeTipShown = $true; trayTipShown = $true; shareNotice = $false; privateCallsMigrated = $true; privateCallsNotice = $false
    afterCall = 'always_transcribe'; afterCallNotice = $false; captionsOnRecord = [bool]$Captions; skipCallsShorterThanS = 0
    autoMode = $false; askUnknownApps = $false; autostart = $false; appLock = $false; screenMoments = $false
    sendDiagnostics = $false; activityNotifications = $false
  } | ConvertTo-Json -Depth 5 | Set-Content -Path (Join-Path $dataDir 'settings.json') -Encoding utf8NoBOM
  # The automatic Share Check ran for this app and system, so its test windows don't open 90 s after the start.
  [ordered]@{
    checks = @([ordered]@{ at = [DateTime]::UtcNow.ToString('o'); osBuild = "10.0.$($version.Build)"; appVersion = $appVersion; result = 'pass'; reason = $null; methods = @(); why = 'first' })
    guided = @()
  } | ConvertTo-Json -Depth 5 | Set-Content -Path (Join-Path $dataDir 'share-check.json') -Encoding utf8NoBOM

  # ---- The call, played over and over --------------------------------------------------------------------------------
  $call = Join-Path $work 'call.wav'
  if ($Steady) { & node (Join-Path $PSScriptRoot 'madad-real-window' 'steady.mjs') $call (($Minutes + 8) * 60) }
  else { & node (Join-Path $PSScriptRoot 'soak-audio.mjs') $call }
  if ($LASTEXITCODE -ne 0 -or -not (Test-Path $call)) { throw 'The call sound could not be made.' }
  $playFor = ($Minutes + 30) * 60 + $Calls * ($CallSeconds + 70)
  $player = Start-Process -FilePath powershell.exe -ArgumentList '-NoProfile', '-Command', "`$p = New-Object System.Media.SoundPlayer '$call'; `$p.PlayLooping(); Start-Sleep -Seconds $playFor" -PassThru -WindowStyle Hidden
  Start-Sleep -Seconds 2
  if ($player.HasExited) { throw 'The call sound stopped playing at once.' }
  if ($Steady) { $player.PriorityClass = 'High' }

  # ---- The app, and the recording started as a person starts one ------------------------------------------------------
  $app = Start-Process -FilePath $Exe -PassThru -RedirectStandardOutput $appOut -RedirectStandardError $appErr
  $null = $app.Handle # keeps the exit code readable after it ended
  if ($AppPriority) {
    $given = $app.PriorityClass
    $app.PriorityClass = $AppPriority
    $app.Refresh()
    Say "The app's priority: $($app.PriorityClass) (it was started with $given; this script has $((Get-Process -Id $PID).PriorityClass))."
  }
  $deadline = (Get-Date).AddSeconds(120)
  while (-not (Requests | Where-Object { $_.path -eq '/api/config' -and $_.status -eq 200 })) {
    if ($app.HasExited) { throw "The app exited with $($app.ExitCode) before it asked the server anything." }
    if ((Get-Date) -gt $deadline) { throw 'The app did not ask the stand-in for its config within 120 s.' }
    Start-Sleep -Milliseconds 500
  }
  Say 'The app is signed in to the stand-in.'
  Start-Sleep -Seconds 15
  $null = Sample 0 'before' ''

  # ---- -Calls: the short ones, one after the other in this run of the app ---------------------------------------------
  for ($n = 1; $n -lt $Calls; $n++) {
    $already = @(Sent).Count
    $name = "call $n of $Calls"
    Say "Now $name starts."
    $one = StartOne
    if (-not $one) { throw "No recording started in $name." }
    Start-Sleep -Seconds $CallSeconds
    [ElSoak]::Keys([byte[]](0x11, 0x12, 0x10, 0x52))
    Say "Now $name ended."
    MakeSureItStopped (Join-Path $one 'mic.wav')
    $deadline = (Get-Date).AddSeconds(60)
    while (@(Sent).Count -le $already -and -not $app.HasExited -and (Get-Date) -lt $deadline) { Start-Sleep -Milliseconds 500 }
    if ($app.HasExited) { throw "The app stopped in $name (exit code $($app.ExitCode))." }
    if (@(Sent).Count -le $already) { throw "The recording of $name was not sent within 60 s of its end." }
    if (-not @(Sent)[-1].ok) { Fail "The file of $name does not match what the app declared." }
    $facts.calls = $n
    if ($n % 5 -eq 0) { $null = Sample $n 'short call' '' }
  }

  $already = @(Sent).Count
  $folder = StartOne
  $startedAt = Get-Date
  if (-not $folder) { throw "No recording started. The app said: $((Get-Content $appErr -Tail 15 -ErrorAction SilentlyContinue) -join ' | ')" }
  if (-not (Test-Path (Join-Path $folder 'system.wav'))) { Start-Sleep -Seconds 2 }
  if (-not (Test-Path (Join-Path $folder 'system.wav'))) { Fail 'The recording has no system.wav: it is not a two-sided call recording.' }
  Say "Recording in $folder"
  $facts.recording = Split-Path $folder -Leaf
  $starts = Join-Path $dataDir 'recording-starts.log'

  # ---- Every minute ---------------------------------------------------------------------------------------------------
  $micBefore = 0.0; $systemBefore = 0.0
  for ($minute = 1; $minute -le $Minutes; $minute++) {
    $due = $startedAt.AddSeconds(60 * $minute)
    while ((Get-Date) -lt $due) {
      if ($app.HasExited) { break }
      Start-Sleep -Milliseconds ([math]::Min(1000, [math]::Max(10, ($due - (Get-Date)).TotalMilliseconds)))
    }
    if ($app.HasExited) { Fail "The app stopped during minute $minute (exit code $($app.ExitCode))."; break }
    if ($player.HasExited) { Fail "The call sound stopped playing during minute $minute." }
    $row = Sample $minute 'recording' $folder
    # Each file holds about a minute more than a minute ago (16 kHz: a stalled or slowed side shows here).
    if ($row.mic_seconds - $micBefore -lt 50) { Fail "mic.wav grew $([math]::Round($row.mic_seconds - $micBefore, 1)) s in minute $minute." }
    if ($row.system_seconds - $systemBefore -lt 50) { Fail "system.wav grew $([math]::Round($row.system_seconds - $systemBefore, 1)) s in minute $minute." }
    # And holds the call, not silence: the voices play at about -20 dB, VB-Cable carries them to both sides.
    if ($row.mic_db -lt -50) { Fail "The microphone side was silent in minute $minute ($($row.mic_db) dB over the last 10 s)." }
    if ($row.system_db -lt -50) { Fail "The computer's-sound side was silent in minute $minute ($($row.system_db) dB over the last 10 s)." }
    $micBefore = $row.mic_seconds; $systemBefore = $row.system_seconds
  }

  # ---- Stopped as it was started, finished, uploaded ------------------------------------------------------------------
  if (-not $app.HasExited) {
    $wavAtStop = Seconds (Size (Join-Path $folder 'mic.wav'))
    [ElSoak]::Keys([byte[]](0x11, 0x12, 0x10, 0x52))
    $stoppedAt = Get-Date
    $facts.recordedSeconds = [math]::Round(($stoppedAt - $startedAt).TotalSeconds, 1)
    Say "Stopped after $($facts.recordedSeconds) s (mic.wav had $wavAtStop s)."
    MakeSureItStopped (Join-Path $folder 'mic.wav')

    # The finished file, as soon as it shows (it may be deleted once uploaded).
    $deadline = (Get-Date).AddMinutes(15)
    $done = $null; $finalSize = $null; $finalAt = $null
    while ((Get-Date) -lt $deadline) {
      if (-not $finalSize) {
        foreach ($name in 'recording.ogg', 'recording.flac') {
          $path = Join-Path $folder $name
          if (Test-Path $path) { $finalSize = Size $path; $facts.finalFile = $name }
        }
      }
      $done = @(Sent | Select-Object -Skip $already)[-1]
      if ($done) { $finalAt = Get-Date; break }
      if ($app.HasExited) { Fail "The app stopped while finishing the recording (exit code $($app.ExitCode))."; break }
      Start-Sleep -Seconds 1
    }
    $finish = Requests | Where-Object { $_.path -match '^/api/sessions/[^/]+/finish$' -or ($_.path -eq '/api/sessions' -and $_.method -eq 'POST') } | Select-Object -Last 1
    if ($finish) { $facts.finishedAfterSeconds = [math]::Round(([datetime]$finish.at - $stoppedAt.ToUniversalTime()).TotalSeconds, 1) }
    if (-not $done) { Fail "No upload reached the stand-in within 15 minutes of the stop. The app said: $((Get-Content $appErr -Tail 15 -ErrorAction SilentlyContinue) -join ' | ')" }
    else {
      $facts.calls++
      $facts.uploadedAfterSeconds = [math]::Round(($finalAt - $stoppedAt).TotalSeconds, 1)
      $facts.upload = "$($done.mime), $($done.chunks) chunks, $(Mb $done.size) MB, declared $($done.declared_duration_ms) ms, $($done.channels) channels"
      Say "Uploaded: $($facts.upload)"
      if (-not $done.ok) { Fail "The uploaded file does not match what the app declared (size $($done.size) of $($done.declared_size), SHA-256 $($done.sha256) of $($done.declared_sha256))." }
      if ($done.mime -notmatch 'ogg|opus') { Note "The recording was kept as $($done.mime), not Ogg Opus (the encoder's fallback)." }
      if ($done.channels -ne 2) { Fail "The upload has $($done.channels) channel(s), not the call's two." }
      $declared = [double]$done.declared_duration_ms / 1000
      $facts.declaredSeconds = $declared
      if ([math]::Abs($declared - $facts.recordedSeconds) -gt $LengthToleranceS) {
        Fail "The recording says it is $declared s long; it recorded for $($facts.recordedSeconds) s."
      }
      if ($done.mime -match 'ogg|opus') {
        $check = & node (Join-Path $PSScriptRoot 'ogg-check.mjs') $done.file
        $check | Set-Content -Path (Join-Path $Out 'ogg-check.json') -Encoding utf8NoBOM
        $ogg = $check | ConvertFrom-Json
        $facts.oggSeconds = [math]::Round($ogg.durationMs / 1000, 1)
        $facts.oggPages = $ogg.pages
        foreach ($problem in @($ogg.problems)) { if ($problem) { Fail "The uploaded Ogg file: $problem" } }
        if ($ogg.channels -ne 2) { Fail "The Ogg file has $($ogg.channels) channel(s), not two." }
        if ([math]::Abs($ogg.durationMs / 1000 - $declared) -gt 2) { Fail "The Ogg file plays $($facts.oggSeconds) s; the app declared $declared s." }
        if ([math]::Abs($ogg.durationMs / 1000 - $facts.recordedSeconds) -gt $LengthToleranceS) { Fail "The Ogg file plays $($facts.oggSeconds) s; it recorded for $($facts.recordedSeconds) s." }
        Say "Ogg check: $($facts.oggSeconds) s, $($ogg.pages) pages, $(@($ogg.problems).Count) problems."
      }
      if ($finalSize -and $finalSize -ne $done.size) { Note "recording.ogg was $finalSize bytes when first seen; the upload is $($done.size) (seen while still being written)." }
    }

    # Once it is all done: what the app holds a minute later, with nothing recording.
    if (-not $app.HasExited) {
      Start-Sleep -Seconds 60
      # The lines of the call follow the recording and its captions.
      for ($waited = 0; $Captions -and $waited -lt 180 -and -not (Select-String -Path $captionsLog -Pattern '"lines":' -SimpleMatch -Quiet -ErrorAction SilentlyContinue); $waited++) { Start-Sleep -Seconds 1 }
      $null = Sample ($Minutes + 1) 'after' ''
    }
  }

  # ---- What the short calls say, from the fifth on --------------------------------------------------------------------
  $short = @($rows | Where-Object { $_.phase -eq 'short call' })
  if ($short.Count -ge 2) {
    $over = [ordered]@{}
    foreach ($measure in @(
        @{ name = 'app'; column = 'app_private_mb'; bound = $AppGrowthMb },
        @{ name = 'WebView2'; column = 'webview_private_mb'; bound = $WebViewGrowthMb },
        @{ name = 'app handles'; column = 'app_handles'; bound = $HandleGrowth },
        @{ name = 'app USER objects'; column = 'app_user'; bound = $GuiGrowth })) {
      $from = [double]$short[0].($measure.column); $to = [double]$short[-1].($measure.column)
      $change = [math]::Round($to - $from, 1)
      $over[$measure.name] = "$from -> $to (change $change from call $($short[0].minute) to call $($short[-1].minute); bound $($measure.bound))"
      if ($change -ge $measure.bound) { Fail "$($measure.name) grew $change from call $($short[0].minute) to call $($short[-1].minute) (bound $($measure.bound))." }
    }
    $facts.growthOverCalls = $over
  }

  # ---- What the minutes say -------------------------------------------------------------------------------------------
  $recorded = @($rows | Where-Object { $_.phase -eq 'recording' })
  $settled = @($recorded | Where-Object { $_.minute -ge $Warmup })
  if ($settled.Count -ge 2) {
    $first = $settled[0]; $lastRow = $settled[-1]
    $growth = [ordered]@{}
    foreach ($measure in @(
        @{ name = 'app private memory'; column = 'app_private_mb'; bound = $AppGrowthMb; unit = 'MB' },
        @{ name = 'WebView2 private memory'; column = 'webview_private_mb'; bound = $WebViewGrowthMb; unit = 'MB' },
        @{ name = 'app handles'; column = 'app_handles'; bound = $HandleGrowth; unit = '' },
        @{ name = 'WebView2 handles'; column = 'webview_handles'; bound = $HandleGrowth; unit = '' },
        @{ name = 'app GDI objects'; column = 'app_gdi'; bound = $GuiGrowth; unit = '' },
        @{ name = 'app USER objects'; column = 'app_user'; bound = $GuiGrowth; unit = '' })) {
      $change = [math]::Round([double]$lastRow.($measure.column) - [double]$first.($measure.column), 1)
      $slope = Slope @($settled | ForEach-Object { [pscustomobject]@{ X = [double]$_.minute; Y = [double]$_.($measure.column) } })
      $peak = ($recorded | Measure-Object -Property $measure.column -Maximum).Maximum
      $growth[$measure.name] = "$($first.($measure.column)) -> $($lastRow.($measure.column)) $($measure.unit) (change $change, trend $slope/h, peak $peak; bound $($measure.bound))"
      if ($change -ge $measure.bound) { Fail "$($measure.name) grew $change $($measure.unit) from minute $Warmup to minute $($lastRow.minute) (bound $($measure.bound)); trend $slope per hour." }
    }
    $facts.growth = $growth
    $cpu = @($recorded | Where-Object { $_.app_cpu_pct -ne '' })
    if ($cpu.Count) { $facts.appCpuPct = "mean $([math]::Round(($cpu | Measure-Object -Property app_cpu_pct -Average).Average, 1)), max $(($cpu | Measure-Object -Property app_cpu_pct -Maximum).Maximum) (100 = one core)" }
    $webCpu = @($recorded | Where-Object { $_.webview_cpu_pct -ne '' })
    if ($webCpu.Count) { $facts.webviewCpuPct = "mean $([math]::Round(($webCpu | Measure-Object -Property webview_cpu_pct -Average).Average, 1)), max $(($webCpu | Measure-Object -Property webview_cpu_pct -Maximum).Maximum)" }
  } elseif (-not $failures.Count) { Fail 'Too few minutes were recorded to tell memory growth.' }

  # ---- Errors -------------------------------------------------------------------------------------------------------
  $said = @(Get-Content $appErr, $appOut -ErrorAction SilentlyContinue)
  $panics = @($said | Where-Object { $_ -match 'panicked|thread .* panicked|RUST_BACKTRACE' })
  foreach ($line in $panics | Select-Object -First 5) { Fail "The app panicked: $line" }
  $errorLines = @($said | Where-Object { $_ -match '(?i)\b(error|failed|failure)\b' -and $_ -notmatch 'panicked' })
  $facts.appErrorLines = $errorLines.Count
  foreach ($line in $errorLines | Select-Object -Unique -First 10) { Note "The app said: $line" }
  $crash = @(Get-ChildItem $dumps -Filter '*.dmp' -ErrorAction SilentlyContinue)
  if ($crash.Count) { Fail "The app left $($crash.Count) crash dump(s) ($(($crash | ForEach-Object { "$($_.Name), $(Mb $_.Length) MB" }) -join '; '))." }
  $seen = Requests
  foreach ($r in $seen | Where-Object { $_.status -ge 500 }) { Fail "The stand-in answered $($r.method) $($r.path) with $($r.status): $($r.error)" }
  $uploadPaths = '^/api/sessions$|^/api/sessions/[^/]+/finish$|^/api/recordings/[^/]+/(chunks|complete)$'
  foreach ($r in $seen | Where-Object { $_.method -eq 'POST' -and $_.path -match $uploadPaths -and $_.status -ge 400 }) { Fail "An upload request was refused: $($r.method) $($r.path) $($r.status)." }
  $refused = @($seen | Where-Object { $_.status -eq 401 } | ForEach-Object path | Select-Object -Unique)
  if ($refused.Count) { Fail "The stand-in refused the app's token for: $($refused -join ', ')" }
  $missing = @($seen | Where-Object { $_.status -eq 404 } | ForEach-Object { "$($_.method) $($_.path -replace '/[0-9a-z]{26}(?=/|$)', '/{id}')" } | Group-Object | ForEach-Object { "$($_.Name) x$($_.Count)" })
  $facts.notAnswered = $missing
  $facts.requests = $seen.Count
  if (Test-Path $starts) { Copy-Item $starts (Join-Path $Out 'recording-starts.log') }
} catch {
  Fail $_.Exception.Message
  Write-Host $_.ScriptStackTrace
} finally {
  if ($app -and -not $app.HasExited) { $app.Kill(); $null = $app.WaitForExit(15000) }
  if ($player -and -not $player.HasExited) { $player.Kill() }
  if ($server -and -not $server.HasExited) { $server.Kill() }
  $null = & cmdkey "/delete:$target" 2>$null
  # No audio leaves the runner: the uploaded file and the call's sound go with the job's temp folder, never to -Out.
  Get-ChildItem $Out -Recurse -Include '*.wav', '*.ogg', '*.flac', '*.opus', '*.part*', '*.dmp' -ErrorAction SilentlyContinue | Remove-Item -Force -ErrorAction SilentlyContinue
}

# ---- The summary ----------------------------------------------------------------------------------------------------
$passed = $failures.Count -eq 0
$facts.result = if ($passed) { 'pass' } else { 'fail' }
$facts.failures = @($failures)
$facts.notes = @($notes)
$facts.bounds = "after minute ${Warmup}: app private memory < $AppGrowthMb MB, WebView2 < $WebViewGrowthMb MB, handles < $HandleGrowth, GDI/USER objects < $GuiGrowth; length within $LengthToleranceS s"
$facts | ConvertTo-Json -Depth 6 | Set-Content -Path (Join-Path $Out 'summary.json') -Encoding utf8NoBOM
$md = [System.Text.StringBuilder]::new()
$null = $md.AppendLine("## Long-recording soak test: $(if ($passed) { 'passed' } else { 'FAILED' })")
$null = $md.AppendLine()
$null = $md.AppendLine("$($facts.app) on $($facts.windows). Recorded for $($facts.recordedSeconds) s ($Minutes min asked), sampled every minute; warm-up $Warmup min.")
$null = $md.AppendLine()
foreach ($f in $failures) { $null = $md.AppendLine("- FAIL: $f") }
if ($facts.growth) {
  $null = $md.AppendLine()
  $null = $md.AppendLine('| After the warm-up | Change |')
  $null = $md.AppendLine('|---|---|')
  foreach ($k in $facts.growth.Keys) { $null = $md.AppendLine("| $k | $($facts.growth[$k]) |") }
}
$null = $md.AppendLine()
if ($Calls -gt 1) { $null = $md.AppendLine("- Calls in this run of the app: $([int]$facts.calls) of $Calls") }
if ($facts.growthOverCalls) { foreach ($k in $facts.growthOverCalls.Keys) { $null = $md.AppendLine("- $k over the short calls: $($facts.growthOverCalls[$k])") } }
foreach ($k in 'appCpuPct', 'webviewCpuPct', 'finalFile', 'finishedAfterSeconds', 'uploadedAfterSeconds', 'upload', 'declaredSeconds', 'oggSeconds', 'oggPages', 'requests', 'appErrorLines') {
  if ($null -ne $facts[$k]) { $null = $md.AppendLine("- ${k}: $($facts[$k])") }
}
if ($facts.notAnswered) { $null = $md.AppendLine("- Not answered by the stand-in (404): $($facts.notAnswered -join ', ')") }
foreach ($n in $notes) { $null = $md.AppendLine("- Note: $n") }
$null = $md.AppendLine()
$null = $md.AppendLine("Bounds: $($facts.bounds).")
$md.ToString() | Set-Content -Path (Join-Path $Out 'summary.md') -Encoding utf8NoBOM
if ($env:GITHUB_STEP_SUMMARY) { $md.ToString() >> $env:GITHUB_STEP_SUMMARY }
$md.ToString()
if (-not $passed) { exit 1 }
