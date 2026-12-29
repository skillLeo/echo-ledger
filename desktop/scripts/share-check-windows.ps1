# Runs the built Windows app's Share Check (src-tauri/src/privacy/check.rs, `--smoke-test --share-check`): a protected
# magenta window and an unprotected green control open on the primary monitor, the monitor is captured with
# Windows.Graphics.Capture and DXGI Desktop Duplication, and the colours are counted. Passes when the test window's
# pattern is not in the captures and the green control is; fails when the pattern is, at once and without another try.
# A run that measured nothing is no answer. The app looks at three places of the screen itself; when a window lies over
# all of them (Windows 11 on Arm's image shows its first sign-in screen about a minute after it started: two full-screen
# windows, one behind the other), the place is freed here (Free-Place) and the check runs again, $Tries times in all.
# Still nothing measured: the step is red, for whatever reason (covered, not drawn, no control in the picture, no capture
# session). A skip is never green.
#   pwsh -File desktop/scripts/share-check-windows.ps1 path\to\echoledger-desktop.exe [seconds] [tries]
param(
  [Parameter(Mandatory = $true)][string]$Exe,
  [int]$Limit = 180,
  [int]$Tries = 4
)
$ErrorActionPreference = 'Stop'
$version = [System.Environment]::OSVersion.Version
"Windows build $($version.Build), $env:PROCESSOR_ARCHITECTURE, session $([System.Diagnostics.Process]::GetCurrentProcess().SessionId)"
$temp = if ($env:RUNNER_TEMP) { $env:RUNNER_TEMP } else { [System.IO.Path]::GetTempPath() }
$out = Join-Path $temp 'share-check-out.txt'
$err = Join-Path $temp 'share-check-err.txt'

# The window at a point of the screen, whose it is and where; the way out of it, softest first.
function Import-Cover {
  if ('ElCover' -as [type]) { return }
  Add-Type -TypeDefinition @'
using System;
using System.Runtime.InteropServices;
using System.Text;
public static class ElCover {
    [StructLayout(LayoutKind.Sequential)] struct POINT { public int X, Y; }
    [StructLayout(LayoutKind.Sequential)] struct RECT { public int Left, Top, Right, Bottom; }
    [DllImport("user32.dll")] static extern IntPtr SetThreadDpiAwarenessContext(IntPtr context);
    [DllImport("user32.dll")] static extern IntPtr WindowFromPoint(POINT at);
    [DllImport("user32.dll")] static extern IntPtr GetAncestor(IntPtr window, uint how);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern int GetClassName(IntPtr window, StringBuilder name, int size);
    [DllImport("user32.dll")] static extern uint GetWindowThreadProcessId(IntPtr window, out uint pid);
    [DllImport("user32.dll")] static extern bool GetWindowRect(IntPtr window, out RECT rect);
    [DllImport("user32.dll")] static extern bool ShowWindowAsync(IntPtr window, int how);
    [DllImport("user32.dll")] static extern void keybd_event(byte key, byte scan, uint flags, UIntPtr extra);
    // The app counts in real pixels, whatever the scaling.
    public static IntPtr At(int x, int y) {
        SetThreadDpiAwarenessContext(new IntPtr(-4));
        var hit = WindowFromPoint(new POINT { X = x, Y = y });
        var root = hit == IntPtr.Zero ? hit : GetAncestor(hit, 2);
        return root == IntPtr.Zero ? hit : root;
    }
    public static string Class(IntPtr window) { var name = new StringBuilder(128); GetClassName(window, name, 128); return name.ToString(); }
    public static uint Pid(IntPtr window) { uint pid; GetWindowThreadProcessId(window, out pid); return pid; }
    public static string Place(IntPtr window) { RECT r; GetWindowRect(window, out r); return string.Format("{0},{1} {2}x{3}", r.Left, r.Top, r.Right - r.Left, r.Bottom - r.Top); }
    public static void Escape() { keybd_event(0x1B, 0, 0, UIntPtr.Zero); keybd_event(0x1B, 0, 2, UIntPtr.Zero); }
    public static void Hide(IntPtr window) { ShowWindowAsync(window, 0); }
}
'@
}

# Frees the place where the app says another window lay over its test window ("at 736,743 the screen has ..."). Only on a
# machine of GitHub, which is thrown away after the run: nothing of a person's PC is ever closed or hidden, there the
# check only waits and runs again.
function Free-Place([string]$told) {
  # The first sign-in screen of Windows: the page itself, a window of WWAHost, and behind it a frame of explorer's own,
  # which stays on the screen when only the page is taken away.
  $signIn = 'Windows.UI.Core.CoreWindow', 'UserOOBEWindowClass'
  if ($told -notmatch 'at (-?\d+),(-?\d+) the screen has') { return }
  $x, $y = [int]$Matches[1], [int]$Matches[2]
  if ($env:GITHUB_ACTIONS -ne 'true') { return }
  Import-Cover
  foreach ($way in 'Escape', 'hide it', 'end its program') {
    $window = [ElCover]::At($x, $y)
    if ($window -eq [IntPtr]::Zero) { return }
    $class = [ElCover]::Class($window)
    $owner = Get-Process -Id ([ElCover]::Pid($window)) -ErrorAction SilentlyContinue
    "  over ${x},${y}: $class of $($owner.ProcessName) at $([ElCover]::Place($window))"
    # The desktop itself is a free place, and a window of a normal program (the runner's own console) is left alone.
    if ($class -notin $signIn) { return }
    "  the place is freed: $way"
    switch ($way) {
      'Escape' { [ElCover]::Escape() }
      'hide it' { [ElCover]::Hide($window) }
      # Without this the page would come back. The page is ended by its name: when it is hidden already, the window here is
      # the frame, and explorer itself is never ended.
      'end its program' {
        $oobe = 'HKLM:\SOFTWARE\Policies\Microsoft\Windows\OOBE'
        if (-not (Test-Path $oobe)) { $null = New-Item -Path $oobe -Force -ErrorAction SilentlyContinue }
        Set-ItemProperty -Path $oobe -Name DisablePrivacyExperience -Value 1 -Type DWord -ErrorAction SilentlyContinue
        Get-Process -Name WWAHost -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
        if ($owner -and $owner.ProcessName -notin 'explorer', 'dwm') { $owner | Stop-Process -Force -ErrorAction SilentlyContinue }
      }
    }
    Start-Sleep -Seconds 2
  }
}

$nothing = ''
for ($try = 1; $try -le $Tries; $try++) {
  "Share Check, try $try of $Tries"
  $process = Start-Process -FilePath $Exe -ArgumentList '--smoke-test', '--share-check' -PassThru -RedirectStandardOutput $out -RedirectStandardError $err
  $null = $process.Handle
  if (-not $process.WaitForExit($Limit * 1000)) {
    $process.Kill()
    Get-Content $err -ErrorAction SilentlyContinue
    throw "Share Check failed: the app was still running after $Limit s."
  }
  Get-Content $out -ErrorAction SilentlyContinue
  $log = Get-Content $err -ErrorAction SilentlyContinue
  $log
  $code = $process.ExitCode
  switch ($code) {
    0 {
      if (-not ($log -match 'share check: pass')) { throw 'Share Check failed: the app ended without a result.' }
      if (-not ($log -match 'wgc pass') -or -not ($log -match 'dxgi pass')) {
        $reason = ($log | Select-String -Pattern '(wgc|dxgi) error.*').Matches.Value -join '; '
        "::warning title=Share Check::One capture method measured nothing on this runner: $reason"
      }
      'Share Check passed: no magenta pixel, the green control present.'
      exit 0
    }
    4 { throw 'Share Check failed: the protected test window was in a screen capture.' }
    5 { $nothing = ($log | Select-String -Pattern 'SKIPPED.*').Matches.Value -join ' ' }
    6 { $nothing = ($log | Select-String -Pattern 'FAILED.*').Matches.Value -join ' ' }
    default { throw "Share Check failed: the app exited with $code." }
  }
  "Nothing was measured in try $try. $nothing"
  if ($try -lt $Tries) {
    Free-Place ($log -join "`n")
    Start-Sleep -Seconds 2
  }
}
throw "Share Check failed: nothing was measured in $Tries tries. $nothing"
