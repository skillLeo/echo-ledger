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

    /** @var array<string, true> all of them, also "hundred", "thousand" and "point": two of them side by side join as in English */
    public readonly array $english;

    /** @var array<string, int|float> ون, فور, تو: ordinary words too, numbers only beside another one of [$english], a hundred or a thousand */
    public readonly array $englishBeside;

    /** @var array<string, true> اینڈ joins two English numbers behind a hundred or a thousand: سکس ہنڈرڈ اینڈ ففٹی is 650 */
    public readonly array $englishAnd;

    /** @var array<string, int|float> English ordinals in the letters of this language: سکسٹینتھ, فيفتينث */
    public readonly array $loanOrdinal;

    /** @var array<string, true> */
    public readonly array $weak;

    /** @var array<string, true> weak only where a part of the line begins: سو میں نے کہا, "so I said" */
    public readonly array $weakFirst;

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

    /** @var array<string, int|float> ساتھ is "with", and right before a lakh or a thousand سات, seven: nobody says "with lakh" */
    public readonly array $withBeforeScale;

    /** @var array<string, true> not behind these: کے ساتھ لاکھ روپے is "with it a lakh rupees" */
    public readonly array $withNotBehind;

    /** @var array<string, true> سارے is ساڑھے as it sounds, and "all": before 6,000 in digits it is "all" */
    public readonly array $partOrAll;

    /** @var array<string, true> only behind a number or before money: "the LAC unit" is the AC unit */
    public readonly array $scaleBehind;

    /** @var array<string, true> الفان is "the van" too: two thousand only with its hamza or before money */
    public readonly array $dualOrThing;

    /** @var array<string, int|float> عرب is "Arab", and a billion between a number and money */
    public readonly array $scaleBeforeMoney;

    /** @var array<string, int|float> أحد عشر ألفا: a thousand only behind a number, ألفا alone is a company */
    public readonly array $scaleAfter;

    /** @var array<string, true> آلاف, ہزاروں, "thousands": with no number in front nobody said how many */
    public readonly array $scalePlural;

    /** @var array<string, int|float> dozen */
    public readonly array $times;

    /** @var array<string, true> "a few thousand": nobody said how many */
    public readonly array $vague;

    /** @var array<string, true> */
    public readonly array $minus;

    /** @var array<string, int|float> "double five", "triple zero" in a code: how many times */
    public readonly array $again;

    /**
     * What a weak number can count, by the word behind it: these words, or the ending of a plural in a word of at least
     * [min] letters.
     *
     * @var array{numbers: array<string, true>, words: array<string, true>, ends: list<string>, min: int, not: array<string, true>}
     */
    public readonly array $counted;

    /**
     * "this one", "the new one": there "one" names a thing. [beside]: this, which, second. [kind]: new, red, big, behind a
     * word of [the] or where a part of the line begins. [not_after]: "make that one fifty" is 150.
     *
     * @var array<string, array<string, true>>
     */
    public readonly array $thatOne;

    /** @var array{sizes: list<int|float>, words: array<string, true>} a container is twenty or forty foot long */
    public readonly array $foot;

    /** @var array<string, true> Roman Urdu "so" is a hundred only right after a number or before money */
    public readonly array $hundredAfter;

    /** @var array<string, true> ordinary words one letter away from a number word */
    public readonly array $likeNoNumber;

    /** @var array<string, true> ان تیس is "those thirty", سن تیس "listen, thirty": never the first piece of a cut number word */
    public readonly array $cutNotFirst;

    /** @var array<string, true> the second piece of a number, and no word: سٹھ of تری سٹھ */
    public readonly array $cutEnd;

    /** @var array<string, true> */
    public readonly array $half;

    /** @var array<string, true> */
    public readonly array $quarter;

    public readonly Phrases $skip;

    /** @var array<string, string> the number words with every double letter written once, for a slip of the pen: سبعيين */
    private readonly array $once;

    /** @var array<string, true> the weak words in the same form */
    private readonly array $onceWeak;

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
        $this->english = $set('english');
        $this->englishBeside = $map('english_beside');
        $this->englishAnd = $set('english_and');
        $this->loanOrdinal = $map('loan_ordinal');
        $this->weak = $set('weak');
        $this->weakFirst = $set('weak_first');
        $this->and = $set('and');
        $this->point = $set('point');
        $this->partAfter = $map('part_after');
        $this->less = $set('part_less');
        $this->prefixPart = $map('prefix_part');
        $this->prefixAlone = $map('prefix_alone');
        $this->beforeScale = $map('before_scale');
        $this->withBeforeScale = $map('with_before_scale');
        $this->withNotBehind = $set('with_not_behind');
        $this->partOrAll = $set('part_or_all');
        $this->scaleBehind = $set('scale_behind');
        $this->dualOrThing = $set('dual_or_thing');
        $this->scaleBeforeMoney = $map('scale_before_money');
        $this->scaleAfter = $map('scale_after');
        $this->scalePlural = $set('scale_plural');
        $this->times = $map('times');
        $this->vague = $set('vague');
        $this->minus = $set('minus');
        $this->again = $map('again');
        $list = fn (string $key, string $part): array => array_fill_keys($this->words($src[$key][$part] ?? []), true);
        $this->counted = [
            'numbers' => $list('counted', 'numbers'),
            'words' => $list('counted', 'words'),
            'ends' => $this->words($src['counted']['ends'] ?? []),
            'min' => (int) ($src['counted']['min'] ?? 0),
            'not' => $list('counted', 'not'),
        ];
        $this->thatOne = [
            'beside' => $list('that_one', 'beside'),
            'kind' => $list('that_one', 'kind'),
            'the' => $list('that_one', 'the'),
            'not_after' => $list('that_one', 'not_after'),
        ];
        $this->foot = ['sizes' => $src['foot']['sizes'] ?? [], 'words' => $list('foot', 'words')];
        $this->hundredAfter = $set('hundred_after');
        $this->likeNoNumber = $set('like_no_number');
        $this->cutNotFirst = $set('cut_not_first');
        $this->cutEnd = $set('cut_end');
        $this->half = $set('half');
        $this->quarter = $set('quarter');
        $this->skip = new Phrases(array_fill_keys(array_map('strval', $src['skip_phrases']), true), $lang, $data['not_in']);

        // In the order of the file: of two spellings of one number the first one counts.
        $once = [];
        foreach (['value', 'hundreds', 'scale', 'dual_scale', 'joined_scale', 'times'] as $key) {
            foreach ($src[$key] ?? [] as $word => $value) {
                $word = Text::fold((string) $word, $lang);
                $once[self::lettersOnce($word)][] = [$word, $value];
            }
        }
        // Not where the short form stands for two different numbers.
        $once = array_filter($once, static fn (array $words): bool => count(array_unique(array_map(Text::key(...), array_column($words, 1)))) === 1);
        $this->once = array_map(static fn (array $words): string => $words[0][0], $once);
        $this->onceWeak = array_fill_keys(array_map(static fn (int|string $w): string => self::lettersOnce((string) $w), array_keys($this->weak)), true);
    }

    /** The number word a slip of the pen stands for: وسبعيين, الااف. Not اللف, "the turn". */
    public function slip(string $word): ?string
    {
        $short = self::lettersOnce($word);
        if ($short === $word || mb_strlen($word) < 4 || str_starts_with($word, 'الل') || isset($this->likeNoNumber[$word])) {
            return null; // تتسع, "it seats"
        }

        return $this->once[$short] ?? null;
    }

    /**
     * An ordinary word too: "one", دو, "sat". A slip is weak when it could be a slip of such a word; a number word of the
     * list itself is no slip ("saat" is seven, although "sat" is weak).
     */
    public function isWeak(string $word): bool
    {
        if (isset($this->weak[$word])) {
            return true;
        }
        $listed = isset($this->value[$word]) || isset($this->hundreds[$word]) || isset($this->scale[$word]) || isset($this->dual[$word])
            || isset($this->joined[$word]) || isset($this->times[$word]);

        return ! $listed && $this->slip($word) !== null && isset($this->onceWeak[self::lettersOnce($word)]);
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
