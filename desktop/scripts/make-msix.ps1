# Packs the built Windows app as an MSIX for the Microsoft Store (full trust): the exe, the Store logos and the manifest
# (src-tauri/windows/msix/AppxManifest.xml, its {{…}} values filled here), packed with the Windows SDK's makeappx and,
# when a certificate's thumbprint is given, signed with signtool from this user's store. The Store signs what it
# publishes itself, so the package for it is unsigned; CI signs its test package with a throwaway certificate made in
# the job, so the runner can install it (.github/workflows/desktop-windows.yml).
#   pwsh -File desktop/scripts/make-msix.ps1 -Exe target\release\echoledger-desktop.exe -Arch x64 -Out out\EchoLedger.msix
#        -IdentityName EchoLedger.Test -Publisher 'CN=EchoLedger Test' [-Thumbprint <sha1>]
param(
  [Parameter(Mandatory = $true)][string]$Exe,
  [Parameter(Mandatory = $true)][ValidateSet('x64', 'arm64')][string]$Arch,
  [Parameter(Mandatory = $true)][string]$Out,
  [Parameter(Mandatory = $true)][string]$IdentityName,
  [Parameter(Mandatory = $true)][string]$Publisher,
  [string]$PublisherDisplayName = 'SkillLeo',
  [string]$Thumbprint = ''
)
$ErrorActionPreference = 'Stop'
$tauri = Join-Path $PSScriptRoot '..\src-tauri'

# The Store's version has four parts, the last 0: the app's own version with .0.
$version = (Get-Content (Join-Path $tauri 'tauri.conf.json') -Raw | ConvertFrom-Json).version
if ($version -notmatch '^\d+\.\d+\.\d+$') { throw "tauri.conf.json's version is not x.y.z: $version" }
$version = "$version.0"

# The Windows SDK's newest tools for this machine's own chip (x64 ones run on Arm too).
$kits = Join-Path ${env:ProgramFiles(x86)} 'Windows Kits\10\bin'
$toolArch = if ($env:PROCESSOR_ARCHITECTURE -eq 'ARM64' -and (Get-ChildItem $kits -Filter makeappx.exe -Recurse | Where-Object { $_.Directory.Name -eq 'arm64' })) { 'arm64' } else { 'x64' }
function Find-Tool($name) {
  $tool = Get-ChildItem $kits -Filter $name -Recurse -ErrorAction SilentlyContinue | Where-Object { $_.Directory.Name -eq $toolArch -and $_.Directory.Parent.Name -match '^\d+(\.\d+){3}$' } |
    Sort-Object { [version]$_.Directory.Parent.Name } -Descending | Select-Object -First 1
  if (-not $tool) { throw "No $name in the Windows SDK ($kits)." }
  $tool.FullName
}
$makeappx = Find-Tool 'makeappx.exe'

$layout = Join-Path ([System.IO.Path]::GetTempPath()) "echoledger-msix-$PID"
Remove-Item $layout -Recurse -Force -ErrorAction SilentlyContinue
New-Item -ItemType Directory -Path (Join-Path $layout 'Assets') | Out-Null
Copy-Item $Exe (Join-Path $layout 'EchoLedger.exe')
foreach ($logo in 'Square150x150Logo.png', 'Square44x44Logo.png', 'StoreLogo.png') {
  Copy-Item (Join-Path $tauri "icons\$logo") (Join-Path $layout "Assets\$logo")
}
$manifest = Get-Content (Join-Path $tauri 'windows\msix\AppxManifest.xml') -Raw
$values = @{ IDENTITY_NAME = $IdentityName; PUBLISHER = $Publisher; VERSION = $version; ARCH = $Arch; PUBLISHER_DISPLAY_NAME = $PublisherDisplayName }
foreach ($name in $values.Keys) { $manifest = $manifest.Replace("{{$name}}", [System.Security.SecurityElement]::Escape($values[$name])) }
if ($manifest -match '\{\{[A-Z_]+\}\}') { throw "A value of the manifest was not filled: $($Matches[0])" }
Set-Content -Path (Join-Path $layout 'AppxManifest.xml') -Value $manifest -Encoding utf8NoBOM

New-Item -ItemType Directory -Path (Split-Path $Out -Parent) -Force | Out-Null
& $makeappx pack /o /d $layout /p $Out
if ($LASTEXITCODE -ne 0) { throw "makeappx could not pack it ($LASTEXITCODE)." }
Remove-Item $layout -Recurse -Force

if ($Thumbprint) {
  $signtool = Find-Tool 'signtool.exe'
  & $signtool sign /fd SHA256 /sha1 $Thumbprint $Out
  if ($LASTEXITCODE -ne 0) { throw "signtool could not sign it ($LASTEXITCODE)." }
}
"Packed ${Out}: $IdentityName $version $Arch, publisher $Publisher$(if ($Thumbprint) { ', signed' } else { ', unsigned (the Store signs it)' })"
