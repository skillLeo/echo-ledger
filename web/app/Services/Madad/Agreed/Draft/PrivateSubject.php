<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Services\Madad\Agreed\PageWords;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Phrases;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;

/**
 * Whether a call is about something that nobody sends on: health, a court case, or bank codes and passwords. Counted by code from the
 * words of the call and a table (page_words.json, `private_subjects`); in doubt it is private, and somebody of the family or a word of
 * comfort is a doubt. "What now?" then marks "Keep it for me" and no summary. The call window has the same rules for its live lines (desktop/src/madad/now/private.ts), and both read
 * private_calls.json as their test.
 *
 * @phpstan-type SpokenLine array{text: string, lang: string|null}
 * @phpstan-type Has array{code: bool, odd: bool, named: bool, part: string}
 */
final class PrivateSubject
{
    /** No subject by itself, only a sign that code cannot be sure: a line that has a subject is named by that. */
    private const FAMILY = 'a family matter';

    /** Its words are in a language that the table cannot read, so nobody knows. */
    public const UNREAD = 'not readable';

    /** More than one word in so many that cannot be read: nobody knows what the call is about. */
    private const UNREAD_ONE_IN = 5;

    /** So many digits in a row are the number of a card or an account, also when one was heard wrong. A phone number is shorter. */
    private const LONG_NUMBER = 15;

    private const CARD_FROM = 13;

    /** A code has so many digits, and they stand so close behind their word, or in front of it. */
    private const CODE = [4, 8];

    private const NEAR = 3;

    /** What a line can have: it speaks of a code, digits that are hardly anything but one, a thing with a number of its own, a part of a long number. */
    private const NOTHING = ['code' => false, 'odd' => false, 'named' => false, 'part' => ''];

    /** So many lines apart, a code and digits that can hardly be anything else still belong together. */
    private const LINES = 3;

    /** The digits that a one-time code mostly has: they need no word of a code, only none like "order" or "invoice" close in front of them. */
    private const ALONE = 6;

    /** The letters that Urdu has and Arabic does not. */
    private const URDU = '/[ٹڈڑںےہگچپژکیھۂۓ]/u';

    /** A letter that is neither Latin nor Arabic: no list has its words. */
    private const OTHER_LETTERS = '/(?![\p{Latin}\p{Arabic}\x{0640}])\p{L}/u';

    /** @var array<string, Phrases> */
    private static array $phrases = [];

    /** @var array<string, string> */
    private static array $beginnings = [];

    /** What this call says of itself; null: nobody knows yet, because its words are not written down. */
    public static function isIn(CaptureSession $call): ?bool
    {
        $words = $call->finalTranscript;
        if ($words === null || $words->status !== TranscriptStatus::Completed) {
            return null;
        }

        return self::of(array_map(static fn (array $line): array => ['text' => is_string($line['text'] ?? null) ? $line['text'] : '', 'lang' => is_string($line['language'] ?? null) ? $line['language'] : null], array_values(array_filter($words->segments ?? [], is_array(...))))) !== null;
    }

    /**
     * @param  list<SpokenLine>  $lines
     * @return string|null one of WhatNow::PRIVATE_SUBJECTS, or UNREAD; null: nothing private in it
     */
    public static function of(array $lines): ?string
    {
        [$all, $unread, $at] = [0, 0, 0];
        $before = self::NOTHING; // what the line before had
        $last = ['code' => null, 'digits' => null]; // in which line a code was spoken of, and digits said that can hardly be anything else
        $parts = ['', 0]; // digits read out in parts over some lines, and in which line the last ones
        foreach ($lines as $line) {
            $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', $line['text'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $count = count($words);
            [$has, $family] = [self::NOTHING, null];
            foreach (self::lists($line['text'], $line['lang']) as $lang) {
                $tokens = Text::tokens($line['text'], $lang);
                $subject = self::inLine($tokens, $lang, $before, $has);
                if ($subject !== null && $subject !== self::FAMILY) {
                    return $subject;
                }
                $family ??= $subject;
            }
            if ($family !== null) {
                return $family;
            }
            $all += $count;
            // Word by word: a digit or an "ok" in a line of Hindi does not make the rest of it readable.
            $unread += self::isRead($line['lang']) ? count(preg_grep(self::OTHER_LETTERS, $words) ?: []) : $count;
            if ($count === 0) {
                continue;
            }
            $before = $has;
            $at++;
            $last = ['code' => $has['code'] ? $at : $last['code'], 'digits' => $has['odd'] ? $at : $last['digits']];
            // The same digits again are the other one who repeats them.
            if ($has['part'] !== '' && (str_contains($has['part'], '#') || ! str_ends_with($parts[0], $has['part']))) {
                $parts = [($at - $parts[1] <= self::LINES ? $parts[0] : '').$has['part'], $at];
            }
            if ((! str_starts_with($parts[0], '0') && self::isLong($parts[0])) || ($last['code'] !== null && $last['digits'] !== null && abs($last['code'] - $last['digits']) <= self::LINES)) {
                return 'bank codes';
            }
        }

        return $unread * self::UNREAD_ONE_IN > $all ? self::UNREAD : null;
    }

    /**
     * @param  list<Token>  $tokens
     * @param  Has  $before  the line before: when it spoke of a code, digits at the beginning of this one can be it
     * @param  Has  $has  what this one has, over all its lists
     */
    private static function inLine(array $tokens, string $lang, array $before, array &$has): ?string
    {
        [$family, $part] = [null, ''];
        $codes = [];
        $digits = [];
        for ($at = 0, $end = count($tokens); $at < $end; $at++) {
            $other = self::at('other_things', $tokens, $at, $lang);
            if ($other !== null) {
                $at += $other - 1;

                continue;
            }
            foreach (WhatNow::PRIVATE_SUBJECTS as $subject) {
                if (self::at($subject, $tokens, $at, $lang) !== null || self::begins($subject, $tokens[$at]->word, $lang)) {
                    if ($subject !== self::FAMILY) {
                        return $subject;
                    }
                    $family = $subject;
                }
            }
            $has['named'] = $has['named'] || self::at('number_of', $tokens, $at, $lang) !== null;
            if (self::at('codes', $tokens, $at, $lang) !== null) {
                $codes[] = $at;
            } elseif (($run = self::run($tokens, $at, $lang)) !== null) {
                $digits[] = [$at, $at + $run[0] - 1, $run[1]];
                $at += $run[0] - 1;
            }
        }
        $has['code'] = $has['code'] || $codes !== [];
        foreach ($digits as [$from, $to, $number]) {
            // "Fix the code for 5000 riyals": an amount is no code, wherever it stands.
            $isFree = strlen($number) >= self::CODE[0] && ! self::isUnit($tokens, $from - 1, $lang) && ! self::isUnit($tokens, $to + 1, $lang);
            $isShort = $isFree && strlen($number) <= self::CODE[1];
            if (self::isLong($number) || ($isShort && (($before['code'] && $from < self::NEAR && ! self::isPrice($tokens[$from]->word)) || array_any($codes, static fn (int $code): bool => ($from > $code && $from - $code <= self::NEAR) || ($to < $code && $code - $to < self::NEAR))))) {
                return 'bank codes';
            }
            $odd = $isShort && self::isOdd($tokens, $from, $to, $number);
            $has['odd'] = $has['odd'] || $odd;
            $part .= $isFree && self::isPart($tokens, $from, $to, $number) ? $number : '';
            if ($odd && ! $before['named'] && strlen($number) === self::ALONE && ! array_any(range($from - self::NEAR, $from - 1), static fn (int $before): bool => self::isUnit($tokens, $before, $lang))) {
                return 'bank codes';
            }
        }

        $has['part'] = strlen($part) > strlen($has['part']) ? $part : $has['part'];

        return $family;
    }

    /**
     * Whether these digits can be a part of a number that is read out over some lines, as that of a card: groups of them, or nothing else in the
     * line. One number in a sentence is a price, and so is a round one.
     *
     * @param  list<Token>  $tokens
     */
    private static function isPart(array $tokens, int $from, int $to, string $number): bool
    {
        return $to > $from ? ! str_ends_with($number, '000') : count($tokens) === 1 && Text::allDigits($tokens[$from]->word) && ! str_ends_with($number, '00');
    }

    /**
     * Whether these digits, which are no amount, can hardly be anything but a code: no round number, no year, nothing written with commas; and
     * said one by one, at least as many words as a code has digits.
     *
     * @param  list<Token>  $tokens
     */
    private static function isOdd(array $tokens, int $from, int $to, string $number): bool
    {
        return str_contains($number, '#') ? $to - $from + 1 >= self::CODE[0]
            : array_all(array_slice($tokens, $from, $to - $from + 1), static fn (Token $one): bool => Text::allDigits($one->word)) && preg_match('/00$|^(?:19|20)\d\d$/D', $number) !== 1;
    }

    /**
     * "Riyals", "pieces", "invoice": what makes the number beside it an amount or a name.
     *
     * @param  list<Token>  $tokens
     */
    private static function isUnit(array $tokens, int $at, string $lang): bool
    {
        return isset($tokens[$at]) && self::at('with_a_number', $tokens, $at, $lang) !== null;
    }

    /** "5,000": as an answer to a line about a code that is a price, not a code. */
    private static function isPrice(string $word): bool
    {
        return preg_match('/\d\D000$/', $word) === 1;
    }

    /**
     * The digits that begin here, said one by one, in groups or as words. A number that is written with commas or dots stands alone, or
     * three prices or two days in a row would make the number of a card.
     *
     * @param  list<Token>  $tokens
     * @return array{0: int, 1: string}|null how many tokens, and the number
     */
    private static function run(array $tokens, int $at, string $lang): ?array
    {
        if (preg_match('/^\d+(?:\D\d+)+$/u', $tokens[$at]->word) === 1) {
            $number = (string) preg_replace('/\D+/u', '', $tokens[$at]->word);

            // A time or a day with strokes is no code, but nothing else is as long as a card.
            return preg_match('/[:\/]/', $tokens[$at]->word) === 1 && strlen($number) < self::CARD_FROM ? null : [1, $number];
        }
        $number = '';
        for ($n = 0; isset($tokens[$at + $n]); $n++) {
            $word = $tokens[$at + $n]->word;
            $is = static fn (string $list, int $where): bool => isset($tokens[$where]) && self::at($list, $tokens, $where, $lang, strip: false) !== null;
            if (Text::allDigits($word)) {
                $number .= $word;
            } elseif ($is('digits', $at + $n)) {
                $number .= '#'; // a digit all the same: which one it is does not count
            } elseif ($is('two_digits', $at + $n)) {
                $number .= '##';
            } elseif ($is('tens', $at + $n)) {
                // "forty five", and in Arabic "five and forty": two digits together.
                $number .= $is('digits', $at + $n + 1) || ($n > 0 && str_starts_with($word, 'و') && $is('digits', $at + $n - 1)) ? '#' : '##';
            } else {
                break;
            }
        }

        return $n === 0 ? null : [$n, $number];
    }

    /** The number of a card or an account. What begins with 00 is a phone number with its country. */
    private static function isLong(string $number): bool
    {
        return ! str_starts_with($number, '00') && (strlen($number) >= self::LONG_NUMBER || (strlen($number) >= self::CARD_FROM && self::isCard($number)));
    }

    /** The check digit that every card has. */
    private static function isCard(string $number): bool
    {
        $sum = 0;
        foreach (array_reverse(str_split($number)) as $n => $digit) {
            if ($digit === '#') {
                return true;
            }
            $twice = (int) $digit * 2;
            $sum += $n % 2 === 0 ? (int) $digit : ($twice > 9 ? $twice - 9 : $twice);
        }

        return $sum % 10 === 0;
    }

    /**
     * The lists for these letters: an engine can call a line by another language, so its letters count first.
     *
     * @return list<string>
     */
    private static function lists(string $text, ?string $tag): array
    {
        $tag = Book::language((string) $tag);
        $lists = [];
        if (preg_match('/\p{Arabic}/u', $text) === 1) {
            $isUrdu = preg_match(self::URDU, $text) === 1;
            $lists = [...($isUrdu || $tag === 'ur' ? ['ur'] : []), ...(! $isUrdu || $tag === 'ar' ? ['ar'] : [])];
        }
        if (preg_match('/[\p{Latin}\p{Nd}]/u', $text) === 1) {
            $lists = [...$lists, 'en', 'ur-Latn'];
        }

        return $lists;
    }

    private static function isRead(?string $tag): bool
    {
        $tag = strtolower((preg_split('/[-_]/', trim((string) $tag)) ?: [''])[0]);

        return $tag === '' || in_array($tag, self::table()['reads']['tags'], true);
    }

    /**
     * @param  list<Token>  $tokens
     * @return int|null how many tokens the phrase of [$list] has that begins here
     */
    private static function at(string $list, array $tokens, int $at, string $lang, bool $strip = true): ?int
    {
        $phrases = self::$phrases[$list.'|'.$lang] ??= new Phrases(array_fill_keys(self::words($list, $lang), true), $lang, Book::data()['not_in']);

        return ($phrases->at($tokens, $at) ?? ($strip && $lang === 'ar' ? $phrases->at($tokens, $at, strip: true) : null))[1] ?? null;
    }

    /**
     * "1250 SAR" can stand in a line of any language, so every list has all amounts; and English words stand in lines of Roman Urdu, so their
     * other meanings ("hours of operation") count there too.
     *
     * @return list<string>
     */
    private static function words(string $list, string $lang): array
    {
        $table = self::table()[$list];

        return match (true) {
            $list === 'with_a_number' => array_merge($table['en'], $table['ar'], $table['ur']),
            $list === 'other_things' && $lang === 'ur-Latn' => array_merge($table['en'], $table[$lang]),
            default => $table[$lang] ?? [],
        };
    }

    /** Whether the word begins like one of [$subject], in Arabic also behind "and", "the", "for", "with". */
    private static function begins(string $subject, string $word, string $lang): bool
    {
        /** @var array<string, array<string, list<string>>> $table */
        $table = PageWords::table()['private_subjects']['beginnings'];
        if (! isset($table[$subject])) {
            return false;
        }
        $of = self::$beginnings[$subject.'|'.$lang] ??= '/^(?:'.implode('|', array_map(static fn (string $one): string => preg_quote(Text::fold($one, $lang), '/'), $table[$subject][$lang])).')/u';

        return array_any([$word, ...($lang === 'ar' ? array_column(Text::arabicPrefixes($word), 1) : [])], static fn (string $form): bool => preg_match($of, $form) === 1);
    }

    /** @return array<string, array<string, list<string>>> */
    private static function table(): array
    {
        /** @var array<string, array<string, list<string>>> */
        return PageWords::table()['private_subjects'];
    }
}
