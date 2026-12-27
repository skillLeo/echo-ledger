<?php

declare(strict_types=1);

namespace App\Services\Madad\Signing;

use App\Services\Madad\Agreed\PageWords;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;
use RuntimeException;

/**
 * Papers that need an official office: a house or land, a family, a will, a power of attorney, a cheque. No list of words finds all of
 * them, and a list stops work that is none ("Al Noor Real Estate"). So its owner is asked each time before they sign, and a yes stops
 * the paper: its summary stays confirmed. What is found here only stands beside that question, for whoever did not think of it.
 * The words stand in resources/madad/sign/office_papers.json. The mark of whoever read the call is the second way to find one.
 */
final class OfficePaper
{
    public const SUBJECTS = ['property', 'family', 'will', 'attorney', 'cheque'];

    /** What is written behind an Arabic word: my, your, his, two of them, more of them. */
    private const ARABIC_ENDINGS = ['ا', 'ي', 'ك', 'ه', 'ها', 'نا', 'كم', 'هم', 'ين', 'ان', 'ات'];

    /** Letters that only Urdu writes. Without one of them a line in Arabic letters may be Arabic. */
    private const URDU_ONLY = '/[ٹڈڑںےۓہھگچپژکی]/u';

    /** @var array<string, array<string, list<list<string>>>>|null subject => list => its phrases, each as folded words */
    private static ?array $lists = null;

    /** @var list<array<string, list<list<string>>>>|null the lists of page_words.json */
    private static ?array $said = null;

    /**
     * What these [$lines] sound like: one of SUBJECTS, 'marked' when only the mark says so, or null when nothing does.
     *
     * @param  list<array{text: string, lang: string}>  $lines
     */
    public static function subject(array $lines, bool $isMarked = false): ?string
    {
        $found = [];
        foreach ($lines as $line) {
            foreach (self::readAs($line['text'], $line['lang']) as $list) {
                $lang = $list === 'ur-Latn' ? 'en' : $list;
                $tokens = Text::tokens($line['text'], $lang);
                $isEveryday = array_fill_keys(self::places($tokens, self::lists()['not'][$list], $lang), true);
                foreach (self::SUBJECTS as $subject) {
                    if (array_diff_key(array_fill_keys(self::places($tokens, self::lists()[$subject][$list], $lang), true), $isEveryday) !== []) {
                        $found[$subject] = true;
                    }
                }
            }
        }

        return array_find(self::SUBJECTS, static fn (string $subject): bool => isset($found[$subject])) ?? ($isMarked ? 'marked' : null);
    }

    /**
     * The same for what was said in a call: only the clear phrases of page_words.json ("sell the house"), because people speak of
     * their house in many calls about something else.
     *
     * @param  iterable<array{text: string, lang: string}>  $lines
     */
    public static function isInCall(iterable $lines): bool
    {
        self::$said ??= array_values(array_map(static fn (array $lists): array => self::cut($lists), array_filter(PageWords::table()['official_office'], is_array(...))));
        foreach ($lines as $line) {
            foreach (self::readAs($line['text'], $line['lang']) as $list) {
                $lang = $list === 'ur-Latn' ? 'en' : $list;
                $tokens = Text::tokens($line['text'], $lang);
                if (array_any(self::$said, static fn (array $lists): bool => self::places($tokens, $lists[$list] ?? [], $lang) !== [])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The lists a line is read with. What it says about its own language is not enough: people mix them, and an engine errs.
     *
     * @return list<string>
     */
    private static function readAs(string $text, string $lang): array
    {
        $isUrdu = preg_match(self::URDU_ONLY, $text) === 1;

        return ['en', 'ur-Latn', ...($lang === 'ar' || ! $isUrdu ? ['ar'] : []), ...($lang === 'ur' || $isUrdu ? ['ur'] : [])];
    }

    /**
     * The numbers of all tokens that belong to one of [$phrases].
     *
     * @param  list<Token>  $tokens
     * @param  list<list<string>>  $phrases
     * @return list<int>
     */
    private static function places(array $tokens, array $phrases, string $lang): array
    {
        // Every way a word can be read: as it stands, and without the small Arabic words in front of it.
        $forms = array_map(static fn (Token $token): array => $lang === 'ar' ? [$token->word, ...array_column(Text::arabicPrefixes($token->word), 1)] : [$token->word], $tokens);
        $places = [];
        foreach (array_keys($tokens) as $at) {
            foreach ($phrases as $words) {
                foreach ($words as $n => $word) {
                    if (! isset($forms[$at + $n]) || ! self::fits($forms[$at + $n], $word, $lang)) {
                        continue 2;
                    }
                }
                array_push($places, ...range($at, $at + count($words) - 1));
            }
        }

        return $places;
    }

    /** @param  list<string>  $forms */
    private static function fits(array $forms, string $word, string $lang): bool
    {
        if (in_array($word, $forms, true)) {
            return true;
        }
        if ($lang === 'en') {
            return in_array($forms[0], [$word.'s', $word.'es', $word."'s"], true);
        }
        if ($lang !== 'ar') {
            return false;
        }
        // A word that ends in ه writes ت before an ending.
        $stem = str_ends_with($word, 'ه') ? substr($word, 0, -strlen('ه')).'ت' : $word;

        return array_any($forms, static fn (string $form): bool => str_starts_with($form, $stem) && in_array(substr($form, strlen($stem)), self::ARABIC_ENDINGS, true));
    }

    /** @return array<string, array<string, list<list<string>>>> */
    private static function lists(): array
    {
        if (self::$lists !== null) {
            return self::$lists;
        }
        $table = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/resources/madad/sign/office_papers.json'), true, flags: JSON_THROW_ON_ERROR);
        $lists = [];
        foreach ([...self::SUBJECTS, 'not'] as $subject) {
            foreach (['en', 'ar', 'ur', 'ur-Latn'] as $list) {
                // A missing list would let papers through without a word about it.
                is_array($table[$subject][$list] ?? null) || throw new RuntimeException("office_papers.json has no {$subject} in {$list}.");
            }
            $lists[$subject] = self::cut($table[$subject]);
        }

        return self::$lists = $lists;
    }

    /**
     * @param  array<string, list<string>>  $lists  phrases by language
     * @return array<string, list<list<string>>> the same, each phrase as its folded words
     */
    private static function cut(array $lists): array
    {
        $cut = [];
        foreach ($lists as $list => $phrases) {
            $cut[$list] = array_map(static fn (string $phrase): array => array_map(static fn (Token $token): string => $token->word, Text::tokens($phrase, $list === 'ur-Latn' ? 'en' : $list)), $phrases);
        }

        return $cut;
    }
}
