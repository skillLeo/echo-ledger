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

    // Accounts and keys.
    'MA-02a' => [
    ],

    // Sound pieces to the relay.
    'MA-04d' => [
    ],

    // The web page that follows a call.
    'MC-13' => [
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
