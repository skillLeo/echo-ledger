# Relay VPS: SSH and machine checklist

Hassam or the release lead runs this on the relay VPS. No one runs it from a Claude session, and no session opens SSH.
The scripts that make these changes are in `deploy/vps/`. Read `deploy/vps/README.md` before running them.

**Order:**
1. Change the root password.
2. Run `harden.sh`.
3. Run `ssh-lockdown.sh` twice, as its own header explains.
4. Run `check.sh`.

Keep one root shell open the whole time. If something goes wrong, that shell is the way to put it right.

## The checklist

| # | What | How to check (on the VPS, with sudo) | Expected |
|---|---|---|---|
| 1 | Keys only: no passwords, no keyboard-interactive | `sshd -T \| grep -E '^(passwordauthentication\|kbdinteractiveauthentication\|pubkeyauthentication\|authenticationmethods) '` | `no`, `no`, `yes`, `publickey` |
| 2 | No root sign-in | `sshd -T \| grep '^permitrootlogin '` | `no` |
| 3 | Recommended, not set by the scripts yet: only the admin account may sign in. Add `AllowUsers elops` to `/etc/ssh/sshd_config.d/00-echoledger.conf`, then `sshd -t && systemctl reload ssh`, with the root shell still open | `sshd -T \| grep -E '^allowusers '` | `elops` |
| 4 | Short sign-in window, no X11 | `sshd -T \| grep -E '^(logingracetime\|x11forwarding) '` | `30`, `no` |
| 5 | Admin's key is the only one | `cat ~elops/.ssh/authorized_keys \| wc -l` and `sudo wc -l /root/.ssh/authorized_keys` | the keys you expect, no unknown ones |
| 6 | Firewall on: SSH rate-limited; 80 and 443 open; nothing else | `ufw status verbose` | default deny incoming; `LIMIT` for SSH; `Nginx Full`; no 8787 |
| 7 | Nothing else listens on a public address | `ss -tlnp \| grep -vE '127\.0\.0\.1\|\[::1\]'` | sshd, nginx only |
| 8 | fail2ban guards SSH | `fail2ban-client status sshd` | jail running |
| 9 | Security updates on, no automatic reboot | `systemctl is-enabled unattended-upgrades` and `grep -r Automatic-Reboot /etc/apt/apt.conf.d/` | `enabled`; `"false"` |
| 10 | Updates run at a quiet hour; the relay is not restarted under a call | `systemctl cat apt-daily-upgrade.timer \| grep OnCalendar` and `cat /etc/needrestart/conf.d/echoledger.conf` | 22:30 UTC (03:30 PKT); relay and nginx listed |
| 11 | Clock in sync (tokens are time-limited) | `timedatectl show -p NTPSynchronized --value` | `yes` |
| 12 | The provider's web console | in the hosting panel | two-factor sign-in on; console password not reused |
| 13 | All of the above at once | `bash ~/echoledger-vps/check.sh --expect-lockdown` | no FAIL |

## From the Mac

- Use a key made for this server only, with a passphrase: `ssh-keygen -t ed25519 -f ~/.ssh/relay_vps`.
- Sign in with `ssh -o IdentitiesOnly=yes -i ~/.ssh/relay_vps elops@<vps>`.
- Never use agent forwarding (`-A`) to the VPS.

## When something looks wrong

- **An unknown key in `authorized_keys`, or a sign-in you didn't make in `journalctl -u ssh`:**
  1. Remove the key.
  2. Rotate the `assist_relay` secret (`services/assist-relay/DEPLOY.md` section 2).
  3. Tell the team on the board.
- **Locked out:** use the hosting panel's web console (VNC). Then put `/etc/ssh/sshd_config.d/` back from
  `/var/backups/echoledger-harden/`.
