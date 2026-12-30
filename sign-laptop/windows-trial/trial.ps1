# The small program on a real Windows, used as a person uses it: the zip lies in Downloads as a browser leaves it there, the
# mouse double-clicks, a key is pressed, the text is copied and lies on the desktop. Then every wrong case with its sentence.
# Only throw-away keys (the folder trial/ of this branch), and only on a machine of GitHub's: this makes an account, takes files
# away and changes settings of Windows.
#   pwsh -File trial.ps1 -Out <folder for the pictures and the texts>
param([Parameter(Mandatory)][string]$Out)
$ErrorActionPreference = 'Stop'
if ($env:GITHUB_ACTIONS -ne 'true' -or $env:RUNNER_ENVIRONMENT -ne 'github-hosted') { throw 'This runs only on a machine of GitHub''s.' }
[Console]::OutputEncoding = [Text.Encoding]::UTF8
Add-Type -AssemblyName UIAutomationClient, UIAutomationTypes, System.Drawing, System.Windows.Forms
Add-Type -Path "$PSScriptRoot\computer.cs"
[Computer]::Exact()
$since = [DateTime]::UtcNow
$null = New-Item $Out, "$HOME\Downloads" -ItemType Directory -Force

# The program does not look into ProgramData for a key, so the throw-away keys lie there and nowhere else.
$box = 'C:\ProgramData\el-trial'
$branch = (Resolve-Path "$PSScriptRoot\..\..").Path
Copy-Item "$branch\trial" $box -Recurse
Remove-Item "$branch\trial" -Recurse -Force
$expect = Get-Content "$box\expect.json" -Raw | ConvertFrom-Json
$program = "Sign EchoLedger $($expect.version)"
$signatures = "EchoLedger $($expect.version) signatures.txt"
$place = 'C:\el-trial\key folder\trial.key'
$desktop = [Environment]::GetFolderPath('Desktop')
$documents = [Environment]::GetFolderPath('MyDocuments')
$urdu = 'حسن علی'

# ---- What was seen ---------------------------------------------------------------------------------------------------------
$results = [Collections.Generic.List[object]]::new()
$case = ''; $pictures = 0; $broke = $null
function Check([string]$what, [bool]$good, [string]$detail = '') {
  $results.Add([pscustomobject]@{ Case = $case; What = $what; Good = $good; Detail = $detail })
  Write-Host "$(if ($good) { 'ok    ' } else { 'FAILED' }) $what$(if ($detail -and -not $good) { "  <- $detail" })"
}
function Note([string]$what) { Write-Host "       $what"; Add-Content "$Out\notes.txt" "[$case] $what" }
function Picture([string]$name, $window) {
  $width, $height = [Computer]::Screen()
  $left, $top, $right, $bottom = 0, 0, $width, $height
  if ($window) {
    $r = $window.Element.Current.BoundingRectangle
    $left, $top = [Math]::Max(0, [int]$r.X - 20), [Math]::Max(0, [int]$r.Y - 20)
    $right, $bottom = [Math]::Min($width, [int]$r.Right + 20), [Math]::Min($height, [int]$r.Bottom + 20)
  }
  $picture = [Drawing.Bitmap]::new($right - $left, $bottom - $top)
  $draw = [Drawing.Graphics]::FromImage($picture)
  $draw.CopyFromScreen($left, $top, 0, 0, $picture.Size)
  $script:pictures++
  $picture.Save("$Out\$('{0:00}' -f $pictures)-$name.png", [Drawing.Imaging.ImageFormat]::Png)
  $draw.Dispose(); $picture.Dispose()
}

# ---- Windows on the screen -------------------------------------------------------------------------------------------------
$all = [Windows.Automation.Condition]::TrueCondition
$desk = [Windows.Automation.AutomationElement]::RootElement
$children, $below = [Windows.Automation.TreeScope]::Children, [Windows.Automation.TreeScope]::Descendants
$kind = [Windows.Automation.AutomationElement]::ControlTypeProperty
$isItem = [Windows.Automation.PropertyCondition]::new($kind, [Windows.Automation.ControlType]::ListItem)
$isWindow = [Windows.Automation.PropertyCondition]::new($kind, [Windows.Automation.ControlType]::Window)
function Tops { # every window, and the ones that belong to it, such as a question of Windows' own folder window
  foreach ($top in $desk.FindAll($children, $all)) {
    try { $elements = @($top) + @($top.FindAll($children, $isWindow)) } catch { continue } # it has just closed
    foreach ($one in $elements) {
      try { $c = $one.Current; [pscustomobject]@{ Element = $one; Title = $c.Name; Class = $c.ClassName; Process = $c.ProcessId; Handle = [IntPtr]$c.NativeWindowHandle } } catch { }
    }
  }
}
function Words($window) {
  $texts = try { foreach ($part in $window.Element.FindAll($below, $all)) { try { $part.Current.Name } catch { } } } catch { }
  (($texts | Where-Object { $_ }) -join ' | ') -replace '\s+', ' '
}
# The names here are unusual on purpose: what is looked for may use names of its own.
function Wait([double]$waitSeconds, [scriptblock]$waitLook) {
  $waitEnd = [DateTime]::UtcNow.AddSeconds($waitSeconds)
  do {
    $waitSeen = & $waitLook
    if ($waitSeen) { return $waitSeen }
    Start-Sleep -Milliseconds 150
  } while ([DateTime]::UtcNow -lt $waitEnd)
}
function Part($window, [string]$name) { # a button: the lowest thing with this name, because the cross at the top may have it too
  $found = foreach ($part in $window.Element.FindAll($below, $all)) {
    try { $c = $part.Current; if ($c.Name -eq $name -and $c.BoundingRectangle.Height -gt 0) { [pscustomobject]@{ Element = $part; Top = $c.BoundingRectangle.Y } } } catch { }
  }
  ($found | Sort-Object Top -Descending | Select-Object -First 1).Element
}
function Press($window, [string]$name) {
  $part = Part $window $name
  if (-not $part) { throw "There is no `"$name`" in: $(Words $window)" }
  $r = $part.Current.BoundingRectangle
  [Computer]::Click($r.X + $r.Width / 2, $r.Y + $r.Height / 2, 1)
}
# Waits for the program's window with this sentence, and looks for the others in it.
function Expect([string]$main, [string[]]$also = @(), [string]$picture, [double]$atMost = 25, [string]$titled = $program) {
  $window = Wait $atMost { Tops | Where-Object { $_.Title -eq $titled -and $_.Class -eq '#32770' -and (Words $_).Contains($main) } | Select-Object -First 1 }
  if (-not $window) {
    Check "`"$main`"" $false "on the screen: $((Tops | ForEach-Object { "$($_.Title) [$($_.Class)] $(if ($_.Class -eq '#32770') { Words $_ })" }) -join '; ')"
    throw 'the window did not come'
  }
  Start-Sleep -Milliseconds 400
  $words = Words $window
  Add-Content "$Out\windows.txt" "[$case] ${titled}: $words"
  $missing = @($also | Where-Object { -not $words.Contains($_) })
  Check "`"$main`"" (-not $missing) "missing: $($missing -join ' / ') in: $words"
  if ($picture) { Picture $picture $window }
  $window
}
function InFront($window) { [bool](Wait 4 { [Computer]::GetForegroundWindow() -eq $window.Handle }) }

# ---- The program, the key, the text ----------------------------------------------------------------------------------------
$start = @('Is this the same code as in the chat?', "Version $($expect.version), three files:", "EchoLedger_$($expect.version)_x64-setup.exe (Windows)",
  'EchoLedger.app.tar.gz (Mac, Apple chip)', 'EchoLedger.app.tar.gz (Mac, Intel)', 'Your key stays on this computer. The program only reads it.', 'Yes, sign now', 'No, stop')
$done = @('Send it to yourself, then paste it into the chat. It is no secret.', 'Close', 'Copy the text again')
$photo = 'If you are not sure, send a photo of this window into the chat.'
function Programs { @(Get-Process | Where-Object ProcessName -like 'Sign EchoLedger*') }
function State([string]$file) {
  $about = Get-Item -LiteralPath $file
  $sum = try { (Get-FileHash -LiteralPath $file).Hash } catch { 'closed' }
  "$sum, $($about.LastWriteTimeUtc.Ticks), $($about.CreationTimeUtc.Ticks), $($about.Attributes), $((Get-Acl -LiteralPath $file).Sddl), beside it: $((Get-ChildItem (Split-Path $file) -Force).Name -join ' ')"
}
function Remember([string]$file) { $script:laid = $file; $script:state = State $file }
function Lay([string]$key, [string]$to = $place) {
  $null = New-Item (Split-Path $to) -ItemType Directory -Force
  Copy-Item "$box\keys\THROW-AWAY-$key.key" $to
  if ($to -eq $place) { Copy-Item "$box\keys\THROW-AWAY-$key.key.pub" "$to.pub" }
  Remember $to
}
function Clear-All {
  Programs | Stop-Process -Force
  Get-Process notepad -ErrorAction SilentlyContinue | Stop-Process -Force
  Remove-Item 'C:\el-trial', "$documents\old things", "$desktop\$signatures", "$env:TEMP\$signatures" -Recurse -Force -ErrorAction SilentlyContinue
  if (Test-Path K:\) { $null = subst K: /D }
  $script:laid = $null
  Set-Clipboard 'nothing yet'
}
function Case([string]$name, [scriptblock]$do) {
  $script:case = $name
  Write-Host "::group::$name"
  try {
    Clear-All
    & $do
    if ($laid) { Check 'the key file and its folder are as they were' ((State $laid) -eq $state) "$state -> $(State $laid)" }
  } catch {
    Check 'the case went to its end' $false "$($_.Exception.Message) $($_.ScriptStackTrace -replace '\s+', ' ')"
    Picture 'stopped-here'
  }
  Write-Host '::endgroup::'
}
function Sign-With([string]$file, [string]$code = $expect.code) { # starts the unpacked program and presses its first button
  Start-Process $file
  Press (Expect "Code: $code" $start) 'Yes, sign now'
}
function Not-Signed {
  Check 'nothing was signed' (-not (Test-Path "$desktop\$signatures") -and -not (Test-Path "$env:TEMP\$signatures") -and "$(Get-Clipboard -Raw)".Trim() -eq 'nothing yet')
}
function Close-It($window) {
  Press $window 'Close'
  Check 'the program ends' ([bool](Wait 6 { -not (Programs) }))
}
function Signed([string]$name, [string]$code = $expect.code, [string]$folder = $desktop) {
  $text = [IO.File]::ReadAllText("$folder\$signatures")
  Check 'the text in the file is whole' ($text.StartsWith('Send this text to yourself') -and $text.TrimEnd().EndsWith('END OF SIGNATURES') -and $text.Contains("CODE $($code -replace ' ')")) $text
  Check 'the same text is copied' ((("$(Get-Clipboard -Raw)" -replace '\r').Trim()) -ceq (($text -replace '\r').Trim()))
  Copy-Item "$folder\$signatures" "$Out\text-$name.txt"
}

# ---- The zip in Windows' own window ----------------------------------------------------------------------------------------
function Item([string]$name) {
  $item = Wait 40 {
    foreach ($window in Tops | Where-Object Class -eq 'CabinetWClass') {
      foreach ($one in $window.Element.FindAll($below, $isItem)) { if ($one.Current.Name -like "$name*") { return [pscustomobject]@{ Window = $window; Element = $one } } }
    }
  }
  if (-not $item) { throw "There is no `"$name`" in Windows' own window." }
  $item
}
function DoubleClick($item) {
  [Computer]::Raise($item.Window.Handle)
  Start-Sleep -Seconds 1
  $r = $item.Element.Current.BoundingRectangle
  [Computer]::Click($r.X + [Math]::Min(70, $r.Width / 2), $r.Y + $r.Height / 2, 2)
}
# What Windows asks before it starts a program from the internet, answered as the page for the owner says.
$asked = 0
function Answer-Windows([scriptblock]$until, [double]$atMost = 60) {
  $null = Wait $atMost {
    foreach ($window in Tops | Where-Object { $_.Title -ne $program -and $_.Class -notin 'CabinetWClass', 'Progman', 'WorkerW', 'Shell_TrayWnd', 'Notepad' }) {
      foreach ($answer in 'Run anyway', 'More info', 'Run') {
        if (Part $window $answer) {
          Start-Sleep -Milliseconds 700
          Note "Windows asks: `"$($window.Title)`" [$($window.Class), $((Get-Process -Id $window.Process).ProcessName)] $(Words $window)  ->  $answer"
          Picture "windows-asks-$($answer -replace ' ', '-')"
          Press $window $answer
          $script:asked++
          Start-Sleep -Milliseconds 1200
          return
        }
      }
    }
    & $until
  }
}
$firstWindow = { Tops | Where-Object { $_.Title -eq $program -and $_.Class -eq '#32770' } }

# ---- Windows as on a computer at home --------------------------------------------------------------------------------------
Note "$((Get-CimInstance Win32_OperatingSystem).Caption), build $([Environment]::OSVersion.Version.Build), $env:PROCESSOR_ARCHITECTURE, screen $([Computer]::Screen() -join ' x ')"
$explorer = 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Explorer'
$policy = 'HKLM:\SOFTWARE\Policies\Microsoft\Windows\System'
Note "warnings before: SmartScreenEnabled=$((Get-ItemProperty $explorer).SmartScreenEnabled), EnableSmartScreen=$((Get-ItemProperty $policy -ErrorAction SilentlyContinue).EnableSmartScreen), smartscreen.exe is there: $(Test-Path C:\Windows\System32\smartscreen.exe)"
$control = (Get-ItemProperty HKLM:\SYSTEM\CurrentControlSet\Control\CI\Policy -ErrorAction SilentlyContinue).VerifiedAndReputablePolicyState
$accounts = (Get-ItemProperty HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Policies\System).EnableLUA
Note "Smart App Control (0 off, 1 on, 2 watching): $control, EnableLUA=$accounts"
foreach ($rules in 'Attachments', 'Associations') { # they can switch these questions off
  foreach ($hive in 'HKLM:', 'HKCU:') {
    $there = Get-Item "$hive\Software\Microsoft\Windows\CurrentVersion\Policies\$rules" -ErrorAction SilentlyContinue
    if ($there) { Note "rules before: $($there.Name) $(($there.Property | ForEach-Object { "$_=$($there.GetValue($_))" }) -join ', ')" }
  }
}
foreach ($of in 'Process', 'User', 'Machine') {
  if ($off = [Environment]::GetEnvironmentVariable('SEE_MASK_NOZONECHECKS', $of)) {
    Note "questions switched off before: SEE_MASK_NOZONECHECKS=$off ($of)"
    [Environment]::SetEnvironmentVariable('SEE_MASK_NOZONECHECKS', $null, $of)
  }
}
foreach ($zone in 'HKCU:\Software', 'HKLM:\Software', 'HKCU:\Software\Policies', 'HKLM:\Software\Policies' | ForEach-Object { "$_\Microsoft\Windows\CurrentVersion\Internet Settings\Zones\3" }) {
  $launch = (Get-ItemProperty $zone -ErrorAction SilentlyContinue).'1806' # programs from the internet: 0 starts them, 1 asks
  if ($null -ne $launch) { Note "programs from the internet before: $launch in $zone" }
  if ($launch -eq 0) { Set-ItemProperty $zone 1806 1 -Type DWord }
}
function Warnings([bool]$on) {
  Set-ItemProperty $explorer SmartScreenEnabled $(if ($on) { 'Warn' } else { 'Off' })
  if (-not (Test-Path $policy)) { $null = New-Item $policy }
  Set-ItemProperty $policy EnableSmartScreen ([int]$on) -Type DWord
  Set-ItemProperty $policy ShellSmartScreenLevel Warn
}
# On a new Windows 11 a first page of Windows lies over everything. A computer that somebody uses does not show it any more.
$welcome = 'HKLM:\SOFTWARE\Policies\Microsoft\Windows\OOBE'
if (-not (Test-Path $welcome)) { $null = New-Item $welcome }
Set-ItemProperty $welcome DisablePrivacyExperience 1 -Type DWord
foreach ($time in 1..3) {
  Get-Process WWAHost -ErrorAction SilentlyContinue | Stop-Process -Force
  Tops | Where-Object Class -eq 'UserOOBEWindowClass' | ForEach-Object { [Computer]::Hide($_.Handle) }
  Start-Sleep -Seconds 2
}
# GitHub's Windows 11 opens a console now and then ("Windows Subsystem for Linux must be updated") and lays it over everything.
$console = 'HKLM:\SOFTWARE\Microsoft\Windows NT\CurrentVersion\Image File Execution Options\wsl.exe'
if (-not (Test-Path $console)) { $null = New-Item $console }
Set-ItemProperty $console Debugger 'C:\Windows\System32\systray.exe' # this one ends at once and shows nothing
foreach ($one in Get-CimInstance Win32_Process -Filter "Name='wsl.exe'") {
  $by = Get-CimInstance Win32_Process -Filter "ProcessId=$($one.ParentProcessId)"
  Note "a console of this machine: $($one.CommandLine), started by $($by.Name) $($by.CommandLine)"
}
Get-Process wsl -ErrorAction SilentlyContinue | Stop-Process -Force
Start-Sleep -Seconds 1
Tops | Where-Object Title -like '*wsl.exe*' | ForEach-Object { [Computer]::Hide($_.Handle) }
$front = [Computer]::GetForegroundWindow()
if (Tops | Where-Object { $_.Handle -eq $front -and $_.Class -eq 'Windows.UI.Core.CoreWindow' }) { [Computer]::Key(27); Start-Sleep -Seconds 1 } # the Start menu
Note "on the screen: $((Tops | ForEach-Object { "$($_.Title) [$($_.Class)]" }) -join '; ')"
Picture 'before'
# Every way into the network is written down from here on.
$null = auditpol /set /subcategory:"Filtering Platform Connection" /success:enable /failure:enable
$null = wevtutil sl Security /ms:536870912

$zip = "$HOME\Downloads\$($expect.zip)"
Copy-Item "$box\open.zip" $zip
Set-Content -LiteralPath $zip -Stream Zone.Identifier -Value "[ZoneTransfer]`r`nZoneId=3`r`nHostUrl=https://example.com/"
$unpacked = "$documents\نئی فائلیں, new files (1)"
Expand-Archive "$box\open.zip" $unpacked
Expand-Archive "$box\password.zip" "$box\password"
$exe, $exeWithPassword = "$unpacked\$program.exe", "$box\password\$program.exe"

Case 'the zip from Downloads, with the mouse' {
  Lay open
  $bytes = [IO.File]::ReadAllBytes($exe)[0..($expect.size - 1)]
  Check 'the program in the zip is the tested one' ([Convert]::ToHexString([Security.Cryptography.SHA256]::HashData([byte[]]$bytes)).ToLower() -eq $expect.program)
  Warnings $true
  Start-Process explorer.exe "$HOME\Downloads"
  $item = Item ([IO.Path]::GetFileNameWithoutExtension($zip))
  Start-Sleep -Seconds 2
  Picture 'downloads'
  DoubleClick $item
  $item = Item $program
  Start-Sleep -Seconds 1
  Picture 'inside-the-zip'
  $script:asked = 0
  DoubleClick $item
  Answer-Windows $firstWindow
  $window = Expect "Code: $($expect.code)" $start -picture 'first-window'
  Picture 'first-window-on-the-screen'
  Note "Windows asked $asked times. The program runs from $((Programs)[0].Path)"
  foreach ($file in $zip, (Programs)[0].Path) { Note "the mark of the internet on $(Split-Path $file -Leaf): $((Get-Content -LiteralPath $file -Stream Zone.Identifier -ErrorAction SilentlyContinue) -join ' ')" }
  Check 'its window has the keyboard' (InFront $window)
  Not-Signed

  # The second double-click, while the first window is open.
  $first = (Programs)[0].Id
  DoubleClick (Item $program)
  Answer-Windows { Programs | Where-Object Id -ne $first } 15
  Start-Sleep -Seconds 4
  Check 'a second double-click opens no second window' ((Programs).Count -eq 1 -and (Programs)[0].Id -eq $first) "$((Programs).Id)"
  Check 'the first window is in front again' (InFront $window)
  Picture 'after-a-second-double-click'

  [Computer]::Key(13)
  $window = Expect 'Done. The three files are signed.' ($done + @('The text is copied.', "It is also on your desktop: $signatures")) -picture 'done'
  Check 'it says nothing about another place of the key' (-not (Words $window).Contains('another place'))
  $text = Wait 20 { Tops | Where-Object { $_.Title -like "*$([IO.Path]::GetFileNameWithoutExtension($signatures))*" -and $_.Title -ne $program -and $_.Class -ne 'CabinetWClass' } | Select-Object -First 1 }
  Check 'the text is open in a window' ([bool]$text) "$((Tops).Title -join '; ')"
  Start-Sleep -Seconds 2
  Picture 'done-on-the-screen'
  Check 'the last window stays above the text' ([Computer]::AlwaysOnTop($window.Handle))
  Signed 'from-the-zip'
  Close-It $window
}

Case 'the same double-click again and again, on a Windows without the blue window' {
  Lay open
  Warnings $false
  $script:asked = 0
  DoubleClick (Item $program)
  Answer-Windows $firstWindow
  $window = Expect "Code: $($expect.code)" $start
  Note "Windows asked $asked times"
  Press $window 'No, stop'
  $window = Expect 'Nothing was signed.' @('If the code was not the same, please write that into the chat.', 'Close') -picture 'stopped'
  Not-Signed
  Close-It $window
  foreach ($time in 'first', 'second') {
    DoubleClick (Item $program)
    Answer-Windows $firstWindow
    $window = Expect "Code: $($expect.code)" $start
    Check 'its window has the keyboard' (InFront $window)
    [Computer]::Key(13)
    $window = Expect 'Done. The three files are signed.' $done
    Signed "from-the-zip-$time-time"
    Close-It $window
    Start-Sleep -Seconds 1
  }
  Check 'the second text is a new one' ((Get-Content "$Out\text-from-the-zip-first-time.txt" -Raw) -ne (Get-Content "$Out\text-from-the-zip-second-time.txt" -Raw))
  Get-Process explorer | Where-Object MainWindowTitle | ForEach-Object { $null = $_.CloseMainWindow() }
}

Case 'two double-clicks at the same moment, a folder with spaces and Urdu letters' {
  Lay open
  Start-Process $exe
  Start-Process $exe
  $window = Expect "Code: $($expect.code)" $start
  Start-Sleep -Seconds 5
  $windows = @(Tops | Where-Object Title -eq $program)
  Check 'one program, one window' ((Programs).Count -eq 1 -and $windows.Count -eq 1) "$((Programs).Count) programs, $($windows.Count) windows: $(($windows | ForEach-Object { Words $_ }) -join ' // ')"
  Press $window 'Yes, sign now'
  $window = Expect 'Done. The three files are signed.' $done
  Signed 'folder-with-urdu-letters'
  Close-It $window
}

Case 'no key file' {
  Sign-With $exe
  $clock = [Diagnostics.Stopwatch]::StartNew()
  $window = Expect 'I am looking for the key file.' @('It is not in its usual place. This can take a minute.', 'Stop') -picture 'looking'
  $window = Expect 'I did not find the key file.' @("It should be here: $place", 'If you know where it is, please choose it yourself.', 'Choose the file', 'Close', $photo) -picture 'no-key' -atMost 90
  Note "it looked for about $([int]$clock.Elapsed.TotalSeconds) seconds"
  Not-Signed

  # The person points at a wrong file, then at the right one.
  $letter = "$documents\letter.txt"
  Set-Content $letter 'Dear Sir'
  foreach ($file in $letter, "$box\keys\THROW-AWAY-open.key") {
    Press $window 'Choose the file'
    $choose = Wait 20 { Tops | Where-Object Title -eq 'Choose the key file' }
    Check 'the window for choosing a file opens' ([bool]$choose)
    Start-Sleep -Seconds 1
    if ($file -eq $letter) { Picture 'choose' }
    [Windows.Forms.SendKeys]::SendWait(($file -replace '([+^%~(){}\[\]])', '{$1}') + '{ENTER}')
    if ($file -eq $letter) { $window = Expect 'This file is not a key file.' @('Nothing was signed.', $file, 'Choose the file', $photo) -picture 'not-a-key' }
  }
  $window = Expect 'Done. The three files are signed.' ($done + "The key was in another place: $box\keys\THROW-AWAY-open.key") -picture 'done-another-place'
  Signed 'chosen'
  Close-It $window
}

Case 'a key of somebody else' {
  Lay another
  Sign-With $exe
  Press (Expect 'I am looking for the key file.') 'Stop'
  $window = Expect 'This is a key, but not the key of the EchoLedger apps.' @('The apps would refuse its signatures, so nothing was signed.', $place, 'Choose the file', $photo) -picture 'another-key'
  Not-Signed
  Close-It $window
}

Case 'a key file that somebody has cut' {
  Lay open
  Set-Content $place ((Get-Content $place -Raw).Substring(0, 300)) -NoNewline
  Remember $place
  Sign-With $exe
  Press (Expect 'I am looking for the key file.') 'Stop'
  $window = Expect 'The key file is damaged.' @('A part of it is missing or was changed, so nothing was signed.', $place, $photo) -picture 'damaged'
  Not-Signed
  Close-It $window
}

Case 'only the public half' {
  Lay open
  Copy-Item "$place.pub" $place
  Remember $place
  Sign-With $exe
  Press (Expect 'I am looking for the key file.') 'Stop'
  $window = Expect 'This file is only the public half of the key.' @('I need the other file. It has the same name, but without .pub at the end.', $place, $photo) -picture 'public-half'
  Not-Signed
  Close-It $window
}

Case 'the key has another name' {
  $other = 'C:\el-trial\key folder\پرانی چابی, old key (2).txt'
  Lay open $other
  Sign-With $exe
  $window = Expect 'Done. The three files are signed.' ($done + "The key was in another place: $other") -picture 'done-another-name'
  Signed 'key-with-another-name'
  Close-It $window
}

Case 'the key lies somewhere else: in Documents, on another drive' {
  $null = New-Item "$box\stick" -ItemType Directory -Force
  $null = subst K: "$box\stick"
  foreach ($other in "$documents\old things\2026\چابی.key", 'K:\old things\signing.key') {
    Lay open $other
    Sign-With $exe
    $window = Expect 'Done. The three files are signed.' ($done + "The key was in another place: $other") -atMost 90
    Signed "key-on-$($other[0])"
    Close-It $window
    Check 'the key file is as it was' ((State $other) -eq $state)
    $script:laid = $null
    Remove-Item (Split-Path $other) -Recurse -Force
    Set-Clipboard 'nothing yet'
  }
}

Case 'another program holds the key file' {
  Lay open
  $hold = [IO.File]::Open($place, 'Open', 'Read', 'None')
  try {
    Sign-With $exe
    Press (Expect 'I am looking for the key file.') 'Stop'
    $window = Expect 'I could not read the key file.' @('Nothing was signed. Windows says:', $place, $photo) -picture 'held'
  } finally { $hold.Dispose() }
  Not-Signed
  Close-It $window
}

Case 'a key with a password: none typed, a wrong one, the right one' {
  Note "the screen's scaling is now $([Computer]::Scale(150)) %"
  try {
    Lay password
    Sign-With $exeWithPassword $expect.codeWithPassword
    $window = Expect 'The key file has a password. Please type it.' @($place, 'OK', 'Cancel') -picture 'password'
    Check 'the password can be typed at once' (InFront $window)
    [Computer]::Key(13)
    $null = Expect 'Please type the password of the key file first.'
    [Windows.Forms.SendKeys]::SendWait('not this one{ENTER}')
    $null = Expect 'This password is not right. Please try again.'
    [Windows.Forms.SendKeys]::SendWait($expect.password)
    Start-Sleep -Milliseconds 700
    $window = Expect 'This password is not right. Please try again.' -picture 'password-typed'
    Check 'nobody can read what was typed' (-not (Words $window).Contains($expect.password))
    [Computer]::Key(13)
    $window = Expect 'Done. The three files are signed.' $done -picture 'done-large-letters'
    Signed 'password' $expect.codeWithPassword
    Close-It $window
  } finally { $null = [Computer]::Scale(100) }
}

Case 'a key with a password: three wrong ones, and somebody who does not know it' {
  Lay password
  Sign-With $exeWithPassword $expect.codeWithPassword
  $null = Expect 'The key file has a password. Please type it.'
  foreach ($word in 'one', 'two') {
    [Windows.Forms.SendKeys]::SendWait("$word{ENTER}")
    Start-Sleep -Seconds 1
    $null = Expect 'This password is not right. Please try again.'
  }
  [Windows.Forms.SendKeys]::SendWait('three{ENTER}')
  $window = Expect 'The password was not right three times.' @('Nothing was signed. If you are sure about the password, the key file is damaged.', $photo) -picture 'three-wrong-passwords'
  Not-Signed
  Close-It $window
  Sign-With $exeWithPassword $expect.codeWithPassword
  Press (Expect 'The key file has a password. Please type it.') 'Cancel'
  $window = Expect 'Nothing was signed.' @('The key file needs its password. Start the program again when you know it.')
  Not-Signed
  Close-It $window
}

Case 'a program file that is not whole, or that somebody has changed' {
  Lay open
  $whole = [IO.File]::ReadAllBytes($exe)
  $changed = [byte[]]$whole.Clone(); $changed[$whole.Length - 300] = $changed[$whole.Length - 300] -bxor 1
  $files = [ordered]@{ 'cut short' = [byte[]]$whole[0..($whole.Length - 21)]; 'one letter changed' = $changed; 'without its list' = [byte[]]$whole[0..($expect.size - 1)] }
  foreach ($name in $files.Keys) {
    [IO.File]::WriteAllBytes("$box\$program, $name.exe", $files[$name])
    Start-Process "$box\$program, $name.exe"
    $window = Expect 'This program file is not complete.' @('Please download the zip again and start the program from there.', 'Close', $photo) -titled 'EchoLedger' -picture ($name -replace ' ', '-')
    Not-Signed
    Close-It $window
  }
}

Case 'Windows protects the desktop, another program holds the clipboard' {
  Lay open
  $me = "$env:USERDOMAIN\$env:USERNAME"
  $null = icacls $desktop /deny "${me}:(WD,AD)"
  try {
    Check 'the clipboard is held' ([bool](Wait 5 { [Computer]::OpenClipboard([IntPtr]::Zero) }))
    Sign-With $exe
    $window = Expect 'Done. The three files are signed.' @('Please copy the text from the window that opened, send it to yourself, then paste it into the chat. It is no secret.', 'Windows did not let me write it to your desktop.') -picture 'no-desktop-no-clipboard'
    $null = [Computer]::CloseClipboard()
    Press $window 'Copy the text again'
    $window = Expect 'The text is copied.' ($done + 'Windows did not let me write it to your desktop.')
    Signed 'without-desktop' $expect.code $env:TEMP
    Close-It $window
  } finally {
    $null = [Computer]::CloseClipboard()
    $null = icacls $desktop /remove:d $me
  }
}

Case 'an account with an Urdu name' {
  Lay open
  $word = 'Tr1al-' + [guid]::NewGuid().ToString('N').Substring(0, 8)
  $null = net user $urdu $word /add
  $credential = [pscredential]::new("$env:COMPUTERNAME\$urdu", (ConvertTo-SecureString $word -AsPlainText -Force))
  $theirs = "C:\Users\Public\$program.exe"
  Copy-Item $exe $theirs
  # With an environment of its own, as if this account had signed in; otherwise it would get the folders of the first account.
  $asThem = @{ Credential = $credential; LoadUserProfile = $true; UseNewEnvironment = $true; WorkingDirectory = 'C:\Users\Public' }
  Start-Process $theirs @asThem
  $window = Expect "Code: $($expect.code)" $start -atMost 90
  Note "it runs as $((Get-Process -Id (Programs)[0].Id -IncludeUserName).UserName)"
  Press $window 'Yes, sign now'
  $window = Expect 'Done. The three files are signed.' ($done + "It is also on your desktop: $signatures") -picture 'urdu-account'
  Start-Sleep -Seconds 3
  Picture 'urdu-account-on-the-screen'
  Note "the text lies in: $((Get-ChildItem "C:\Users\*\Desktop\$signatures", "C:\Users\*\AppData\Local\Temp\$signatures" -ErrorAction SilentlyContinue).FullName -join '; ')"
  Signed 'account-with-urdu-name' $expect.code "C:\Users\$urdu\Desktop"
  Close-It $window
  Check 'the key file and its folder are as they were' ((State $laid) -eq $state)
  Clear-All

  # Now only the first account may read the key.
  Lay open
  $rights = [Security.AccessControl.FileSecurity]::new()
  $rights.SetSecurityDescriptorSddlForm("D:P(A;;FA;;;$([Security.Principal.WindowsIdentity]::GetCurrent().User.Value))")
  Set-Acl $place $rights
  Remember $place
  # Another program of the second account cannot read it either; otherwise this case would say nothing.
  $other = 'C:\Users\Public\other.txt'
  Start-Process cmd.exe "/c type `"$place`" > $other 2>&1" @asThem -WindowStyle Hidden
  $said = Wait 20 { Get-Content $other -Raw -ErrorAction SilentlyContinue }
  Remove-Item $other -Force -ErrorAction SilentlyContinue
  Check 'Windows keeps every program of this account away from the key' ("$said" -like '*denied*') "$((Get-Acl $place).Sddl) $((net user $urdu | Select-String 'Group') -replace '\s+', ' ')"
  Start-Process $theirs @asThem
  Press (Expect "Code: $($expect.code)" $start -atMost 60) 'Yes, sign now'
  $window = Expect 'Windows does not let me open the key file.' @('Please sign in to Windows with the account that made the key, and start the program again.', $place, $photo) -picture 'refused'
  Not-Signed
  Close-It $window
}

if ($env:PROCESSOR_ARCHITECTURE -eq 'AMD64') {
  Case 'the program breaks while it has the key file open' {
    # Windows is told to keep a picture of the memory of every program that breaks.
    $dumps = 'C:\el-dumps'
    $reports = 'HKLM:\SOFTWARE\Microsoft\Windows\Windows Error Reporting\LocalDumps'
    $null = New-Item $dumps -ItemType Directory -Force
    if (-not (Test-Path $reports)) { $null = New-Item $reports }
    Set-ItemProperty $reports DumpFolder $dumps -Type ExpandString
    Set-ItemProperty $reports DumpType 2 -Type DWord
    $other = Start-Process cmd.exe '/c pause' -WindowStyle Hidden -PassThru
    Start-Sleep -Seconds 1
    $null = [Computer]::Break($other.Handle)
    Check 'another program that breaks leaves a picture of its memory' ([bool](Wait 40 { Get-ChildItem "$dumps\cmd.exe*" }))
    Lay password
    Sign-With $exeWithPassword $expect.codeWithPassword
    $null = Expect 'The key file has a password. Please type it.'
    $one = (Programs)[0]; $null = $one.Handle
    $script:broke = Get-Date
    $null = [Computer]::Break($one.Handle)
    Check 'this program ends at once' ([bool](Wait 10 { $one.HasExited }))
    Note "it ended with $($one.ExitCode)"
    Start-Sleep -Seconds 6
    $left = @(Get-ChildItem $dumps, 'C:\ProgramData\Microsoft\Windows\WER', "$env:LOCALAPPDATA\Microsoft\Windows\WER", "$env:LOCALAPPDATA\CrashDumps" -Recurse -ErrorAction SilentlyContinue | Where-Object Name -like '*Sign*EchoLedger*')
    Check 'it leaves no picture of its memory and no report' (-not $left) "$($left.FullName)"
    Remove-Item $dumps -Recurse -Force
  }
}

Case 'afterwards: the network, what was left on the disk, Windows Defender' {
  $query = "*[System[EventID >= 5154 and EventID <= 5159 and TimeCreated[@SystemTime >= '$($since.ToString('yyyy-MM-ddTHH:mm:ss.000Z'))']]]"
  $reader = [Diagnostics.Eventing.Reader.EventLogReader]::new([Diagnostics.Eventing.Reader.EventLogQuery]::new('Security', 'LogName', $query))
  $ways, $ours = 0, 0
  while ($entry = $reader.ReadEvent()) { $ways++; if ("$($entry.Properties[1].Value)" -like '*Sign EchoLedger*') { $ours++ }; $entry.Dispose() }
  Check "Windows wrote down $ways ways into the network, none of them from this program" ($ways -gt 0 -and $ours -eq 0) "$ours"

  # No part of a throw-away key, of what is in it, or of its password may be in any file that was written meanwhile.
  $parts = [Collections.Generic.List[byte[]]]::new()
  $expect.inside | ForEach-Object { $parts.Add([Convert]::FromHexString($_)) }
  $texts = @($expect.password) + @(Get-ChildItem "$box\keys\*.key" | ForEach-Object {
    $letters = Get-Content $_ -Raw
    $lines = [Text.Encoding]::ASCII.GetString([Convert]::FromBase64String($letters.Trim()))
    160, 220, 280 | ForEach-Object { $letters.Substring($_, 24) }
    110, 150, 190 | ForEach-Object { $lines.Substring($_, 24) }
  })
  foreach ($text in $texts) { $parts.Add([Text.Encoding]::ASCII.GetBytes($text)); $parts.Add([Text.Encoding]::Unicode.GetBytes($text)) }
  $probe = "$HOME\probe.bin"
  [IO.File]::WriteAllBytes($probe, [byte[]]([byte[]](1..200) + [Convert]::FromHexString($expect.inside[0])))
  $holding, $closed = [Collections.Generic.List[string]]::new(), [Collections.Generic.List[string]]::new()
  $looked = 0
  foreach ($root in 'C:\Users', 'C:\Windows\Temp', 'C:\Windows\Prefetch', 'C:\ProgramData', $branch, $Out) { $looked += [Computer]::Search($root, $since, $parts.ToArray(), $holding, $closed) }
  $found = @($holding | Where-Object { $_ -notlike "$box\*" })
  Check 'the search finds what it is meant to find' ($found -contains $probe) "$holding"
  Remove-Item $probe
  Check "none of the other $looked files written meanwhile holds a part of a key or the password" (-not ($found | Where-Object { $_ -ne $probe })) "$found"
  if ($broke) {
    $new = @($closed | Where-Object { $_ -like '*\WER\*' -and (Get-Item -LiteralPath $_ -Force -ErrorAction SilentlyContinue).CreationTime -ge $broke })
    Check 'no error report was begun when this program broke' (-not $new) "$new"
  }
  Note "$($closed.Count) files could not be read: $(($closed | Select-Object -First 15) -join '; ')"

  $defender = "$env:ProgramFiles\Windows Defender\MpCmdRun.exe"
  function Defender([string[]]$words, [int]$seconds) {
    $run = Start-Process $defender $words -NoNewWindow -PassThru -RedirectStandardOutput "$box\defender.txt"
    $null = $run.Handle
    if (-not $run.WaitForExit($seconds * 1000)) { $run.Kill(); return 'it took too long' }
    "it ended with $($run.ExitCode): $((Get-Content "$box\defender.txt" -Raw) -replace '\s+', ' ')"
  }
  if (Test-Path $defender) {
    Note "Windows Defender's news: $(Defender '-SignatureUpdate' 240)"
    foreach ($file in $zip, $exe) {
      $words = '-Scan', '-ScanType', '3', '-File', "`"$file`"", '-DisableRemediation'
      Note "Windows Defender on $(Split-Path $file -Leaf): $(Defender $words 240)"
    }
  } else { Note 'there is no Windows Defender here' }
}
$case = 'the end'
Clear-All

$bad = @($results | Where-Object { -not $_.Good })
$table = @('| Case | What | |', '| --- | --- | --- |') + @($results | ForEach-Object { "| $($_.Case) | $($_.What -replace '\|', '/') | $(if ($_.Good) { 'ok' } else { "**FAILED** $($_.Detail -replace '\|', '/' -replace '\s+', ' ')" }) |" })
$table | Set-Content "$Out\results.md"
if ($env:GITHUB_STEP_SUMMARY) { @("### $($results.Count - $bad.Count) of $($results.Count) ok", '') + $table >> $env:GITHUB_STEP_SUMMARY }
"$($results.Count - $bad.Count) of $($results.Count) ok"
if ($bad) { $bad | Format-List | Out-String | Write-Host; exit 1 }
