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
 * words of the call and a table (page_words.json, `private_subjects`); in doubt it is private. "What now?" then marks "Keep it for me"
 * and no summary. The call window has the same rules for its live lines (desktop/src/madad/now/private.ts), and both read
 * private_calls.json as their test.
 *
 * @phpstan-type SpokenLine array{text: string, lang: string|null}
 */
final class PrivateSubject
{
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

    /** The letters that Urdu has and Arabic does not. */
    private const URDU = '/[ٹڈڑںےہگچپژکیھۂۓ]/u';

    /** A letter that is neither Latin nor Arabic: no list has its words. */
    private const OTHER_LETTERS = '/(?![\p{Latin}\p{Arabic}\x{0640}])\p{L}/u';

    /** @var array<string, Phrases> */
    private static array $phrases = [];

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
        [$all, $unread, $asked] = [0, 0, false];
        foreach ($lines as $line) {
            $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', $line['text'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $count = count($words);
            $isCode = false;
            foreach (self::lists($line['text'], $line['lang']) as $lang) {
                $tokens = Text::tokens($line['text'], $lang);
                $subject = self::inLine($tokens, $lang, $asked, $isCode);
                if ($subject !== null) {
                    return $subject;
                }
            }
            $all += $count;
            // Word by word: a digit or an "ok" in a line of Hindi does not make the rest of it readable.
            $unread += self::isRead($line['lang']) ? count(preg_grep(self::OTHER_LETTERS, $words) ?: []) : $count;
            $asked = $count === 0 ? $asked : $isCode;
        }

        return $unread * self::UNREAD_ONE_IN > $all ? self::UNREAD : null;
    }

    /**
     * @param  list<Token>  $tokens
     * @param  bool  $asked  the line before spoke of a code, so digits at the beginning of this one can be it
     * @param  bool  $isCode  set when this one does
     */
    private static function inLine(array $tokens, string $lang, bool $asked, bool &$isCode): ?string
    {
        $codes = [];
        $digits = [];
        for ($at = 0, $end = count($tokens); $at < $end; $at++) {
            $other = self::at('other_things', $tokens, $at, $lang);
            if ($other !== null) {
                $at += $other - 1;

                continue;
            }
            foreach (WhatNow::PRIVATE_SUBJECTS as $subject) {
                if (self::at($subject, $tokens, $at, $lang) !== null) {
                    return $subject;
                }
            }
            if (self::at('codes', $tokens, $at, $lang) !== null) {
                $codes[] = $at;
            } elseif (($run = self::run($tokens, $at, $lang)) !== null) {
                $digits[] = [$at, $at + $run[0] - 1, $run[1]];
                $at += $run[0] - 1;
            }
        }
        $isCode = $isCode || $codes !== [];
        foreach ($digits as [$from, $to, $number]) {
            $isShort = strlen($number) >= self::CODE[0] && strlen($number) <= self::CODE[1];
            if (self::isLong($number) || ($isShort && (($asked && $from < self::NEAR && ! self::isPrice($tokens[$from]->word)) || array_any($codes, static fn (int $code): bool => ($from > $code && $from - $code <= self::NEAR) || ($to < $code && $code - $to < self::NEAR))))) {
                return 'bank codes';
            }
        }

        return null;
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
            if (Text::allDigits($word)) {
                $number .= $word;
            } elseif (self::at('digits', $tokens, $at + $n, $lang, strip: false) !== null) {
                $number .= '#'; // a digit all the same: which one it is does not count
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
        $phrases = self::$phrases[$list.'|'.$lang] ??= new Phrases(array_fill_keys(self::table()[$list][$lang] ?? [], true), $lang, Book::data()['not_in']);

        return ($phrases->at($tokens, $at) ?? ($strip && $lang === 'ar' ? $phrases->at($tokens, $at, strip: true) : null))[1] ?? null;
    }

    /** @return array<string, array<string, list<string>>> */
    private static function table(): array
    {
        /** @var array<string, array<string, list<string>>> */
        return PageWords::table()['private_subjects'];
    }
}
