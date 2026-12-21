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
use Illuminate\Support\Facades\Cache;

/**
 * The words a call's speech engine should hear right (V23-32): names, company names and tool words are the ones most
 * often misheard with Pakistani and Indian accents. From a prep, its names (the company, the interviewer or client,
 * how Me introduces themself) and the terms its files and the preparation use (React, Laravel, Node.js, AWS, Karachi),
 * merged with the project's and the server's own key terms: at most [MAX] terms, each at most 50 characters and 5 words.
 * Never a sentence or any other words of the person's files: only single names and terms go to the speech provider.
 * From the files (and the preparation built from them) only tool words and single names of places and products: a
 * person's name there (a referee or a colleague on a CV) goes only when the person typed it in the prep too. No word
 * with a digit (a password, a key, a postcode) but a short tool form (S3, EC2, Vue3), and no word over 20 characters.
 */
final class PrepKeyTerms
{
    /** AssemblyAI streaming takes at most 100 key terms a session (more is an error); every engine gets at most this. */
    public const MAX = 100;

    /** Text read from a prep's items, at most: the start of each file is where names and tools usually stand. */
    private const ITEM_CHARS = 20_000;

    /** A word longer than this is no name or term (a key, a hash, a run of letters). */
    private const WORD_CHARS = 20;

    /** The scan of a prep is kept this long, per version of the prep and its items (Cache): a call's refreshes reuse it. */
    private const SCAN_TTL_SECONDS = 3_600;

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
        'am', 'pm', 'eg', 'ie', 'vs', 'api', 'apis', 'however', 'also', 'achievements', 'certifications', 'certificates',
        'projects', 'references', 'objective', 'contact', 'awards', 'languages', 'interests', 'hobbies', 'qualifications',
        'employment', 'overview', 'highlights', 'courses', 'training', 'tools', 'technologies', 'name', 'email', 'phone',
        'address', 'location', 'date', 'notes',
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
        $scan = $this->scan($prep);

        return self::cap([...$scan['names'], ...$scan['terms']]);
    }

    /**
     * The key terms of a call: the prep's names, then the project's and the server's own (people chose those), then the
     * terms the prep's files use, de-duplicated (case aside) and cut at [MAX]. The project is [$client], else the
     * prep's own. [$scan] is the prep's scan when the caller has it already (one per request).
     *
     * @param  array{names: list<string>, terms: list<string>}|null  $scan
     * @return list<string>
     */
    public function merged(?AssistPrep $prep, ?Client $client, ?array $scan = null): array
    {
        // The prep's own project, when it uses it; only one of the person's own in its workspace.
        $client ??= $prep?->client_id !== null && $prep->use_project !== false
            ? Client::query()->withoutGlobalScopes()->where('workspace_id', $prep->workspace_id)->where('user_id', $prep->user_id)->find($prep->client_id) : null;
        $scan ??= $prep !== null ? $this->scan($prep) : ['names' => [], 'terms' => []];

        return self::cap([...$scan['names'], ...$this->stt->keytermsFor($client), ...$scan['terms']]);
    }

    /**
     * [$prep]'s names and terms (names(), terms()), kept per version of the prep and of its items: reading its files
     * again is the costly part, and a start, its captions and each token refresh ask for them.
     *
     * @return array{names: list<string>, terms: list<string>}
     */
    public function scan(AssistPrep $prep): array
    {
        $items = AssistPrepItem::query()->withoutGlobalScopes()->where('assist_prep_id', $prep->id)->toBase()
            ->selectRaw('COUNT(*) AS n, MAX(updated_at) AS at')->first();
        $key = implode(':', ['assist_prep_keyterms', 'v2', $prep->id, (string) $prep->updated_at?->getTimestamp(), (int) ($items->n ?? 0), (string) ($items->at ?? '')]);

        /** @var array{names: list<string>, terms: list<string>} */
        return Cache::remember($key, self::SCAN_TTL_SECONDS, fn (): array => ['names' => $this->names($prep), 'terms' => $this->terms($prep)]);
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
     * own `stt`. The engine is the one the recording's language picks (else the console's default); the device's own
     * stream follows its language, so the apps send the messages only to streams that run on AssemblyAI. [$scan] is the
     * prep's scan when the caller has it already.
     *
     * @param  array{names: list<string>, terms: list<string>}|null  $scan
     * @return array{keyterms: list<string>, assemblyai: array{update: array<string, mixed>, restore: array<string, mixed>}|null}|null
     */
    public function captions(AssistSession $session, ?array $scan = null): ?array
    {
        if ($session->practice || $session->capture_session_id === null) {
            return null;
        }
        $recording = CaptureSession::query()->withoutGlobalScopes()->where('user_id', $session->user_id)->find($session->capture_session_id);
        $client = $recording?->client_id !== null ? Client::query()->withoutGlobalScopes()->where('user_id', $session->user_id)->find($recording->client_id) : null;
        $keyterms = $this->merged(self::prepOf($session), $client, $scan);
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
     * and how Me introduces themself. Only the people are split: "Sara Khan and Ali Raza" gives both, while a company
     * stays whole ("Procter & Gamble", "AT&T", "Marks and Spencer").
     *
     * @return list<string>
     */
    private function names(AssistPrep $prep): array
    {
        $result = (array) ($prep->prep_result ?? []);
        $out = [];
        $fields = [[$prep->company, false], [$result['company'] ?? null, false], [$prep->counterpart, true], [$result['counterpart'] ?? null, true], [$prep->my_name, false]];
        foreach ($fields as [$field, $people]) {
            $field = is_string($field) ? $field : '';
            foreach ($people ? (preg_split('/\s*(?:,|;|\/|&|\band\b|\bor\b|\+)\s*/u', $field) ?: []) : [$field] as $name) {
                $name = self::edges($name);
                if (self::isTerm($name)) {
                    $out[] = $name;
                }
            }
        }

        return $out;
    }

    /** What the person typed in the prep's own fields: their names are theirs to give (lower case, for a lookup). */
    private static function typed(AssistPrep $prep): string
    {
        $result = (array) ($prep->prep_result ?? []);
        $fields = [$prep->company, $prep->counterpart, $prep->my_name, $prep->goals, $prep->done, $prep->not_done, $prep->to_discuss,
            $prep->instructions, $result['company'] ?? null, $result['counterpart'] ?? null];

        return mb_strtolower(implode("\n", array_filter($fields, 'is_string')));
    }

    /** [$text] without spaces, dots, dashes, brackets and quotes at its two ends (whole characters, never bytes). */
    private static function edges(string $text): string
    {
        return (string) preg_replace("/^[\s.\-–()'’]+|[\s.\-–()'’]+$/u", '', $text);
    }

    /**
     * The terms the prep's typed fields, its preparation and its files use, most used first: tool and product words
     * (Node.js, C#, .NET, JavaScript, iOS), short capitals (AWS, SQL) and capitalised words inside a sentence, alone on
     * a line or in a list (Laravel, Karachi). Words that start a sentence, and common words, are left out. Names of a
     * few words together (Sara Khan) come from the files only when the person typed them in the prep too, and their
     * words never go alone: a referee or a colleague on a CV stays out.
     *
     * @return list<string>
     */
    private function terms(AssistPrep $prep): array
    {
        $typed = self::typed($prep);
        $texts = [[$prep->goals, true], [$prep->done, true], [$prep->not_done, true], [$prep->to_discuss, true], [$prep->instructions, true]];
        // The preparation's own names are names() (a company stays whole there); the rest is read like the files.
        $result = array_diff_key((array) ($prep->prep_result ?? []), ['company' => true, 'counterpart' => true]);
        array_walk_recursive($result, function (mixed $value) use (&$texts): void {
            $texts[] = [$value, false];
        });
        AssistPrepItem::query()->withoutGlobalScopes()->where('assist_prep_id', $prep->id)->where('status', 'ready')->orderBy('position')
            ->get(['text', 'digest'])->each(function (AssistPrepItem $item) use (&$texts): void {
                $texts[] = [mb_substr((string) ($item->digest ?: $item->text), 0, self::ITEM_CHARS), false];
            });

        $counts = [];
        $withheld = [];
        foreach ($texts as [$text, $own]) {
            foreach (self::candidates(is_string($text) ? $text : '') as $term) {
                $key = mb_strtolower($term);
                // Several words together from a file may be a person: only when the person typed them as well.
                if (! $own && str_contains($term, ' ') && preg_match('/(?<!\p{L})'.preg_quote($key, '/').'(?!\p{L})/u', $typed) !== 1) {
                    foreach (explode(' ', $key) as $word) {
                        $withheld[$word] = true;
                    }

                    continue;
                }
                $counts[$key] ??= ['term' => $term, 'count' => 0, 'order' => count($counts)];
                $counts[$key]['count']++;
            }
        }
        // A word of a name left out never goes alone ("Sara" of "Sara Khan"), unless typed.
        $counts = array_filter($counts, fn (array $c, string $key): bool => ! isset($withheld[$key])
            || preg_match('/(?<!\p{L})'.preg_quote($key, '/').'(?!\p{L})/u', $typed) === 1, ARRAY_FILTER_USE_BOTH);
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
        // Sentences and lines, then their words: a capitalised word that starts a sentence is no name by itself ("Tell",
        // "The"), but it is the start of one that runs on ("Sara Khan joined", "Ayesha Malik."). A word alone on its
        // line, or an item of a list ("Skills: Laravel, React"), is one.
        foreach (preg_split('/(?<=[.!?])\s+|\n+|[•·|;:()\[\]"“”]+/u', $text) ?: [] as $sentence) {
            $sentence = trim($sentence);
            // A list: two or more items of at most 3 words, each starting with a capital or a tool word ("Laravel,
            // React, and Docker"); "Meanwhile, the team grew" is a sentence.
            $items = array_map(fn (string $item): string => (string) preg_replace('/^(?:and|or|&)\s+/iu', '', $item), preg_split('/\s*,\s*/u', rtrim($sentence, '.')) ?: []);
            $list = count($items) >= 2 && array_filter($items, fn (string $item): bool => $item === '' || preg_match('/^\p{Ll}/u', $item) === 1
                && preg_match('/^[a-z]+[A-Z.]/u', $item) !== 1 || count(preg_split('/\s+/u', $item) ?: []) > 3) === [];
            foreach ($list ? $items : [$sentence] as $part) {
                self::partCandidates($part, $list, $out);
            }
        }

        return $out;
    }

    /**
     * The candidates of one sentence or list item [$part] into [$out]. [$item]: an item of a list, whose words are a
     * name or a term wherever they stand.
     *
     * @param  list<string>  $out
     */
    private static function partCandidates(string $part, bool $item, array &$out): void
    {
        $words = preg_split('/\s+/u', $part) ?: [];
        $alone = $item || count($words) === 1;
        $run = [];
        $fromStart = false;
        foreach ($words as $i => $raw) {
            // A comma ends a name: "Karachi, Pakistan" is two.
            $comma = str_ends_with($raw, ',');
            $word = (string) preg_replace("/['’]s$/u", '', (string) preg_replace("/^['’\-–]+|[.,!?'’\-–]+$/u", '', $raw));
            $tool = preg_match('/^(?:[A-Za-z][A-Za-z0-9]*(?:\.(?:js|ts|io|NET|net))|\.NET|C#|C\+\+|F#|[A-Z][a-z]*[A-Z][A-Za-z0-9]*|[a-z]+[A-Z][A-Za-z0-9]*|[A-Z][A-Z0-9]{1,5}s?)$/u', $word) === 1;
            $proper = preg_match('/^\p{Lu}[\p{Ll}\p{Lu}0-9]+$/u', $word) === 1;
            if ($word === '' || ! self::wordFits($word) || ! ($tool || $proper) || self::common($word)) {
                self::flush($run, $out, $fromStart && ! $alone);
            } elseif ($tool) {
                // A tool word stands alone; proper words may run together into one name (at most 3).
                self::flush($run, $out, $fromStart && ! $alone);
                $out[] = $word;
            } else {
                if ($run === []) {
                    $fromStart = $i === 0;
                }
                $run[] = $word;
                if (count($run) === 3 || $comma) {
                    self::flush($run, $out, $fromStart && ! $alone);
                }
            }
        }
        self::flush($run, $out, $fromStart && ! $alone);
    }

    /**
     * Whether [$word] may be (part of) a name or a term: at most [WORD_CHARS] characters, and a digit only in a short
     * tool form (S3, EC2, ES6, Vue3, Web3, HTML5), never in a password, a key or a postcode (Passw0rd, SW1A).
     */
    private static function wordFits(string $word): bool
    {
        if (mb_strlen($word) > self::WORD_CHARS) {
            return false;
        }

        return preg_match('/\d/u', $word) !== 1 || (mb_strlen($word) <= 6 && preg_match('/^\p{L}+\d+$/u', $word) === 1);
    }

    /** Whether [$word] is a common word, not a name or a term (case aside). */
    private static function common(string $word): bool
    {
        static $common = null;
        $common ??= array_flip(self::COMMON);

        return isset($common[mb_strtolower($word)]);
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

    /** A single name or term the speech engine can take: 2 to 50 characters, at most 5 words that fit, no sentence. */
    private static function isTerm(string $term): bool
    {
        $term = trim($term);
        $words = preg_split('/\s+/u', $term) ?: [];

        return mb_strlen($term) >= 2 && mb_strlen($term) <= KeytermPolicy::MAX_CHARS && count($words) <= KeytermPolicy::MAX_WORDS
            && array_filter($words, fn (string $w): bool => ! self::wordFits(self::edges($w))) === []
            && preg_match('/[.!?]\s|[.!?]$|https?:|@|\d{4,}/u', $term) !== 1
            && ! self::common($term)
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
