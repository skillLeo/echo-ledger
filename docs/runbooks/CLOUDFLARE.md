# Cloudflare in front of the website

Step by step for the owner of the Cloudflare and Hostinger accounts. About one hour of work, then up to a day for
the name servers to change. The website keeps working the whole time.

What it gives: attacks and floods are stopped before they reach the hosting, a free anti-bot check (Turnstile) for
sign-up, signed DNS (DNSSEC), and one place to switch it all off again.

## Read first: what must be true before the switch

1. **The server must see each visitor's real address.** Behind Cloudflare every request arrives from a Cloudflare
   address. Until the server is told to trust Cloudflare, it would treat everyone as one visitor: the sign-in limits,
   the "new accounts a day from one network" limit and the sign-in alerts would hit all users together. The switch is
   `TRUSTED_PROXIES=cloudflare` in the server's `.env`, then `php artisan optimize`; web/config/trustedproxy.php says
   what it does, and step 6.4 is the setting that belongs with it. **Don't change the name servers until the live web
   release has that file and the switch is set.**
2. **The apps must not pin the certificate.** Admin → Settings → Privacy & security → Certificate pins: the list must
   be **empty**. Cloudflare changes its certificates often and does not support pinning them; a device that holds pins
   stops connecting after the switch. If the list was empty since the apps were first signed in, no device holds any.
   If it is, or ever was, not empty, it depends on the app: a version after 2.2.0 clears its pins when it reads an empty
   list. In 2.2.0 and older the desktop app replaces its pins only with a new non-empty set, and the phone keeps the
   pins from its sign-in QR code. So wait until a version after 2.2.0 is out for the desktop and the phone, and make it
   the lowest version in Admin panel → App versions with "Refuse older apps" on, so every device that still connects
   runs it; then empty the list, wait until each device has opened the app since, and only then change the name
   servers.
3. **The whole domain moves.** Cloudflare's free plan cannot take only `<server>`: the name servers of
   `<your-domain>` change, so every record of the domain (email included) must be copied correctly (step 2).
4. **Hostinger's CDN goes off.** Hostinger's own CDN is in front of the site today. Two CDNs one behind the other
   cause redirect loops; Hostinger's guide says to turn its CDN off first (step 4).
5. **Uploads are fine.** Cloudflare's free plan takes up to 100 MB per request; the apps send recordings in parts of at
   most 5 MB, and screens and receipts are smaller.
6. **The Call Assistant relay stays outside Cloudflare** ("DNS only"): it has its own certificate and holds long live
   connections.

## 1. Add the domain

1. dash.cloudflare.com → sign up or sign in. Turn on two-factor sign-in first (My Profile → Authentication).
2. **Add a domain** → `<your-domain>` → **Free** plan → let it scan the DNS records. If it offers to block AI
   crawlers, say **no**: the Claude and ChatGPT connectors come from those companies' servers. Look at it again only
   after the connector check in step 6 passes.

## 2. Check every DNS record (the most important step)

Open two tabs: Cloudflare → DNS → Records, and hPanel → Domains → `<your-domain>` → DNS / Nameservers → DNS records.
Go down the hPanel list one by one. Every record must be in Cloudflare with the same type, name and value. Add any
that are missing.

| Record | Cloudflare setting |
|---|---|
| the server's name (A, and AAAA if the hosting has IPv6) | **the server's own address**, not the CDN's: hPanel → Websites → `<server>` → Dashboard → the hosting details show it. Delete the scanned A/AAAA values that are the CDN's. **Proxied** (orange cloud). |
| `@` and `www` (the main website) | as in hPanel. **DNS only** (grey) at first. |
| MX (the mail provider's) | as in hPanel, with the same priorities. Email records are always DNS only. |
| TXT `@` `v=spf1 …` (SPF) | same value |
| CNAME or TXT `<selector>._domainkey` (DKIM; Hostinger's mail uses three) | **DNS only**. Without these, email lands in spam. |
| TXT `_dmarc` | same value (docs/EMAIL_DNS.md §3: from `p=none` to `p=reject` in steps, each step only when the reports show every sender for the domain passing aligned DKIM or SPF). Edit it where the DNS is live: hPanel before step 5, Cloudflare after, and check it again after the switch |
| `autodiscover`, `autoconfig` (if hPanel has them) | DNS only |
| the relay's name | **DNS only** |
| any other TXT (site verifications) | same value |

Count the records on both sides: the numbers must match. Take a screenshot of the hPanel list and keep it: it is the
way back.

## 3. Certificates and HTTPS (Cloudflare → SSL/TLS)

1. **Overview → Full (strict).** Cloudflare then checks the hosting's own certificate. hPanel → Websites →
   `<server>` → Security → SSL must show an active certificate (Let's Encrypt, from Hostinger). Its renewal can fail
   once the site is behind Cloudflare, so it is replaced by a Cloudflare origin certificate after the switch (step 6.3).
2. **Edge Certificates:** Always Use HTTPS **on**, Minimum TLS Version **1.2**, TLS 1.3 **on**, Automatic HTTPS
   Rewrites **on**. Leave HSTS off here: the server sends it already.

## 4. Turn off Hostinger's CDN

hPanel → Websites → `<server>` → Performance → **CDN** → off. Wait 10 minutes and open the website: it
must still load (now straight from the hosting).

## 5. Change the name servers

If hPanel shows DNSSEC on for the domain (Domains → DNS / Nameservers → DNSSEC), turn it off and wait 48 hours first:
signed records from the old name servers would make the new ones fail. On the day, check again:
`dig +short DS <your-domain> @8.8.8.8` must print nothing. Write down the current name servers.

1. Cloudflare shows two name servers (like `ada.ns.cloudflare.com`).
2. hPanel → Domains → `<your-domain>` → DNS / Nameservers → **Change nameservers** → enter the two → Save.
3. Cloudflare emails when the domain is active: from minutes to 24 hours. Nothing breaks meanwhile.

## 6. When Cloudflare says "Active"

1. **DNSSEC:** Cloudflare → DNS → Settings → **Enable DNSSEC** → it shows a DS record. hPanel → Domains →
   `<your-domain>` → DNS / Nameservers → **DNSSEC** → add it (key tag, algorithm 13, digest type 2, digest). Cloudflare
   says "Success" within a day.
2. **Checks:**
   - `curl -sI https://<server>/healthz` shows `server: cloudflare` and 200;
   - sign in to the console; open a recording;
   - the desktop and phone apps connect and upload a short recording, and it is transcribed (the speech provider's
     webhook gets through);
   - Claude or ChatGPT's EchoLedger connector answers;
   - send a test email (Admin → Settings → Email) and receive one at `<alerts-address>`;
   - the sign-in alert email, or the list in Settings → Sign-in & security → Signed-in browsers, shows your real
     address, not a Cloudflare one.
3. **Origin certificate (two days after "Active", within the first week).** Some networks keep the old name servers
   for up to 48 hours and still reach the hosting directly, so wait that long; then:
   - Cloudflare → SSL/TLS → Origin Server → **Create Certificate**: RSA, hostname `<server>`, 15 years. It shows a
     certificate and a private key.
   - hPanel → Websites → `<server>` → Security → SSL → install a **custom** certificate: paste both straight from the
     Cloudflare page (never into a chat or a file). Close the page: Cloudflare can make a new one any time.
   - Check: `curl -sI https://<server>/healthz` still gives 200 (Cloudflare accepts the new certificate). Browsers do
     not trust this certificate directly, which is why it waits until every visitor comes through Cloudflare.

   Until it is in, check the hosting's own certificate date once a week:
   `echo | openssl s_client -connect <hosting address>:443 -servername <server> 2>/dev/null | openssl x509 -noout -enddate`.
4. **Authenticated Origin Pulls (after 6.3, the same waiting time).** With it the web server answers only requests that
   come through this site's Cloudflare. It belongs with `TRUSTED_PROXIES=cloudflare`. It needs the web server's own TLS
   settings: on a VPS they are yours (docs/DEPLOY_VPS.md); on shared hosting ask the host's support for this site before
   you begin. Use the **zone-level** kind with a certificate of your own: the certificate of the "Global" kind is the same
   for every Cloudflare account. The commands are on Cloudflare's page
   (`https://developers.cloudflare.com/ssl/origin-configuration/authenticated-origin-pull/set-up/zone-level/`).
   - Make a CA certificate and, signed by it, a client certificate (`basicConstraints=CA:FALSE`). Keep both private keys
     offline, never in a chat.
   - Cloudflare → SSL/TLS → Origin Server → **Authenticated Origin Pulls** → Zone-level → **Upload certificate**: the
     client certificate and its private key, not the CA's.
   - Put the CA certificate (not its key) on the server. Nginx, in the site's `server` block:
     `ssl_client_certificate <path of the CA certificate>;` and `ssl_verify_client optional;`, then reload Nginx. Apache:
     `SSLCACertificateFile <path>`.
   - Cloudflare, the same page: Zone-level **On**. Do the checks of step 6.2 again.
   - Only then make it required: Nginx `ssl_verify_client on;`, Apache `SSLVerifyClient require`, and reload. Check:
     `curl -sI https://<server>/healthz` still gives 200, and straight to the hosting
     (`curl -skI --resolve <server>:443:<hosting address> https://<server>/healthz`) no longer does.
   - Cloudflare → Notifications: the alert before this certificate expires. An expired one takes the site down.

## 7. Security rules (Cloudflare → Security)

Order matters: make rule A before anything else.

**Bot Fight Mode: leave it OFF.** On the free plan it cannot be switched off for some addresses, and it challenges the
desktop and phone apps, the speech provider's webhooks and the Claude and ChatGPT servers, which cannot answer a
challenge.

**Managed rules:** the Cloudflare Free Managed Ruleset is on by default. Keep it.

**Custom rule A, "Apps and connectors pass"** (Security → WAF → Custom rules → Create rule → Edit expression):

```
(starts_with(http.request.uri.path, "/api/")
 or starts_with(http.request.uri.path, "/oauth/")
 or starts_with(http.request.uri.path, "/mcp")
 or starts_with(http.request.uri.path, "/.well-known/")
 or starts_with(http.request.uri.path, "/downloads/")
 or http.request.uri.path eq "/healthz")
```

Action **Skip** → tick **Security Level** and **Browser Integrity Check** only. Don't skip the managed rules or rate
limiting.

**Rate limiting rule** (Security → WAF → Rate limiting rules; the free plan has one, counting per address over 10
seconds):

```
(starts_with(http.request.uri.path, "/livewire")
 or starts_with(http.request.uri.path, "/login")
 or starts_with(http.request.uri.path, "/app/login")
 or starts_with(http.request.uri.path, "/oauth/")
 or starts_with(http.request.uri.path, "/api/auth/"))
```

**100 requests in 10 seconds** from one address → **Block** for 10 seconds. The console's sign-in form and every
click in it go through `/livewire…`, so this is where a password-guessing script hits. The limit is generous on
purpose: in Pakistan many phones share one mobile-network address, and the server's own limits (per route, per
account, per network) already do the fine work once it sees real addresses. Cloudflare's rule only stops floods. If
abuse shows in Security → Events, the Pro plan allows two rules with a one-minute window.

**Don't add cache rules.** Cloudflare caches only files such as scripts, styles and pictures by default. A "Cache
Everything" rule would show one person's signed-in pages to another.

**After publishing an app build again under the same name:** Cloudflare also caches the builds (`.apk`, `.exe`, `.dmg`,
`.gz`), and `/downloads/files/` allows a day. Purge them (Caching → Configuration → Purge Cache → Custom Purge, the
file addresses under `https://<server>/downloads/files/`, or Purge Everything), or people get the old file for a day
and its hash check fails.

## 8. Turnstile (the anti-bot check for sign-up)

1. Cloudflare → **Turnstile** → **Add widget**: name `EchoLedger sign-up`, hostname `<server>`, mode
   **Managed**. It shows a **site key** and a **secret key**.
2. In the console: **Admin panel → API Credentials → Turnstile**: paste both (never in a chat). Then **Admin panel →
   Sign-up**: turn the anti-bot check on.
3. Check: open the sign-up page in a private window; the check appears and sign-up works.

## If something goes wrong

- **Quick way back (minutes):** Cloudflare → DNS → the `<server>` record → click the orange cloud so it turns grey
  ("DNS only"). Visitors then go straight to the hosting again; Cloudflare stays only as the DNS. Once the origin
  certificate (step 6.3) is in, browsers refuse it: straight after the grey cloud, hPanel → Security → SSL → install
  the free Let's Encrypt certificate again (a few minutes of certificate errors). If step 6.4 is done, take the
  requirement away on the web server first (Nginx: `ssl_verify_client off;`), or nobody gets in.
- **All the way back (two days or more), in this order:**
  1. hPanel → Domains → `<your-domain>` → DNS / Nameservers → DNSSEC → remove the DS record.
  2. Wait 48 hours, and until `dig +short DS <your-domain> @8.8.8.8` prints nothing. Networks that still hold the old
     DS would refuse the domain: the site, the apps and email down for a day or two. The quick way back covers the
     website meanwhile.
  3. Cloudflare → DNS → Settings → disable DNSSEC.
  4. hPanel → change the name servers back to the ones written down in step 5; copy back any record added in
     Cloudflare since. Install Let's Encrypt again if the origin certificate is in.
  5. Turn Hostinger's CDN on again (hPanel → Performance → CDN).
- **Error 526** on the site: the hosting's certificate is missing or expired. Behind Cloudflare: install a Cloudflare
  origin certificate (step 6.3). Error 521 or 522: the hosting does not answer; see docs/runbooks/INCIDENT.md.

## Once a year

Cloudflare publishes its address ranges at `https://www.cloudflare.com/ips-v4` and `https://www.cloudflare.com/ips-v6`.
The server trusts exactly those. If they change, the server's list must be updated.
