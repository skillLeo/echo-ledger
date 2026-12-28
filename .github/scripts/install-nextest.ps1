# Puts cargo-nextest on this Windows machine's PATH: ./.github/scripts/install-nextest.ps1 -Arch x64
# Its version and the checksum of each file are fixed here (they stand with the release on GitHub), and moved together with
# nextest-version in desktop/src-tauri/.config/nextest.toml. A file that is not that one is not unpacked.
param([Parameter(Mandatory)][ValidateSet('x64', 'arm64')][string]$Arch)
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'

$version = '0.9.154'
$chip = @{ x64 = 'x86_64'; arm64 = 'aarch64' }[$Arch]
$sum = @{
  x64   = '5e12f72b603894c6e0a2b2b8c4421e1a3009633ff6ef49be8c85be61f43a9e83'
  arm64 = 'bc74b7b67ff0abdb955c5797e104c757975ce4bcaf9c8d4a5f440af5ca0ca8b5'
}[$Arch]
$url = "https://github.com/nextest-rs/nextest/releases/download/cargo-nextest-$version/cargo-nextest-$version-$chip-pc-windows-msvc.zip"
$zip = Join-Path $env:RUNNER_TEMP 'nextest.zip'
$folder = Join-Path $env:RUNNER_TEMP 'nextest'

foreach ($try in 1..3) {
  try {
    Invoke-WebRequest -Uri $url -OutFile $zip -TimeoutSec 60
    break
  } catch {
    if ($try -eq 3) { throw "nextest could not be loaded in three tries: $_" }
    "::warning::Try $try of 3: nextest did not load."
    Start-Sleep -Seconds 5
  }
}
$got = (Get-FileHash $zip -Algorithm SHA256).Hash
if ($got -ne $sum) { throw "nextest $version for $Arch is not the file it should be: $got" }
Expand-Archive -Path $zip -DestinationPath $folder -Force
$exe = Get-ChildItem $folder -Recurse -Filter cargo-nextest.exe | Select-Object -First 1
if (-not $exe) { throw 'No cargo-nextest.exe in the file.' }
$exe.DirectoryName >> $env:GITHUB_PATH
& $exe.FullName nextest --version
if ($LASTEXITCODE -ne 0) { throw 'nextest does not start here.' }
