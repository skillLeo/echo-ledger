<?php

declare(strict_types=1);

return [

    /*
    | The product's name as people read it (since v1.9, L0): the website, the console and the admin panel, emails,
    | notifications and the messages the apps and the connector show. A rename is this one value (read through
    | App\Support\Brand); the desktop and phone apps have their own brand files. Technical names never follow it: this
    | `echoledger` namespace, the echoledger:// links, cookies, storage paths, webhook headers and release file names.
    */
    'brand' => [
        'name' => 'EchoLedger',
    ],

    /*
    | Dedicated 32-byte key (base64) for encrypting recordings at rest.
    | Generate with `php artisan echoledger:key`. Back it up offline: losing it makes every
    | stored recording unreadable. It is intentionally NOT derived from APP_KEY.
    */
    'recordings_key' => env('ECHOLEDGER_RECORDINGS_KEY'),

    /*
    | Older names of this server that keep working beside APP_URL (comma-separated, e.g. https://old.example.com): no
    | redirect, an app signed in there stays there, links made there follow that name. Emails and share links use APP_URL.
    | App\Support\ServerNames.
    */
    'other_urls' => array_values(array_filter(array_map('trim', explode(',', (string) env('ECHOLEDGER_OTHER_URLS', ''))))),

    // The host passkeys belong to (their relying party id). Empty = the host of APP_URL. Every passkey made so far
    // works only under the id it was made for, so this stays on the older name when APP_URL changes; pages on the
    // other names use it through /.well-known/webauthn (App\Services\Passkeys).
    'passkey_rp_id' => env('ECHOLEDGER_PASSKEY_RP_ID'),

    // Defaults; the admin overrides these on the Settings page (settings table).
    'retention_days' => (int) env('ECHOLEDGER_RETENTION_DAYS', 30),

    'max_chunk_bytes' => 5 * 1024 * 1024,

    // Pictures (screens, receipts) decoded at a time on one server, about 200 MB each at most (one at a time per person),
    // and how long one waits for a free slot before the answer is 503 server_busy (App\Services\Screens\ScreenStore::decoding).
    'picture_decodes' => [
        'slots' => (int) env('ECHOLEDGER_PICTURE_DECODE_SLOTS', 2),
        'wait_seconds' => (float) env('ECHOLEDGER_PICTURE_DECODE_WAIT', 4),
    ],

    'max_recording_bytes' => (int) env('ECHOLEDGER_MAX_RECORDING_BYTES', 2 * 1024 * 1024 * 1024),

    // MA-01 (API 2.0.0-ck): from this moment Soniox refuses a live connection whose key is only in its first message.
    // After it, Soniox's fallback streams go only to apps that send the key with the connection, and Live Translate
    // answers an older app `403 not_allowed` (App\Stt\SonioxKey). Soniox names a day and no time zone: this is that
    // day's first moment anywhere. Moved only if Soniox names another time; a whole date, time and time zone, or it is
    // not taken.
    'soniox_key_in_message_until' => env('ECHOLEDGER_SONIOX_KEY_IN_MESSAGE_UNTIL', '2027-01-14T10:00:00Z'),

    // Only for a server of our own tests: the most live streams it may have open at Soniox, all kinds together. It shares the
    // account with the customers (100 streams since 28 December 2026): tests take at most 30 of them, and the customers' server
    // counts to 70, because neither sees the other. With a number here they are always counted, whatever Admin says
    // (App\Services\Usage\EngineRoom). Never on the customers' server.
    'soniox_streams_at_most' => env('ECHOLEDGER_SONIOX_STREAMS_AT_MOST'),

    // CA-A9, launch day: AssemblyAI starts only so many new live sessions a minute (Admin › Settings › AssemblyAI, 5 on
    // its Free plan). A start past them, from an app that speaks Soniox's stream (`protocols: ["soniox_rt"]`, or
    // `fallback: "soniox"` after AssemblyAI refused it as busy), streams from Soniox instead, with its key, in one of
    // these languages (Auto included) on this real-time model (App\Stt\SonioxFallback). Off, no Soniox key or another
    // language: the start waits its turn (429 streaming_busy), as it does for every older app.
    'stt_fallback' => [
        'enabled' => (bool) env('ECHOLEDGER_STT_FALLBACK', true),
        'soniox_model' => env('ECHOLEDGER_SONIOX_REALTIME_MODEL', 'stt-rt-v6'),
        'soniox_languages' => ['en', 'ur', 'ar', 'fr', 'de', 'es', 'it', 'pt', 'nl', 'tr', 'ru'],
        // New Soniox sessions a minute (one per channel; a start of captions is two) per device, person, workspace and
        // for the whole site (App\Services\Usage\FallbackStarts), never below 2; past one, the start waits for the next
        // minute.
        'limits' => [
            'device' => (int) env('ECHOLEDGER_STT_FALLBACK_DEVICE_PER_MINUTE', 4),
            'user' => (int) env('ECHOLEDGER_STT_FALLBACK_USER_PER_MINUTE', 6),
            'workspace' => (int) env('ECHOLEDGER_STT_FALLBACK_WORKSPACE_PER_MINUTE', 30),
            'site' => (int) env('ECHOLEDGER_STT_FALLBACK_SITE_PER_MINUTE', 120),
        ],
    ],

    // STO-E: the same person's second upload of the very same file reads the stored copy instead of storing it again.
    // false: every upload stores its own file (what was shared stays shared; `php artisan recordings:unshare` undoes
    // that, and must run before rolling the code back past STO-E).
    'dedupe_recordings' => (bool) env('ECHOLEDGER_DEDUPE_RECORDINGS', true),

    'device_token_days' => (int) env('ECHOLEDGER_DEVICE_TOKEN_DAYS', 365),

    'pairing_code_minutes' => 10,

    // Audio and screen links for the phone (since 2.0.0-br, 10 instead of 30): it asks for a fresh one on every 403.
    'playback_url_minutes' => 10,
    // A desktop app's links stay 30 until a desktop release asks for a fresh one on every 403 (today once per open
    // recording); then this comes down to 10 (App\Support\MediaLinks).
    'desktop_media_link_minutes' => 30,

    // Console and admin actions (Livewire's update route) a minute: per signed-in person, and per network for guests.
    // An empty or mistyped line in .env counts as none, and never below 60: too few would keep everybody out, also of
    // signing in.
    'livewire_updates_per_minute' => max(60, (int) env('ECHOLEDGER_CONSOLE_ACTIONS_PER_MINUTE') ?: 600),
    'livewire_guest_updates_per_minute' => max(60, (int) env('ECHOLEDGER_CONSOLE_GUEST_ACTIONS_PER_MINUTE') ?: 300),
    // Pages of the public website a minute, for everybody on one network together (a mobile carrier's address has many).
    'site_requests_per_minute' => max(60, (int) env('ECHOLEDGER_SITE_REQUESTS_PER_MINUTE') ?: 300),

    // Plaintext temp files (decrypt for provider upload) live here and are deleted in `finally`.
    'tmp_dir' => storage_path('app/private/tmp'),

    // Since v1.5: the request header a proxy in front of the server names the visitor's country in (for example
    // CF-IPCountry behind Cloudflare), shown next to devices and sign-in alerts. Unset = the country is not known.
    'country_header' => env('ECHOLEDGER_COUNTRY_HEADER'),

    // The landing and downloads pages ask search engines to stay away until the public launch (since v1.5).
    'site_indexable' => (bool) env('ECHOLEDGER_SITE_INDEXABLE', false),

    // The public website's company pages and Pricing (since v2.1): Pricing, Refund, Contact, About and the legal pages
    // read the company's details, the prices and the offers here (App\Support\Company, App\Support\SitePricing).
    // Since PR-H06: the key of the hashes kept to give the free trial once per person (trial_claims) and of the
    // student offer's links. Stable on purpose: changing it forgets who had a trial. Unset, the app key is used.
    'hash_key' => env('ECHOLEDGER_HASH_KEY'),

    'site' => [
        // Pricing for every visitor; off, /pricing is 404 unless the new design (ui_v2.website) shows it.
        'pricing' => (bool) env('ECHOLEDGER_SITE_PRICING', true),
        // The one support address of the site and the legal pages: moves to the product's own domain here.
        'support_email' => env('ECHOLEDGER_SUPPORT_EMAIL', 'contact@skillleo.com'),
        'whatsapp' => '+92 310 1111571',
        'company' => [
            'legal_name' => 'SKILLLEO (SMC-PRIVATE) LIMITED',
            'cuin' => '0330718',
            'incorporated' => '2026-03-19',
            'ntn' => 'I750441',
            'pseb' => 'Z-25-19355/26',
            'address' => ['House No 1, Block A, Istaqlalabad Colony', 'Sargodha 40100, Punjab', 'Pakistan'],
            'city' => 'Sargodha',
        ],
        // The prices the plans table has no column for, by plan key, in whole rupees and US dollars: the yearly ones and
        // the dollar ones. A plan's own rupee price a month (Admin › Plans) wins over `pkr.month`. A currency left out
        // (null) is "Contact us"; a period left out is paid monthly.
        'prices' => [
            'pro' => ['pkr' => ['month' => 2999, 'year' => 29990], 'usd' => ['month' => 12, 'year' => 108]],
            'business' => ['pkr' => ['month' => 12499, 'year' => null], 'usd' => null],
        ],
        'refund_days' => 14,
        // Card payments in US dollars: off, a paid plan in dollars leads to Contact with "Card payments coming soon".
        'card_payments' => (bool) env('ECHOLEDGER_CARD_PAYMENTS', false),
        // Offers (since PR-H06). `live` false shows them on Pricing as "Coming soon" and offers neither. Admin › Sign-up
        // switches the trial on or off and lists more university domains (App\Services\Entitlements\Trials, StudentOffer).
        // The student offer is `percent` off `plan` for a university email confirmed by a link, for `months` after
        // that; `paddle_discount_id` is the discount card checkout applies once Paddle is live (StudentOffer::checkout()).
        'student_offer' => [
            'percent' => 30,
            'plan' => 'pro',
            'months' => 12,
            'live' => (bool) env('ECHOLEDGER_STUDENT_OFFER_LIVE', true),
            'paddle_discount_id' => env('PADDLE_STUDENT_DISCOUNT_ID'),
            // The academic zones whose addresses count as university ones (a name must come before the zone), beside
            // the domains staff add on Admin › Sign-up. Only zones kept for universities: a country's ".ac" or ".edu"
            // that anyone may register is left out.
            'academic_suffixes' => [
                'edu', 'edu.pk', 'ac.uk', 'ac.jp', 'edu.au', 'ac.in', 'edu.in', 'ac.nz', 'ac.za', 'edu.sg', 'edu.my',
                'ac.kr', 'edu.cn', 'ac.cn', 'edu.hk', 'edu.tw', 'ac.th', 'ac.id', 'edu.bd', 'ac.bd', 'edu.lk', 'ac.lk',
                'edu.np', 'edu.sa', 'ac.ae', 'edu.qa', 'edu.kw', 'edu.om', 'edu.jo', 'edu.eg', 'ac.ma', 'edu.tr',
                'ac.il', 'ac.ir', 'edu.ng', 'edu.gh', 'ac.ke', 'ac.ug', 'ac.tz', 'ac.at', 'edu.ph', 'edu.vn', 'edu.mx',
                'edu.br', 'edu.ar', 'edu.co',
            ],
        ],
        // A new account's own workspace has `plan` for `days`, no payment details, once per person.
        'trial' => ['days' => 7, 'plan' => 'pro', 'live' => (bool) env('ECHOLEDGER_TRIAL_LIVE', true)],
        // Named in the Privacy Policy: the company hosting this server, and how long its backups are kept.
        'hosting_provider' => env('ECHOLEDGER_HOSTING_PROVIDER', 'Hostinger'),
        'backup_days' => (int) env('ECHOLEDGER_BACKUP_DAYS', 30),
    ],

    'accepted_mimes' => [
        'audio/ogg', 'audio/opus', 'audio/flac', 'audio/x-flac', 'audio/wav', 'audio/x-wav', 'audio/wave',
        'audio/mpeg', 'audio/mp4', 'audio/x-m4a', 'audio/aac', 'audio/webm', 'audio/amr', 'application/ogg',
        // What PHP's finfo reports for AMR, ADTS AAC and WebM files (the console upload checks sniffed types);
        // stored as audio/amr, audio/aac and audio/webm (RecordingIngestor::canonicalMime).
        'audio/AMR', 'audio/x-hx-aac-adts', 'video/webm',
    ],

    // Android App Links (v1.5): /.well-known/assetlinks.json lets the phone app open /s/, /p/ and /r/ links of this
    // server, and (since 2.0.0-l) the phone add passkeys for it. The SHA-256 fingerprints of the signing certificates,
    // comma separated, from ECHOLEDGER_ANDROID_FINGERPRINTS: the release key's on a server, the debug builds' in a local
    // .env (see .env.example).
    'android_app' => [
        'package' => env('ECHOLEDGER_ANDROID_PACKAGE', 'com.echoledger.mobile'),
        'fingerprints' => array_values(array_filter(array_map('trim', explode(',', (string) env(
            'ECHOLEDGER_ANDROID_FINGERPRINTS',
            // Since the security review of 2.0.0-l empty by default: the debug keys go in a local .env only, and with
            // none set phone passkeys are off (passkeys_available false) and App Links list no key.
            '',
        ))))),
    ],

    // Since QA-H10 (docs/ADMIN_GUIDE.md "Uptime and error alerts"): errors, failed jobs and failed backups told off the
    // server (App\Services\Health\ErrorAlerts, one mail for each problem: App\Services\Health\Alarms), and the scheduler's
    // heartbeat for /healthz and an outside check. With no address set, only the super admins hear of the server's problems.
    'alerts' => [
        // ntfy (https://ntfy.sh/<topic>), a Discord or Slack incoming webhook, or any URL that takes JSON.
        'webhook_url' => env('ERROR_ALERT_WEBHOOK_URL'),
        'email' => env('ERROR_ALERT_EMAIL'),
        'per_hour' => (int) env('ERROR_ALERT_PER_HOUR', 10),
        // The same problem, back after it was over: told again so long after the last mail about it at the earliest.
        'repeat_minutes' => (int) env('ERROR_ALERT_REPEAT_MINUTES', 60),
        // A dead-man's switch such as https://hc-ping.com/<uuid>: pinged by the scheduler every few minutes.
        'heartbeat_url' => env('HEALTHCHECK_PING_URL'),
        // The open problems live in files, which work while the database does not and which a deploy does not empty.
        'cache_store' => env('ERROR_ALERT_CACHE_STORE', 'alerts'),
    ],

    // The second hearing of unsure lines (App\Services\DoubleCheck).
    'double_check' => [
        // AssemblyAI in Europe takes the lines that Groq has no room for, when Soniox wrote the text. Off until the owner says yes.
        'assemblyai' => filter_var(env('DOUBLE_CHECK_ASSEMBLYAI', false), FILTER_VALIDATE_BOOL),
    ],

    // The deploy preflight, `php artisan echoledger:preflight` (docs/ADMIN_GUIDE.md "Before turning on flags").
    'preflight' => [
        // The relay's prompt pack folder (services/assist-relay/DEPLOY.md): its own environment file (no secret in it)
        // when it is on this host, else RELAY_PACK_DIR here. Unset, the relay uses the pack it carries.
        'relay_pack_dir' => env('RELAY_PACK_DIR'),
        'relay_env_file' => env('RELAY_ENV_FILE', '/etc/assist-relay/relay.env'),
        // Where cron looks for a bare command name: qpdf must be there unless ASSIST_QPDF_BINARY is its full path.
        'cron_path' => '/usr/bin:/bin',
        // New AssemblyAI live sessions a minute the server must have stored (Admin › Settings): the account's plan.
        'assemblyai_starts_per_minute' => (int) env('PREFLIGHT_ASSEMBLYAI_STARTS', 5),
        // The packages whose installed version must be composer.lock's.
        'locked_packages' => ['mpdf/mpdf', 'filament/filament'],
        'composer_lock' => env('PREFLIGHT_COMPOSER_LOCK'),
    ],

    // Since QA-H01 (docs/ADMIN_GUIDE.md "Backups"): the nightly `echoledger:backup` (App\Services\Backup\Backups).
    'backup' => [
        // 32 random bytes in base64 (`openssl rand -base64 32`): the database copy is encrypted with it, and only an
        // encrypted copy leaves the server. Keep it in a password manager: without it a backup cannot be opened.
        'key' => env('BACKUP_ENCRYPTION_KEY'),
        'connection' => env('BACKUP_DB_CONNECTION'),
        'mysqldump' => env('BACKUP_MYSQLDUMP', 'mysqldump'),
        'local_path' => env('BACKUP_LOCAL_PATH') ?: storage_path('app/backups'),
        // How many database copies stay on this server; 0 keeps none here.
        'local_keep' => (int) env('BACKUP_LOCAL_KEEP', 7),
        // Also a copy of the recordings on this server's backup path (a second disk on a VPS); off by default.
        'local_recordings' => (bool) env('BACKUP_LOCAL_RECORDINGS', false),
        // Off the server: a disk of config/filesystems.php by name, or any S3-compatible bucket. Neither set: off.
        'disk' => env('BACKUP_DISK'),
        's3' => [
            'bucket' => env('BACKUP_S3_BUCKET'),
            'key' => env('BACKUP_S3_KEY'),
            'secret' => env('BACKUP_S3_SECRET'),
            'region' => env('BACKUP_S3_REGION', 'auto'),
            'endpoint' => env('BACKUP_S3_ENDPOINT'),
            'path_style' => (bool) env('BACKUP_S3_PATH_STYLE', false),
        ],
        // A folder inside the bucket, so one bucket can hold more than one server's backups.
        'prefix' => env('BACKUP_PREFIX', ''),
        // How long the off-site database copies and erased files stay: the days the Privacy Policy names.
        'keep_days' => (int) env('ECHOLEDGER_BACKUP_DAYS', 30),
        'allow_removals' => false,
        'status_file' => env('BACKUP_STATUS_FILE'),
    ],

    // Since launch: the list of what was deleted, ended or taken back (App\Services\Deletions\DeletionList), kept beside
    // the database and sealed in the backup bucket, so a restored backup is brought up to date before it opens
    // (docs/runbooks/BACKUP_RESTORE.md "After a restore").
    'deletions' => [
        'path' => env('ECHOLEDGER_DELETIONS_PATH') ?: storage_path('app/private/deletions'),
        // How long a line stays: longer than any backup that may still be restored (the hosting keeps its own 7 weeks).
        'keep_days' => (int) env('ECHOLEDGER_DELETIONS_DAYS', 60),
    ],
];
