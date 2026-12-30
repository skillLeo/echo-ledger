<?php

declare(strict_types=1);

namespace App\Services\Views;

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\MakeTranscriptViewsJob;
use App\Models\CaptureSession;
use App\Models\EngineRun;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\CredentialVault;
use App\Services\Entitlements\Entitlements;
use App\Services\FastPath;
use App\Services\InterfaceFlags;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Doubt;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;
use App\Services\NumberChecks;
use App\Services\SettingsRepository;
use App\Services\ShortNoteCheck;
use App\Services\Titles\AutoTitles;
use App\Services\Usage\AiOff;
use App\Services\Usage\AiPause;
use App\Services\Usage\AiRest;
use App\Services\Usage\AiResting;
use App\Services\Usage\UnusableAnswer;
use App\Services\Usage\UsagePeriod;
use App\Services\Workspaces\PlanLimits;
use App\Stt\HindiLines;
use App\Stt\LanguageChoice;
use App\Stt\ScriptCheck;
use App\Support\FlagScope;
use App\Support\ProviderText;
use App\Support\UnsureMarkers;
use App\Support\UrduText;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * "Show as" (since v1.2): Roman Urdu, اردو and English reading views of a finished transcript, made once with the Claude
 * API on the queue and kept with the transcript (`meta.views`). They are labelled as views everywhere; the transcript
 * itself never changes.
 *
 * Since v1.3 (plan A3): Roman Urdu is how Urdu and mixed calls open by default (console setting per language), so the
 * views are made as soon as the transcript is finished, and again after an edit (an edit makes them stale). Each line
 * is checked ([failures]: markers kept, a transliteration keeps its word count within 25 %, no Hindi letters); the lines
 * that fail are asked once more, and a line that still fails keeps the original words (listed in `kept`). The views'
 * text is searchable, so a search in Roman Urdu or in Urdu letters finds the call.
 */
final class TranscriptViews
{
    /**
     * view => label. Since Madad: `arabic`, an Arabic translation of an English or Urdu call, labelled by its own name as
     * اردو is, and offered only while ARABIC_FLAG is on for the call's owner (available()).
     */
    public const VIEWS = ['roman' => 'Roman Urdu', 'urdu' => 'اردو', 'english' => 'English', 'arabic' => 'العربية'];

    /** The flag the Arabic view goes by (the Gulf plan's Part A): off, English and Urdu calls have today's views. */
    public const ARABIC_FLAG = 'gt_captions';

    /** The languages whose calls get the Arabic view while ARABIC_FLAG is on. */
    public const ARABIC_FROM = ['en', 'ur'];

    /**
     * Letters only Urdu (or Persian) writes, never Arabic: an Arabic view with one of them was written in Urdu letters
     * (ی and ک read differently from ي and ك in Naskh). گ پ چ ژ are left out: Gulf writing uses them for foreign sounds.
     */
    private const URDU_ONLY_LETTERS = '/[\x{0679}\x{0688}\x{0691}\x{06BA}\x{06BE}\x{06C1}\x{06C3}\x{06CC}\x{06D2}\x{06D3}\x{06A9}]/u';

    /** Since U19: an export of several recordings in each one's own view as shown (its default view once made). */
    public const SHOWN = 'shown';

    /** Settings key of the view each language opens in, and its default (Roman Urdu for Urdu, the original otherwise). */
    public const DEFAULT_SETTINGS = ['ur' => 'views.default_ur', 'en' => 'views.default_en', 'ar' => 'views.default_ar'];

    /** "[unclear]", "[unclear: …]" and "[?word]" (a word the engine was unsure of): kept on the same word in every view. */
    private const MARKER = '/\[(?:unclear(?::[^\]]*)?|\?[^\]]+)\]/u';

    /**
     * A transliteration may have this share more words than the original (and always 2): one Urdu word is often two
     * in Roman Urdu ("کیلئے" → "ke liye").
     */
    private const WORD_SLACK = 0.25;

    /**
     * Key facts a view must keep (Gulf plan GT-02): amounts, percents, numbers, how long, times, dates, months and codes,
     * read by the shared key facts reader (App\Services\Madad\KeyFacts) in both languages.
     */
    private const FACT_KINDS = ['amount', 'percent', 'number', 'duration', 'time', 'date', 'month', 'code'];

    /** Second requests that may fail in one run before no more are sent: each may take its whole time limit. */
    private const SECOND_REQUESTS_MAY_FAIL = 2;

    /** The language the key facts reader reads each view in. */
    private const FACTS_LANGUAGE = ['roman' => 'ur-Latn', 'urdu' => 'ur', 'english' => 'en', 'arabic' => 'ar'];

    /** Source characters per request; a chunk whose answer does not fit is split again. */
    public const CHUNK_CHARS = 6000;

    /** Whether this call has already said in the log that its key facts could not be checked. */
    private static bool $notChecked = false;

    /**
     * A "making" state that moved no line for this long is treated as lost: since U19 it reads as `failed` ("Couldn't
     * convert … · Try again") and may be started again. Also how long after a transcript is finished (or edited) a
     * missing view it opens in counts as on its way (`making` with no progress yet), so the apps show "Converting to
     * Roman Urdu…" from the moment the transcript is there, also before the job has started.
     */
    public const STALE_AFTER_MINUTES = 20;

    /** The reason a "making" state that went quiet reads as failed. */
    public const TOOK_TOO_LONG = 'Converting took too long. Try again.';

    /**
     * Since launch (2.3), the views' own limits (Admin › Settings › Recording, beside Show as): what one workspace's
     * views may cost in a month (US$, null for no limit), the longest transcript they are made for (characters of its
     * lines), and how long they wait after an edit before they are made again, so a run of edits makes them once.
     */
    public const MONTHLY_USD_SETTING = 'views.monthly_usd';

    public const MAX_CHARS_SETTING = 'views.max_chars';

    public const EDIT_WAIT_SETTING = 'views.edit_wait_seconds';

    public const DEFAULT_MONTHLY_USD = 15.0;

    public const DEFAULT_MAX_CHARS = 120_000;

    public const DEFAULT_EDIT_WAIT_SECONDS = 120;

    /** The longest wait after an edit the setting takes: well inside STALE_AFTER_MINUTES. */
    public const MAX_EDIT_WAIT_SECONDS = 600;

    /** Said when the workspace's views cost this month's views budget. */
    public const MONTH_USED_UP = 'This month\'s views are used up for this workspace. They start again next month; the transcript is here in its own words.';

    /** Said for a transcript longer than the views take. */
    public const TOO_LONG = 'This transcript is too long for views. Read and search it in its own words.';

    /** US$ per million input / output tokens of the models offered (Anthropic list prices, checked 2026-10-28). */
    private const PRICES = [
        'claude-opus-5-5' => [4.0, 20.0],
        'claude-sonnet-5-5' => [2.0, 10.0],
        'claude-haiku-5-5' => [0.10, 0.50],
    ];

    public function __construct(private readonly TranscriptConverter $converter, private readonly CredentialVault $vault) {}

    /**
     * The views a transcript can have (plan A3): Urdu and mixed calls Roman Urdu, اردو (English words back in English
     * letters) and an English translation; English calls an Urdu translation; Arabic English and Urdu translations;
     * the other languages an English translation. Since Madad, English and Urdu calls an Arabic translation too, last,
     * while ARABIC_FLAG is on for the call's owner.
     *
     * @return list<string>
     */
    public static function available(Transcript $transcript): array
    {
        $language = self::sourceLanguage($transcript);
        $views = self::ofLanguage($language);

        return in_array($language, self::ARABIC_FROM, true) && self::arabicOn($transcript) ? [...$views, 'arabic'] : $views;
    }

    /**
     * The views of a call in [$language] whatever its owner's flags are: all a Library row needs, so a page of rows asks
     * the database nothing about the Arabic view, which no recording opens in.
     *
     * @return list<string>
     */
    private static function ofLanguage(string $language): array
    {
        return match ($language) {
            'ur' => ['roman', 'urdu', 'english'],
            'en' => ['urdu'],
            'ar' => ['english', 'urdu'],
            default => ['english'],
        };
    }

    /** Whether the Arabic view is on for anybody. While it is not, the console's pages are byte for byte as before. */
    public static function arabicForAnyone(): bool
    {
        $rule = app(InterfaceFlags::class)->rules()[self::ARABIC_FLAG] ?? null;

        return $rule !== null && (InterfaceFlags::availabilityOf($rule) !== 'off' || $rule->percent > 0 || ($rule->workspace_ids ?? []) !== [] || ($rule->user_ids ?? []) !== []);
    }

    /**
     * Whether ARABIC_FLAG is on for the owner of [$transcript]'s call. Off, and on for everyone, look nobody up; the
     * admin's lists look the owner up once per transcript as loaded, as entitled() does.
     */
    private static function arabicOn(Transcript $transcript): bool
    {
        $flags = app(InterfaceFlags::class);
        $rule = $flags->rules()[self::ARABIC_FLAG] ?? null;
        if ($rule === null || InterfaceFlags::availabilityOf($rule) === 'everyone') {
            return $rule !== null;
        }
        self::$arabicOn ??= new WeakMap;
        if (! isset(self::$arabicOn[$transcript])) {
            $session = CaptureSession::acrossPeople()->withTrashed()->find($transcript->capture_session_id, ['id', 'workspace_id', 'user_id']);
            self::$arabicOn[$transcript] = $session instanceof CaptureSession
                && $flags->decide(self::ARABIC_FLAG, new FlagScope((int) $session->user_id, $session->workspace_id !== null ? (int) $session->workspace_id : null, false));
        }

        return self::$arabicOn[$transcript];
    }

    /** @var WeakMap<Transcript, bool>|null whether ARABIC_FLAG is on for each loaded transcript's owner (arabicOn) */
    private static ?WeakMap $arabicOn = null;

    /**
     * VIEWS as a list of choices for [$user] in [$workspaceId] (a bulk export's Show as): without the Arabic view while
     * ARABIC_FLAG is off for them, so nobody sees a choice they never get.
     *
     * @return array<string, string>
     */
    public static function choicesFor(?User $user, ?int $workspaceId = null): array
    {
        $on = $user instanceof User && app(InterfaceFlags::class)->active(self::ARABIC_FLAG, $user, $workspaceId);

        return $on ? self::VIEWS : array_diff_key(self::VIEWS, ['arabic' => true]);
    }

    /** The language the views are made from: the transcript's, Urdu for an Auto one in Urdu letters, else English. */
    public static function sourceLanguage(Transcript $transcript): string
    {
        $language = LanguageChoice::normalize($transcript->language);
        if ($language !== null) {
            return $language;
        }

        return ScriptCheck::counts((string) $transcript->text)['arabic'] > 0 ? 'ur' : 'en';
    }

    /**
     * The views of a converted line that fail the checks, given its original [$source]: a missing or empty view, Hindi
     * letters, a marker lost or added, and for a transliteration (Roman Urdu, and اردو of an Urdu call) a word count more
     * than 25 % away from the original or, since v1.5 (Phase 1C), a word whose sound is not the original's
     * (App\Services\Views\SoundCheck), for an Arabic view (since Madad) a letter only Urdu writes, or no Arabic letter for a
     * line of three words or more (the original copied), and since Madad (GT-02) a key fact that is not the original's
     * (factDoubts; left out with [$facts] false). Pure; unit-tested.
     *
     * @param  array<string, string>  $out  view => text
     * @param  list<string>  $views
     * @return list<string>
     */
    public static function failures(string $source, array $out, array $views, string $language, bool $facts = true): array
    {
        $source = self::withoutAlternatives($source);
        $markers = preg_match_all(self::MARKER, $source);
        $words = self::words($source);
        $failed = [];
        foreach ($views as $view) {
            $text = trim((string) ($out[$view] ?? ''));
            $transliteration = $view === 'roman' || ($view === 'urdu' && $language === 'ur');
            $more = max(2, (int) round($words * self::WORD_SLACK));
            $difference = self::words($text) - $words;
            if ($text === ''
                || ScriptCheck::hasDevanagari($text)
                || preg_match_all(self::MARKER, $text) !== $markers
                || ($transliteration && $difference > $more)
                // Since v1.5 (Phase 1C): every word keeps its sound ("تعل" never becomes "dekh"); a dropped word fails
                // here too, while number words written as digits ("دو ہزار پانچ سو" → "2,500") may make fewer words.
                || ($transliteration && ! SoundCheck::matches($source, $text))
                || ($view === 'arabic' && ! self::readsAsArabic($text, $words))
                // Since Madad (GT-02): every number, amount, percent, date and time stays ("15,000" never becomes
                // "50,000"). In a transliteration too: its sound check lets a number word become any digits.
                || ($facts && self::factDoubts($source, $text, $view, $language) !== [])) {
                $failed[] = $view;
            }
        }

        return $failed;
    }

    /**
     * Whether an Arabic view's [$text] is in Arabic letters: none only Urdu writes, and some Arabic letter when the
     * original has [$words] of three or more (a short line may be a name or a number kept as it is).
     */
    private static function readsAsArabic(string $text, int $words): bool
    {
        return ! self::hasUrduLetters($text) && ($words < 3 || ScriptCheck::counts($text)['arabic'] > 0);
    }

    /** Whether [$text] has a letter only Urdu (or Persian) writes: in an Arabic view, a line that kept its Urdu words. */
    public static function hasUrduLetters(string $text): bool
    {
        return preg_match(self::URDU_ONLY_LETTERS, $text) === 1;
    }

    /**
     * "[?أفحم|probably أفهم]" (an unsure word with another engine's version, since v1.5 Phase 1C) as "[?أفحم]": what
     * the checks compare against, and what a view keeps if the model copied the alternative. Pure.
     */
    public static function withoutAlternatives(string $text): string
    {
        return preg_replace('/\[\?([^\]|]*)\|[^\]]*\]/u', '[?$1]', $text) ?? $text;
    }

    /**
     * The key facts of a view that are not its original's (since Madad, Gulf plan GT-02): an amount, percent, number, how
     * long, time, date, month or code that changed, went missing or was added. Read in both languages by the shared key
     * facts reader, so "پندرہ ہزار روپے", "pandrah hazar", "15,000 rupees" and "fifteen thousand" are the same. The words
     * of "[?word]" and "[unclear: words]" count like any others. None for a language the reader does not know, and none
     * when the reader itself fails: such a line is not checked, and the views are made all the same. A number written as
     * nobody says it ("6-6,000 dollars") is in doubt even when both have it. A translation must keep the "not" too: "I agree"
     * is no translation of مو موافق.
     *
     * In a transliteration without a digit only what it shows can be wrong: its sound check finds a word that was left out,
     * and a number word in a spelling the reader does not know ("pndrh") is not a missing one. With a digit in it every
     * number must be there: the sound check lets "دس پندرہ ہزار" (10 to 15 thousand) become "10 hazar".
     *
     * @return list<Doubt>
     */
    public static function factDoubts(string $source, string $text, string $view, string $language): array
    {
        $to = self::FACTS_LANGUAGE[$view] ?? null;
        if ($to === null || ! in_array($language, ['ur', 'en', 'ar'], true) || trim($text) === '') {
            return [];
        }
        $source = self::withoutBrackets(self::withoutAlternatives($source));
        $text = self::withoutBrackets(self::withoutAlternatives($text));
        try {
            // An Urdu call's line in Latin letters is Roman Urdu ("saat lakh" is 700,000) unless its English view repeats
            // it as it is. Never by which reading fits better: "saat lakh" read as English is one lakh.
            $from = $language !== 'ur' || ScriptCheck::counts($source)['arabic'] > 0 ? $language
                : (KeyFacts::isEnglish($source, $text) ? 'en' : 'ur-Latn');
            // An English line stays English in the views of an Urdu call: "So ten thousand" is no "سو" (100) there.
            if ($from === 'en' && $language === 'ur' && ScriptCheck::counts($text)['arabic'] === 0) {
                $to = 'en';
            }
            $transliteration = self::isTransliteration($view, $language);
            $everyNumber = ! $transliteration || preg_match('/\p{Nd}/u', $text) === 1;
            $kinds = $transliteration ? self::FACT_KINDS : [...self::FACT_KINDS, 'not'];

            return array_values(array_filter(
                // The same words in other letters keep their order; a translation may turn it round.
                $transliteration ? KeyFacts::compare($source, $text, $from, $to, odd: true) : KeyFacts::translated($source, $text, $from, $to, odd: true),
                fn (Doubt $d): bool => in_array($d->kind, $kinds, true) && ($d->second !== null || $everyNumber)
                    && ! ($d->first === null ? self::saidMonth($d->second, $source, $from) : ($d->second === null && self::saidMonth($d->first, $text, $to))),
            ));
        } catch (Throwable $e) {
            // Only what failed and where: the message could hold words of the line. Once for a call, not for each line.
            if (! self::$notChecked) {
                self::$notChecked = true;
                Log::warning('Key facts of a view were not checked', ['error' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine()]);
            }

            return [];
        }
    }

    /**
     * Whether a month that only one text has is in the other one, read in its own language, as a word that can also mean
     * something else ("march", "may", "dec", ماي): the reader takes such a word for a month only beside a day. Pure.
     */
    private static function saidMonth(?Fact $month, string $text, string $language): bool
    {
        if ($month?->kind !== 'month') {
            return false;
        }
        $book = Book::for($language);
        $words = Text::tokens($text, $language);

        return array_any($words, fn (Token $word, int $i): bool => $book->has('month_needs_day', $word->word)
            && Text::same((string) ($book->at('month', $words, $i)[0] ?? ''), (string) $month->value));
    }

    /**
     * A line with spaces where its markers have "[?", "[unclear:" and "]", so that a number they stand in is read as one
     * and every character keeps its place. A bare "[unclear]" stays: nobody knows what was said there. Pure.
     */
    private static function withoutBrackets(string $text): string
    {
        return preg_replace_callback(
            '/(\[\?|\[unclear:)([^\]]*)\]/u',
            fn (array $m): string => str_repeat(' ', strlen($m[1])).$m[2].' ',
            $text,
        ) ?? $text;
    }

    /**
     * A view whose key facts still differ after the second answer (since Madad, GT-02): of [$answers] the one that passes
     * every other check, with the fewest facts in doubt, kept with what to check (the original's words beside the view's,
     * for "Check amount"), not the original's words: a reader of the view may not read the original. Null when no answer
     * passes the other checks. A "not" that is still missing decides between the answers; the marks are for numbers only. Pure.
     *
     * @param  list<string|null>  $answers  the second answer first
     * @return array{0: string, 1: list<array{kind: string, heard: ?string, shown: ?string, at: ?array{0: int, 1: int}}>}|null
     */
    public static function checkedTranslation(string $source, array $answers, string $view, string $language): ?array
    {
        $best = null;
        foreach ($answers as $answer) {
            if (! is_string($answer) || trim($answer) === '' || self::failures($source, [$view => $answer], [$view], $language, facts: false) !== []) {
                continue;
            }
            $text = self::withoutAlternatives($answer);
            $doubts = self::factDoubts($source, $text, $view, $language);
            if ($best === null || count($doubts) < count($best[1])) {
                $best = [$text, $doubts];
            }
        }
        if ($best === null) {
            return null;
        }

        return [$best[0], self::marksOf($best[0], $best[1])];
    }

    /**
     * What the apps show of [$doubts] beside a view's line [$text]: numbers only (FACT_KINDS), each with the original's
     * words, the view's, and where those stand in it.
     *
     * @param  list<Doubt>  $doubts
     * @return list<array{kind: string, heard: ?string, shown: ?string, at: ?array{0: int, 1: int}}>
     */
    private static function marksOf(string $text, array $doubts): array
    {
        $doubts = array_values(array_filter($doubts, fn (Doubt $d): bool => in_array($d->kind, self::FACT_KINDS, true)));
        // The words of a fact without the spaces its markers left.
        $words = fn (?Fact $fact): ?string => $fact === null ? null : preg_replace('/ {2,}/', ' ', $fact->text);

        return array_map(fn (Doubt $d): array => [
            'kind' => $d->kind,
            'heard' => $words($d->first),
            'shown' => $words($d->second),
            'at' => $d->second === null ? null : self::placeOf($text, $d->second),
        ], $doubts);
    }

    /**
     * Where a fact stands in the view's line kept here (not in the original's), to mark it: [start, end) in UTF-16 units,
     * as the apps count. A marker it begins or ends in belongs to it whole, so no bracket is cut in two.
     *
     * @return array{0: int, 1: int}
     */
    private static function placeOf(string $text, Fact $fact): array
    {
        [$start, $end] = [$fact->start, $fact->end];
        preg_match_all(self::MARKER, $text, $markers, PREG_OFFSET_CAPTURE);
        foreach ($markers[0] as [$marker, $byte]) {
            $from = mb_strlen(substr($text, 0, $byte));
            $to = $from + mb_strlen($marker);
            if ($from < $fact->end && $fact->start < $to) {
                [$start, $end] = [min($start, $from), max($end, $to)];
            }
        }

        return [Text::utf16($text, $start), Text::utf16($text, $end)];
    }

    /** Roman Urdu, and اردو of an Urdu call: the same words in other letters (a translation may reword). */
    public static function isTransliteration(string $view, string $language): bool
    {
        return $view === 'roman' || ($view === 'urdu' && $language === 'ur');
    }

    /**
     * A transliteration that failed twice, mended word by word (since v1.5, Phase 1C): of the two answers the one with
     * fewer words off, with the words that sound right kept and each other word of the original in plain letters (Roman
     * Urdu) or as it is (اردو). Null when nothing usable came back or the mended line still fails (Hindi letters, or
     * since Madad (GT-02) a key fact; left out with [$facts] false).
     *
     * @param  list<string|null>  $answers
     */
    public static function mended(string $source, array $answers, string $view, string $language, bool $facts = true): ?string
    {
        $source = self::withoutAlternatives($source);
        $best = null;
        $bestOff = PHP_INT_MAX;
        foreach ($answers as $answer) {
            if (! is_string($answer) || trim($answer) === '' || ScriptCheck::hasDevanagari($answer)) {
                continue;
            }
            $off = count(SoundCheck::failing($source, $answer)) + SoundCheck::added($source, $answer);
            if ($off < $bestOff) {
                [$best, $bestOff] = [$answer, $off];
            }
        }
        if ($best === null) {
            return null;
        }
        $plain = $view === 'roman' ? SoundCheck::plainRoman(...) : fn (string $word): string => $word;
        $mended = SoundCheck::repair($source, $best, $plain);

        return self::failures($source, [$view => $mended], [$view], $language, $facts) === [] ? $mended : null;
    }

    private static function words(string $text): int
    {
        return count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /** Fingerprint of the lines the views were made from. */
    public static function fingerprint(Transcript $transcript): string
    {
        return sha1((string) json_encode(array_map(fn ($s): string => (string) ($s['text'] ?? ''), $transcript->segments ?? [])));
    }

    /**
     * What the apps show: `status` none | making | ready | failed | unavailable, and when ready each view as a list
     * aligned with the segments (null for an empty line).
     *
     * Since Madad `arabic` too. Ready views made before the Arabic view was offered are listed without it in `available`
     * (they have no Arabic lines) until they are made again, as after an edit.
     *
     * @return array{status: string, available: list<string>, roman: list<string|null>|null, english: list<string|null>|null, urdu: list<string|null>|null, arabic: list<string|null>|null, default: string, model: string|null, made_at: string|null, error: string|null, progress: object|array<string, array{done: int, total: int}>, kept: object|array<string, list<int>>, check: object|array<string, object>}
     */
    public function state(Transcript $transcript): array
    {
        $available = self::available($transcript);
        $views = $transcript->meta['views'] ?? null;
        $stored = self::storedStatus($transcript);
        // Since U19: the view it opens in that is about to be made counts as being made, and as failed once that ran
        // out (see expected).
        $status = $stored === 'none' ? (self::expected($transcript, $available) ?? 'none') : $stored;
        $ready = $status === 'ready';
        if ($ready && in_array('arabic', $available, true) && ! is_array($views['arabic'] ?? null)) {
            $available = array_values(array_diff($available, ['arabic']));
        }
        if ($ready && is_array($views) && ! in_array('arabic', $available, true)) {
            // Made while it was offered, and not offered now: nothing of it is named either.
            $views = [...$views, 'kept' => array_diff_key((array) ($views['kept'] ?? []), ['arabic' => true]), 'check' => array_diff_key((array) ($views['check'] ?? []), ['arabic' => true])];
        }

        return [
            'status' => $status,
            'available' => $available,
            'roman' => $ready && in_array('roman', $available, true) ? self::aligned($views['roman'] ?? [], $transcript) : null,
            'english' => $ready && in_array('english', $available, true) ? self::aligned($views['english'] ?? [], $transcript) : null,
            'urdu' => $ready && in_array('urdu', $available, true) ? self::aligned($views['urdu'] ?? [], $transcript) : null,
            'arabic' => $ready && in_array('arabic', $available, true) ? self::aligned($views['arabic'] ?? [], $transcript) : null,
            'default' => self::defaultView($available, self::sourceLanguage($transcript)),
            'model' => $ready ? ($views['model'] ?? null) : null,
            'made_at' => $ready ? ($views['made_at'] ?? null) : null,
            // As people may read it: a reason kept from before v1.8.1 may name the AI's maker.
            'error' => $status === 'failed' ? ProviderText::forPeople($stored === 'failed' && is_array($views) && is_string($views['error'] ?? null) ? $views['error'] : self::TOOK_TOO_LONG) : null,
            // Lines shown with their original words in a view because the view's text failed the checks twice.
            // Always a JSON object (view => line indexes), also when empty, so the apps can read it as a map.
            // Since v1.5 (Phase 1C): lines done of lines per view while the views are being made, {} otherwise.
            'progress' => self::progressOf($status, $views, $available),
            'kept' => $ready && is_array($views['kept'] ?? null) && $views['kept'] !== []
                ? array_map(fn ($l): array => array_values(array_map('intval', (array) $l)), $views['kept']) : (object) [],
            // Since Madad (GT-02): lines of a view whose numbers, amounts, dates or times still differ from the original's
            // after the second answer, shown as "Check amount": view => line index => [{kind, heard (the original's words,
            // null when added), shown (the view's, null when left out), at ([start, end) of `shown` in this view's own
            // line as given here, never in the original's line; in UTF-16 units, whole "[?word]" markers included, null
            // when left out)}]. Always JSON objects, also when empty.
            'check' => $ready && is_array($views['check'] ?? null) && $views['check'] !== []
                ? array_map(fn ($lines): object => (object) $lines, $views['check']) : (object) [],
        ];
    }

    /**
     * The views in a Library row (since v1.5, Phase 1C): whether they are being made and how far, from what is stored,
     * without reading the lines (a list may hold many recordings). Null when the transcript has no views to make.
     *
     * @return array{status: string, default: string, progress: object|array<string, array{done: int, total: int}>}|null
     */
    public static function rowSummary(?Transcript $transcript): ?array
    {
        if ($transcript === null || $transcript->status !== TranscriptStatus::Completed) {
            return null;
        }
        $available = self::ofLanguage(self::sourceLanguage($transcript));
        $views = $transcript->meta['views'] ?? null;
        // Only this transcript's own views: ones made (or that failed) before the last edit are stale, as in state().
        $status = is_array($views) && self::storedFresh($transcript, $views) ? (string) ($views['status'] ?? 'none') : 'none';
        if ($status === 'making' && is_array($views) && self::isStale($views)) {
            $status = 'failed';
        }
        if ($status === 'none') {
            $status = self::expected($transcript, $available) ?? 'none';
        }

        // Only a row that shows how far its views are says so for the Arabic one too.
        $making = $status === 'making' && is_array($views) ? self::available($transcript) : $available;

        return ['status' => $status, 'default' => self::defaultView($available, self::sourceLanguage($transcript)), 'progress' => self::progressOf($status, $views, $making)];
    }

    /**
     * Since 2.0.0-n (U19): a Library row's preview in the view the recording opens in (Roman Urdu for Urdu and mixed
     * calls) once that view is made, from what is stored (a row loads no lines): the view's lines in order, one a line,
     * at most [$length] characters. Null while the view is not made, was made before the last edit, or the recording
     * opens in its original words; the row then shows the transcript's own words. LIST-07: each view line i starts
     * with the speaker of the transcript's line i, by the same rule as Transcript::previewOf (nobody when one spoke,
     * else the name where known, [$names] label => name, else the label). A line with something to check is in its
     * original words: the apps show a row on one line and cut it where the screen ends, and a mark behind the number
     * would be what is cut; the same words also make a voice note's title and a notification.
     *
     * @param  array<string, string>  $names
     * @return array{text: string, view: string}|null
     */
    public static function rowPreview(?Transcript $transcript, int $length = 160, array $names = []): ?array
    {
        if ($transcript === null || $transcript->status !== TranscriptStatus::Completed) {
            return null;
        }
        $views = $transcript->meta['views'] ?? null;
        $language = self::sourceLanguage($transcript);
        $default = self::defaultView(self::ofLanguage($language), $language);
        // The console's Library loads no meta, only the start of each view (CaptureSessionsTable::rowTranscriptColumns).
        if (! is_array($views) && $default !== 'original' && $transcript->getAttribute('views_status_head') !== null) {
            $views = self::fromHeads($transcript, $default);
        }
        if ($default === 'original' || ! is_array($views) || ($views['status'] ?? null) !== 'ready' || ! is_array($views[$default] ?? null)) {
            return null;
        }
        // Made before the last edit: stale (made again soon), so the edited words show meanwhile.
        if ($transcript->edited_at !== null && (! is_string($views['made_at'] ?? null) || $transcript->edited_at->gt($views['made_at']))) {
            return null;
        }
        $lines = $views[$default];
        ksort($lines, SORT_NUMERIC);
        // Who said each line, from the start of the transcript's own text (what a row loads of it).
        $head = Transcript::speakerLines((string) $transcript->getAttribute('text'), $names);
        $checks = CheckMarks::of($views, $default);
        $said = [];
        foreach ($lines as $i => $line) {
            $words = is_string($line) ? trim($line) : '';
            if ($words === '') {
                continue;
            }
            [$label, $original] = $head['lines'][(int) $i] ?? [null, ''];
            if (($checks[(int) $i] ?? []) !== []) {
                // Its original words may be past the start of the text that a row has: then the row ends before this line.
                if ($original === '') {
                    $said[] = '…';
                    break;
                }
                $words = $original;
            }
            $said[] = Transcript::spokenBy($label, $words, $head['speakers'], $names);
        }
        $text = $said === ['…'] ? '' : trim(implode("\n", $said));

        return $text === '' ? null : ['text' => mb_strimwidth($text, 0, $length, '…'), 'view' => $default];
    }

    /** How much of each view a console Library row reads for its snippet (characters of the stored JSON). */
    public const ROW_HEAD_CHARS = 1200;

    /** How much of what is to be checked in the views such a row reads: a few dozen numbers. */
    public const ROW_CHECK_CHARS = 6000;

    /**
     * The views' state, when made and the first lines of [$view] from a row's heads (JSON_EXTRACT of the stored meta,
     * the view's list or object cut after ROW_HEAD_CHARS): the lines that arrived whole.
     *
     * @return array<string, mixed>
     */
    private static function fromHeads(Transcript $transcript, string $view): array
    {
        $unquote = fn (mixed $v): ?string => is_string($v) ? (string) (json_decode($v) ?? trim($v, '"')) : null;
        $lines = [];
        $head = ltrim((string) $transcript->getAttribute("views_{$view}_head"));
        // Stored as a list when every line has words ("0", "1", … in order), else as an object of line => text.
        $pattern = str_starts_with($head, '[') ? '/()("(?:[^"\\\\]|\\\\.)*")/u' : '/"(\d+)"\s*:\s*("(?:[^"\\\\]|\\\\.)*")/u';
        preg_match_all($pattern, $head, $m, PREG_SET_ORDER);
        foreach ($m as $n => [, $key, $text]) {
            $decoded = json_decode($text);
            if (is_string($decoded)) {
                $lines[$key === '' ? $n : (int) $key] = $decoded;
            }
        }

        // Cut off, it no longer says which numbers are in doubt: the row then shows the transcript's own words.
        $check = (string) $transcript->getAttribute('views_check_head');
        $check = $check === '' ? [] : json_decode($check, true);

        return ['status' => $check === null ? null : $unquote($transcript->getAttribute('views_status_head')),
            'made_at' => $unquote($transcript->getAttribute('views_made_at_head')), 'check' => $check, $view => $lines];
    }

    /**
     * The views' state as stored (none | making | ready | failed | unavailable): `none` when they were never made or an
     * edit made them stale, and since U19 `failed` for a "making" state that went quiet (isStale). What request() goes by.
     */
    public static function storedStatus(Transcript $transcript): string
    {
        if (self::available($transcript) === [] || $transcript->status !== TranscriptStatus::Completed) {
            return 'unavailable';
        }
        $views = $transcript->meta['views'] ?? null;
        if (! is_array($views) || ($views['fingerprint'] ?? null) !== self::fingerprint($transcript)) {
            return 'none';
        }
        $status = (string) ($views['status'] ?? 'none');

        return $status === 'making' && self::isStale($views) ? 'failed' : $status;
    }

    /**
     * Whether a "making" state moved no line for STALE_AFTER_MINUTES (since it started, or since its last line).
     *
     * @param  array<string, mixed>  $views
     */
    private static function isStale(array $views): bool
    {
        $last = $views['touched_at'] ?? $views['started_at'] ?? null;

        return is_string($last) && now()->subMinutes(self::STALE_AFTER_MINUTES)->gt($last);
    }

    /** How long after the transcript a view that never came reads as failed (Try again); older ones read as none. */
    public const RAN_OUT_HOURS = 24;

    /**
     * Since U19: what the view [$transcript] opens in (Roman Urdu for Urdu and mixed calls) is when nothing is stored
     * yet, although it opens in a view, a key is set and the plan has views (so autoMake makes it; a short note first
     * goes through ShortNoteCheckJob): `making` for STALE_AFTER_MINUTES after the final transcript (or a new version)
     * was finished or edited, so the apps show "Converting to Roman Urdu…" from the first moment; then `failed` (it
     * never started: "Converting took too long. Try again.") until RAN_OUT_HOURS; null otherwise (none).
     *
     * @param  list<string>  $available
     */
    public static function expected(Transcript $transcript, array $available): ?string
    {
        if ($available === [] || $transcript->status !== TranscriptStatus::Completed
            || ! in_array($transcript->kind, [TranscriptKind::Final, TranscriptKind::Alternate], true)) {
            return null;
        }
        // A Library row reads no meta when views are stored (has_views, CaptureSessionsTable): they are not on their way.
        if (! is_array($transcript->meta['views'] ?? null) && (int) $transcript->getAttribute('has_views') === 1) {
            return null;
        }
        $at = collect([$transcript->completed_at, $transcript->edited_at])->filter()->max();
        if ($at === null || now()->subHours(self::RAN_OUT_HOURS)->gt($at)
            || self::defaultView($available, self::sourceLanguage($transcript)) === 'original'
            || ! app(self::class)->configured() || ! self::entitled($transcript)) {
            return null;
        }

        return now()->subMinutes(self::STALE_AFTER_MINUTES)->gt($at) ? 'failed' : 'making';
    }

    /**
     * Whether the stored [$views] are this transcript's own, as a Library row can tell without its lines (the same with
     * them, so a row and the full recording agree): made, failed or last moved after the last edit.
     *
     * @param  array<string, mixed>  $views
     */
    private static function storedFresh(Transcript $transcript, array $views): bool
    {
        if ($transcript->edited_at === null) {
            return true;
        }
        $at = $views['failed_at'] ?? $views['made_at'] ?? $views['touched_at'] ?? $views['started_at'] ?? null;

        return is_string($at) && ! $transcript->edited_at->gt($at);
    }

    /**
     * `{"roman": {"done": 12, "total": 20}, …}` while the views are being made (one entry per view, lines done of
     * lines), an empty object otherwise, so the apps can read it as a map.
     *
     * @param  list<string>  $available
     * @return object|array<string, array{done: int, total: int}>
     */
    private static function progressOf(string $status, mixed $views, array $available): object|array
    {
        if ($status !== 'making' || ! is_array($views)) {
            return (object) [];
        }
        $total = max(0, (int) ($views['lines_total'] ?? 0));
        if ($total === 0) {
            return (object) [];
        }
        $done = max(0, min($total, (int) ($views['lines_done'] ?? 0)));

        return array_combine($available, array_fill(0, count($available), ['done' => $done, 'total' => $total]));
    }

    /**
     * Keeps how many lines are done while the views are made, without touching anything else of the making state (and
     * since launch, 2.3, only while it is [$run]'s).
     */
    private function rememberProgress(Transcript $transcript, int $done, int $total, ?string $run = null): void
    {
        $fresh = EngineRun::transcript($transcript->id);
        $views = $fresh?->meta['views'] ?? null;
        if ($fresh === null || ! is_array($views) || ($views['status'] ?? null) !== 'making' || ($run !== null && ($views['run'] ?? null) !== $run)) {
            return;
        }
        $fresh->forceFill(['meta' => [...($fresh->meta ?? []), 'views' => [...$views, 'lines_done' => $done, 'lines_total' => $total, 'touched_at' => now()->toAtomString()]]])->saveQuietly();
    }

    /**
     * The view the apps open a transcript in (Settings → Transcription: per language, Roman Urdu for Urdu and mixed
     * calls, the original otherwise), when this transcript has it.
     *
     * @param  list<string>  $available
     */
    public static function defaultView(array $available, string $language): string
    {
        $key = self::DEFAULT_SETTINGS[$language] ?? null;
        $default = $key === null ? 'original' : app(SettingsRepository::class)->get($key, $language === 'ur' ? 'roman' : 'original');

        return is_string($default) && in_array($default, $available, true) ? $default : 'original';
    }

    /**
     * Makes the views of a finished transcript at once when its language opens in one (Roman Urdu for Urdu calls by
     * default) and a key is set: after the final transcript, a re-transcription or an edit (since launch, 2.3, once the
     * edits stop for views.edit_wait_seconds: [$afterEdit]). Never throws.
     */
    public function autoMake(Transcript $transcript, bool $afterEdit = false): void
    {
        if (! $this->configured() || $transcript->status !== TranscriptStatus::Completed || ! self::entitled($transcript)) {
            return;
        }
        $available = self::available($transcript);
        if (self::defaultView($available, self::sourceLanguage($transcript)) === 'original') {
            return;
        }
        try {
            $this->request($transcript, $afterEdit);
        } catch (Throwable $e) {
            Log::info('Show as not started', ['transcript' => $transcript->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }

    /**
     * Said in every app when the AI key is missing: in plain words, never which provider (since v1.8.1, D-129). Since
     * launch (2.3, PR-M10) without "whoever runs the server" and the admin's address: people of the service read it.
     */
    public static function missingKeyMessage(): string
    {
        return 'Roman Urdu and English views are not set up yet. Try again later.';
    }

    /** Whether views can be made at all now (a key is set; the vault keeps it once a request or a queued job). */
    public function configured(): bool
    {
        $key = $this->vault->get('anthropic', 'api_key');

        return $key !== null && $key !== '';
    }

    /**
     * Starts making the views unless they are ready or being made. Throws when the transcript has none or no key is
     * set, and since launch (2.3) when the views may not be made now (refusal(), the reason then kept as the views'
     * failure). After an edit ([$afterEdit]) they are made once the transcript has not changed for the edit wait
     * (views.edit_wait_seconds): each edit starts the wait again, and only the last one's run is made. Asked for
     * while that wait runs, they are made at once.
     *
     * @return array<string, mixed> the state after the request
     */
    public function request(Transcript $transcript, bool $afterEdit = false): array
    {
        $stored = self::storedStatus($transcript);
        if ($stored === 'unavailable') {
            throw new RuntimeException('This transcript has no Show as view yet: it is not finished.');
        }
        // As stored: a view about to be made, or that never came (expected), is started here.
        $views = $transcript->meta['views'] ?? null;
        $waiting = $stored === 'making' && is_array($views) && is_string($views['due_at'] ?? null) && now()->lt($views['due_at']);
        if ($stored === 'ready' || ($stored === 'making' && ($afterEdit || ! $waiting))) {
            return $this->state($transcript);
        }
        // Since v1.6 the views are a paid feature (403 feature_not_in_plan with the plan that has them).
        if (! self::entitled($transcript)) {
            throw Entitlements::locked('views');
        }
        if (! $this->configured()) {
            throw new RuntimeException(self::missingKeyMessage());
        }
        // Since launch (2.3): kept as the views' failure, so every app shows why (and Try again once it is over).
        $refusal = $this->refusal($transcript);
        if ($refusal !== null) {
            $this->remember($transcript, ['status' => 'failed', 'fingerprint' => self::fingerprint($transcript), 'failed_at' => now()->toAtomString(), 'error' => $refusal]);

            // `403 turned_off` while the AI answers nothing: the one refusal whose sentence every app shows as it comes.
            throw $refusal === AiRest::VIEWS ? AiRest::refusal($refusal) : new RuntimeException(__($refusal));
        }
        // Since launch (2.3): each run has its own id; a job whose run is no longer the stored one makes nothing.
        $run = (string) Str::ulid();
        $wait = $afterEdit ? self::editWaitSeconds() : 0;
        $this->remember($transcript, ['status' => 'making', 'fingerprint' => self::fingerprint($transcript), 'started_at' => now()->toAtomString(), 'run' => $run,
            ...($wait > 0 ? ['due_at' => now()->addSeconds($wait)->toAtomString()] : [])]);
        $job = new MakeTranscriptViewsJob($transcript->id, $run);
        if ($wait > 0) {
            dispatch($job->delay(now()->addSeconds($wait)));
        } else {
            // Since v1.5: a note of a minute or less gets its views on the fast path, not after the next queue run.
            FastPath::dispatch($job, FastPath::isShortTranscript($transcript));
        }

        return $this->state($transcript->refresh());
    }

    /**
     * Why the views of [$transcript] may not be made now, or null (since launch, 2.3): turned off by the admin (AiOff,
     * since 2.0.0-bv), the month's AI spend at its stop (AiPause), no answers from the AI for now (AiRest), a transcript
     * longer than views.max_chars, or the workspace's views this month at views.monthly_usd.
     */
    public function refusal(Transcript $transcript): ?string
    {
        if (AiOff::is(AiOff::VIEWS)) {
            return (string) AiOff::FEATURES[AiOff::VIEWS][1];
        }
        if (AiPause::on()) {
            return AiPause::VIEWS;
        }
        if (AiRest::on()) {
            return AiRest::VIEWS;
        }
        if (self::sourceChars($transcript) > self::maxChars()) {
            return self::TOO_LONG;
        }
        $limit = self::monthlyUsd();
        $workspaceId = CaptureSession::acrossPeople()->withTrashed()->whereKey($transcript->capture_session_id)->value('workspace_id');
        if ($limit !== null && $workspaceId !== null && self::spentThisMonth((int) $workspaceId) >= $limit) {
            return self::MONTH_USED_UP;
        }

        return null;
    }

    /** Characters of the transcript's lines, what a run of the views reads. */
    public static function sourceChars(Transcript $transcript): int
    {
        return array_sum(array_map(fn ($s): int => mb_strlen((string) ($s['text'] ?? '')), $transcript->segments ?? []));
    }

    /** What [$workspaceId]'s views cost this month (US$), runs on their way included. */
    public static function spentThisMonth(int $workspaceId): float
    {
        $period = UsagePeriod::current(app(SettingsRepository::class));

        return (float) UsageLedgerEntry::query()->withoutGlobalScopes()->where('workspace_id', $workspaceId)->where('use_case', 'show_as')
            ->where('occurred_at', '>=', $period['start'])->where('occurred_at', '<', $period['end'])->sum('cost_usd');
    }

    /** views.monthly_usd: a workspace's views budget a month in US$, null for none. */
    public static function monthlyUsd(): ?float
    {
        $value = app(SettingsRepository::class)->get(self::MONTHLY_USD_SETTING, self::DEFAULT_MONTHLY_USD);

        return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
    }

    /** views.max_chars: the longest transcript the views are made for, in characters of its lines. */
    public static function maxChars(): int
    {
        $value = app(SettingsRepository::class)->get(self::MAX_CHARS_SETTING, self::DEFAULT_MAX_CHARS);

        return is_numeric($value) && (int) $value >= 1000 ? (int) $value : self::DEFAULT_MAX_CHARS;
    }

    /** views.edit_wait_seconds: how long the views wait after an edit (0 to MAX_EDIT_WAIT_SECONDS). */
    public static function editWaitSeconds(): int
    {
        $value = app(SettingsRepository::class)->get(self::EDIT_WAIT_SETTING, self::DEFAULT_EDIT_WAIT_SECONDS);

        return is_numeric($value) ? max(0, min(self::MAX_EDIT_WAIT_SECONDS, (int) $value)) : self::DEFAULT_EDIT_WAIT_SECONDS;
    }

    /** Whether the person whose recording it is may have views made (since v1.6, the plan's `views`). */
    public static function entitled(Transcript $transcript): bool
    {
        // Once per transcript as loaded (a Library row asks several times for the one it shows); a transcript read again
        // (the next request, the next poll) asks again, so a plan that changed meanwhile counts.
        self::$entitled ??= new WeakMap;
        if (! isset(self::$entitled[$transcript])) {
            $session = CaptureSession::acrossPeople()->withTrashed()->find($transcript->capture_session_id, ['id', 'workspace_id', 'user_id']);
            self::$entitled[$transcript] = $session instanceof CaptureSession && app(PlanLimits::class)->allows($session->workspace_id, 'views', $session->user_id);
        }

        return self::$entitled[$transcript];
    }

    /** @var WeakMap<Transcript, bool>|null whether each loaded transcript's plan has views (entitled) */
    private static ?WeakMap $entitled = null;

    /**
     * Makes the views (on the queue) and stores them with the transcript, or the reason they failed. Since launch (2.3)
     * the job names its [$run] (request()): a run that is no longer the stored one (an edit or a new request came
     * after it) makes nothing, and writes nothing over the newer one when it is overtaken on its way. A run that waited
     * past a reason the views may not be made now (refusal()) spends nothing. Its usage row is written before the first
     * request and kept up to date after each part, with the worst case of the part on its way, so a run stopped at its
     * time limit is billed too.
     */
    public function make(Transcript $transcript, ?string $run = null): void
    {
        if (! $this->owns($transcript, $run)) {
            return;
        }
        $available = self::available($transcript);
        $fingerprint = self::fingerprint($transcript);
        $refusal = $this->refusal($transcript);
        if ($refusal !== null) {
            $this->remember($transcript, ['status' => 'failed', 'fingerprint' => $fingerprint, 'failed_at' => now()->toAtomString(), 'error' => $refusal]);

            return;
        }
        $reportId = 'views/'.$transcript->id.'/'.now()->format('YmdHis');
        $lines = [];
        // Unsure words go in as "[?word]", so every view keeps them on the same word (plan A4). A line that came in Hindi letters
        // goes in without marks, so that each word of it is checked; the finished view gets them here (HindiLines::inView).
        $threshold = UnsureMarkers::settings()['threshold'];
        $hindi = array_filter($transcript->segments ?? [], HindiLines::isUnsure(...));
        foreach ($transcript->segments ?? [] as $i => $segment) {
            $text = isset($hindi[$i]) ? trim((string) $segment['text']) : UnsureMarkers::markForViews($segment, $threshold);
            if ($text !== '') {
                $lines[(int) $i] = $text;
            }
        }
        // Since v1.5 (Phase 1C): a note of 3 minutes or less may use a cheaper model (Settings → Recording, off until
        // measured as good as the main one); the main model for everything else.
        $short = app(SettingsRepository::class)->get('views.short_model');
        if ($this->converter instanceof ClaudeTranscriptConverter) {
            $this->converter->modelForThisTranscript = is_string($short) && $short !== '' && ShortNoteCheck::lengthMs($transcript) <= ShortNoteCheck::MAX_MS ? $short : null;
        }
        $tokens = ['input' => 0, 'output' => 0];
        $model = null;
        $result = [];
        $kept = [];
        $mendedLines = [];
        $checks = [];
        $misheard = [];
        $secondFailed = 0;
        self::$notChecked = false;
        // Whether a number that differs is a reason to ask the AI once more. If not, the first answer stays, with what to
        // check beside it (below): no request more than before Madad.
        $facts = NumberChecks::on();
        $language = self::sourceLanguage($transcript);
        $linesDone = 0;
        $this->rememberProgress($transcript, 0, count($lines), $run);
        try {
            foreach (self::chunks($lines) as $chunk) {
                // Since launch (2.3): billed before it is asked, at its worst case, and set right once it answered.
                $this->bill($transcript, $model, self::withWorstCase($tokens, $chunk, count($available)), $reportId);
                $answer = $this->convertAll($chunk, $language, $available, $tokens, $model, $misheard);
                // Lines that fail the checks are asked once more (Roman Urdu word by word, since v1.5); a view that fails
                // again keeps the original words, or since Madad (GT-02) a view whose only fault is a key fact is kept with
                // what to check.
                $bad = array_filter($chunk, fn (string $text, int $i): bool => self::failures($text, $answer[$i] ?? [], $available, $language, $facts) !== [], ARRAY_FILTER_USE_BOTH);
                $again = [];
                $answered = false;
                if ($bad !== [] && $secondFailed < self::SECOND_REQUESTS_MAY_FAIL) {
                    try {
                        $again = $this->convertAll($bad, $language, $available, $tokens, $model, $misheard);
                        $answered = true;
                    } catch (Throwable $e) {
                        if (! $facts) {
                            throw $e;
                        }
                        // The first answers are good enough to keep: what is wrong in them is mended, marked or left out below.
                        $secondFailed++;
                        Log::warning('Show as: a second request failed', ['transcript' => $transcript->id, 'error' => $e::class]);
                    }
                }
                $romanAgainBad = array_filter(
                    $bad,
                    fn (string $text, int $i): bool => in_array('roman', self::failures($text, $answer[$i] ?? [], $available, $language, $facts), true)
                        && self::failures($text, ['roman' => (string) ($again[$i]['roman'] ?? '')], ['roman'], $language, $facts) !== [],
                    ARRAY_FILTER_USE_BOTH
                );
                // Not after a second request that failed: this one would wait as long, and the whole job has its time limit.
                $byWord = $answered ? $this->romanByWord($romanAgainBad, $language, $tokens, $model) : [];
                foreach ($bad as $i => $text) {
                    foreach (self::failures($text, $answer[$i] ?? [], $available, $language, $facts) as $view) {
                        $retry = $view === 'roman' && isset($byWord[$i]) ? $byWord[$i] : ($again[$i][$view] ?? null);
                        $transliteration = self::isTransliteration($view, $language);
                        $answers = [is_string($retry) ? $retry : null, $answer[$i][$view] ?? null];
                        $mended = null;
                        if (is_string($retry) && self::failures($text, [$view => $retry], [$view], $language, $facts) === []) {
                            $answer[$i][$view] = $retry;
                        } elseif ($transliteration && ($mended = self::mended($text, array_reverse($answers), $view, $language, $facts)) !== null) {
                            // Since v1.5 (Phase 1C): the words that sound right stay, the others are the original's.
                            $answer[$i][$view] = $mended;
                            $mendedLines[$view][] = $i;
                        } elseif ($facts && ($checked = self::checkedTranslation($text, [...$answers, $transliteration ? self::mended($text, array_reverse($answers), $view, $language, facts: false) : null], $view, $language)) !== null) {
                            // Since Madad (GT-02): a number that still differs keeps the view, marked "Check amount" with the
                            // original's words; the original's own words are no help to its reader.
                            [$answer[$i][$view], $check] = $checked;
                            if ($check !== []) {
                                $checks[$view][(string) $i] = $check;
                            }
                        } else {
                            unset($answer[$i][$view]);
                            $kept[$view][] = $i;
                        }
                    }
                }
                foreach ($answer as $i => $view) {
                    $result[$i] = array_map(self::withoutAlternatives(...), $view);
                    foreach (isset($hindi[$i]) ? $result[$i] : [] as $name => $text) {
                        $result[$i][$name] = HindiLines::inView($hindi[$i], $text, self::isTransliteration($name, $language));
                    }
                }
                // Without $facts the words are the ones of before Madad; a number that differs is only marked. With them it was marked
                // above, but in a line that came in Hindi letters its place has moved behind the marks.
                foreach ($facts ? array_intersect_key($chunk, $hindi) : $chunk as $i => $text) {
                    foreach (array_intersect($available, array_keys($result[$i] ?? [])) as $view) {
                        if (($check = self::marksOf($result[$i][$view], self::factDoubts($text, $result[$i][$view], $view, $language))) !== []) {
                            $checks[$view][(string) $i] = $check;
                        }
                    }
                }
                $linesDone += count($chunk);
                $this->bill($transcript, $model, $tokens, $reportId);
                $this->rememberProgress($transcript, $linesDone, count($lines), $run);
            }
        } catch (Throwable $e) {
            Log::warning('Show as failed', ['transcript' => $transcript->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            $this->bill($transcript, $model, $tokens, $reportId);
            if ($this->owns($transcript, $run)) {
                $this->remember($transcript, ['status' => 'failed', 'fingerprint' => $fingerprint, 'failed_at' => now()->toAtomString(), 'error' => match (true) {
                    $e instanceof AiResting => AiRest::VIEWS,
                    $e instanceof RuntimeException => $e->getMessage(),
                    default => 'The views could not be made.',
                }]);
            }

            return;
        }
        $views = ['status' => 'ready', 'fingerprint' => $fingerprint, 'model' => $model, 'made_at' => now()->toAtomString(), 'kept' => $kept, 'mended' => $mendedLines,
            // Since Madad (GT-02): view => line => the key facts to check, shown by the apps as "Check amount".
            'check' => $checks];
        foreach ($available as $view) {
            $views[$view] = [];
            foreach ($lines as $i => $text) {
                // A line Claude left out keeps its own words, so no line goes missing from a view.
                $views[$view][(string) $i] = $result[$i][$view] ?? (isset($hindi[$i]) ? HindiLines::said($hindi[$i]) : $text);
            }
        }
        $this->bill($transcript, $model, $tokens, $reportId);
        // Overtaken on its way (an edit, a new request): the newer run makes the views; this one's are not kept.
        if (! $this->owns($transcript, $run)) {
            return;
        }
        $this->remember($transcript, $views);
        // Since U19: an automatic title in Urdu letters is written again in Roman Urdu once the Roman view is in.
        app(AutoTitles::class)->afterViews($transcript);
        $this->suggestMisheard($transcript, $misheard);
    }

    /** Whether [$run] is still the stored run of [$transcript]'s views (always, for a call without one). */
    private function owns(Transcript $transcript, ?string $run): bool
    {
        if ($run === null) {
            return true;
        }
        $views = EngineRun::transcript($transcript->id)?->meta['views'] ?? null;

        return is_array($views) && ($views['run'] ?? null) === $run && ($views['status'] ?? null) === 'making';
    }

    /**
     * [$tokens] with the worst case of [$chunk] added (since launch, 2.3): what its request may use, about two
     * characters a token in and the same again for each view out, with room for the instructions and a second try.
     *
     * @param  array{input: int, output: int}  $tokens
     * @param  array<int, string>  $chunk
     * @return array{input: int, output: int}
     */
    private static function withWorstCase(array $tokens, array $chunk, int $views): array
    {
        $chars = array_sum(array_map(mb_strlen(...), $chunk));

        return ['input' => $tokens['input'] + (int) ceil($chars / 2) + 2000, 'output' => $tokens['output'] + (int) ceil($chars / 2 * max(1, $views) * 1.5)];
    }

    /** Open suggested fixes from one run of the views at most (the model's "probably misheard"). */
    public const MAX_VIEW_SUGGESTIONS = 20;

    /**
     * The words the model believes were misheard become suggested fixes (`reason: "view_check"`, since v1.5, Phase 1C):
     * nothing changes until a person accepts one. Those of an earlier run of the views that are still open are put aside
     * (the lines may have changed since); ids stay what they were.
     *
     * @param  array<int, list<array{from: string, to: string}>>  $misheard
     */
    private function suggestMisheard(Transcript $transcript, array $misheard): void
    {
        $transcript->changeMeta(fn (array $meta, Transcript $fresh): array => self::withMisheard($meta, $fresh->segments ?? [], $misheard));
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<array<string, mixed>>  $segments
     * @param  array<int, list<array{from: string, to: string}>>  $misheard
     * @return array<string, mixed>
     */
    private static function withMisheard(array $meta, array $segments, array $misheard): array
    {
        $suggestions = $meta['suggestions'] ?? [];
        $suggestions = is_array($suggestions) ? $suggestions : [];
        $changed = false;
        foreach ($suggestions as $n => $s) {
            if (is_array($s) && ($s['reason'] ?? null) === 'view_check' && ($s['status'] ?? 'open') === 'open') {
                $suggestions[$n]['status'] = 'stale';
                $changed = true;
            }
        }
        $added = 0;
        $seen = [];
        foreach ($misheard as $line => $words) {
            foreach ($words as $word) {
                $from = mb_substr(trim($word['from']), 0, 100);
                $to = mb_substr(trim($word['to']), 0, 100);
                $key = $line."\0".$from;
                if ($added >= self::MAX_VIEW_SUGGESTIONS || $from === '' || $to === '' || $from === $to || isset($seen[$key])
                    || ! str_contains((string) ($segments[$line]['text'] ?? ''), $from)) {
                    continue;
                }
                $seen[$key] = true;
                $suggestions[] = ['line' => (int) $line, 'from' => $from, 'to' => $to, 'reason' => 'view_check', 'status' => 'open'];
                $added++;
                $changed = true;
            }
        }

        return $changed ? [...$meta, 'suggestions' => $suggestions] : $meta;
    }

    /**
     * Roman Urdu word by word (since v1.5) for lines whose Roman Urdu lost words twice: one transliteration per word,
     * kept only when there is exactly one per word and none is empty. Converters without the word-by-word mode, an
     * empty list or a failed request give nothing back (the lines then keep their original words).
     *
     * @param  array<int, string>  $lines
     * @param  array{input: int, output: int}  $tokens
     * @return array<int, string>
     */
    private function romanByWord(array $lines, string $language, array &$tokens, ?string &$model): array
    {
        if ($lines === [] || ! $this->converter instanceof WordByWordConverter) {
            return [];
        }
        $words = array_map(self::wordList(...), $lines);
        try {
            $answer = $this->converter->romanWords($words, $language);
        } catch (Throwable $e) {
            Log::info('Roman Urdu word by word failed', ['error' => mb_substr($e->getMessage(), 0, 200)]);
            if ($e instanceof UnusableAnswer) {
                self::addUsage($tokens, $model, $e->usage);
            }

            return [];
        }
        $tokens['input'] += $answer['input_tokens'];
        $tokens['output'] += $answer['output_tokens'];
        $model = $answer['model'];
        $out = [];
        foreach ($answer['lines'] as $i => $roman) {
            if (isset($words[$i]) && count($roman) === count($words[$i]) && ! in_array('', $roman, true)) {
                $out[$i] = implode(' ', $roman);
            }
        }

        return $out;
    }

    /**
     * The words of a line for the word-by-word mode; a marker ("[unclear: two words]", "[?word]") stays one word.
     *
     * @return list<string>
     */
    public static function wordList(string $text): array
    {
        preg_match_all('/\[[^\]]*\]\S*|\S+/u', trim($text), $m);

        return $m[0];
    }

    /**
     * Adds an answer's [$usage] to the run's [$tokens] (and its model, when it names one).
     *
     * @param  array{input: int, output: int}  $tokens
     * @param  array{input_tokens: int, output_tokens: int, model: string}  $usage
     */
    private static function addUsage(array &$tokens, ?string &$model, array $usage): void
    {
        $tokens['input'] += $usage['input_tokens'];
        $tokens['output'] += $usage['output_tokens'];
        if ($usage['model'] !== '') {
            $model = $usage['model'];
        }
    }

    /**
     * One chunk, split in two when its answer does not fit in one request.
     *
     * @param  array<int, string>  $chunk
     * @param  array{input: int, output: int}  $tokens
     * @param  list<string>  $views
     * @param  array<int, list<array{from: string, to: string}>>  $misheard  the words the model believes were misheard, per line
     * @return array<int, array<string, string>>
     */
    private function convertAll(array $chunk, string $language, array $views, array &$tokens, ?string &$model, array &$misheard): array
    {
        try {
            $answer = $this->converter->convert($chunk, $language, $views);
        } catch (UnusableAnswer $e) {
            // Paid for though it cannot be used: on the run's usage row before it is split or fails.
            self::addUsage($tokens, $model, $e->usage);
            if (! $e instanceof TooLongForOneRequest || count($chunk) < 2) {
                throw $e;
            }
            $half = (int) ceil(count($chunk) / 2);

            return array_replace(
                $this->convertAll(array_slice($chunk, 0, $half, true), $language, $views, $tokens, $model, $misheard),
                $this->convertAll(array_slice($chunk, $half, null, true), $language, $views, $tokens, $model, $misheard),
            );
        }
        $tokens['input'] += $answer['input_tokens'];
        $tokens['output'] += $answer['output_tokens'];
        $model = $answer['model'];
        foreach ($answer['misheard'] ?? [] as $line => $words) {
            foreach ($words as $word) {
                $misheard[(int) $line][] = $word;
            }
        }

        return $answer['lines'];
    }

    /**
     * Lines in order, cut into chunks of about [CHUNK_CHARS] characters.
     *
     * @param  array<int, string>  $lines
     * @return list<array<int, string>>
     */
    public static function chunks(array $lines): array
    {
        $chunks = [];
        $current = [];
        $size = 0;
        foreach ($lines as $i => $text) {
            $length = mb_strlen($text);
            if ($current !== [] && $size + $length > self::CHUNK_CHARS) {
                $chunks[] = $current;
                $current = [];
                $size = 0;
            }
            $current[$i] = $text;
            $size += $length;
        }
        if ($current !== []) {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /** The view [$transcript] is shown in: its default view once it is made, else null (the original words). */
    public function shownView(Transcript $transcript): ?string
    {
        $state = $this->state($transcript);

        return $state['status'] === 'ready' && $state['default'] !== 'original' && is_array($state[$state['default']] ?? null) ? $state['default'] : null;
    }

    /**
     * The view's text for each segment (aligned), or null when that view is not ready.
     *
     * @return list<string|null>|null
     */
    public function textsFor(Transcript $transcript, string $view): ?array
    {
        $state = $this->state($transcript);

        return $state['status'] === 'ready' ? ($state[$view] ?? null) : null;
    }

    /**
     * @param  array<string, mixed>  $views
     */
    private function remember(Transcript $transcript, array $views): void
    {
        $fresh = EngineRun::transcript($transcript->id);
        if ($fresh === null) {
            return;
        }
        $fill = ['meta' => [...($fresh->meta ?? []), 'views' => $views]];
        // Ready views are searchable too: Roman Urdu and Urdu letters find the call (folded like the transcript). A kept
        // comparison run is never searched.
        if (($views['status'] ?? null) === 'ready' && ! $fresh instanceof EngineRun) {
            $texts = [$fresh->searchable()];
            foreach (array_keys(self::VIEWS) as $view) {
                $texts[] = implode("\n", array_filter((array) ($views[$view] ?? []), 'is_string'));
            }
            $fill['search_text'] = UrduText::fold(implode("\n", array_filter($texts)));
        }
        $fresh->forceFill($fill)->save();
        if ($fresh::class === $transcript::class) { // not a comparison run that moved while its views were made
            $transcript->setRawAttributes($fresh->getAttributes(), true);
        }
    }

    /**
     * One usage row per run (token-priced; no audio minutes), [$reportId]; since launch (2.3) written again with what the
     * run used so far each time it is called.
     *
     * @param  array{input: int, output: int}  $tokens
     */
    private function bill(Transcript $transcript, ?string $model, array $tokens, string $reportId): void
    {
        if ($tokens['input'] + $tokens['output'] === 0) {
            // Nothing was used after all (the first request failed): the worst case written before it goes.
            UsageLedgerEntry::query()->withoutGlobalScopes()->where('report_id', $reportId)->where('transcript_id', $transcript->id)->delete();

            return;
        }
        $session = CaptureSession::withTrashed()->find($transcript->capture_session_id);
        if ($session === null) {
            return;
        }
        [$in, $out] = self::PRICES[$model ?? ''] ?? self::PRICES['claude-opus-5-5'];
        $cost = round(($tokens['input'] * $in + $tokens['output'] * $out) / 1_000_000, 6);
        $row = UsageLedgerEntry::query()->withoutGlobalScopes()->firstOrNew(['user_id' => $session->user_id, 'report_id' => $reportId]);
        $row->fill([
            'workspace_id' => $session->workspace_id,
            'device_id' => $session->device_id,
            'capture_session_id' => $session->id,
            'transcript_id' => $transcript->id,
            'source' => UsageLedgerEntry::SOURCE_SERVER,
            'use_case' => 'show_as',
            'provider' => 'claude',
            'duration_ms' => 0,
            'channels' => 1,
            'billed_ms' => 0,
            'input_tokens' => $tokens['input'],
            'output_tokens' => $tokens['output'],
            'unit_price_usd' => 0,
            'cost_usd' => $cost,
            'billable' => true,
            'model' => $model !== null ? mb_substr($model, 0, 64) : null,
            // When the run began: a run that goes past midnight at the end of a month stays in the month it began in.
            'occurred_at' => $row->occurred_at ?? now(),
        ])->save();
    }

    /**
     * @param  mixed  $map  segment index => text (stored with string keys)
     * @return list<string|null>
     */
    private static function aligned(mixed $map, Transcript $transcript): array
    {
        $map = is_array($map) ? $map : [];
        $out = [];
        foreach (array_keys($transcript->segments ?? []) as $i) {
            $text = $map[(string) $i] ?? $map[$i] ?? null;
            $out[] = is_string($text) ? $text : null;
        }

        return $out;
    }
}
