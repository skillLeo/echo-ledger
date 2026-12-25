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

    // "Your rules" of a file.
    'MM-15a' => [
        // As many as the call pack takes (docs/MADAD_PACK.md, 1).
        'rules' => 50,
        'letters' => 500,
        // Read back, add, change and delete together, from one app, a minute.
        'a_minute' => 60,
        // Words that say for sure what a typed rule means; the person still sees it before saving. `alone` says it by
        // itself, `with_not` only beside a "not" ("not below"). Arabic and Urdu: needs_native_check (25 Dec 2026).
        'op_words' => [
            'at_least' => [
                'alone' => ['at least', 'minimum', 'على الأقل', 'كحد أدنى', 'بحد أدنى', 'الحد الأدنى', 'أقل شي', 'کم از کم', 'کم سے کم', 'kam az kam', 'kam se kam'],
                'with_not' => ['below', 'under', 'less than', 'lower than', 'أقل من', 'أنزل عن', 'ننزل عن', 'ينزل عن', 'تحت', 'سے کم', 'سے نیچے', 'se kam', 'se neeche', 'se niche'],
            ],
            'at_most' => [
                'alone' => ['at most', 'maximum', 'max', 'على الأكثر', 'كحد أقصى', 'بحد أقصى', 'الحد الأقصى', 'أكثر شي', 'زیادہ سے زیادہ', 'zyada se zyada', 'ziada se ziada'],
                'with_not' => ['above', 'over', 'more than', 'higher than', 'أكثر من', 'أزيد عن', 'نزيد عن', 'يزيد عن', 'فوق', 'سے زیادہ', 'سے اوپر', 'se zyada', 'se ziada', 'se upar', 'se oopar'],
            ],
        ],
    ],

    // Change the file in the call.
    'MM-16' => [
    ],

];
