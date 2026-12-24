# Gives a CI runner a sound card for the MSIX job's sound rows (desktop/scripts/msix-check.ps1): VB-Cable, VB-Audio's
# virtual audio cable (donationware: https://vb-audio.com/Services/licensing.htm), one playback device whose sound
# comes back on one recording device, so a tone played is heard as system sound and as the microphone. GitHub's Windows
# runners have no sound devices. Used only by that job, which holds no secret, and never by a release.
# One pinned download from the vendor, checked against its SHA-256 (any other file stops here) and its Authenticode
# signatures before anything of it runs. Writes sound=true or sound=false to the step's outputs: no device after the
# install (the vendor asks for a restart, which a hosted runner can't do) leaves the sound rows unproven, said plainly.
#   pwsh -File desktop/scripts/install-test-audio.ps1
param([string]$Work = (Join-Path $(if ($env:RUNNER_TEMP) { $env:RUNNER_TEMP } else { [System.IO.Path]::GetTempPath() }) 'vbcable'))
$ErrorActionPreference = 'Stop'
$url = 'https://download.vb-audio.com/Download_CABLE/VBCABLE_Driver_Pack46.zip'
$sha256 = 'BC44E8974191A5A2427D6C979E2DAB08DBB09925F3F435DFA2F0BA3E45B6EB90'
function Output($value) {
  "sound=$value"
  if ($env:GITHUB_OUTPUT) { "sound=$value" >> $env:GITHUB_OUTPUT }
}

# Any failure (a download that isn't the pinned one, a signature, the install) stops here: nothing more of it runs, a
# warning says why, and the sound rows are reported unproven.
try {
  New-Item -ItemType Directory -Path $Work -Force | Out-Null
  $zip = Join-Path $Work 'VBCABLE_Driver_Pack46.zip'
  Invoke-WebRequest -Uri $url -OutFile $zip -UseBasicParsing
  $got = (Get-FileHash $zip -Algorithm SHA256).Hash
  if ($got -ne $sha256) { throw "VB-Cable's download is not the pinned one (SHA-256 $got): nothing of it runs." }
  "Pinned download: $url, SHA-256 $got"
  $pack = Join-Path $Work 'pack'
  Expand-Archive -Path $zip -DestinationPath $pack -Force

  # The setup program and the driver's catalog (which signs its .inf and .sys) must carry valid signatures, the catalog's
  # from Microsoft's hardware programme or from VB-Audio itself.
  $setup = Join-Path $pack 'VBCABLE_Setup_x64.exe'
  $catalog = Join-Path $pack 'vbaudio_cable64_win10.cat'
  foreach ($file in $setup, $catalog) {
    $signature = Get-AuthenticodeSignature -FilePath $file
    if ($signature.Status -ne 'Valid') { throw "$(Split-Path $file -Leaf) is not validly signed ($($signature.Status): $($signature.StatusMessage)): nothing of it runs." }
    "$(Split-Path $file -Leaf): signed by $($signature.SignerCertificate.Subject)"
  }
  $publisher = (Get-AuthenticodeSignature -FilePath $catalog).SignerCertificate
  if ($publisher.Subject -notmatch 'Microsoft Windows Hardware Compatibility Publisher|VB-Audio|Burel') {
    throw "The driver's catalog is signed by someone else ($($publisher.Subject)): nothing of it runs."
  }
  $driver = Get-AuthenticodeSignature -FilePath (Join-Path $pack 'vbaudio_cable64_win10.sys')
  "vbaudio_cable64_win10.sys: $($driver.Status)$(if ($driver.SignerCertificate) { ", signed by $($driver.SignerCertificate.Subject)" })"
  if ($driver.Status -ne 'Valid' -and $driver.Status -ne 'NotSigned') { throw "The driver's own signature is $($driver.Status): nothing of it runs." }

  # The catalog's signer is trusted for this throwaway runner, so the driver installs without Windows asking.
  $cer = Join-Path $Work 'publisher.cer'
  [IO.File]::WriteAllBytes($cer, $publisher.Export([System.Security.Cryptography.X509Certificates.X509ContentType]::Cert))
  Import-Certificate -FilePath $cer -CertStoreLocation Cert:\LocalMachine\TrustedPublisher | Out-Null

  # Windows Server images keep the audio services off.
  foreach ($service in 'AudioEndpointBuilder', 'Audiosrv') {
    Set-Service -Name $service -StartupType Automatic
    Start-Service -Name $service
  }
  $process = Start-Process -FilePath $setup -ArgumentList '-i', '-h' -PassThru
  $null = $process.Handle
  if (-not $process.WaitForExit(300000)) { $process.Kill(); throw 'VB-Cable setup was still running after 300 s.' }
  "VB-Cable setup exited with $($process.ExitCode)."
  Restart-Service -Name Audiosrv -Force

  $deadline = (Get-Date).AddSeconds(90)
  do {
    $endpoints = @(Get-PnpDevice -Class AudioEndpoint -PresentOnly -ErrorAction SilentlyContinue | Where-Object { $_.FriendlyName -like '*CABLE*' })
    if ($endpoints.Count -ge 2) { break }
    Start-Sleep -Seconds 3
  } while ((Get-Date) -lt $deadline)
  Get-PnpDevice -Class AudioEndpoint -ErrorAction SilentlyContinue | ForEach-Object { "  endpoint: $($_.FriendlyName) ($($_.Status))" }
  if ($endpoints.Count -ge 2) {
    'VB-Cable is in place without a restart: a playback and a recording device.'
    Output 'true'
  } else {
    'No VB-Cable device appeared without a restart: the sound rows stay unproven on this runner.'
    Output 'false'
  }
} catch {
  "::warning title=No sound card for the MSIX check::$($_.Exception.Message)"
  Output 'false'
}
