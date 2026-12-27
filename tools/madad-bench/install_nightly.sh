#!/bin/zsh
# Installs the nightly layer-1 run (03:30) as a user LaunchAgent with the current MADAD_* settings. Remove it with:
#   launchctl bootout gui/$(id -u)/com.echoledger.madad-layer1 && rm ~/Library/LaunchAgents/com.echoledger.madad-layer1.plist
set -euo pipefail
: "${MADAD_STARTER:?set MADAD_STARTER}"
W="${MADAD_BENCH_WORK:-$HOME/madad-bench}"
P="$HOME/Library/LaunchAgents/com.echoledger.madad-layer1.plist"
cat > "$P" <<PLIST
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
  <key>Label</key><string>com.echoledger.madad-layer1</string>
  <key>ProgramArguments</key><array><string>/bin/zsh</string><string>${0:A:h}/run_layer1.sh</string></array>
  <key>StartCalendarInterval</key><dict><key>Hour</key><integer>3</integer><key>Minute</key><integer>30</integer></dict>
  <key>EnvironmentVariables</key><dict>
    <key>PATH</key><string>/opt/homebrew/bin:/usr/bin:/bin:/usr/sbin:/sbin</string>
    <key>MADAD_STARTER</key><string>$MADAD_STARTER</string>
    <key>MADAD_BENCH_WORK</key><string>$W</string>
    <key>MADAD_PIPER</key><string>${MADAD_PIPER:-piper}</string>
  </dict>
  <key>LowPriorityIO</key><true/>
  <key>Nice</key><integer>10</integer>
  <key>StandardOutPath</key><string>$W/logs/launchd.out</string>
  <key>StandardErrorPath</key><string>$W/logs/launchd.err</string>
</dict></plist>
PLIST
plutil -lint "$P"
launchctl bootout "gui/$(id -u)/com.echoledger.madad-layer1" 2>/dev/null || true
launchctl bootstrap "gui/$(id -u)" "$P"
echo "installed: $P"
