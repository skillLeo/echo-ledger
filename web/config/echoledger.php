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

    // STO-E: the same person's second upload of the very same file reads the stored copy instead of storing it again.
    // false: every upload stores its own file (what was shared stays shared; `php artisan recordings:unshare` undoes
    // that, and must run before rolling the code back past STO-E).
    'dedupe_recordings' => (bool) env('ECHOLEDGER_DEDUPE_RECORDINGS', true),

    'device_token_days' => (int) env('ECHOLEDGER_DEVICE_TOKEN_DAYS', 365),

    'pairing_code_minutes' => 10,

    'playback_url_minutes' => 30,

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
];
