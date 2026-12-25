<?php

namespace App\Services\Madad\KeyFacts;

/** The number words of one language, folded. */
final class Words
{
    /** @var array<string, int|float> */
    public readonly array $value;

    /** @var array<string, true> */
    public readonly array $hundred;

    /** @var array<string, int|float> */
    public readonly array $hundreds;

    /** @var array<string, int|float> */
    public readonly array $scale;

    /** @var array<string, int|float> */
    public readonly array $dual;

    /** @var array<string, int|float> the number and its thousand in one word: سبعتالاف */
    public readonly array $joined;

    /** @var array<string, int|float> */
    public readonly array $ordinal;

    /** @var array<string, true> ordinals that are ordinary words when they stand alone: "the first time" */
    public readonly array $ordinalWeak;

    /** @var list<string> endings that make an ordinal of a number word: پندرہ + ویں */
    public readonly array $ordinalEnd;

    /** @var list<string> English numbers in other letters: engines spell them in many ways */
    public readonly array $loan;

    /** @var array<string, true> */
    public readonly array $weak;

    /** @var array<string, true> */
    public readonly array $and;

    /** @var array<string, true> */
    public readonly array $point;

    /** @var array<string, int|float> */
    public readonly array $partAfter;

    /** @var array<string, true> */
    public readonly array $less;

    /** @var array<string, int|float> */
    public readonly array $prefixPart;

    /** @var array<string, int|float> سوا and پون with no number behind them: 1.25 and 0.75 */
    public readonly array $prefixAlone;

    /** @var array<string, int|float> ڈیر, دیر: "one and a half" written like an ordinary word, only before a hundred or a thousand */
    public readonly array $beforeScale;

    /** @var array<string, int|float> عرب is "Arab", and a billion between a number and money */
    public readonly array $scaleBeforeMoney;

    /** @var array<string, int|float> dozen */
    public readonly array $times;

    /** @var array<string, true> "a few thousand": nobody said how many */
    public readonly array $vague;

    /** @var array<string, true> */
    public readonly array $minus;

    /** @var array<string, true> Roman Urdu "so" is a hundred only right after a number */
    public readonly array $hundredAfter;

    /** @var array<string, true> ordinary words one letter away from a number word */
    public readonly array $likeNoNumber;

    /** @var array<string, true> ordinary words that fold to a number word, with their last letter as it is written: ملیں and ملین */
    public readonly array $otherEnd;

    /** @var array<string, true> */
    public readonly array $half;

    /** @var array<string, true> */
    public readonly array $quarter;

    public readonly Phrases $skip;

    /** @var array<string, string> the number words with every double letter written once, for a slip of the pen: سبعيين */
    private readonly array $once;

    /** @param  array<string, mixed>  $data */
    public function __construct(public readonly string $lang, array $data)
    {
        $src = $data['numbers'][$lang];
        $map = fn (string $key): array => $this->map($src[$key] ?? []);
        $set = fn (string $key): array => array_fill_keys($this->words($src[$key] ?? []), true);
        $this->value = $map('value');
        $this->hundred = $set('hundred');
        $this->hundreds = $map('hundreds');
        $this->scale = $map('scale');
        $this->dual = $map('dual_scale');
        $this->joined = $map('joined_scale');
        $this->ordinal = $map('ordinal');
        $this->ordinalWeak = $set('ordinal_weak');
        $this->ordinalEnd = $this->words($src['ordinal_end'] ?? []);
        $this->loan = array_values(array_filter($this->words($src['loan'] ?? []), static fn (string $w): bool => mb_strlen($w) >= 4));
        $this->weak = $set('weak');
        $this->and = $set('and');
        $this->point = $set('point');
        $this->partAfter = $map('part_after');
        $this->less = $set('part_less');
        $this->prefixPart = $map('prefix_part');
        $this->prefixAlone = $map('prefix_alone');
        $this->beforeScale = $map('before_scale');
        $this->scaleBeforeMoney = $map('scale_before_money');
        $this->times = $map('times');
        $this->vague = $set('vague');
        $this->minus = $set('minus');
        $this->hundredAfter = $set('hundred_after');
        $this->likeNoNumber = $set('like_no_number');
        $this->otherEnd = array_fill_keys(array_map(fn (string $w): string => self::ending(Text::fold($w, $lang), $w), array_map('strval', $src['other_end'] ?? [])), true);
        $this->half = $set('half');
        $this->quarter = $set('quarter');
        $this->skip = new Phrases(array_fill_keys(array_map('strval', $src['skip_phrases']), true), $lang, $data['not_in']);

        $once = [];
        foreach ([$this->value, $this->hundreds, $this->scale, $this->dual, $this->joined, $this->times] as $table) {
            foreach ($table as $word => $value) {
                $once[self::lettersOnce((string) $word)][] = [(string) $word, $value];
            }
        }
        // Not where the short form stands for two different numbers.
        $once = array_filter($once, static fn (array $words): bool => count(array_unique(array_map(Text::key(...), array_column($words, 1)))) === 1);
        $this->once = array_map(static fn (array $words): string => $words[0][0], $once);
    }

    /** A folded word with its last letter as it was written, the key of [$otherEnd]. */
    public static function ending(string $word, string $text): string
    {
        return $word."\0".mb_substr($text, -1);
    }

    /** The number word a slip of the pen stands for: وسبعيين, الااف. Not اللف, "the turn". */
    public function slip(string $word): ?string
    {
        $short = self::lettersOnce($word);
        if ($short === $word || mb_strlen($word) < 4 || str_starts_with($word, 'الل')) {
            return null;
        }

        return $this->once[$short] ?? null;
    }

    /** Every double letter written once. */
    private static function lettersOnce(string $word): string
    {
        return preg_replace('/(.)\1+/us', '$1', $word) ?? $word;
    }

    /**
     * @param  array<int|string, mixed>  $table
     * @return array<string, mixed>
     */
    private function map(array $table): array
    {
        $out = [];
        foreach ($table as $word => $value) {
            $out[Text::fold((string) $word, $this->lang)] = $value;
        }

        return $out;
    }

    /**
     * @param  list<int|string>  $list
     * @return list<string>
     */
    private function words(array $list): array
    {
        return array_map(fn (int|string $word): string => Text::fold((string) $word, $this->lang), $list);
    }
}
