# Moving the EchoLedger server to a VPS

The server runs on shared hosting today (web/DEPLOY.md), which is fine for one person and a few teammates. Before
the public launch it moves to a VPS. Nothing has been moved yet. The move needs Hassam's go-ahead, a VPS and about
two hours with a short maintenance window.

Why move:

- **Workers.** Shared hosting allows no long-running processes. Background jobs (transcription hand-offs, Roman Urdu
  views, screen descriptions, exports) run from cron in 55-second slices, one at a time.
- **No Redis.** The cache and the queue live in MariaDB tables.
- **One disk.** Recordings, screens and exports share the hosting account's disk, with no separate backups.
- **Neighbours.** Other sites on the same account share its CPU, memory and limits.

## What to rent

- **VPS:** 2 vCPU, 4 GB RAM, 80 GB SSD to start (about $10–20/month). Use Ubuntu 24.04 LTS, in a region near the
  people who record (Europe or the Gulf for Pakistan; latency to the speech providers matters less).
- **Object storage (optional):** S3-compatible storage for recordings once they outgrow the disk (Backblaze B2,
  Cloudflare R2, Wasabi or the VPS provider's own). Recordings are encrypted before they are stored, so the storage
  company never sees audio.
- **Backups:** a second provider for nightly copies, for example a storage box or another bucket.

## Software

| Piece | Version | Notes |
|---|---|---|
| PHP-FPM | 8.4 | Extensions: `sodium`, `pdo_mysql`, `mbstring`, `intl`, `fileinfo`, `zip`, `curl`, `openssl`, `gd` (with WebP), `redis`, `pcntl` |
| Nginx | current | HTTPS with Let's Encrypt (`--reuse-key`, see the pins below) |
| MariaDB | 10.11 or newer | `max_allowed_packet=64M`. From 11.6 on, with REPEATABLE READ (the default), a save can be refused with error 1020 when another one came in between; the usual test runs cannot show that, only tests with two connections do (`web/tests/Feature/Database`) |
| Redis | 7 | Bound to localhost, with a password |
| Supervisor | current | Keeps the queue workers running |
| ffmpeg | current | Audio preparation for the speech engines |
| qpdf | 10 or later | Counts a PDF's pages and splits long ones for Live Assist's Get ready; without it PDFs are refused (`ASSIST_QPDF_BINARY` names another path) |
| Poppler's programs | our own build (`deploy/poppler`), 26.05 or later | The text of a PDF page by page; without them a PDF's facts are not read (see "The PDF programs" below) |
| Composer, Node 22 | current | Only to build; Node is not needed on the server if `public/build` is uploaded |

### The PDF programs

Files come from strangers, so the server runs one fixed, static build of poppler's `pdftotext`, `pdftohtml`, `pdftoppm`
and `pdfinfo`, not the system's: Ubuntu 24.04 brings version 24.02, which turns "10-" at the end of a line and "15" on the
next into 1015. In production an older one than 26.05 counts as not installed.

1. The workflow "PDF programs" builds it (`deploy/poppler/build.sh`) and keeps it for 14 days as `pdf-programs`.
2. A build is accepted when its tests are green and its checksum stands in `deploy/poppler/ACCEPTED.sha256`. Compare
   before you unpack: `sha256sum -c ACCEPTED.sha256` in the folder with the archive. If it differs, stop.
3. Unpack it outside the website's folder and name that folder (it holds `bin/` and `fonts.conf`) in `.env`:
   `MADAD_POPPLER_DIR=/home/echoledger/poppler-26.12.0-x86_64`. Then `php artisan config:cache`.
4. `php artisan echoledger:health` shows the version it found, or why it doesn't use it.

The programs don't update themselves with the server. On the first working day of each month, whoever deploys compares
`deploy/poppler/sources.env` with the newest poppler and OpenJPEG, and Alpine's freetype, libpng and libjpeg-turbo (the
versions stand in the archive's `packages.txt`). A security fix in one of them is a new build, on the same day.

## Settings that change on a VPS

The rest of `.env` is copied from the shared host unchanged. Keep `APP_KEY` and `ECHOLEDGER_RECORDINGS_KEY` exactly
as they are: they unlock the stored recordings.

```
QUEUE_CONNECTION=redis
# The default queue gives a job back to another worker only a minute after its longest job (900 s) could have
# finished, so none runs twice. The queues with a connection of their own set theirs in config/queue.php.
REDIS_QUEUE_RETRY_AFTER=960
CACHE_STORE=redis
# Sessions stay in the database: "Sign out everywhere" and Profile → Devices read and delete them there, with Redis browsers stay signed in.
SESSION_DRIVER=database
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=<the Redis password>
REDIS_PORT=6379
# The scheduler stops starting a worker every minute; Supervisor runs them instead.
QUEUE_VIA_SCHEDULER=false
```

For object storage, recordings, screens and exports move off the disk:

```
RECORDINGS_DRIVER=s3
RECORDINGS_S3_KEY=<access key>
RECORDINGS_S3_SECRET=<secret key>
RECORDINGS_S3_REGION=<region>
RECORDINGS_S3_BUCKET=<bucket>
RECORDINGS_S3_ENDPOINT=https://<the provider's S3 endpoint>
RECORDINGS_S3_PATH_STYLE=true
```

Leave `RECORDINGS_DRIVER` unset (or `local`) to keep them on the VPS disk. The region is what the provider says (`auto`
on Cloudflare R2), and `_ENDPOINT` can stay empty on Amazon S3. Keep `_PATH_STYLE=true` unless the provider asks for the
bucket's name in the host (`<bucket>.<endpoint>`).

Check the settings before anything depends on them. This writes, reads, lists and deletes a small test file:

```
php artisan config:cache
php artisan recordings:check-storage
```

- **The bucket stays private.** Files are never served from it: every download goes through the server, which decrypts
  it. Give the key reading, writing, deleting and listing, on this one bucket only.
- **What the storage company can see:** encrypted files, their sizes and their dates. Upload parts, which wait
  unencrypted on the server's own disk until the whole file is in, are encrypted one by one on the way to a bucket. The
  keys (`files/2026/11/<id>.elr`, `screens/...`, `client-files/...`, `exports/...`) hold only ids.
- **Temp space:** the server still needs room in `storage/app/private/tmp`. A file is copied there to be decrypted, played
  or sent to a speech engine, and goes as soon as that is done. Plan for twice the largest recording per queue worker
  (2 GB by default), and for an account export, twice the account's size.
- **Speed:** playing a recording fetches and decrypts the whole file for each request, also for a range, as it does from
  the disk; from a bucket that adds the download. Choose a bucket in the VPS's region.
- **Failed deletes:** a delete the bucket refuses after three tries is retried by `stt:reconcile` from
  the `storage_deletions` table (5 minutes, doubling up to 6 hours) until it goes. Upload parts a failed delete left are
  removed by the same command after 24 hours.
- **A bucket that is down for a while:** assembling a finished upload tries again after 1 and after 5 more minutes, then
  asks for the file again (a device keeps its audio until the recording is ready). Reading a project file's text tries as
  often, then marks the file failed. A document sent through a request link keeps its parts: choosing the file again goes on.
- **Add two rules at the provider:**
  - Abort unfinished multipart uploads after a day. A file from 64 MB goes up in parts; a server that dies halfway leaves
    them in the bucket, billed but not visible.
  - **Old versions must go, or erasing does not erase.** Erasing sends a plain delete. On a bucket that keeps versions
    that only hides the file: the old version stays, and this server's key still opens it. With versioning on, add a rule
    that expires noncurrent versions and leftover delete markers after at most 30 days, the time the database backups are
    kept. Backblaze B2 keeps every version unless told otherwise: set its lifecycle to "Keep only the last version". With
    versioning off there is nothing to do. `recordings:check-storage` warns when versioning is on, or when the key may not
    read that setting; it cannot see the rule, so check that at the provider.
- **The console's "Server disk" meter disappears,** and `GET /api/storage` answers `null` for the disk fields: a bucket has
  no size to report. What the recordings take is still counted, from the database.

Moving existing files: keep the keys, and leave the unfinished upload parts out (they are not encrypted):

```
rclone copy storage/app/private/recordings remote:<bucket> --exclude "parts/**" --exclude "request-parts/**" --exclude "page-file-parts/**"
```

Run it once while the site works, once more after setting the site to maintenance, then switch `RECORDINGS_DRIVER` and
check a recording plays. Uploads that were under way ask for their parts again and carry on by themselves. Keep the old
folder until a backup of the bucket exists.

Back up the bucket as well: `APP_KEY` and `ECHOLEDGER_RECORDINGS_KEY` never go there, so a copy of it is as safe as the
bucket itself, and useless without those two keys. A copy holds erased files for as long as it is kept: 30 days at most,
as with the rule above.


**Phone App Links and passkeys (since 2.0.0-l):** set `ECHOLEDGER_ANDROID_FINGERPRINTS` to the SHA-256 of the phone app's
release signing key (comma separated if more than one). It is empty by default, and until it is set Android App Links
and phone passkeys stay off (`/.well-known/assetlinks.json` lists no key, `passkeys_available` is false), and
`echoledger:publish-release` refuses every APK (since 2.0.0-ci it publishes only one signed with a key listed here). The
debug builds' keys belong only in a local `.env` (see `.env.example`).

## PHP-FPM workers and pictures

A screen or a payment receipt is decoded on the request that sends it: up to about 200 MB of memory for the largest
picture taken (25 megapixels), for a moment. The server raises PHP's memory limit to 512M for that step only and puts
it back after, and decodes **at most 2 pictures at a time** (a cache lock per slot, so it holds for every FPM process;
`ECHOLEDGER_PICTURE_DECODE_SLOTS`), and one at a time per person. A third waits up to 4 seconds
(`ECHOLEDGER_PICTURE_DECODE_WAIT`), then answers `503 server_busy`; the apps send it again later.

Size the pool with that in mind, in `/etc/php/8.4/fpm/pool.d/www.conf`:

```
pm = dynamic
; (RAM for PHP) / (about 60 MB an ordinary request), less 2 × 200 MB for the pictures being decoded.
; 4 GB VPS, about 2.5 GB for PHP: (2500 - 400) / 60 ≈ 35.
pm.max_children = 35
pm.start_servers = 6
pm.min_spare_servers = 4
pm.max_spare_servers = 10
pm.max_requests = 500
```

Keep `memory_limit` at 256M in `php.ini`: the server raises it only around a decode. If uploads often get
`server_busy`, add a slot and 200 MB of memory for it, rather than more children.

## Claude and ChatGPT connector

The connector signs its tokens with a key pair in `storage/` (web/DEPLOY.md, "Claude and ChatGPT connector"). They do
not come with `storage/app/private`. Copy them from the old server when you move, so nobody has to connect again:

```
rsync -a old-server:/path/to/web/storage/oauth-private.key old-server:/path/to/web/storage/oauth-public.key /var/www/echoledger/web/storage/
chown www-data:www-data /var/www/echoledger/web/storage/oauth-*.key
chmod 600 /var/www/echoledger/web/storage/oauth-*.key
```

On a new server with nothing to copy, run this once instead: `sudo -u www-data php artisan passport:keys`, then the same
`chmod`. Never commit them. Nginx below already lets `/.well-known/` through to the app.

## Queue workers (Supervisor)

`/etc/supervisor/conf.d/echoledger-worker.conf`:

```
[program:echoledger-worker]
command=/usr/bin/php /var/www/echoledger/web/artisan queue:work redis --sleep=1 --tries=3 --timeout=900 --max-time=3600
user=www-data
numprocs=2
process_name=%(program_name)s_%(process_num)02d
autostart=true
autorestart=true
stopwaitsecs=960
stdout_logfile=/var/log/echoledger-worker.log
```

Since v1.9 Live Assist's reports have a queue of their own (a report waits up to 300 s for the model; its connection,
`assist-reports` in `config/queue.php`, gives a job back only after 480 s). Add a second program to the same file:

```
[program:echoledger-assist-reports]
command=/usr/bin/php /var/www/echoledger/web/artisan queue:work assist-reports --queue=assist-reports --sleep=1 --tries=1 --timeout=420 --max-time=3600
user=www-data
numprocs=1
autostart=true
autorestart=true
stopwaitsecs=480
stdout_logfile=/var/log/echoledger-assist-reports.log
```

Since 2.1 (AIX-01) For AI exports of large recordings have a queue of their own too (a PDF can take minutes; its
connection, `ai-exports`, gives a job back only after 960 s). Add a third program:

```
[program:echoledger-ai-exports]
command=/usr/bin/php -d memory_limit=1G /var/www/echoledger/web/artisan queue:work ai-exports --queue=ai-exports --sleep=3 --tries=1 --timeout=900 --max-time=3600
user=www-data
numprocs=1
autostart=true
autorestart=true
stopwaitsecs=960
stdout_logfile=/var/log/echoledger-ai-exports.log
```

Since 1.9.0-t (V23-14) the Call Assistant's Get ready (reading prep files and building the preparation) has a queue of
its own too, so a prep is ready in seconds while the main workers run long jobs. Every job on it takes at most 180 s;
its connection, `assist-prep`, gives a job back only after 240 s. One worker, as on shared hosting, so the jobs of one
prep never run side by side. With `QUEUE_VIA_SCHEDULER=false` nothing else runs this queue, so add a fourth program:

```
[program:echoledger-assist-prep]
command=/usr/bin/php /var/www/echoledger/web/artisan queue:work assist-prep --queue=assist-prep --sleep=1 --tries=1 --timeout=180 --max-time=3600
user=www-data
numprocs=1
autostart=true
autorestart=true
stopwaitsecs=240
stdout_logfile=/var/log/echoledger-assist-prep.log
```

Since launch (2.3) a transcript's Roman Urdu and English views have a queue of their own too. A long transcript can take
up to 30 minutes (`--timeout=1800`); its connection, `transcript-views`, gives a job back only after 1860 s, so a second
worker never takes one over mid-run, and the default queue keeps its quick retry for transcriptions. One worker. Add a
fifth program:

```
[program:echoledger-transcript-views]
command=/usr/bin/php /var/www/echoledger/web/artisan queue:work transcript-views --queue=transcript-views --sleep=3 --tries=1 --timeout=1800 --max-time=3600
user=www-data
numprocs=1
autostart=true
autorestart=true
stopwaitsecs=1860
stdout_logfile=/var/log/echoledger-transcript-views.log
```

Only when Madad is open (`MADAD_OPEN=true`): finished calls are read for facts on a queue of their own. One question to the
model can take 5 minutes, a job at most 420 s; its connection, `madad-reading`, gives a job back only after 480 s. One
worker, which takes the next part of a long call and corrected words (`madad-reading-next`) before anything new. Add a sixth program:

```
[program:echoledger-madad-reading]
command=/usr/bin/php /var/www/echoledger/web/artisan queue:work madad-reading --queue=madad-reading-next,madad-reading --sleep=3 --tries=1 --timeout=420 --max-time=3600
user=www-data
numprocs=1
autostart=true
autorestart=true
stopwaitsecs=480
stdout_logfile=/var/log/echoledger-madad-reading.log
```

Start them with `supervisorctl reread && supervisorctl update`. Every deploy ends with `php artisan queue:restart`,
so the workers pick up the new code.

**Keep the website away for less than a minute.** The relay asks the website every 15 seconds which engines and switches
are on. When no answer has come for 60 seconds, it closes the engines and asks no more questions in every running call,
until the website answers again. `php artisan down` during a slow migration does that too, so run such a deploy when
nobody is on a call.

Since v1.8.1, after that restart, wait until the old workers have finished their jobs (`supervisorctl status` shows
them restarted), then run `php artisan echoledger:plain-failure-notifications` once more. It rewrites any
"Transcription failed" notification an old worker posted during the deploy into plain words; it is safe to run
again (`--dry-run` shows what it would change).

## Scheduler (cron)

The same single line as on shared hosting, for the `www-data` user:

```
* * * * * cd /var/www/echoledger/web && php artisan schedule:run >> /dev/null 2>&1
```

With `QUEUE_VIA_SCHEDULER=false` it still runs the reconciler, retention, account deletions and the other clean-ups,
but no longer starts workers.

## Nginx

Since v1.8 P6.3 an invite link (`/join/<token>`), an email invitation (`/invitations/<token>?…signature=…`) and the
sign-up page opened with one (`/app/register?invite=…`) carry a secret in their address: the access log keeps them
masked. Put this in the `http {}` block (`/etc/nginx/conf.d/echoledger-log.conf`):

```
map $request_uri $echoledger_uri {
    ~^/join/[^/?]+(?<rest>.*)$          /join/***$rest;
    ~^/invitations/[^/?]+                /invitations/***;
    ~^(?<path>/app/register)\?.*        $path?***;
    default                              $request_uri;
}
log_format echoledger '$remote_addr - $remote_user [$time_local] "$request_method $echoledger_uri $server_protocol" $status $body_bytes_sent "$http_user_agent"';
server_tokens off;    # nginx's version stays out of every header and error page
```

and in the console's `server {}` block below: `access_log /var/log/nginx/echoledger.access.log echoledger;` (the format
leaves out `$http_referer`, which can carry the same addresses). `$request_uri` is the address as asked, so the map
holds after the request goes on to `index.php`.

nginx adds **no `Referrer-Policy`** of its own: the app sends one on every page (`same-origin`, and `no-referrer` on
the invitation, share and request-link pages, whose addresses hold a secret). A second one from nginx would come last,
and browsers follow the last one.

The first block closes the connection for any address that is not yours, so a made-up `Host` header never reaches the
app (the app refuses one too, and `APP_URL` must be the address in `server_name`: see `web/DEPLOY.md`).

```
server {
    listen 80 default_server;
    listen 443 ssl http2 default_server;
    server_name _;
    ssl_reject_handshake on;          # no certificate for a name that is not yours
    return 444;
}

server {
    listen 80;
    server_name <console host>;
    return 301 https://<console host>$request_uri;
}

server {
    listen 443 ssl http2;
    server_name <console host>;
    root /var/www/echoledger/web/public;
    index index.php;
    client_max_body_size 8m;          # upload chunks are at most 5 MiB
    access_log /var/log/nginx/echoledger.access.log echoledger;   # invitation tokens masked (above)
    add_header X-Content-Type-Options nosniff always;
    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        fastcgi_read_timeout 120;
    }
    location ~ /\.(?!well-known) { deny all; }
}
```

## Backups

- **Database:** every night, `mysqldump --single-transaction --routines --triggers`, compressed, copied to the
  backup provider and kept for 30 days.
- **Recordings, screens and files** (when on the disk): every night with `restic` or `borg` to the backup provider.
  They are already encrypted. Object storage gets bucket versioning instead, with the rule that removes old versions
  after 30 days ("Add two rules at the provider" above).
- **Keys:** keep `APP_KEY` and `ECHOLEDGER_RECORDINGS_KEY` offline in a password manager. A backup without the
  recordings key cannot be played. Losing `storage/oauth-*.key` only means making new ones: connected apps sign in again.
- **The list of deletions** (`storage/app/private/deletions/`, a small file a day): with the `BACKUP_…` settings the app
  sends it to its bucket within a minute, encrypted. A database restored from a dump made as above does not close the site
  by itself: `php artisan down` first, then docs/runbooks/BACKUP_RESTORE.md, "A copy without a mark".
- Restore one backup to a scratch database once a month, to know the backups work. A test server never gets the live
  server's `BACKUP_S3_…` settings: it would write to the live bucket.

## Monitoring

- **Uptime:** a check on `https://<console host>/up` every minute (UptimeRobot, Better Stack or similar), with
  email or SMS alerts.
- **Disk and memory:** alerts at 80 % from the VPS provider's panel, or a small agent.
- **Jobs:** the console's Usage page shows failed jobs. `php artisan queue:failed` lists them on the server.
- **Logs:** `storage/logs/laravel.log` with daily rotation (`LOG_STACK=daily`, kept 14 days).

## Moving, step by step

1. **Two days before:** lower the DNS TTL of the console host to 5 minutes.
2. **Certificate pins:** look at Admin → Settings → Privacy & security → Certificate pins on the **current** server
   (web/DEPLOY.md, "Certificate pins for the device apps"). If the list has pins, the phone and desktop apps accept only
   those keys: make the VPS's TLS key first, add its pin to the list, and wait until every device has synced once (a
   day). Otherwise the apps refuse the new server. If the list is empty and always was, there is nothing to do here; if
   it had pins once, older apps may still hold them (docs/runbooks/CLOUDFLARE.md, "Read first").
3. Set up the VPS: the software above, the code at the same commit as production, `.env` (copied, with the changes
   above), `composer install --no-dev --optimize-autoloader`, `public/build` uploaded, the connector's keys (above),
   Nginx, Supervisor and cron.
4. **Rehearsal:** copy the database and `storage/app/private` from the shared host and run `php artisan migrate
   --force`, which should have nothing to do. Open the console through a hosts-file entry and play an old
   recording: that proves the recordings key works.
5. **The switch (about 15 minutes):** `php artisan down` on the shared host; a final database dump and recordings
   sync; import them on the VPS; `php artisan optimize`; `php artisan queue:restart`; point DNS at the VPS; `php
   artisan up` on the VPS.
6. **Check:** sign in to the console, play a recording, record a short voice note on the phone and watch it get
   transcribed, and confirm that a provider webhook arrived (Activity).
7. Keep the shared host untouched (in maintenance mode) for 7 days. To go back, point DNS at it again and run
   `php artisan up`.

## Costs

| What | About |
|---|---|
| VPS | $10–20/month |
| Object storage | $0.005–0.02 per GB/month (optional) |
| Backups | $3–5/month |
| Uptime monitoring | Free tier |
