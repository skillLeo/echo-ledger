<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;

/**
 * Gate 1: the quote stands in the line, once. Models mix ي and ی, ك and ک or the digits when they copy, so both sides are
 * folded to compare. What is kept is the piece of our own text, never the model's copy.
 */
final class QuoteGate
{
    public static function find(Line $line, string $quote): Span|Refusal
    {
        if (! $line->clear || preg_match('/\[\s*(?:\?|unclear|inaudible)/iu', $line->text) === 1) {
            return Refusal::Unclear;
        }
        $lang = $line->lang();
        $span = $line->written ? self::onPage($line, $quote, $lang) : self::inSpeech($line, $quote, $lang);

        return $span instanceof Refusal || self::isSure($span) ? $span : Refusal::Unclear;
    }

    /** The engine was sure of every word in it. */
    public static function isSure(Span $span): bool
    {
        $lang = $span->line->lang();
        // "five-thousand," comes from the engine as one word: its pieces count.
        $unsure = array_map(static fn (Token $token): string => $token->word, Text::tokens(implode(' ', $span->line->unsure), $lang));

        return array_filter(Text::tokens($span->text(), $lang), static fn (Token $token): bool => in_array($token->word, $unsure, true)) === [];
    }

    /**
     * Spoken words: word for word, from the edge of one to the edge of another. A quote may leave out the "and" or "for"
     * that has grown onto its first word in Arabic; what is kept is our whole word.
     */
    private static function inSpeech(Line $line, string $quote, string $lang): Span|Refusal
    {
        $places = self::places($line, $quote);
        foreach (array_slice($places, 1) as $n => $next) {
            // "5,000 riyals, yes, 5,000 riyals": said again, not said about something else.
            if (! self::isAgain(mb_substr($line->text, $places[$n]->to, max(0, $next->from - $places[$n]->to), 'UTF-8'), $lang)) {
                return Refusal::Twice;
            }
        }

        return end($places) === false ? Refusal::Quote : end($places);
    }

    /**
     * Every place where the spoken words of [$quote] stand in the line.
     *
     * @return list<Span>
     */
    public static function places(Line $line, string $quote): array
    {
        $lang = $line->lang();
        // One comma and one point for the digits of every script.
        $word = static fn (Token $token): string => Text::startsWithDigit($token->word) ? strtr($token->word, ['٬' => ',', '،' => ',', '٫' => '.']) : $token->word;
        $want = array_map($word, Text::tokens($quote, $lang));
        $have = $line->written ? [] : Text::tokens($line->text, $lang);
        $length = count($want);
        $places = [];
        for ($i = 0; $length > 0 && $i + $length <= count($have); $i++) {
            for ($j = 0; $j < $length && $word($have[$i + $j]) === $want[$j]; $j++);
            if ($j === 0 && in_array($want[0], array_column(Text::arabicPrefixes($have[$i]->word), 1), true)) {
                for ($j = 1; $j < $length && $word($have[$i + $j]) === $want[$j]; $j++);
            }
            if ($j === $length) {
                $places[] = new Span($line, $have[$i]->start, $have[$i + $length - 1]->end);
            }
        }

        return $places;
    }

    private static function isAgain(string $between, string $lang): bool
    {
        return Nearby::isOnly(['filler'], $between, $lang, Answers::yes($between, $lang));
    }

    /**
     * Words of a page: letter for letter, whatever the spaces. A PDF tears Arabic words apart and turns joined letters
     * around (لا comes back as ال), so a run of these two letters counts the same in any order. A number is never cut. Both end
     * at the edge of a cell: "14 | 500" holds two numbers.
     */
    private static function onPage(Line $line, string $quote, string $lang): Span|Refusal
    {
        [$want] = self::letters($quote, $lang);
        [$have, $places, $cells] = self::letters($line->text, $lang);
        $length = count($want);
        if ($length === 0) {
            return Refusal::Quote;
        }
        // The number goes on from letter [$i] to the next one.
        $goesOn = static fn (int $i): bool => isset($have[$i], $have[$i + 1]) && ctype_digit($have[$i].$have[$i + 1]) && $cells[$i] === $cells[$i + 1];
        $at = null;
        for ($i = 0; $i + $length <= count($have); $i++) {
            for ($j = 0; $j < $length && $have[$i + $j] === $want[$j]; $j++);
            if ($j < $length || $goesOn($i - 1) || $goesOn($i + $length - 1)) {
                continue;
            }
            if ($at !== null) {
                return Refusal::Twice;
            }
            $at = $i;
        }

        if ($at === null) {
            return Refusal::Quote;
        }
        // The last letter of «مساء» and «الثلاثاء» is none to whoever compares, and it still belongs to the word.
        $to = $places[$at + $length - 1] + 1;
        $behind = preg_match('/^[\p{L}\p{M}]+/u', mb_substr($line->text, $to, null, 'UTF-8'), $word) === 1 ? $word[0] : '';

        return new Span($line, $places[$at], $to + ($behind !== '' && self::letters($behind, $lang)[0] === [] ? mb_strlen($behind, 'UTF-8') : 0));
    }

    /**
     * Its letters and digits, folded, each with its place in [$text] and the number of the cell it stands in.
     *
     * @return array{0: list<string>, 1: list<int>, 2: list<int>}
     */
    private static function letters(string $text, string $lang): array
    {
        $letters = $places = $cells = [];
        $cell = 0;
        foreach (mb_str_split($text, 1, 'UTF-8') as $place => $char) {
            $cell += (int) ($char === '|');
            foreach (mb_str_split(Text::fold($char, $lang), 1, 'UTF-8') as $letter) {
                if (preg_match('/[\p{L}\p{N}]/u', $letter) === 1) {
                    $letters[] = $letter;
                    $places[] = $place;
                    $cells[] = $cell;
                }
            }
        }
        for ($i = 0; $i < count($letters); $i = $end + 1) {
            for ($end = $i; in_array($letters[$end] ?? null, ['ا', 'ل'], true) && $cells[$end] === $cells[$i]; $end++);
            if ($end - $i > 1) {
                $run = array_slice($letters, $i, $end - $i);
                sort($run);
                array_splice($letters, $i, $end - $i, $run);
            }
        }

        return [$letters, $places, $cells];
    }
}
