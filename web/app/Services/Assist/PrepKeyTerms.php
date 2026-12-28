<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Models\AssistPrep;
use App\Models\AssistPrepItem;
use App\Models\AssistSession;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Services\SettingsRepository;
use App\Services\Workspaces\ChangeSwitch;
use App\Stt\Drivers\AssemblyAiDriver;
use App\Stt\KeytermPolicy;
use App\Stt\LanguageChoice;
use App\Stt\SttManager;
use Illuminate\Support\Facades\Cache;

/**
 * The words a call's speech engine should hear right (V23-32): names, company names and tool words are the ones most
 * often misheard with Pakistani and Indian accents. From a prep, its names (the company, the interviewer or client,
 * how Me introduces themself) and the terms its files and the preparation use (React, Laravel, Node.js, AWS, Karachi),
 * merged with the project's and the server's own key terms: at most [MAX] terms, each at most 50 characters and 5 words.
 * Never a sentence or any other words of the person's files: only single names and terms go to the speech provider.
 * From the files (and the preparation built from them) only tool words and words alone on a line or in a list (a
 * skills list, "Karachi, Pakistan"): any other name there, of one word or several (a referee or a colleague on a CV,
 * "I worked with Bilal"), goes only when the person typed it in the prep too. In the files no word with a digit (a
 * password, a key, a postcode) but a short tool form (S3, EC2, Vue3, Java17), and no word over 20 characters. The
 * names the person typed keep theirs ("10Pearls", "Zong 4G"), unless the server takes every number out of what an engine is
 * sent ("Studio 54" goes as "Studio": KeytermPolicy::toSend()).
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

    public function __construct(private readonly SttManager $stt, private readonly SettingsRepository $settings) {}

    /**
     * The key terms of [$prep] alone: its names first, then the terms its preparation and files use most, at most
     * [MAX].
     *
     * @return list<string>
     */
    public function forPrep(AssistPrep $prep): array
    {
        $scan = $this->scan($prep);

        return self::cap([...$scan['names'], ...$scan['terms']], $prep->workspace_id);
    }

    /**
     * The key terms of a call: the prep's names, then the project's and the server's own (people chose those), then the
     * terms the prep's files use, de-duplicated (case aside) and cut at [MAX]. The project is [$client], else the
     * prep's own. [$scan] is the prep's scan when the caller has it already (one per request).
     *
     * @param  array{names: list<string>, terms: list<string>}|null  $scan
     * @param  int|null  $workspaceId  the call's workspace, for a call without a prep and a project
     * @return list<string>
     */
    public function merged(?AssistPrep $prep, ?Client $client, ?array $scan = null, ?int $workspaceId = null): array
    {
        // The prep's own project, when it uses it; only one of the person's own in its workspace.
        $client ??= $prep?->client_id !== null && $prep->use_project !== false
            ? Client::query()->withoutGlobalScopes()->where('workspace_id', $prep->workspace_id)->where('user_id', $prep->user_id)->find($prep->client_id) : null;
        $scan ??= $prep !== null ? $this->scan($prep) : ['names' => [], 'terms' => []];

        $workspaceId ??= $client->workspace_id ?? $prep?->workspace_id;

        return self::cap([...$scan['names'], ...$this->stt->keytermsFor($client, workspaceId: $workspaceId), ...$scan['terms']], $workspaceId);
    }

    /**
     * [$prep]'s names and terms (names(), terms()), kept per version of the prep and of its items: reading its files
     * again is the costly part, and a start, its captions and each token refresh ask for them.
     *
     * @return array{names: list<string>, terms: list<string>}
     */
    public function scan(AssistPrep $prep): array
    {
        /** @var array{names: list<string>, terms: list<string>} */
        return Cache::remember(self::scanKey($prep), self::SCAN_TTL_SECONDS, fn (): array => ['names' => $this->names($prep), 'terms' => $this->terms($prep)]);
    }

    /** Forgets [$prep]'s kept scan (AssistRecords::erasePrep, before its fields and items go). */
    public static function forget(AssistPrep $prep): void
    {
        Cache::forget(self::scanKey($prep));
    }

    /** The cache key of [$prep]'s scan: the prep's last change, and its items' count and last change. */
    public static function scanKey(AssistPrep $prep): string
    {
        $items = AssistPrepItem::query()->withoutGlobalScopes()->where('assist_prep_id', $prep->id)->toBase()
            ->selectRaw('COUNT(*) AS n, MAX(updated_at) AS at')->first();

        return implode(':', ['assist_prep_keyterms', 'v3', $prep->id, (string) $prep->updated_at?->getTimestamp(), (int) ($items->n ?? 0), (string) ($items->at ?? '')]);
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
     * key terms, and the UpdateConfiguration messages that give an open AssemblyAI captions stream the prep's terms and
     * the assistant's turn silence (`update`) and take them back when the session ends (`restore`). Null for Practice
     * and a session without a recording: those captions are the session's own `stt`. Since 1.10.6 the messages come
     * whatever engine the recording's stored language picks: each device's stream follows the language it streams in
     * now (the chip), so a stream moved to an AssemblyAI language mid-call takes them, and its restore, too; the apps
     * send them only to streams that run on AssemblyAI. Their turn silence is for the model of the recording's language
     * (else the console's default); since 1.10.8 `turn_silence` gives each streaming model its own pair (`update`,
     * `restore`), which a stream takes by the `speech_model` in its grant's address. [$scan] is the prep's scan when the
     * caller has it already.
     *
     * @param  array{names: list<string>, terms: list<string>}|null  $scan
     * @return array{keyterms: list<string>, assemblyai: array{update: array<string, mixed>, restore: array<string, mixed>, turn_silence: array<string, array{update: int, restore: int}>}}|null
     */
    public function captions(AssistSession $session, ?array $scan = null): ?array
    {
        if ($session->practice || $session->capture_session_id === null) {
            return null;
        }
        $recording = CaptureSession::query()->withoutGlobalScopes()->where('user_id', $session->user_id)->find($session->capture_session_id);
        $client = $recording?->client_id !== null ? Client::query()->withoutGlobalScopes()->where('user_id', $session->user_id)->find($recording->client_id) : null;
        $keyterms = $this->merged(self::prepOf($session), $client, $scan, $session->workspace_id);
        $language = LanguageChoice::normalize($recording?->language) ?? LanguageChoice::normalize($this->settings->get('default_language'));
        $driver = app(AssemblyAiDriver::class);
        $model = $driver->streamingModelFor($language);
        $caps = $driver->capabilities();

        // Since 1.10.8: each streaming model's own pair, so a stream on either gets back exactly what its grant had.
        $silences = [];
        foreach ([AssemblyAiDriver::STREAMING_MODEL, AssemblyAiDriver::FAST_ENGLISH_MODEL] as $each) {
            $silences[$each] = ['update' => (int) $driver->turnSettings($each, true)['min_turn_silence'], 'restore' => (int) $driver->turnSettings($each)['min_turn_silence']];
        }

        return ['keyterms' => $keyterms, 'assemblyai' => [
            'update' => ['type' => 'UpdateConfiguration', 'keyterms_prompt' => KeytermPolicy::forProvider($keyterms, $caps, true),
                'min_turn_silence' => $silences[$model]['update'] ?? (int) $driver->turnSettings($model, true)['min_turn_silence']],
            'restore' => ['type' => 'UpdateConfiguration', 'keyterms_prompt' => KeytermPolicy::forProvider($this->stt->keytermsFor($client, workspaceId: $session->workspace_id), $caps, true),
                'min_turn_silence' => $silences[$model]['restore'] ?? (int) $driver->turnSettings($model)['min_turn_silence']],
            'turn_silence' => $silences,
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
                // Typed on purpose: a digit or a long word stays ("10Pearls", "Channel 4"), if cap() lets it.
                if (self::isTerm($name, typed: true)) {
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
     * a line or in a list (Laravel, Karachi). Words that start a sentence, and common words, are left out. Other names
     * in the files, of one word or a few (Bilal, Sara Khan), only when the person typed them in the prep too: a referee
     * or a colleague on a CV stays out.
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

        // A file's tool words and the words alone on a line or in a list go; any other name there (one word or several,
        // perhaps a person) only when the person typed it in the prep, or it goes some other way above.
        $found = [];
        $allowed = [];
        foreach ($texts as [$text, $own]) {
            foreach (self::found(is_string($text) ? $text : '') as [$term, $kind]) {
                $key = mb_strtolower($term);
                $found[] = [$key, $term];
                if ($own || $kind === 'tool' || $kind === 'alone' || preg_match('/(?<!\p{L})'.preg_quote($key, '/').'(?!\p{L})/u', $typed) === 1) {
                    $allowed[$key] = true;
                }
            }
        }
        $counts = [];
        foreach ($found as [$key, $term]) {
            if (isset($allowed[$key])) {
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
        return array_column(self::found($text), 0);
    }

    /**
     * The name and term candidates of one text, in order, each with how it stood: `tool` (a tool word), `alone` (a word
     * alone on its line or an item of a list), `word` (a single name inside a sentence) or `run` (a few words together).
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function found(string $text): array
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
     * @param  list<array{0: string, 1: string}>  $out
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
                self::flush($run, $out, $fromStart, $alone);
            } elseif ($tool) {
                // A tool word stands alone; proper words may run together into one name (at most 3).
                self::flush($run, $out, $fromStart, $alone);
                $out[] = [$word, 'tool'];
            } else {
                if ($run === []) {
                    $fromStart = $i === 0;
                }
                $run[] = $word;
                if (count($run) === 3 || $comma) {
                    self::flush($run, $out, $fromStart, $alone);
                }
            }
        }
        self::flush($run, $out, $fromStart, $alone);
    }

    /**
     * Whether [$word] of a file may be (part of) a name or a term: at most [WORD_CHARS] characters, and a digit only in
     * a short tool form of at most 2 digits (S3, EC2, ES6, Vue3, Web3, HTML5, Java17, Win10), never in a password, a
     * key, a postcode or a handle (Passw0rd, SW1A, Ali786).
     */
    private static function wordFits(string $word): bool
    {
        if (mb_strlen($word) > self::WORD_CHARS) {
            return false;
        }

        return preg_match('/\d/u', $word) !== 1 || (mb_strlen($word) <= 6 && preg_match('/^\p{L}+\d{1,2}$/u', $word) === 1);
    }

    /** Whether [$word] is a common word, not a name or a term (case aside). */
    private static function common(string $word): bool
    {
        static $common = null;
        $common ??= array_flip(self::COMMON);

        return isset($common[mb_strtolower($word)]);
    }

    /**
     * The proper words gathered in [$run] as one name, when it is one; a single word that started its sentence is not,
     * unless it is [$alone] on its line or in a list. [$run] starts again.
     *
     * @param  list<string>  $run
     * @param  list<array{0: string, 1: string}>  $out
     */
    private static function flush(array &$run, array &$out, bool $fromStart, bool $alone): void
    {
        $single = count($run) === 1;
        if ($run !== [] && ! ($fromStart && $single && ! $alone) && self::isTerm($term = implode(' ', $run))) {
            $out[] = [$term, match (true) {
                ! $single => 'run',
                $alone => 'alone',
                default => 'word',
            }];
        }
        $run = [];
    }

    /**
     * A single name or term the speech engine can take: 2 to 50 characters, at most 5 words, no sentence, address or
     * link. The words of a file's also fit wordFits(); a name the person [$typed] keeps its digits and long words.
     */
    private static function isTerm(string $term, bool $typed = false): bool
    {
        $term = trim($term);
        $words = preg_split('/\s+/u', $term) ?: [];

        return mb_strlen($term) >= 2 && mb_strlen($term) <= KeytermPolicy::MAX_CHARS && count($words) <= KeytermPolicy::MAX_WORDS
            && ($typed || array_filter($words, fn (string $w): bool => ! self::wordFits(self::edges($w))) === [])
            && preg_match('/[.!?]\s|[.!?]$|https?:|@|\d{4,}/u', $term) !== 1
            && ! self::common($term)
            && preg_match('/\p{L}/u', $term) === 1;
    }

    /**
     * The first [MAX] of [$terms] as they are sent (KeytermPolicy::toSend()) and de-duplicated (case aside), each within the
     * key term limits. The prep's own are checked as they are found (isTerm()); the project's and the server's are people's
     * own choice.
     *
     * @param  list<string>  $terms
     * @return list<string>
     */
    private static function cap(array $terms, ?int $workspaceId): array
    {
        $fits = array_filter(KeytermPolicy::toSend($terms, ChangeSwitch::on(ChangeSwitch::RIYALS, $workspaceId)), fn (string $t): bool => mb_strlen($t) <= KeytermPolicy::MAX_CHARS
            && count(explode(' ', $t)) <= KeytermPolicy::MAX_WORDS);

        return array_slice(array_values($fits), 0, self::MAX);
    }
}
