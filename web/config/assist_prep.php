<?php

declare(strict_types=1);

/*
 * Get ready (docs/API_ASSIST.md "Preps", contract 1.9.0-t): what a person may give a prep and what reading and building
 * it may cost. The one source of these numbers: App\Services\Assist\PrepLimits reads them, every prep payload and GET
 * /api/me/entitlements carry them, and no app hard-codes one. A plan this file does not name gets `default` (paid).
 */
return [
    // Per plan key; `default` for every paid plan the file doesn't name.
    'limits' => [
        // `voice_notes` per prep and `voice_notes_month` per person in all preps, both counted as they are added.
        'free' => ['files' => 3, 'pages' => 10, 'voice_notes' => 3, 'saved_cvs' => 1, 'voice_notes_month' => 10],
        'pro' => ['files' => 10, 'pages' => 30, 'voice_notes' => 10, 'saved_cvs' => 3, 'voice_notes_month' => 100],
        'business' => ['files' => 10, 'pages' => 60, 'voice_notes' => 10, 'saved_cvs' => 3, 'voice_notes_month' => 150],
        'personal' => ['files' => 10, 'pages' => 60, 'voice_notes' => 10, 'saved_cvs' => 3, 'voice_notes_month' => 300],
        'default' => ['files' => 10, 'pages' => 30, 'voice_notes' => 10, 'saved_cvs' => 3, 'voice_notes_month' => 100],
    ],

    // The same on every plan.
    'file_mb' => 20,
    'photo_mb' => 10,
    // Files in one box (a section), within the plan's files per prep.
    'files_per_box' => 5,
    // A PDF's pages are counted and split by qpdf (docs/DEPLOY_VPS.md; shared hosting: web/DEPLOY.md "qpdf on shared
    // hosting"); without it PDFs are refused (pdf_not_set_up).
    'qpdf' => env('ASSIST_QPDF_BINARY', 'qpdf'),
    // A longer PDF is read this many pages at a time, one queued job per part; `max_output_tokens.read` holds a part's
    // words even in Urdu script (about a token a letter).
    'pdf_part_pages' => 10,
    // A photo's long edge is scaled to this before it is read, to cap its tokens.
    'photo_edge_px' => 1568,
    // A photo of more pixels than this (25 MP) is refused from its header, before it is decoded. A phone's "24 MP" photo has 24.5.
    'photo_max_pixels' => 25_000_000,
    'voice_seconds' => 180,
    'corrections' => 5,
    // One typed or pasted bubble.
    'item_chars' => 20000,
    // Everything the builder reads; a longer document is read as its digest.
    'input_chars' => 100000,
    // A document over about this many tokens also gets a digest of at most `digest_tokens`.
    'digest_over_tokens' => 8000,
    'digest_tokens' => 800,
    // What the live assistant reads of a prep.
    'pack_chars' => 20000,

    // The tiers a person picks for Get ready ("Go deeper and Get ready use") and the model of each. Each costs the
    // month's budget what its model costs.
    'tiers' => ['light' => 'claude-haiku-5-5', 'standard' => 'claude-sonnet-5-5', 'best' => 'claude-opus-5-5'],
    // The tiers each plan may use, and its default. Free runs Light whatever is asked.
    'plan_tiers' => [
        'free' => ['tiers' => ['light'], 'default' => 'light'],
        'pro' => ['tiers' => ['light', 'standard'], 'default' => 'standard'],
        'business' => ['tiers' => ['light', 'standard', 'best'], 'default' => 'standard'],
        'personal' => ['tiers' => ['light', 'standard', 'best'], 'default' => 'standard'],
        'default' => ['tiers' => ['light', 'standard'], 'default' => 'standard'],
    ],
    // The month's model budget for preparing, in US cents per person (reading files, Get ready, corrections). At
    // `light_from` of it Get ready runs on Light to save it (code prep_light_to_save); past all of it, 402
    // budget_exhausted.
    'budget_cents' => ['free' => 15, 'pro' => 150, 'business' => 200, 'personal' => 500, 'default' => 150],
    'light_from' => 0.9,
    'max_output_tokens' => ['build' => 6000, 'correct' => 3000, 'digest' => 1000, 'read' => 16000],

    // A prep is deleted this many days after its meeting (after its last change when it has no date) unless Keep.
    'retention_days' => 180,

    // Get ready's own queue and connection (config/queue.php `assist-prep`), never the default one, whose single
    // worker also runs 900 s jobs.
    'queue' => 'assist-prep',
    // At most this much waits on it per person: one build, and files being read (429 prep_busy).
    'queued' => ['builds' => 1, 'reads' => 3],
    // Requests a minute per person (named limiters in AppServiceProvider: assist-prep-build, assist-prep-upload; the web
    // console's Add counts as `send`).
    'per_minute' => ['build' => 12, 'upload' => 30, 'send' => 30],
    // Typed messages a prep takes in the web console's boxes (more goes in as a file).
    'text_items' => 50,
];
