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

    // The engines, judges and models calls are checked with (App\Services\Madad\Engines). Nothing is switched on here: that
    // is Admin › Engines for calls, and only for a row in which nothing is missing.
    'MA-14a' => [
        // What each engine says about itself: its own print, never edited by hand (the command stands in Engines.php).
        'engines' => resource_path('madad/engines.jsonl'),
        // How many relays share the accounts at the companies: each gets its part of the room.
        'relays' => 1,
        // The models that get words of a call. Their prices are those of assist.models; without one there the row is not
        // complete. Read on 2026-12-25: it deletes what it got within 30 days and not earlier when we ask
        // (https://privacy.claude.com/en/articles/7996866-how-long-do-you-store-my-organization-s-data), and does not train
        // on it (https://www.anthropic.com/legal/commercial-terms).
        'models' => [
            'claude-haiku-5-5' => ['company' => 'anthropic', 'keeps' => ['days' => 30], 'deletes' => 'nothing', 'trains' => false, 'privacy_page' => true],
            'claude-sonnet-5-6' => ['company' => 'anthropic', 'keeps' => ['days' => 30], 'deletes' => 'nothing', 'trains' => false, 'privacy_page' => true],
            'claude-opus-5-5' => ['company' => 'anthropic', 'keeps' => ['days' => 30], 'deletes' => 'nothing', 'trains' => false, 'privacy_page' => true],
        ],
        // What a company allows our whole account on its lowest paid plan, as its own page says, with the day it was read.
        // `streams` are live connections: a call with translation takes two. Calls stay under half of each number
        // (CompanyRoom). What a company's page does not name is not here.
        'limits' => [
            'soniox' => ['at_once' => 100, 'streams' => 10, 'pages' => ['https://docs.soniox.com/stt/async/limits-and-quotas', 'https://docs.soniox.com/stt/rt/limits-and-quotas'], 'read_on' => '2026-12-25'],
            'groq' => ['a_minute' => 10, 'a_day' => 100, 'pages' => ['https://console.groq.com/docs/rate-limits'], 'read_on' => '2026-12-25'],
            'elevenlabs' => ['at_once' => 8, 'streams' => 6, 'pages' => ['https://elevenlabs.io/docs/overview/models'], 'read_on' => '2026-12-25'],
            'assemblyai' => ['a_minute' => 200, 'pages' => ['https://www.assemblyai.com/docs/llms-full/sync-stt-1.txt'], 'read_on' => '2026-12-25'],
            'azure_mai' => ['a_minute' => 600, 'pages' => ['https://learn.microsoft.com/en-us/azure/ai-services/speech-service/speech-services-quotas-and-limits'], 'read_on' => '2026-12-25'],
            'openai' => ['a_minute' => 5000, 'pages' => ['https://developers.openai.com/api/docs/models/gpt-transcribe'], 'read_on' => '2026-12-25'],
            'echonova' => ['a_minute' => 100, 'pages' => ['https://echonova.ai/docs/developers/rate-limits'], 'read_on' => '2026-12-25'],
            'munsit' => ['streams' => 5, 'pages' => ['https://docs.munsit.com/rate-limits'], 'read_on' => '2026-12-25'],
            'anthropic' => ['a_minute' => 4000, 'pages' => ['https://platform.claude.com/docs/en/api/rate-limits'], 'read_on' => '2026-12-25'],
        ],
        // What must be done at a company before it gets anything of a customer's call, as the page shows it. Take a line out
        // only when it is done; every company in MA-04d.engines_not_allowed has one.
        'to_do' => [
            'soniox' => ['Accept its data processing terms in its console.'],
            'groq' => ['Our privacy page has to say that it can keep what it gets for up to 30 days.'],
            'anthropic' => ['Our privacy page has to say that it keeps what it gets for up to 30 days.'],
            'assemblyai' => ['Take a paid plan there: only then can training be switched off.'],
            'gemini' => ['Switch billing on there, and switch its logs off in AI Studio.', 'Decide about people under 18: its terms do not allow them.'],
            'elevenlabs' => ['Decide about people under 18: its terms do not allow them.', 'Our privacy page says that it never gets live sound. That sentence has to change first.'],
            'openai' => ['Our privacy page has to name it, with the 30 days for which it may keep a clip it decides about.'],
            'echonova' => ['Only made-up voices for now. Our privacy page has to name it, with the up to 65 days for which it keeps a deleted clip.'],
            'munsit' => ['It has to allow in writing that paying customers use it.', 'It has to say in writing that it does not train on what it gets.', 'It has to name in writing the call that deletes a clip.'],
        ],
    ],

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
        // What each right needs (App\Services\Madad\CallRights): its flag, its plan feature, and one row open of these kinds at
        // one of these companies (MA-14a).
        'rights' => [
            'ear2' => ['flag' => 'md_ear2', 'feature' => 'call_translate', 'engines' => ['azure_mai', 'echonova', 'munsit', 'openai', 'elevenlabs', 'groq'], 'kinds' => ['engine']],
            'again' => ['flag' => 'gt_doubt', 'feature' => 'call_translate', 'engines' => ['azure_mai', 'echonova', 'munsit', 'openai', 'elevenlabs', 'groq', 'gemini'], 'kinds' => ['engine', 'judge']],
            'checks' => ['flag' => 'md_check', 'feature' => 'call_translate', 'engines' => ['anthropic'], 'kinds' => ['model']],
            'sentences' => ['flag' => 'md_check', 'feature' => 'call_translate', 'engines' => ['anthropic'], 'kinds' => ['model']],
            'web' => ['flag' => 'md_check', 'feature' => 'call_translate', 'engines' => ['anthropic'], 'kinds' => ['model']],
            'agreed' => ['flag' => 'md_agreed', 'feature' => 'call_translate', 'engines' => ['anthropic'], 'kinds' => ['model']],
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

    // Change the file in the call.
    'MM-16' => [
    ],

];
