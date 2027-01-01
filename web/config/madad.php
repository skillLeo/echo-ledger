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
        // What a company allows our whole account, as its own page says, with the day it was read. ElevenLabs' numbers are
        // those of the free plan, its first paid plan has 12 and 9. Groq's page names these for its paid Developer plan.
        // `streams` are live connections: a call with translation takes two. Calls stay under half of each number
        // (CompanyRoom). Soniox's numbers are what it gave our own account on 28 December 2026, more than its pages name for
        // everybody: 100 live streams, 1,000 requests a minute (the starts of translated calls have a limit of their own too,
        // MA-06a), and 25 finished recordings at the same time. Not here: what a company's page does not name, and what no
        // clip counts for: EchoNova takes 10 live streams at the same time (calls open none there).
        'limits' => [
            'soniox' => ['at_once' => 25, 'streams' => 100, 'a_minute' => 1000, 'pages' => ['https://docs.soniox.com/stt/async/limits-and-quotas', 'https://docs.soniox.com/stt/rt/limits-and-quotas'], 'read_on' => '2026-12-28'],
            'groq' => ['a_minute' => 10, 'a_day' => 100, 'pages' => ['https://console.groq.com/docs/rate-limits'], 'read_on' => '2026-12-27'],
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
            'groq' => ['Ask Groq in writing for a higher limit and write it into config/madad.php: its paid plan hears only 10 lines a minute and 100 a day too, about ten minutes of one call.'],
            'assemblyai' => ['Our privacy page has to say that it keeps no live sound, once that is proven. The plan is paid, and since 28 December 2026 it may not train with new sound from us. Never promise that for older sound.'],
            'gemini' => ['Switch billing on there, and switch its logs off in AI Studio.', 'Write its limits from AI Studio into config/madad.php.', 'Decide about people under 18: its terms do not allow them.', 'Our privacy page has to say that it keeps what we ask, and its answer, for 55 days.'],
            'elevenlabs' => ['Decide about people under 18: it does not allow their voices.', 'Our privacy page has to say again that live captions can go there.', 'Our privacy page has to say that a deleted clip can stay in its backups for up to 30 days.'],
            'openai' => [
                'Our privacy page has to name it for sound: it hears a line again that is in doubt or that another company was too late for, and every line while no other company is open. The page has to say in which countries that can happen.',
                'It has to say in our own account that our sound is not used for training, and that is looked up there before the first customer.',
                'Its model that decides a doubt keeps what it gets for up to 30 days. What our privacy page says about OpenAI for text has to say so too, or that model stays off.',
            ],
            'echonova' => ['Only made-up voices for now. Take a paid plan there: only that one allows business use.', 'The owner has to say yes to sound going to Sweden.', 'Keep children\'s, health, bank and card data away from it, or agree on them in writing first.', 'Our privacy page has to name it, with the up to 65 days for which it keeps a deleted clip.'],
            'munsit' => ['It has to allow in writing that paying customers use it.', 'It has to say in writing that it does not train on what it gets.', 'It has to name in writing the call that deletes a clip.'],
        ],
    ],

    // The companies' keys for calls (App\Services\Madad\EngineKeys): nothing to set here, they are typed in Admin › Keys
    // for calls. Which company may be used stands in MA-04d.
    'MA-14b' => [
    ],

    // Sound pieces to the relay: the ticket of a captioned call (App\Services\Madad\CallTicket).
    'MA-04d' => [
        // US cents (App\Services\Madad\Spending), as the owner decided on 26 December 2026. What the AI of one call may cost
        // all together: its checks, however many tickets it gets, and its reading after it. An hour of everything costs more:
        // tests/Feature/Madad/CallCostsTest.php says for how long it lasts, and the relay which questions end first.
        // MADAD_CALL_CENTS lets it be more on a server for our own trial (1 to 1000): never on the live one, there it is for everybody.
        // MADAD_LOOK_CENTS (1 to 1000) is for the same server alone: there the look for problems (`first_look`) has money of its own in
        // each call, on top of that. It ends with it, and it never takes a cent of what is for everything else (AiSteps::give).
        'ticket_cents' => filter_var(env('MADAD_CALL_CENTS'), FILTER_VALIDATE_INT, ['options' => ['default' => 150, 'min_range' => 1, 'max_range' => 1000]])
            + filter_var(env('MADAD_LOOK_CENTS'), FILTER_VALIDATE_INT, ['options' => ['default' => 0, 'min_range' => 1, 'max_range' => 1000]]),
        'look_cents' => filter_var(env('MADAD_LOOK_CENTS'), FILTER_VALIDATE_INT, ['options' => ['default' => 0, 'min_range' => 1, 'max_range' => 1000]]),
        // Of that, kept for the reading of the finished call while finished calls are read: an hour of talk is read in four
        // questions of about 10 cents, and each one leaves only when its highest price is free.
        'after_call_cents' => 85,
        'after_call_question' => ['most' => 55, 'usual' => 10],
        // What one person's month may cost: the checks during calls.
        'month_cents' => 300,
        // A plan that is named here has a month in which everything Madad asks counts: calls, finished calls, papers, pages, sentences.
        'month_cents_all' => ['pro' => 1000],
        'tickets_per_minute' => 30,
        // What each right needs (App\Services\Madad\CallRights): its flag, its plan feature, and one row open of these kinds at
        // one of these companies (MA-14a). Groq is at none of them: it hears 100 lines a day for all customers together, and
        // OpenAI has its place in the relay's list (services/assist-relay/config/relay.toml, [ears.row]).
        'rights' => [
            'ear2' => ['flag' => 'md_ear2', 'feature' => 'call_translate', 'engines' => ['azure_mai', 'assemblyai', 'echonova', 'munsit', 'openai', 'elevenlabs'], 'kinds' => ['engine']],
            // The second ear hears every line of our user too, not only one with a number, a name or an unsure word (`ears.mode` = all in
            // the plan). Off until the privacy page says so.
            'ear2_me' => ['flag' => 'md_ear2_me', 'feature' => 'call_translate', 'engines' => ['azure_mai', 'assemblyai', 'echonova', 'munsit', 'openai', 'elevenlabs'], 'kinds' => ['engine']],
            'again' => ['flag' => 'gt_doubt', 'feature' => 'call_translate', 'engines' => ['azure_mai', 'assemblyai', 'echonova', 'munsit', 'openai', 'elevenlabs', 'gemini'], 'kinds' => ['engine', 'judge']],
            'checks' => ['flag' => 'md_check', 'feature' => 'call_translate', 'engines' => ['anthropic'], 'kinds' => ['model']],
            'sentences' => ['flag' => 'md_check', 'feature' => 'call_translate', 'engines' => ['anthropic'], 'kinds' => ['model']],
            'web' => ['flag' => 'md_check', 'feature' => 'call_translate', 'engines' => ['anthropic'], 'kinds' => ['model']],
            'agreed' => ['flag' => 'md_agreed', 'feature' => 'call_translate', 'engines' => ['anthropic'], 'kinds' => ['model']],
            'translate' => ['flag' => 'gt_captions', 'feature' => 'call_translate', 'engines' => ['anthropic'], 'kinds' => ['model']],
            // Every finished line and not only a doubtful one, by the model that MX-59 names. In a ticket only while it names one, and
            // only for the people of its own switch, which is off for everybody by itself.
            'every_line' => ['flag' => 'md_every_line', 'feature' => 'call_translate', 'engines' => ['openai', 'anthropic'], 'kinds' => ['model']],
        ],
        // No customer's sound or words go to these yet: an answer about keeping, training or deleting is missing, a switch in
        // our account is not set, or the account has no room for customers (Groq). Take one out only when all of that is done.
        'engines_not_allowed' => ['munsit', 'echonova', 'openai', 'assemblyai', 'gemini', 'elevenlabs', 'groq'],
    ],

    // The live streams of a translated call (App\Services\Madad\FirstEar). One start of a call is two streams, one for
    // each side.
    'MA-06a' => [
        // Everybody together: 200 streams, a fifth of what Soniox opens in a minute for our account, so that each of the calls
        // below may connect again as often as its device may. The rest is for the captions of the launch.
        'starts_per_minute' => ['device' => 4, 'user' => 6, 'workspace' => 20, 'site' => 100],
        // Open at the same time, for everybody together: 24 calls. Under half of what Soniox gives our account (100, `limits`
        // in MA-14a), as Live Translate and the captions of a busy minute take theirs from the same 100, uncounted here. It
        // goes up with that number, never alone.
        'open_streams' => 48,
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
            'mai-2.5' => ['name' => 'MAI-Transcribe-2', 'provider' => 'azure_mai'],
            'assemblyai-sync' => ['name' => 'AssemblyAI', 'provider' => 'assemblyai'],
            'scribe-v3' => ['name' => 'Scribe v3', 'provider' => 'elevenlabs'],
            'gpt-transcribe' => ['name' => 'GPT Transcribe', 'provider' => 'openai'],
            'groq-whisper' => ['name' => 'Whisper on Groq', 'provider' => 'groq'],
            'sada' => ['name' => 'Sada', 'provider' => 'echonova'],
            'munsit' => ['name' => 'Munsit', 'provider' => 'munsit'],
            'munsit-en-ar' => ['name' => 'Munsit, Arabic with English', 'provider' => 'munsit'],
            'gemini-3.8-flash' => ['name' => 'Gemini 3.8 Flash', 'provider' => 'gemini'],
            'gpt-6.3-astra' => ['name' => 'GPT-6.3', 'provider' => 'openai'],
            'gpt-6-luna' => ['name' => 'GPT-6 Luna', 'provider' => 'openai'],
            'claude-haiku-5-5' => ['name' => 'Claude Haiku 5.5', 'provider' => 'anthropic'],
            'claude-sonnet-5-6' => ['name' => 'Claude Sonnet 5.6', 'provider' => 'anthropic'],
            'claude-opus-5-5' => ['name' => 'Claude Opus 5.5', 'provider' => 'anthropic'],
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

    // Papers that wait for a yes to their price (App\Services\Madad\OldPapers).
    'MM-03d' => [
        // The newest ones a list shows and one yes can be for. The others follow when these are read.
        'most_papers' => 50,
        // Yes from one app, a minute.
        'a_minute' => 30,
    ],

    // Whether papers are read into facts. Off: no paper is read, counted or paid for, one in the middle waits with what it has,
    // and calls are read as before. What was found in papers already stays. It ships off: 65 of 100 facts of new papers were
    // right on 27 December 2026, and only a clear yes (MADAD_PAPERS=true) turns it on. After changing it on a server, run
    // `php artisan config:cache` and restart the queue workers.
    'MX-20' => [
        'papers' => filter_var(env('MADAD_PAPERS', false), FILTER_VALIDATE_BOOL),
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
            'day_off_is_switched_off' => 'warnings about a day off are switched off',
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

    // How many of the planted problems each check found in made-up talks, with the real AI through the whole relay
    // (App\Services\Madad\CheckSwitches). A check under the share is off for customers and on, with the word "test", for the people
    // of the trial (interface flag madad_trial). Only a new count changes a number here, never a hand on a server.
    'MX-43' => [
        'least_found_percent' => 90,
        'counted_on' => '2026-12-27',
        // By the number of the card: [found, talks] for each kind of problem it warns about. Empty: never counted, so nobody knows
        // that it is good enough. A check that is not here has no number and does not go by one. The relay holds back 3 and 4 by itself
        // too (SHOWS_EXTRA_WORK, SHOWS_DAYS_OFF): with a good number here those two have to go as well.
        'found' => [
            1 => ['another price than agreed' => [25, 32], 'our own yes to a new price' => [10, 32], 'a claim about the deal' => [25, 32]],
            2 => ['changed in the same call' => [25, 32]],
            3 => ['extra work' => [27, 32]],
            4 => [],
            5 => ['a promise that was not kept' => [32, 32]],
            6 => ['our own limit' => [24, 32]],
        ],
        // This server is the owner's own trial: it also gives tickets to a relay that is built with MADAD_ALL_ON, which shows cards
        // that no customer may see. Never on the live server. After changing it, run `php artisan config:cache`.
        'is_trial' => filter_var(env('MADAD_ALL_ON', false), FILTER_VALIDATE_BOOL),
    ],

    // The card, the link and the client's page.
    'MM-13a' => [
    ],

    // What a call may ask a model for (App\Services\Madad\AiSteps). Nothing is switched on here: that is Admin › AI in calls.
    'MM-14b' => [
        // The models of each kind, the second only when the first has no answer that can be used, and the numbers its row
        // begins with. Its money is at least what the made-up hour of `php artisan echoledger:call-costs` takes of it, and never
        // more than one call may cost all together (MA-04d); its questions are 2.9 times those of that hour. Three kinds are not
        // in that hour, so nothing stands behind their numbers yet: short_reply, missed and keep_warm. A kind that is not here
        // cannot be switched on.
        'asks' => [
            // Not Haiku: of 300 hard lines it had the most wrong ones (27 December 2026).
            'translation' => ['models' => ['claude-sonnet-5-6'], 'timeout_ms' => 2000, 'most_asks' => 200, 'most_cents' => 5],
            // A line waits 1.2 seconds for it, whatever stands here. An answer that comes later may still bring its card: until 3.5 s
            // there were 100 of 140 cards, until 5 s 123 (27 December 2026). The relay takes nothing later than 5 s.
            // In 121 made-up calls Sonnet 5.6 found 55 of 56 cards and named no wrong one, Haiku 5.5 found 39 (26 December 2026).
            // MADAD_LOOK_CENTS: see MA-04d.
            'first_look' => ['models' => ['claude-sonnet-5-6'], 'timeout_ms' => 5000, 'most_asks' => 1000, 'most_cents' => filter_var(env('MADAD_LOOK_CENTS'), FILTER_VALIDATE_INT, ['options' => ['default' => 110, 'min_range' => 1, 'max_range' => 1000]])],
            'sentence' => ['models' => ['claude-opus-5-5'], 'timeout_ms' => 1500, 'most_asks' => 75, 'most_cents' => 90],
            'short_reply' => ['models' => ['claude-sonnet-5-6'], 'timeout_ms' => 1500, 'most_asks' => 400, 'most_cents' => 50],
            'answer' => ['models' => ['claude-opus-5-5'], 'timeout_ms' => 6000, 'most_asks' => 10, 'most_cents' => 45],
            // The most Admin allows: a limit really ends a question now, and 20 s would cut names and sentences that came before.
            'before_call' => ['models' => ['claude-opus-5-5'], 'timeout_ms' => 60000, 'most_asks' => 3, 'most_cents' => 30],
            'missed' => ['models' => ['claude-haiku-5-5'], 'timeout_ms' => 1500, 'most_asks' => 20, 'most_cents' => 5],
            // Its limits hold a loop, not a reading: a call that reaches one goes on the night after. What the whole call may cost
            // holds for good (MA-04d).
            'after_call' => ['models' => ['claude-opus-5-5'], 'timeout_ms' => 290000, 'most_asks' => 40, 'most_cents' => 150],
            // One small question for each model whose cache is kept.
            'keep_warm' => ['models' => ['claude-haiku-5-5', 'claude-opus-5-5', 'claude-sonnet-5-6'], 'timeout_ms' => 2000, 'most_asks' => 60, 'most_cents' => 15],
        ],
    ],

    // Who translates each finished line of a call (App\Services\Madad\EveryLine).
    'MX-59' => [
        // `soniox`: the engine that hears, and a model only where our own check finds a doubt. Or the name of a model, which is
        // then asked for every line: `gpt-6-luna` or `claude-sonnet-5-6`. Or both, with a comma: `claude-sonnet-5-6,gpt-6-luna`. Then
        // both get each line at the same moment, and the second one stands in where the first is late, down or not right.
        // A direction may have its own: `gpt-6-luna; ar-en ar-ur ur-ar=claude-sonnet-5-6` is Sonnet for every line from Arabic and from
        // Urdu into Arabic, and Luna for all others. Only who is named for a direction steps in there: with
        // `gpt-6-luna; ar-en ar-ur ur-ar ur-en=claude-sonnet-5-6,gpt-6-luna` Luna does so for Sonnet. A model of a third company also needs a way in the relay
        // (services/assist-relay, hearing/every_line.rs), and then its company in MA-04d.rights.every_line. A person has it only with
        // the switch `md_every_line`: not for customers before the owner says yes and our privacy page names the company.
        'translates' => env('MADAD_TRANSLATES', 'soniox'),
        // Models that nothing else in a call asks. Read on 2026-12-27: it keeps what it got for up to 30 days and does not train
        // on it (https://developers.openai.com/api/docs/guides/your-data).
        'models' => [
            'gpt-6-luna' => ['company' => 'openai', 'keeps' => ['days' => 30], 'deletes' => 'nothing', 'trains' => false, 'privacy_page' => false],
        ],
        // So long a line waits for the model, in the relay and in the app: 3000 at the most. The app counts from the last word, and
        // the engine that hears calls a line finished about 0.9 s after it. Of 1,780 answers of gpt-6-luna nearly all came within
        // 2000, of 1,097 of claude-sonnet-5-6 only 55 of 100, and within 3000 then 94 (27 December 2026).
        // Of the two at once at least one is there within 2500 for nearly every line. What comes later, until 6 s, takes the place of a
        // line with a mark; and the first model takes its line back from the one that stood in for it.
        // The most questions are for each model that is named. And the most US cents of one call, for both together. A line of gpt-6-luna costs 0.005 cents, so three hours of talk (2,250 lines) take 12.
        // One of claude-sonnet-5-6 costs 0.15, and an hour of it takes 110.
        // So the translator has money of its own beside that of the call (MA-04d.ticket_cents), as the owner decided on 28 December
        // 2026: `purse_cents` for a call, and `purse_cents_ar_ur` for one between Arabic and Urdu, where that model has both
        // sides. The relay hears which languages it is. The person's month holds for both (Spending). When it is used up, the second model
        // goes on alone, and the window says so once. After that too a line keeps the translation of the engine that hears.
        'purse_cents' => (int) env('MADAD_TRANSLATES_CENTS', 60),
        'purse_cents_ar_ur' => (int) env('MADAD_TRANSLATES_CENTS_AR_UR', 120),
        'timeout_ms' => (int) env('MADAD_TRANSLATES_MS', 2000), 'most_asks' => 3000,
        // A file with another question for the first model than the relay's own one, to try a text without building anything. Its shape
        // is that of services/madad-translate/data/every_line_question.json (or …_long.json).
        'question' => env('MADAD_TRANSLATES_QUESTION'),
    ],

    // Teach Madad: add, check, try.
    'MM-15' => [
        // The newest calls and files a project's list of sources holds.
        'sources' => 200,
        // Letters of one pasted text, as many as the instructions of a project take.
        'letters' => 100_000,
        // How long the same text sent again is the same source: an answer that was lost, a button pressed twice.
        'same_minutes' => 10,
        // Pasted texts from one app, a minute.
        'a_minute' => 20,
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

    // Try a sentence (App\Services\Madad\TrySentence): tries of one person, on all their devices together.
    'MM-15b' => [
        'an_hour' => 20,
        'a_day' => 100,
    ],

    // "Good answer" and "Correct it" under a tried sentence: answers from one app, a minute.
    'MM-15d' => [
        'a_minute' => 20,
    ],

    // Old calls as a source (App\Services\Madad\OldCalls): read only after a yes to the price.
    'MM-15c' => [
        // The newest calls one yes is for. More are asked about again when these are read.
        'most_calls' => 200,
        // "Which one is you?", for so many recordings at once.
        'questions' => 3,
        // Read, stop and answer together, from one app, a minute.
        'a_minute' => 30,
        // So long a yes waits for one that another device gave at the same moment.
        'wait_seconds' => 10,
    ],

    // Change the file in the call.
    'MM-16' => [
    ],

    // The sentences of the page before a call (App\Services\Madad\Pack\SentenceCheck).
    'MM-21' => [
        // Words a sentence never has, unless its topic is called so: they say yes or promise something for the person, or show
        // that there is a limit. Arabic and Urdu, here and below: needs_native_check (25 Dec 2026).
        'never' => [
            'en' => ['i promise', 'we promise', 'i can promise', 'we can promise', 'guarantee', 'guaranteed', 'i accept', 'we accept', 'can accept', 'we can do', 'i can do', 'we can offer', 'i can offer', 'we can give', 'i can give',
                'we will', 'i will', "we'll", "i'll", 'works for us', 'works for me', 'fine with us', 'fine with me', 'fine by us', 'fine by me', 'happy with', 'for free', 'free of charge', 'discount', 'cheaper', 'lower', 'lowest', 'higher', 'highest',
                'minimum', 'maximum', 'at least', 'at most', 'limit', 'limits', 'below', 'above', 'less than', 'more than', 'up to', 'best price', 'last price', 'final price', 'best offer', 'final offer', 'last offer', 'go down', 'come down', 'go up',
                'budget', 'margin', 'profit', 'cost us', 'costs us', 'afford', 'negotiable', 'flexible', 'my rule', 'our rule', 'rules', 'policy', 'private', 'secret', 'my boss', 'my manager'],
            'ar' => ['أعدك', 'نعدك', 'أعدكم', 'نعدكم', 'أضمن', 'نضمن', 'أقبل', 'نقبل', 'أوافق', 'نوافق', 'موافق', 'موافقون', 'يناسبنا', 'يناسبني', 'سنقدم', 'سندفع', 'سنعطي', 'سوف ندفع', 'سوف نقدم', 'يمكننا أن نقدم', 'يمكننا تقديم', 'نستطيع أن نقدم',
                'مجانا', 'مجاني', 'خصم', 'تخفيض', 'أرخص', 'أقل', 'أدنى', 'أعلى', 'أقصى', 'أكثر من', 'على الأقل', 'على الأكثر', 'حد', 'حدود', 'سقف', 'أفضل سعر', 'آخر سعر', 'السعر النهائي', 'أفضل عرض', 'آخر عرض', 'العرض النهائي',
                'ميزانية', 'ميزانيتنا', 'ميزانيتي', 'هامش', 'ربح', 'أرباح', 'تكلفنا', 'قابل للتفاوض', 'مرونة', 'سياسة', 'سياستنا', 'قاعدة', 'قاعدتنا', 'سري', 'مديري'],
            'ur' => ['وعدہ کرتے ہیں', 'وعدہ کرتا ہوں', 'وعدہ کرتی ہوں', 'گارنٹی', 'ضمانت', 'ہمیں منظور', 'مجھے منظور', 'ہمیں قبول', 'مجھے قبول', 'ہم مان', 'ہم دیں گے', 'ہم کریں گے', 'ہم دے سکتے', 'ہم کر سکتے', 'میں دے سکتا', 'میں کر سکتا',
                'مفت', 'رعایت', 'ڈسکاؤنٹ', 'سستا', 'سستی', 'کم از کم', 'کم سے کم', 'زیادہ سے زیادہ', 'سے کم', 'سے زیادہ', 'سے نیچے', 'سے اوپر', 'حد', 'لمٹ', 'بہترین قیمت', 'آخری قیمت', 'حتمی قیمت', 'بہترین پیشکش', 'آخری پیشکش', 'حتمی پیشکش',
                'بجٹ', 'مارجن', 'منافع', 'گنجائش', 'لچک', 'پالیسی', 'اصول', 'راز', 'خفیہ', 'میرے باس', 'میرے مینیجر'],
        ],
        // Only of what both sides said yes to.
        'of_agreed' => [
            'en' => ['agreed', 'we agree', 'agreement', 'our deal', 'the deal', 'a deal', 'settled', 'confirmed', 'said yes', 'accepted'],
            'ar' => ['اتفقنا', 'اتفاق', 'اتفاقنا', 'متفق', 'متفقون', 'المتفق', 'وافقنا', 'وافقتم'],
            'ur' => ['طے', 'معاہدہ', 'معاہدے', 'متفق', 'مان لیا', 'منظور کیا', 'منظور ہوا'],
        ],
        // Only of a promise.
        'of_promise' => [
            'en' => ['promise', 'promised', 'promises'],
            'ar' => ['وعد', 'وعدت', 'وعدتم', 'وعدنا', 'وعدتنا', 'وعدتمونا'],
            'ur' => ['وعدہ', 'وعدے'],
        ],
        // Who said it. English only: the three languages say the same, and there the person stands in its own word.
        'they' => ['en' => ['you promised', 'you offered', 'you proposed', 'your offer', 'your promise', 'your proposal']],
        'we' => ['en' => ['we promised', 'i promised', 'we offered', 'i offered', 'we proposed', 'i proposed', 'our offer', 'my offer', 'our promise', 'our proposal']],
        // Where the Arabic word for "not" asks "what".
        'asks' => ['ar' => ['ما رأي', 'ما رأيك', 'ما رأيكم', 'ما ردك', 'ما ردكم', 'ما قولك', 'ما قولكم', 'ما موقفك', 'ما موقفكم', 'ما هو', 'ما هي', 'ما موعد', 'ما إذا']],
        // Words that do not say what a rule without a number is about.
        'small' => [
            'en' => ['about', 'above', 'after', 'again', 'agree', 'agreed', 'already', 'also', 'always', 'and', 'another', 'anything', 'before', 'being', 'below', 'both', 'call', 'come', 'could', 'does', 'done', 'dont', 'from', 'give', 'have', 'here',
                'into', 'just', 'know', 'like', 'made', 'make', 'more', 'much', 'must', 'never', 'offer', 'only', 'other', 'over', 'please', 'right', 'shall', 'should', 'some', 'still', 'take', 'tell', 'than', 'that', 'their', 'them', 'then', 'there',
                'they', 'this', 'under', 'until', 'want', 'were', 'what', 'when', 'where', 'which', 'will', 'with', 'without', 'would', 'your'],
            'ar' => ['هذا', 'هذه', 'ذلك', 'التي', 'الذي', 'على', 'إلى', 'عندما', 'قبل', 'بعد', 'كان', 'يكون', 'أبدا', 'دائما', 'فقط', 'لكن', 'أيضا', 'هناك', 'يمكن', 'يجب', 'أكثر', 'أقل'],
            'ur' => ['نہیں', 'کبھی', 'ہمیشہ', 'صرف', 'لیکن', 'پہلے', 'بعد', 'بارے', 'ساتھ', 'کرنا', 'ہونا', 'چاہیے', 'سکتے', 'سکتا', 'گے', 'گی', 'ہوگا', 'ہوگی', 'یہاں', 'وہاں'],
        ],
    ],

    // What our privacy page says about the sound of a checked call (App\Support\CallSoundOnSite).
    'MX-74' => [
        // When true, the page says it in the part about checked calls too: since 28 December 2026 AssemblyAI may not train with
        // new sound from us. Never of the past, and nothing about what it keeps.
        'assemblyai_learning_off' => false,
    ],

];
