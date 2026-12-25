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
            // One the relay knows and this list does not: its numbers and its money still count.
            'other' => 'Other languages',
        ],
        // `checks` asks whether an advice is proven, `answers` is What to say and the short answers, `missed` the button "What
        // did I miss?". These three have no facts that are right or wrong.
        'jobs' => [
            'ear1' => 'Live words', 'ear2' => 'Second ear', 'again' => 'Listen again', 'judge' => 'Judge', 'translation' => 'Translation',
            'checks' => 'Is it proven', 'answers' => 'What to say', 'missed' => 'What did I miss?',
        ],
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
