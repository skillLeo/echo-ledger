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
        // US cents for the checks of one person: in a month, and in one call, however many tickets it gets. First guesses,
        // until real calls are measured.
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

    // The weekly numbers of the calls (App\Services\Madad\CallNumbers): the only words the relay may send, each with its name
    // on the page. A new engine gets its line here before it hears its first clip.
    'MA-13a' => [
        // Arabic also by country, when it is known. `mixed` is with English words inside.
        'languages' => [
            'ar' => 'Arabic', 'ar-AE' => 'Arabic, Emirates', 'ar-SA' => 'Arabic, Saudi Arabia', 'ar-QA' => 'Arabic, Qatar', 'ar-KW' => 'Arabic, Kuwait',
            'ar-OM' => 'Arabic, Oman', 'ar-BH' => 'Arabic, Bahrain', 'ar-mixed' => 'Arabic with English', 'ur' => 'Urdu', 'ur-Latn' => 'Urdu in Latin letters',
            'ur-mixed' => 'Urdu with English', 'en' => 'English', 'bn' => 'Bengali', 'de' => 'German', 'es' => 'Spanish', 'fa' => 'Persian', 'fil' => 'Filipino',
            'fr' => 'French', 'gu' => 'Gujarati', 'he' => 'Hebrew', 'hi' => 'Hindi', 'id' => 'Indonesian', 'it' => 'Italian', 'ja' => 'Japanese', 'ko' => 'Korean',
            'ml' => 'Malayalam', 'mr' => 'Marathi', 'ms' => 'Malay', 'ne' => 'Nepali', 'nl' => 'Dutch', 'pa' => 'Punjabi', 'pl' => 'Polish', 'pt' => 'Portuguese',
            'ru' => 'Russian', 'sw' => 'Swahili', 'ta' => 'Tamil', 'te' => 'Telugu', 'tr' => 'Turkish', 'uk' => 'Ukrainian', 'vi' => 'Vietnamese', 'zh' => 'Chinese',
        ],
        'jobs' => ['ear1' => 'Live words', 'ear2' => 'Second ear', 'again' => 'Listen again', 'judge' => 'Judge', 'translation' => 'Translation'],
        // The ids of services/madad-engines, the live ear and the translators; `provider` is the usage ledger's name for the
        // company that is paid.
        'engines' => [
            'soniox-rt-v6' => ['name' => 'Soniox v6, live', 'provider' => 'soniox'],
            'soniox-async-v6' => ['name' => 'Soniox v6', 'provider' => 'soniox'],
            'mai-2.5' => ['name' => 'MAI-Transcribe-2.5', 'provider' => 'azure_mai'],
            'assemblyai-sync' => ['name' => 'AssemblyAI', 'provider' => 'assemblyai'],
            'scribe-v3' => ['name' => 'Scribe v3', 'provider' => 'elevenlabs'],
            'gpt-transcribe' => ['name' => 'GPT Transcribe', 'provider' => 'openai'],
            'groq-whisper' => ['name' => 'Whisper on Groq', 'provider' => 'groq'],
            'sada' => ['name' => 'Sada', 'provider' => 'echonova'],
            'munsit' => ['name' => 'Munsit', 'provider' => 'munsit'],
            'munsit-en-ar' => ['name' => 'Munsit, Arabic with English', 'provider' => 'munsit'],
            'gemini-3.8-flash' => ['name' => 'Gemini 3.8 Flash', 'provider' => 'gemini'],
            'gpt-6.3-astra' => ['name' => 'GPT-6.3', 'provider' => 'openai'],
            'claude-haiku-5-5' => ['name' => 'Claude Haiku 5.5', 'provider' => 'anthropic'],
            'claude-sonnet-5-6' => ['name' => 'Claude Sonnet 5.6', 'provider' => 'anthropic'],
        ],
        // How long after its last ticket a call's numbers are still taken: the relay tries again while the server was away.
        'hours_late' => 24,
    ],

    // The web page that follows a call.
    'MC-13' => [
        // A page asks for a new ticket every 13 minutes; more only when its line is cut again and again.
        'tickets_per_minute' => 30,
    ],

    // The text of a PDF, page by page: the folder of the PDF programs (deploy/poppler), which holds bin/ and fonts.conf.
    // Empty: the ones on the PATH.
    'MM-03c' => [
        'poppler' => env('MADAD_POPPLER_DIR'),
    ],

    // The checks and their steps.
    'MM-06c' => [
    ],

    // Which check is often wrong (App\Services\Madad\CheckSwitches): the only words the relay may send about the cards.
    'MM-07a' => [
        // The cards by their number (docs/MADAD_CONTRACT.md, 6.1).
        'checks' => [
            1 => 'The price changed', 2 => 'Changed in the same call', 3 => 'Extra work that was never agreed', 4 => 'That day is a day off',
            5 => 'A promise that was not kept', 6 => 'Your own rule is about to break', 7 => 'Not sure I heard this',
            8 => 'Words the other side may not know', 9 => 'Both said yes',
        ],
        // What keeps a check quiet, with the names of services/madad-checks. A new rule gets its line here before the relay
        // sends it: a part with a word that is not here is refused whole, its money too.
        'rules' => [
            'not_the_whole_value' => 'only a part of the value', 'not_now' => 'not about now', 'word_of_another_topic' => 'a word of another topic',
            'not' => '"not" before it', 'number_of_an_unknown_kind' => 'a number of an unknown kind', 'range' => 'a range', 'roughly' => 'said roughly',
            'two_meanings' => 'two meanings', 'year' => 'a year', 'beside_a_phone_number' => 'beside a phone number',
            'part_or_change' => 'a part or a change of a price', 'several_values' => 'several values in one line',
            'day_not_meant' => 'a day named in passing', 'day_off_only_for_banks' => 'a day off for banks only',
            'day_off_said_by_themselves' => 'they said the day off themselves', 'day_off_is_on_a_card' => 'the day off is on a card already',
            'word_told_before' => 'a word explained before',
        ],
        // It goes off for new people when the exact 95% range says that more than this share of its cards were wrong …
        'most_wrong_percent' => 5,
        // … in this week and the ones before it, and "wrong" came from this many different calls. A person counts once a week
        // for a check, so there must be fewer weeks than calls: then nobody switches a check off alone.
        'weeks' => 4,
        'calls_wrong' => 5,
        // Of one part of a call at most this many "wrong" count for a check: one angry person cannot fill the table.
        'wrong_in_a_part' => 3,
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
