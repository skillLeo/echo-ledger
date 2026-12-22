#!/usr/bin/env bash
# Checks the relay's systemd unit (deploy/relay/assist-relay.service) against deploy/relay/HARDENING.md, without
# systemd: runs on the Mac and on any Linux. Exit 0 when every check passes, 1 when any fails.
#   bash deploy/relay/tests/check-unit.sh [unit file]
# On a machine with systemd it also runs `systemd-analyze verify` on the file.
set -u

here=$(cd "$(dirname "$0")" && pwd)
unit=${1:-"$here/../assist-relay.service"}
failed=0

pass() { printf 'PASS  %s\n' "$1"; }
fail() { printf 'FAIL  %s\n' "$1"; failed=1; }

[ -f "$unit" ] || { echo "No unit file at $unit"; exit 1; }

# The value of the last uncommented "Key=" line in the file (systemd uses the last one), or nothing.
value() {
  grep -E "^[[:space:]]*$1=" "$unit" | tail -n 1 | sed -E "s/^[[:space:]]*$1=//; s/[[:space:]]+$//"
}

# want <Key> <value>: the key is set to exactly that value.
want() {
  local got
  got=$(value "$1")
  if [ "$got" = "$2" ]; then pass "$1=$2"; else fail "$1 should be '$2' (is '${got:-unset}')"; fi
}

# want_set <Key>: the key is present (its value may be empty, as CapabilityBoundingSet= is).
want_set() {
  if grep -qE "^[[:space:]]*$1=" "$unit"; then pass "$1 is set"; else fail "$1 is missing"; fi
}

# The limits HARDENING.md asks for.
want NoNewPrivileges yes
want ProtectSystem strict
want ProtectHome yes
want PrivateTmp yes
want PrivateDevices yes
want MemoryMax 2G
want MemorySwapMax 0
want LimitCORE 0
want TasksMax 512
want RestrictNamespaces yes
want RestrictSUIDSGID yes
want MemoryDenyWriteExecute yes
want LockPersonality yes
want RemoveIPC yes
want SystemCallArchitectures native
want SystemCallFilter @system-service
want UMask 0077
want RestrictAddressFamilies "AF_INET AF_INET6 AF_UNIX"
want_set CapabilityBoundingSet
want_set AmbientCapabilities

# No capabilities at all: both sets are empty.
for key in CapabilityBoundingSet AmbientCapabilities; do
  if [ -z "$(value "$key")" ]; then pass "$key is empty"; else fail "$key should be empty (is '$(value "$key")')"; fi
done

# Never root, never a login shell user's home.
user=$(value User)
if [ -n "$user" ] && [ "$user" != "root" ] && [ "$user" != "0" ]; then pass "runs as '$user', not root"; else fail "User must be a system account, not root"; fi

# The secret comes only from an encrypted credential, never from the unit or its environment lines.
if grep -qE '^[[:space:]]*LoadCredentialEncrypted=relay_secret:' "$unit"; then pass "secret from an encrypted credential"; else fail "LoadCredentialEncrypted=relay_secret:… is missing"; fi
if grep -qE '^[[:space:]]*(LoadCredential|SetCredential)=' "$unit"; then fail "only LoadCredentialEncrypted may give the relay a secret"; else pass "no plain credential lines"; fi
if grep -iqE '^[[:space:]]*Environment=.*(secret|key|token|password)' "$unit"; then fail "an Environment= line names a secret"; else pass "no secret in Environment= lines"; fi

# The binary is an absolute path in the release folder (symlinked "current").
exec_start=$(value ExecStart)
case "$exec_start" in
  /opt/assist-relay/current/assist-relay*) pass "ExecStart is the installed release" ;;
  *) fail "ExecStart should be /opt/assist-relay/current/assist-relay (is '$exec_start')" ;;
esac

# A settings error (exit 2) is not restarted in a loop.
want RestartPreventExitStatus 2

if command -v systemd-analyze >/dev/null 2>&1 && [ -d /run/systemd/system ]; then
  # verify needs the unit's own name; the binary and the user need not exist here, so only syntax errors count.
  tmp=$(mktemp -d)
  cp "$unit" "$tmp/assist-relay.service"
  if systemd-analyze verify "$tmp/assist-relay.service" 2>&1 | grep -viE "not executable|No such file|Failed to resolve user|assist-relay.*not found" | grep -qiE "unknown|invalid|error"; then
    fail "systemd-analyze verify reports a problem"
  else
    pass "systemd-analyze verify"
  fi
  rm -rf "$tmp"
fi

if [ "$failed" = 0 ]; then echo "All checks passed."; else echo "Some checks failed."; fi
exit "$failed"
