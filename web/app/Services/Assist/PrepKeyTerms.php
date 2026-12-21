<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Enums\SttProviderKey;
use App\Models\AssistPrep;
use App\Models\AssistPrepItem;
use App\Models\AssistSession;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Services\SettingsRepository;
use App\Stt\Drivers\AssemblyAiDriver;
use App\Stt\KeytermPolicy;
use App\Stt\LanguageChoice;
use App\Stt\LanguageRouter;
use App\Stt\SttManager;

/**
 * The words a call's speech engine should hear right (V23-32): names, company names and tool words are the ones most
 * often misheard with Pakistani and Indian accents. From a prep, its names (the company, the interviewer or client,
 * how Me introduces themself) and the terms its files and the preparation use (React, Laravel, Node.js, AWS, Karachi),
 * merged with the project's and the server's own key terms: at most [MAX] terms, each at most 50 characters and 5 words.
 * Never a sentence or any other words of the person's files: only single names and terms go to the speech provider.
 */
final class PrepKeyTerms
{
    /** AssemblyAI streaming takes at most 100 key terms a session (more is an error); every engine gets at most this. */
    public const MAX = 100;

    /** Text read from a prep's items, at most: the start of each file is where names and tools usually stand. */
    private const ITEM_CHARS = 20_000;

    /**
     * Capitalised words that are not names or terms: sentence words, days, months and titles. Compared in lower case.
     */
    private const COMMON = [
        'i', "i'm", "i've", "i'd", "i'll", 'a', 'an', 'the', 'this', 'that', 'these', 'those', 'my', 'our', 'your', 'we',
        'you', 'he', 'she', 'they', 'it', 'in', 'on', 'at', 'for', 'to', 'of', 'and', 'or', 'but', 'with', 'from', 'by',
        'as', 'if', 'so', 'is', 'are', 'was', 'were', 'be', 'have', 'has', 'had', 'do', 'did', 'not', 'no', 'yes', 'ok',
        'what', 'why', 'how', 'when', 'where', 'who', 'which', 'can', 'could', 'will', 'would', 'should', 'may', 'also',
        'then', 'there', 'here', 'about', 'after', 'before', 'during', 'all', 'some', 'any', 'each', 'more', 'most',
        'other', 'new', 'one', 'two', 'three', 'first', 'last', 'next', 'team', 'role', 'job', 'work', 'project', 'client',
        'company', 'experience', 'skills', 'education', 'summary', 'profile', 'responsibilities', 'requirements', 'about me',
        'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday', 'january', 'february', 'march',
        'april', 'june', 'july', 'august', 'september', 'october', 'november', 'december', 'today', 'tomorrow',
        'mr', 'mrs', 'ms', 'dr', 'sir', 'madam', 'dear', 'hi', 'hello', 'thanks', 'thank', 'regards', 'please',
        'senior', 'junior', 'lead', 'manager', 'developer', 'engineer', 'intern', 'cv', 'resume', 'tbd', 'n/a', 'etc',
        'am', 'pm', 'eg', 'ie', 'vs', 'api', 'apis',
    ];

    public function __construct(private readonly SttManager $stt, private readonly LanguageRouter $router, private readonly SettingsRepository $settings) {}

    /**
     * The key terms of [$prep] alone: its names first, then the terms its preparation and files use most, at most
     * [MAX].
     *
     * @return list<string>
     */
    public function forPrep(AssistPrep $prep): array
    {
        return self::cap([...$this->names($prep), ...$this->terms($prep)]);
    }

    /**
     * The key terms of a call: the prep's names, then the project's and the server's own (people chose those), then the
     * terms the prep's files use, de-duplicated (case aside) and cut at [MAX]. The project is [$client], else the
     * prep's own.
     *
     * @return list<string>
     */
    public function merged(?AssistPrep $prep, ?Client $client): array
    {
        // The prep's own project, when it uses it; only one of the person's own in its workspace.
        $client ??= $prep?->client_id !== null && $prep->use_project !== false
            ? Client::query()->withoutGlobalScopes()->where('workspace_id', $prep->workspace_id)->where('user_id', $prep->user_id)->find($prep->client_id) : null;

        return self::cap([
            ...($prep !== null ? $this->names($prep) : []),
            ...$this->stt->keytermsFor($client),
            ...($prep !== null ? $this->terms($prep) : []),
        ]);
    }

    /**
     * The running Call Assistant session (not Practice) of [$userId] beside the recording [$captureSessionId], if any:
     * its captions get the prep's key terms and the assistant's turn silence.
     */
    public static function runningAssist(int $userId, ?string $captureSessionId): ?AssistSession
    {
        if ($captureSessionId === null || $captureSessionId === '') {
            return null;
        }

        return AssistSession::query()->withoutGlobalScopes()->where('user_id', $userId)->where('capture_session_id', $captureSessionId)
            ->where('status', 'active')->where('practice', false)->latest('started_at')->first();
    }

    /** [$session]'s prep, if it started from one (whatever workspace is current). */
    public static function prepOf(AssistSession $session): ?AssistPrep
    {
        return $session->assist_prep_id !== null
            ? AssistPrep::query()->withoutGlobalScopes()->where('user_id', $session->user_id)->find($session->assist_prep_id) : null;
    }

    /**
     * The `captions` block of a live Call Assistant session beside a recording (docs/API_ASSIST.md, since 1.9.0-w): its
     * key terms, and when the recording's live captions run on AssemblyAI, the UpdateConfiguration messages that give an
     * open captions stream the prep's terms and the assistant's turn silence (`update`) and take them back when the
     * session ends (`restore`). Null for Practice and a session without a recording: those captions are the session's
     * own `stt`.
     *
     * @return array{keyterms: list<string>, assemblyai: array{update: array<string, mixed>, restore: array<string, mixed>}|null}|null
     */
    public function captions(AssistSession $session): ?array
    {
        if ($session->practice || $session->capture_session_id === null) {
            return null;
        }
        $recording = CaptureSession::query()->withoutGlobalScopes()->where('user_id', $session->user_id)->find($session->capture_session_id);
        $client = $recording?->client_id !== null ? Client::query()->withoutGlobalScopes()->where('user_id', $session->user_id)->find($recording->client_id) : null;
        $keyterms = $this->merged(self::prepOf($session), $client);
        $language = LanguageChoice::normalize($recording?->language) ?? LanguageChoice::normalize($this->settings->get('default_language'));
        if ($this->router->live($language)->provider !== SttProviderKey::AssemblyAi) {
            return ['keyterms' => $keyterms, 'assemblyai' => null];
        }
        $driver = app(AssemblyAiDriver::class);
        $model = $driver->streamingModelFor($language);
        $caps = $driver->capabilities();

        return ['keyterms' => $keyterms, 'assemblyai' => [
            'update' => ['type' => 'UpdateConfiguration', 'keyterms_prompt' => KeytermPolicy::forProvider($keyterms, $caps, true),
                'min_turn_silence' => (int) $driver->turnSettings($model, true)['min_turn_silence']],
            'restore' => ['type' => 'UpdateConfiguration', 'keyterms_prompt' => KeytermPolicy::forProvider($this->stt->keytermsFor($client), $caps, true),
                'min_turn_silence' => (int) $driver->turnSettings($model)['min_turn_silence']],
        ]];
    }

    /**
     * The names a prep gives on purpose: the company and the people (in the prep's own fields and in its preparation),
     * and how Me introduces themself. "Sara Khan and Ali Raza" gives both.
     *
     * @return list<string>
     */
    private function names(AssistPrep $prep): array
    {
        $result = (array) ($prep->prep_result ?? []);
        $out = [];
        foreach ([$prep->company, $result['company'] ?? null, $prep->counterpart, $result['counterpart'] ?? null, $prep->my_name] as $field) {
            foreach (preg_split('/\s*(?:,|;|\/|&|\band\b|\bor\b|\+)\s*/u', is_string($field) ? $field : '') ?: [] as $name) {
                $name = trim($name, " \t\n.-–()");
                if (self::isTerm($name)) {
                    $out[] = $name;
                }
            }
        }

        return $out;
    }

    /**
     * The terms the prep's preparation and its files use, most used first: tool and product words (Node.js, C#, .NET,
     * JavaScript, iOS), short capitals (AWS, SQL) and capitalised words inside a sentence (Laravel, Karachi), alone or
     * a few together (Google Cloud). Words that start a sentence, and common words, are left out.
     *
     * @return list<string>
     */
    private function terms(AssistPrep $prep): array
    {
        $result = (array) ($prep->prep_result ?? []);
        $texts = [];
        array_walk_recursive($result, function (mixed $value) use (&$texts): void {
            if (is_string($value)) {
                $texts[] = $value;
            }
        });
        AssistPrepItem::query()->withoutGlobalScopes()->where('assist_prep_id', $prep->id)->where('status', 'ready')->orderBy('position')
            ->get(['text', 'digest'])->each(function (AssistPrepItem $item) use (&$texts): void {
                $texts[] = mb_substr((string) ($item->digest ?: $item->text), 0, self::ITEM_CHARS);
            });

        $counts = [];
        foreach ($texts as $text) {
            foreach (self::candidates($text) as $term) {
                $key = mb_strtolower($term);
                $counts[$key] ??= ['term' => $term, 'count' => 0, 'order' => count($counts)];
                $counts[$key]['count']++;
            }
        }
        uasort($counts, fn (array $a, array $b): int => [$b['count'], $a['order']] <=> [$a['count'], $b['order']]);

        return array_values(array_map(fn (array $c): string => $c['term'], $counts));
    }

    /**
     * The name and term candidates of one text, in order.
     *
     * @return list<string>
     */
    public static function candidates(string $text): array
    {
        $out = [];
        // Sentences, then their words: a capitalised word that starts a sentence is no name by itself ("Tell", "The"),
        // but it is the start of one that runs on ("Sara Khan joined", "Ayesha Malik.").
        foreach (preg_split('/(?<=[.!?])\s+|\n+|[•·|;:()\[\]"“”]+/u', $text) ?: [] as $sentence) {
            $words = preg_split('/\s+/u', trim($sentence)) ?: [];
            $run = [];
            $fromStart = false;
            foreach ($words as $i => $raw) {
                // A comma ends a name: "Karachi, Pakistan" is two.
                $comma = str_ends_with($raw, ',');
                $word = (string) preg_replace("/['’]s$/u", '', rtrim(ltrim($raw, "'’-–"), ".,!?'’-–"));
                $tool = preg_match('/^(?:[A-Za-z][A-Za-z0-9]*(?:\.(?:js|ts|io|NET|net))|\.NET|C#|C\+\+|F#|[A-Z][a-z]*[A-Z][A-Za-z0-9]*|[a-z]+[A-Z][A-Za-z0-9]*|[A-Z][A-Z0-9]{1,5}s?)$/u', $word) === 1;
                $proper = preg_match('/^\p{Lu}[\p{Ll}\p{Lu}0-9]+$/u', $word) === 1;
                if ($word === '' || ! ($tool || $proper) || in_array(mb_strtolower($word), self::COMMON, true)) {
                    self::flush($run, $out, $fromStart);
                } elseif ($tool) {
                    // A tool word stands alone; proper words may run together into one name (at most 3).
                    self::flush($run, $out, $fromStart);
                    $out[] = $word;
                } else {
                    if ($run === []) {
                        $fromStart = $i === 0;
                    }
                    $run[] = $word;
                    if (count($run) === 3 || $comma) {
                        self::flush($run, $out, $fromStart);
                    }
                }
            }
            self::flush($run, $out, $fromStart);
        }

        return $out;
    }

    /**
     * The proper words gathered in [$run] as one name, when it is one; a single word that started its sentence is not.
     * [$run] starts again.
     *
     * @param  list<string>  $run
     * @param  list<string>  $out
     */
    private static function flush(array &$run, array &$out, bool $fromStart): void
    {
        if ($run !== [] && ! ($fromStart && count($run) === 1) && self::isTerm($term = implode(' ', $run))) {
            $out[] = $term;
        }
        $run = [];
    }

    /** A single name or term the speech engine can take: 2 to 50 characters, at most 5 words, no sentence. */
    private static function isTerm(string $term): bool
    {
        $term = trim($term);
        $words = preg_split('/\s+/u', $term) ?: [];

        return mb_strlen($term) >= 2 && mb_strlen($term) <= KeytermPolicy::MAX_CHARS && count($words) <= KeytermPolicy::MAX_WORDS
            && preg_match('/[.!?]\s|[.!?]$|https?:|@|\d{4,}/u', $term) !== 1
            && ! in_array(mb_strtolower($term), self::COMMON, true)
            && preg_match('/\p{L}/u', $term) === 1;
    }

    /**
     * The first [MAX] of [$terms] once de-duplicated (case aside), each within the key term limits. The prep's own are
     * checked as they are found (isTerm()); the project's and the server's are people's own choice and kept as they are.
     *
     * @param  list<string>  $terms
     * @return list<string>
     */
    private static function cap(array $terms): array
    {
        $fits = array_filter(KeytermPolicy::sanitize($terms), fn (string $t): bool => mb_strlen($t) <= KeytermPolicy::MAX_CHARS
            && count(explode(' ', $t)) <= KeytermPolicy::MAX_WORDS);

        return array_slice(array_values($fits), 0, self::MAX);
    }
}
