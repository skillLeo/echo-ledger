<?php

declare(strict_types=1);

/*
| Everything Madad adds to the server (docs/MADAD_API.md): the door, and one array for each card, read as
| config('madad.<card>.<name>'). A card writes only inside its own array, so two cards never change the same line. A card
| that has none here yet puts its array where its name belongs, with an empty line on both sides.
*/

return [

    // The doors of routes/madad (App\Providers\MadadServiceProvider). Shut, none of its addresses answers. Anything but a
    // clear yes (true, 1, on, yes) keeps them shut. After changing it on a server, run `php artisan config:cache` and
    // `php artisan route:cache` again (the deploy does both).
    'open' => filter_var(env('MADAD_OPEN', false), FILTER_VALIDATE_BOOL),

    // The companies' keys for calls (App\Services\Madad\EngineKeys): nothing to set here, they are typed in Admin › Keys
    // for calls. Which company may be used stands in MA-04d.
    'MA-14b' => [
    ],

    // Sound pieces to the relay: the ticket of a captioned call (App\Services\Madad\CallTicket).
    'MA-04d' => [
        // US cents for the checks of one person: in a month, and held back for one call. First guesses, until real calls
        // are measured.
        'month_cents' => 300,
        'ticket_cents' => 50,
        'tickets_per_minute' => 30,
        // What each right needs (App\Services\Madad\CallRights): its flag, its plan feature, and one of its engines open.
        'rights' => [
            'ear2' => ['flag' => 'md_ear2', 'feature' => 'call_translate', 'engines' => ['azure_mai', 'echonova', 'munsit', 'openai', 'elevenlabs', 'groq']],
            'again' => ['flag' => 'gt_doubt', 'feature' => 'call_translate', 'engines' => ['azure_mai', 'echonova', 'munsit', 'openai', 'elevenlabs', 'groq', 'gemini']],
            'checks' => ['flag' => 'md_check', 'feature' => 'call_translate', 'engines' => ['anthropic']],
            'sentences' => ['flag' => 'md_check', 'feature' => 'call_translate', 'engines' => ['anthropic']],
            'web' => ['flag' => 'md_check', 'feature' => 'call_translate', 'engines' => ['anthropic']],
            'agreed' => ['flag' => 'md_agreed', 'feature' => 'call_translate', 'engines' => ['anthropic']],
        ],
        // No customer's sound or words go to these yet: an answer about keeping, training or deleting is missing, or a
        // switch in our account is not set. Take one out only when all of that is done.
        'engines_not_allowed' => ['munsit', 'echonova', 'openai', 'assemblyai', 'gemini', 'elevenlabs'],
    ],

    // The live streams of a translated call (App\Services\Madad\FirstEar). One start of a call is two streams, one for
    // each side.
    'MA-06a' => [
        'starts_per_minute' => ['device' => 4, 'user' => 6, 'workspace' => 20, 'site' => 40],
        // Open at the same time, for everybody together: three calls. Soniox gives an account 10 until it is asked for
        // more, and Live Translate and the captions of a busy minute take theirs from the same 10, uncounted here.
        'open_streams' => 6,
        // One person's translated calls at the same time, so that nobody takes every place.
        'calls_per_person' => 1,
        // One person's streams started in the last 15 minutes (SttGrants::MAX_SESSION_SECONDS), also those reported as
        // ended, because only the engine ends one for certain. Five short calls in that time are ordinary, so a smaller
        // number would take the translation from honest people with a message nobody understands. Above the second number
        // the log says so once.
        'streams_per_person' => 16,
        'streams_noticed' => 8,
    ],

    // The web page that follows a call.
    'MC-13' => [
    ],

    // The text of a PDF, page by page: the folder of the PDF programs (deploy/poppler), which holds bin/ and fonts.conf.
    // Empty: the ones on the PATH.
    'MM-03c' => [
        'poppler' => env('MADAD_POPPLER_DIR'),
    ],

    // The checks and their steps.
    'MM-06c' => [
    ],

    // The card, the link and the client's page.
    'MM-13a' => [
    ],

    // Teach Madad: add, check, try.
    'MM-15' => [
    ],

    // Change the file in the call.
    'MM-16' => [
    ],

];
