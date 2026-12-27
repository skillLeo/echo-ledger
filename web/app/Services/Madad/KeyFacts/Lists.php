<?php

namespace App\Services\Madad\KeyFacts;

/** The shared lists that are the same for every language, folded once per process. */
final class Lists
{
    private static ?self $lists = null;

    /** @var array<string, true> "ninety or nineteen dollars": the unit belongs to both, also when the first is the bigger one */
    public readonly array $or;

    /** @var array<string, true> */
    public readonly array $between;

    /** @var array<string, array{0: string, 1: int|float}> hour => [minute, 60]: 90 minutes are an hour and a half; a month is no number of days */
    public readonly array $lengths;

    /** @var array<string, true> money with three digits after its point: 12.500 KWD is twelve and a half */
    public readonly array $threeDecimals;

    /** @var array<string, list<string>> */
    public readonly array $twoMeanings;

    /** @var array<string, array<string, true>> the verbs beside a "kal": future, past, done, plan, unclear_after */
    public readonly array $kal;

    /** @var array<string, true> */
    private readonly array $sameMoney;

    /** @var array<string, mixed> language => the numbers that sound alike: [[7, 9], [15, 50]] */
    private readonly array $alike;

    /** @var array<string, array<string, list<list<string>>>> kind => language => the names that sound alike: June and July */
    private readonly array $alikeNames;

    private function __construct()
    {
        $d = Book::data();
        $folded = static fn (array $list, string $lang): array => array_fill_keys(array_map(static fn (int|string $w): string => Text::fold((string) $w, $lang), $list), true);
        $this->or = $folded(['or', 'أو', 'او', 'ولا', 'یا', 'ya'], 'ar');
        $this->between = $folded($d['range_link']['between'], 'ar');
        $this->lengths = $d['units']['duration_length'];
        $this->threeDecimals = array_fill_keys($d['units']['three_decimals'], true);
        $this->twoMeanings = $d['when']['two_meanings'];
        $this->kal = array_map(
            static fn (array $list): array => $folded($list, 'ur'),
            array_intersect_key($d['when']['kal_verbs'], array_flip(['future', 'past', 'done', 'plan', 'unclear_after'])),
        );
        $money = [];
        foreach ($d['units']['same_currency'] as [$x, $y]) {
            $money[$x."\0".$y] = $money[$y."\0".$x] = true;
        }
        $this->sameMoney = $money;
        $this->alike = $d['confusable'];
        $this->alikeNames = array_filter($d['confusable_names'], is_array(...));
    }

    public static function all(): self
    {
        return self::$lists ??= new self;
    }

    /** After another folder of tables was chosen. */
    public static function forget(): void
    {
        self::$lists = null;
    }

    /**
     * The numbers of a language that sound alike; null for one without a list.
     *
     * @return list<list<int|float>>|null
     */
    public function alike(string $lang): ?array
    {
        $pairs = $this->alike[$lang] ?? null;

        return is_array($pairs) ? $pairs : null;
    }

    /** Two weekdays or two months that sound alike: Tuesday and Thursday. */
    public function namesAlike(string $kind, string $lang, string $x, string $y): bool
    {
        return array_any($this->alikeNames[$kind][$lang] ?? [], static fn (array $names): bool => in_array($x, $names, true) && in_array($y, $names, true));
    }

    /** The same currency, or two names of one: SAR and riyal, rupee and nothing. */
    public function sameMoney(?string $a, ?string $b): bool
    {
        return $a === $b || isset($this->sameMoney[$a."\0".$b]);
    }
}
