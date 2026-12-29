<?php

namespace App\Services\Madad\KeyFacts;

use RuntimeException;

/**
 * The shared word lists (number_words.json, the one file every reader uses), and everything that is the same for all
 * languages folded for one language. Read once per process.
 */
final class Book
{
    /** Where the shared tables are: resources/madad/data (a byte-identical copy of services/madad-core/data). */
    private static ?string $dir = null;

    /** @var array<string, mixed>|null */
    private static ?array $data = null;

    /** @var array<string, self> */
    private static array $books = [];

    /** The languages with their own word lists. */
    private const LANGS = ['ar', 'ur', 'ur-Latn', 'en'];

    /** @var array<string, string>|null "ara" => "ar" */
    private static ?array $languages = null;

    /** The end of a word in [isOther], a sign that no list has and that is left out of every text. */
    public const OTHER = "\u{200b}";

    /** @var array<string, true> اسے, منڈی, غداء: written like this they are other words than the listed ones they fold to */
    private readonly array $otherWords;

    public readonly Words $words;

    public readonly Words $en;

    /** @var array<string, Phrases> */
    private readonly array $phrases;

    /** @var array<string, array<string, true>> folded words by the name of their list */
    private readonly array $sets;

    /** @var list<string> what makes a word its opposite: un-, غير */
    public readonly array $notPrefix;

    /** @var list<array{0: Phrases, 1: array<string, int>}> paisa, fils, cents: the words, and how many of them make one of each money */
    public readonly array $smallMoney;

    /** @var array<string, string> الساعة 5 م and 5 ص: pm and am */
    public readonly array $clockLetter;

    public static function useDirectory(string $dir): void
    {
        self::$dir = rtrim($dir, '/');
        self::$data = null;
        self::$books = [];
        self::$languages = null;
        Lists::forget();
        AsHeard::forget();
        ShortAnswers::forget();
    }

    public static function directory(): string
    {
        if (self::$dir !== null) {
            return self::$dir;
        }

        // web/resources/madad/data, found from here so it reads the same with or without the framework booted.
        return dirname(__DIR__, 4).'/resources/madad/data';
    }

    /**
     * A shared table by name (number_words, key_facts, …).
     *
     * @return array<string, mixed>
     */
    public static function table(string $name): array
    {
        $path = self::directory().'/'.$name.'.json';
        $json = is_file($path) ? file_get_contents($path) : false;
        $table = $json === false ? null : json_decode($json, true);
        if (! is_array($table)) {
            throw new RuntimeException("The shared table {$name}.json is missing or broken.");
        }

        return $table;
    }

    /** @return array<string, mixed> */
    public static function data(): array
    {
        return self::$data ??= self::table('number_words');
    }

    /**
     * The language of a tag as the engines write it: "ar-AE", "ar_SA", "ara" and "Arabic" are "ar", "ur-Latn-PK" is
     * "ur-Latn". A language without its own word lists stays as it is.
     */
    public static function language(string $tag): string
    {
        if (in_array($tag, self::LANGS, true)) {
            return $tag;
        }
        self::$languages ??= array_merge(...array_map(
            static fn (string $lang): array => array_fill_keys(array_map('strval', self::data()['languages'][$lang] ?? []), $lang),
            self::LANGS,
        ));
        $parts = preg_split('/[-_]/', $tag) ?: [''];
        $lang = self::$languages[mb_strtolower($parts[0], 'UTF-8')] ?? null;
        if ($lang === 'ur' && in_array('latn', array_map(strtolower(...), array_slice($parts, 1)), true)) {
            return 'ur-Latn';
        }

        return $lang ?? $tag;
    }

    /** The book of a language; one without its own lists reads with the English ones. */
    public static function for(string $lang): self
    {
        $lang = self::language($lang);
        $lang = in_array($lang, self::LANGS, true) ? $lang : 'en';

        return self::$books[$lang] ??= new self($lang);
    }

    /** @var array{from: int|float, words: array<string, string>, only_before: array<string, array<string, true>>, round: array{int|float, int|float}} "reels" behind 1,000 or more: riyals */
    public readonly array $lateMoney;

    /** @var array{letter: string, behind: array<string, true>} 7 ليونيو: the letter in the month's own word, and what stands before the day */
    public readonly array $monthJoined;

    /** @var array<string, array<string, true>> "in May", "by March", في جون: behind these words they are the month */
    public readonly array $monthSureAfter;

    /** @var list<array{side: int, turns: bool, number: bool, words: Phrases}> how a text says a limit; side 0 is 5,000 or more, 1 is 5,000 or less */
    public readonly array $limits;

    /** @var array{0: Phrases, 1: Phrases} beside a number these say as much as "not less than" and "not more than": تک, "only" */
    public readonly array $limitSays;

    /** @var list<array{0: Phrases, 1: Phrases}> before and after: a translation must not turn them round */
    public readonly array $turned;

    /** @var array<string, array<string, true>> how a translation may say the time of a prayer: "in the afternoon" */
    public readonly array $prayerSaid;

    /** A "not" written into its verb, told by the beginning and the ending: ماقدرنا, لاتسلم, مايدفعون, مانقدرش. */
    private readonly ?string $notInVerb;

    /**
     * Whether a word is another one than the listed word with the same letters. A vowel sign that is not in the list changes
     * nothing: اِسے is اسے, but اسی is not اِسی.
     */
    public function isOther(string $text): bool
    {
        return $this->otherWords !== [] && (isset($this->otherWords[$text]) || isset($this->otherWords[(string) preg_replace('/['.Text::MARKS.']/u', '', $text)]));
    }

    private function __construct(public readonly string $lang)
    {
        $d = self::data();
        $u = $d['units'];
        $w = $d['when'];
        $m = $d['meaning'];
        $perhaps = $d['perhaps_another'];
        $notIn = $d['not_in'];
        $true = static fn (array $list): array => array_fill_keys(array_map('strval', $list), true);
        $this->otherWords = $true($d['other_words'][$lang] ?? []);
        $to = static fn (array $list, string $value): array => array_fill_keys(array_map('strval', $list), $value);
        $make = static fn (array $table): Phrases => new Phrases($table, $lang, $notIn);
        // The list of this language and the English one: an Urdu speaker says "not" and "until" too.
        $both = static fn (array $lists): array => array_merge($lang === 'en' ? [] : $lists[$lang] ?? [], $lists['en'] ?? []);
        // A "not" written into the next word or the one before (ماندفع, نہیںہے), and "not" only right before a word (نا کریں).
        $joined = $rough = $apart = [];
        foreach ($m['joined_not'][$lang] ?? [] as $group) {
            foreach ($group['first'] as $first) {
                foreach ($group['then'] as $then) {
                    if ($group['apart'] ?? false) {
                        $apart[] = $first.' '.$then;
                    } elseif ($group['rough'] ?? false) {
                        $rough[] = $first.$then; // a form that people do not write: مموافق
                    } else {
                        $joined[] = $first.$then;
                    }
                }
            }
        }
        $this->words = new Words($lang, $d);
        $this->en = $lang === 'en' ? $this->words : new Words('en', $d);
        $this->phrases = [
            'currency' => $make(self::flip($u['currency'])),
            'currency_dual' => $make($u['currency_dual']),
            'percent' => $make($true($u['percent'])),
            'duration' => $make(self::flip($u['duration'])),
            'duration_dual' => $make($u['duration_dual']),
            // a half, a third: in percent; and the words about paying that must stand beside it
            'payment_part' => $make($m['part_of_payment']['parts']),
            'payment' => $make($true($m['part_of_payment']['beside'])),
            'clock_before' => $make($true(array_slice($u['clock_before'], 0, 2))),
            'clock_after' => $make($true($u['clock_after'])),
            'clock_named' => $make($u['clock_named']), // midnight, noon: a time without a number
            'clock_hours' => $make($lang === 'ar' ? $u['clock_hours'] : []), // الساعة السابعة: the hours by their names
            'am' => $make($to($u['am'], 'am')),
            'pm' => $make($to($u['pm'], 'pm')),
            'night' => $make($to($u['night'], 'night')),
            'weekday' => $make(self::flip($w['weekday'])),
            'month' => $make(self::flip($w['month'])),
            'per' => $make(self::flip($w['per'])),
            'per_after_amount' => $make(self::flip($w['per_after_amount']['words'])),
            'per_before_money' => $make(self::flip($w['per_before_money']['words'])), // دن کے in دن کے پانچ ہزار روپے
            'of_month' => $make($true($w['of_month']['words'])), // "of the month", من كل شهر: the number before it is a day
            'day' => $make(self::flip($w['day_word'])),
            'prayer' => $make(self::flip($w['prayer'])),
            'event' => $make(self::flip($w['event'])),
            'before' => $make($to($w['before'], 'before')),
            'after' => $make($to($w['after'], 'after')),
            'past_ur' => $make($true($w['clock_minutes']['ur_past'])),
            'to_ur' => $make($true($w['clock_minutes']['ur_to'])),
            'maybe_not' => $make($true($both($m['maybe_not']['words']))),
            'until' => $make($true($m['maybe_not']['until'][$lang] ?? [])),
            'not_skip' => $make($true($both($m['negation_skip']))),
            'not_before' => $make($true($apart)),
            // "not only", ما عليك أمر: the other language may say it without a "not"; "no problem" only as a part of its own
            'polite_not' => $make($true($m['polite_not']['words'])),
            'polite_not_alone' => $make($true($m['polite_not']['alone'])),
            'no_limit' => $make($true($m['limits']['neither'])),
            'answer' => $make(self::flip($m['answer'])),
            'answer_alone' => $make($true($m['answer_alone']['words'])), // "we'll see": an answer only with little else around it
            'answer_short' => $make($true($m['answer_short']['words'])), // إي, زين, خلاص: a yes only as a part of the line for itself
            'but' => $make($true($m['answer_but']['words'])),
            'except' => $make($true($both($m['except']['words']))),
            'except_soft' => $make($true($both($m['except']['soft']))), // "apart from", کے علاوہ: may be said without one
            'except_skip' => $make($true($both($m['except']['skip']))), // اس کے علاوہ is "besides"
            'change_please' => $make($true($m['change_it']['please'])), // غير السعر من فضلك is "change the price, please"
            'nobody' => $make($true($both($m['nobody']['words']))),
            'nobody_first' => $make($true($both($m['nobody']['first']))), // ولا ريال, only where a part of the line begins
        ];
        $this->smallMoney = array_values(array_map(
            static fn (array $money): array => [$make($true($money['words'])), $money['in']],
            array_filter($u['small_money'], is_array(...)),
        ));
        $this->clockLetter = array_combine(
            array_map(static fn (int|string $letter): string => Text::fold((string) $letter, $lang), array_keys($u['clock_letter'][$lang] ?? [])),
            array_values($u['clock_letter'][$lang] ?? []),
        );

        $other = array_map('strval', $notIn[$lang] ?? []);
        $folded = static fn (array $list): array => array_fill_keys(array_map(static fn (string $x): string => Text::fold($x, $lang), array_values(array_diff(array_map('strval', $list), $other))), true);
        $all = static fn (array $list): array => array_fill_keys(array_map(static fn (int|string $x): string => Text::fold((string) $x, $lang), $list), true);
        $this->lateMoney = [
            'from' => $u['late_money']['from'],
            'words' => array_combine(
                array_map(static fn (string $word): string => Text::fold($word, $lang), array_keys($u['late_money']['words'])),
                array_values($u['late_money']['words']),
            ),
            'only_before' => array_map($all, $u['late_money']['only_before']),
            'round' => $u['late_money']['round'],
        ];
        $link = $w['month_link']['joined'][$lang] ?? ['letter' => '', 'behind' => []];
        $this->monthJoined = ['letter' => $link['letter'], 'behind' => $all($link['behind'])];
        $sure = $w['month_needs_day']['sure_after'][$lang] ?? [];
        $this->monthSureAfter = array_combine(array_map(static fn (string $word): string => Text::fold($word, $lang), array_keys($sure)), array_map($folded, array_values($sure)));
        $limits = $m['limits'];
        $this->limits = array_map(static fn (array $group): array => [
            'side' => $group['side'] === 'most' ? 1 : 0,
            'turns' => $group['turns'] ?? false, // "not more than"; there is no "not at least"
            'number' => $group['number'] ?? false,
            'words' => $make($true($group['words'])),
        ], $limits['groups']);
        $this->limitSays = [$make($true($limits['says']['least'])), $make($true($limits['says']['most']))];
        $this->turned = array_map(static fn (array $pair): array => [$make($true($pair[0])), $make($true($pair[1]))], $m['turned']['pairs']);
        $this->prayerSaid = array_map($folded, array_filter($w['prayer_said'], is_array(...)));
        $verb = $m['not_in_verb'][$lang] ?? null;
        $this->notInVerb = $verb === null ? null : self::verbs($verb, $lang);
        $urdu = str_starts_with($lang, 'ur');
        $this->sets = [
            'per_not_before' => $folded($w['per_after_amount']['not_before']),
            'per_not_after_word' => $folded($w['per_not']['after']),
            'per_not_before_word' => $folded($w['per_not']['before']),
            // words that an engine writes in the same way for two things
            'perhaps_to' => $folded($perhaps['to']),
            // the first word of "كل ما", "whenever", and the others that end in ما and hold no "not"
            'not_skip_ma' => $folded(array_map(static fn (string $x): string => explode(' ', $x)[0], array_values(array_filter($m['negation_skip']['ar'], static fn (string $x): bool => preg_match('/^\S+ ما$/u', $x) === 1)))),
            'perhaps_after' => $folded($perhaps['after']),
            'perhaps_not' => $folded($perhaps['not']),
            'perhaps_most' => $folded($perhaps['most']),
            'perhaps_nor' => $folded($perhaps['nor']),
            'perhaps_coming' => $folded($perhaps['coming']),
            'perhaps_wale' => $folded($perhaps['wale']),
            'perhaps_works' => $folded($perhaps['works']),
            'perhaps_fourth' => $folded($perhaps['fourth']),
            'perhaps_half' => $folded($perhaps['half']),
            'perhaps_past' => $folded($perhaps['past']),
            'perhaps_may' => $folded($perhaps['may']),
            'perhaps_minutes' => $folded($perhaps['minutes']),
            'perhaps_delay' => array_fill_keys($perhaps['delay'], true), // exactly as it is written
            'one_unit_after' => $folded($w['one_unit_after'][$lang] ?? []),
            'never_one' => $folded($w['never_one'][$lang] ?? []),
            'total_always' => $folded($w['kal_total']['always']),
            'total_before_number' => $folded($w['kal_total']['before_number']),
            'total_how_many' => $folded($w['kal_total']['how_many']),
            'total_clock' => $folded($w['kal_total']['clock']),
            'total_comes_to' => $folded($w['kal_total']['comes_to']),
            'total_is' => $folded($w['kal_total']['is']),
            'total_will_be' => $folded($w['kal_total']['will_be']),
            'total_said' => $folded($w['kal_total']['said'][$lang] ?? []),
            'event_after' => $folded($w['event_near']['after']),
            'event_before' => $folded($w['event_near']['before']),
            'event_not_before' => $folded($w['event_near']['not_before']),
            'event_always' => $true($w['event_near']['always']), // Ramadan and the quarters of a year need no such word
            'past' => $folded($w['clock_minutes']['past']),
            'to' => $folded($w['clock_minutes']['to']),
            // half past, quarter to; all but "to" also in other letters: ہاف پاسٹ
            'part_of_hour_half' => $folded($w['clock_minutes']['parts']['half']),
            'part_of_hour_quarter' => $folded($w['clock_minutes']['parts']['quarter']),
            'part_of_hour_past' => $folded($w['clock_minutes']['parts']['past']),
            'part_of_hour_to' => $folded($w['clock_minutes']['parts']['to']),
            'time_near' => $folded($w['time_near']['words']),
            'no_hour' => $folded($w['no_hour']['words']), // "the euro is at 4.10": a rate
            // march, may; in Arabic جون is a man's name
            'month_needs_day' => $folded([...$w['month_needs_day']['any'], ...($w['month_needs_day'][$lang] ?? [])]),
            'month_first' => $folded($w['month_first']['then']), // what may follow the day in "March 5"
            // شهر in "شهر ثلاثة" (Urdu شہر is a city), what it does not follow there (كل), and what stands between a day and its month
            'month_word' => $lang === 'ar' ? $folded($w['month_by_number']['words']) : [],
            'month_word_not_after' => $folded($w['month_by_number']['not_after']),
            'month_said' => $folded([...$w['month_by_number']['words'], ...$w['month_by_number']['other']]), // "month 3", for شهر 3
            'month_link' => $folded($w['month_link']['words']),
            'year_word' => $folded($w['year_word']['words']), // 21 أغسطس سنة 2026
            // یکم is always the first of a month, پہلی before a month or تاریخ
            'first_day' => $folded($w['first_day']['always']),
            'first_day_before_month' => $folded($w['first_day']['before_month']),
            'date_word' => $folded($w['date_word']['words']),
            // "on" in "on the third", and what an ordinal can count ("the fifth floor"): then it is no day
            'ordinal_day_after' => $folded($w['ordinal_day']['after']),
            'ordinal_not_before' => $folded($w['ordinal_day']['not_before']),
            // the words before and after a number that can be an hour: "at 3", تین سے
            'plain_hour_after' => $folded($u['clock_plain']['before']),
            'plain_hour_before' => $folded($u['clock_plain']['after']),
            // the Arabic hour without الساعة: what stands before it (surely, often, and not behind these), its forms, "to",
            // and what may follow it
            'hour_sure' => $folded($u['hour_plain']['sure']),
            'hour_open' => $folded($u['hour_plain']['open']),
            'hour_not_after' => $folded($u['hour_plain']['not_after']),
            'hour_words' => $folded($u['hour_plain']['words']),
            'hour_to' => $folded($u['hour_plain']['to']),
            'hour_then' => $folded($u['hour_plain']['then']),
            'clock_third' => $folded($u['clock_third']['words']), // وتلت behind an hour: a third of it, 20 minutes
            // ہفتہ is Saturday and a week: the word, what follows a Saturday, what stands before a week, and what may stand
            // between a Saturday and another day
            'saturday' => $urdu ? $folded($w['saturday_or_week']['words']) : [],
            'saturday_then' => $urdu ? $folded($w['saturday_or_week']['then']) : [],
            'saturday_not_after' => $urdu ? $folded($w['saturday_or_week']['not_after']) : [],
            'saturday_between' => $urdu ? $folded($w['saturday_or_week']['between']) : [],
            'range' => $folded($d['range_link']['words']),
            'range_from' => $folded($d['range_link']['from']), // "from", "between": such a range is meant as one
            'price_before' => $all($u['late_money']['price_before']),
            // words that make another number of the one beside them: ثمن, "eight" and "price"
            'breath_eight' => $all($d['one_breath']['eight']),
            'breath_whole' => $all($d['one_breath']['whole']),
            'breath_few' => $all($d['one_breath']['few']),
            'breath_the_one' => $all($d['one_breath']['the_one']),
            'breath_not_one' => $all($d['one_breath']['not_one']),
            'breath_owner' => $all($d['one_breath']['owner']),
            // what may stand before a bare thousand and is no number that was misheard
            'breath_known' => $all([...$d['one_breath']['before_one'], ...$u['late_money']['price_before'], ...$u['late_money']['price_behind'], ...$u['late_money']['price_between'],
                ...$d['numbers']['ar']['own_number']]),
            'own_number' => $all($d['numbers']['ar']['own_number']),
            'breath_oh' => $all($d['one_breath']['oh']),
            'breath_to_six' => $all($d['one_breath']['to_six']),
            'breath_zero' => $all($d['one_breath']['zero']),
            'breath_paid_with' => $all($d['one_breath']['paid_with']),
            'breath_verb' => $all($d['one_breath']['verb']),
            'breath_or' => $all($d['one_breath']['or']),
            'breath_measure' => $all($d['one_breath']['measure']),
            'breath_with' => $all($d['one_breath']['with']),
            'breath_with_behind' => $all($d['one_breath']['with_behind']),
            'breath_hour_behind' => $all($d['one_breath']['hour_behind']),
            'breath_year_behind' => $all($d['one_breath']['year_behind']),
            'breath_first_days' => $all($d['one_breath']['first_days']),
            'breath_ke' => $all($d['one_breath']['ke']),
            'breath_near_half' => $all($d['one_breath']['near_half']),
            'breath_near_dedh' => $all($d['one_breath']['near_dedh']),
            'breath_sau' => $all($d['one_breath']['sau']),
            'breath_near_quarter' => $all($d['one_breath']['near_quarter']),
            'breath_behind_part' => $all($d['one_breath']['behind_part']),
            'breath_second_price' => $all($d['one_breath']['second_price']),
            'whole_price' => $folded($u['whole_price']['words']), // لهذا المشروع, مع الضريبة: a price in two pieces is one
            'not' => $all($both($m['negation'])),
            'not_joined' => $all($joined),
            'not_rough' => $all($rough),
            'not_in_verb_never' => $all($verb['never'] ?? []), // words that only look like one
            'not_in_verb_not_after' => $all($verb['not_after'] ?? []), // كل ماندفع is "whatever we pay"
            // علي ما بيجي is "Ali is not coming": the name as it is written, and what makes it "as it seems"
            'name_before_not' => array_fill_keys($m['name_before_not']['names'][$lang] ?? [], true),
            'as_it_seems' => $all($m['name_before_not']['not_before'][$lang] ?? []),
            'not_listed' => $folded($m['not_prefix']['listed']),
            'change_what' => $folded($m['change_it']['what']),
            'change_to' => $folded($m['change_it']['to']),
            'change_for' => $folded($m['change_it']['for']), // غيّر لي, "change it for me"
            'reply_no' => $folded($m['reply_no']['words']),
            'reply_then' => $folded($m['reply_no']['then']),
            'only' => $folded($m['maybe_not']['only'][$lang] ?? []),
            'include' => $folded($m['maybe_not']['include']),
            'accepts' => $folded($m['answer_with_value']['words']),
            'asks' => $folded($m['answer_asks']['words']),
            'buts' => $folded($m['answer_but']['words']),
            'but_next' => $folded($m['answer_but']['next']), // پر is a "but" only right behind the yes or where a part of the line begins
            'answer_short_with' => $folded($m['answer_short']['with']),
            'except_but' => $folded($m['except']['but']), // "every day but Friday", in the other language
            'answer_short_question' => $folded($both($m['answer_short']['question'])),
            'point_not_after' => $folded($m['point_not_after']['words']),
            'limit_clause' => $folded($limits['clause'][$lang]), // "but", an Urdu ہے: a "not" does not reach over them to a limit
            // what may stand in one word with digits, before them (و50, رقم5) and behind them (3rd, 5kg, 5م)
            'before_digits' => $folded($m['with_digits']['before']),
            'after_digits' => $folded($m['with_digits']['after']),
        ];
        $this->notPrefix = array_map('strval', array_keys($all($m['not_prefix'][explode('-', $lang)[0]])));
    }

    /**
     * The words with a "not" in their verb: one of `first`, then the verb of today with its person (and "will" before that,
     * where the group has it) or the one of the past, its ending, for whom, and one of `last`.
     *
     * @param  array<string, mixed>  $verb
     */
    private static function verbs(array $verb, string $lang): string
    {
        $any = static fn (array $list): string => '(?:'.implode('|', array_map(static fn (string $x): string => preg_quote(Text::fold($x, $lang), '/'), $list)).')';
        $ends = array_filter($verb['past_ends'], static fn (string $x): bool => $x !== '');
        $now = $any($verb['person']).$any($verb['now']).$any($verb['now_ends']);
        $past = $any($verb['past']).$any($verb['past_ends']).'|'.$any($verb['past_with_end']).$any($ends); // شف is a past only with an ending: شفنا
        $groups = array_map(static fn (array $group): string => $any($group['first'])
            .'(?:'.($group['will'] ? $any($verb['will']).'?' : '').$now.($group['past'] ? '|'.$past : '').')'
            .$any($verb['whom']).$any($group['last']), $verb['groups']);

        return '/^(?:'.implode('|', $groups).')$/Du';
    }

    /** ماندفع, ماقدرنا, نہیںہے: a "not" inside the word, as people write it. */
    public function hasNotInside(string $word): bool
    {
        return $this->has('not_joined', $word)
            || ($this->notInVerb !== null && preg_match($this->notInVerb, $word) === 1 && ! $this->has('not_in_verb_never', $word));
    }

    /**
     * The phrase of a list at token [$i]: [value, number of tokens], or null.
     *
     * @param  list<Token>  $toks
     * @return array{0: mixed, 1: int}|null
     */
    public function at(string $name, array $toks, int $i, bool $strip = false): ?array
    {
        return $this->phrases[$name]->at($toks, $i, $strip);
    }

    /** A folded word stands in a flat list. */
    public function has(string $list, string $word): bool
    {
        return isset($this->sets[$list][$word]);
    }

    /**
     * {name: [words]} → {word: name}; names stay words ("1" is January, not the number 1).
     *
     * @param  array<int|string, array<int|string>>  $table
     * @return array<string, string>
     */
    public static function flip(array $table): array
    {
        $out = [];
        foreach ($table as $name => $words) {
            foreach ($words as $word) {
                $out[(string) $word] = (string) $name;
            }
        }

        return $out;
    }
}
