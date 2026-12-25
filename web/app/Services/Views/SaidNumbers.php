<?php

declare(strict_types=1);

namespace App\Services\Views;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\NoteCheck;
use App\Services\Madad\KeyFacts\Text;
use App\Stt\ScriptCheck;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The numbers of a text a model wrote about a call (an answer of Ask, a summary, an email), against what was said:
 * sentence by sentence, each against the lines it names when it names some. A sentence with a number, amount, percent,
 * date, time or code that is not there gets a sign behind it, or is left out where a text leaves the house.
 *
 * Two numbers nobody said are no doubt: one that stands in the question, unless the lines named for it say another one,
 * and a sum, a difference or a product of two numbers that stand in the text and were said.
 */
final class SaidNumbers
{
    /** Behind a sentence somebody has to check. */
    public const VERIFY = '(verify)';

    /** The same in a text in Urdu letters. */
    public const VERIFY_URDU = '(تصدیق کریں)';

    private readonly NoteCheck $check;

    /** @var array{0: string, 1: list<int|float>}|null of the text checked last */
    private ?array $amounts = null;

    /**
     * @param  list<string>  $lines  everything the text may rest on; a line that is not sure is given as ''
     * @param  string|null  $language  of the lines; null: told line by line
     * @param  string  $written  the language of the text: "en", "roman_urdu", "ur" or "ar"
     * @param  list<string>  $names  names that may hold a number of their own ("Speaker 2")
     * @param  string  $asked  the question, if the text answers one
     * @param  bool  $advice  the text tells what could be said: NoteCheck
     */
    public function __construct(private readonly array $lines, ?string $language, public readonly string $written, array $names = [], private readonly string $asked = '', bool $advice = false)
    {
        $this->check = new NoteCheck($lines, $language, $written, $names, $advice);
    }

    /**
     * For a text whose language nobody noted: told by its letters. A line with a number the engine was not sure of, or
     * with a sign to check of its own, proves nothing.
     *
     * @param  list<string>  $lines
     * @param  string|null  $spoken  the language of the lines; null: told line by line
     * @param  string|null  $latin  the language of a text in Latin letters: "en" or "roman_urdu"; null: told by its words
     * @param  list<string>  $names
     */
    public static function of(array $lines, ?string $spoken, string $text, ?string $latin = null, array $names = [], string $asked = '', bool $advice = false): self
    {
        $written = match (true) {
            ScriptCheck::counts($text)['arabic'] > 0 => $spoken === 'ar' || KeyFacts::guessLang($text) === 'ar' ? 'ar' : 'ur',
            default => $latin ?? (KeyFacts::guessLang($text) === 'ur-Latn' ? 'roman_urdu' : 'en'),
        };

        return new self(array_map(static fn (string $line): string => SureWords::isSure($line, $spoken) ? SureWords::withoutMarkers($line) : '', $lines), $spoken, $written, $names, $asked, $advice);
    }

    /**
     * [$text] with the sign behind each sentence that has something to check.
     *
     * @param  list<array{start: int, end: int, lines: list<int>}>  $sources  which part of the text (characters) names which lines
     * @param  string|null  $sign  null: the word in the letters of the text
     */
    public function signed(string $text, array $sources = [], ?string $sign = null): string
    {
        $sign ??= $this->written === 'ur' ? self::VERIFY_URDU : self::VERIFY;
        $out = '';
        foreach (self::sentences($text) as [$sentence, $start]) {
            if (str_contains($sentence, self::VERIFY) || str_contains($sentence, $sign) || $this->isSaid($sentence, $text, $this->linesOf($text, $sources, $start, $start + mb_strlen($sentence)))) {
                $out .= $sentence;

                continue;
            }
            // In front of what ends the sentence: "It is 50,000 (verify)."
            preg_match('/^(.*?)([.!?؟۔…]*\s*)$/su', $sentence, $m);
            $out .= $m[1].' '.$sign.$m[2];
        }

        return $out;
    }

    /**
     * [$text] without the sentences that have something to check, and those sentences.
     *
     * @return array{text: string, left_out: list<string>}
     */
    public function without(string $text): array
    {
        $kept = '';
        $left = [];
        foreach (self::sentences($text) as [$sentence]) {
            if ($this->isSaid($sentence, $text, [])) {
                $kept .= $sentence;
            } else {
                $left[] = trim($sentence);
                // The end of its line stays: the next paragraph does not move up.
                $kept .= preg_match('/\R\s*$/u', $sentence, $m) === 1 ? $m[0] : '';
            }
        }

        return ['text' => trim((string) preg_replace(['/[ \t]+(\R|$)/u', "/\n{3,}/u"], ['$1', "\n\n"], $kept)), 'left_out' => $left];
    }

    /** @param  list<int>  $from  the lines the sentence names; none: it is checked against all */
    private function isSaid(string $sentence, string $text, array $from): bool
    {
        try {
            $named = $this->withReplies($from);
            $doubts = $this->check->doubtful($sentence, $named !== [] ? $named : array_keys($this->lines));

            return ! ($named !== [] && $this->check->isAnother($sentence, $named)) && ! array_any($doubts, fn (array $d): bool => ! ($d['heard'] === null && $this->isAsked($d['fact'])) && ! $this->isReckoned($d['fact'], $text));
        } catch (Throwable $e) {
            // Not checked must not look like right. Only what failed: the message could hold words of the call.
            Log::warning('The numbers of a text were not checked', ['error' => $e::class]);

            return preg_match('/\p{N}/u', $sentence) === 0;
        }
    }

    /**
     * The lines, and behind each question the line that answers it: "Final numbers by when?", "The 4th." So too when the
     * question behind a line only goes on with it: "Three lakh for both." "And the time?" "Three months."
     *
     * @param  list<int>  $from
     * @return list<int>
     */
    private function withReplies(array $from): array
    {
        $out = $from;
        foreach ($from as $i) {
            foreach ([$i => '/[?؟]\s*$/u', $i + 1 => '/^\s*(?:[^\s?؟]+\s+){0,2}[^\s?؟]+\s*[?؟]\s*$/u'] as $at => $question) {
                if (isset($this->lines[$at + 1]) && preg_match($question, $this->lines[$at]) === 1) {
                    $out[] = $at + 1;
                }
            }
        }
        sort($out);

        return array_values(array_unique($out));
    }

    private function isAsked(Fact $fact): bool
    {
        return $this->asked !== '' && array_any($this->check->factsOf($this->asked), static fn (Fact $f): bool => KeyFacts::same($fact, $f));
    }

    /** "2,850 for the pages and 180 for the setup, 3,030 in all": the reader sees where it comes from. */
    private function isReckoned(Fact $fact, string $text): bool
    {
        $total = Text::number($fact->value);
        if ($total === null || ! in_array($fact->kind, ['amount', 'number'], true)) {
            return false;
        }
        $said = $this->saidAmounts($text);
        foreach ($said as $i => $a) {
            foreach (array_slice($said, $i + 1) as $b) {
                if (Text::same($a + $b, $total) || Text::same(abs($a - $b), $total) || Text::same($a * $b, $total)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<int|float> the amounts and plain numbers of [$text] that were said */
    private function saidAmounts(string $text): array
    {
        if ($this->amounts === null || $this->amounts[0] !== $text) {
            $doubtful = array_map(static fn (array $d): string => (string) Text::str($d['fact']->value), $this->check->doubtful($text, array_keys($this->lines)));
            $said = [];
            foreach ($this->check->factsOf($text) as $f) {
                $value = Text::number($f->value);
                if ($value !== null && $value > 0 && in_array($f->kind, ['amount', 'number'], true) && ! in_array((string) Text::str($f->value), $doubtful, true)) {
                    $said[] = $value;
                }
            }
            $this->amounts = [$text, $said];
        }

        return $this->amounts[1];
    }

    /**
     * The lines named for the characters [$start] to [$end]; none when a part with a number of its own names none.
     *
     * @param  list<array{start: int, end: int, lines: list<int>}>  $sources
     * @return list<int>
     */
    private function linesOf(string $text, array $sources, int $start, int $end): array
    {
        $lines = [];
        foreach ($sources as $s) {
            if ($s['start'] < $end && $s['end'] > $start) {
                [$from, $to] = [max($s['start'], $start), min($s['end'], $end)];
                if ($s['lines'] === [] && $this->check->factsOf(mb_substr($text, $from, $to - $from)) !== []) {
                    return [];
                }
                array_push($lines, ...$s['lines']);
            }
        }
        sort($lines);

        return array_values(array_unique($lines));
    }

    /** @return list<array{0: string, 1: int}> each sentence with the space behind it, and where it starts */
    private static function sentences(string $text): array
    {
        // Not behind "a.m." or "No." nor inside "2.5".
        $parts = preg_split('/(?<=[!?؟۔…])\s+\K|(?<=\.)(?<!\b[ap]\.m\.)(?<!\bNo\.)\s+\K|\R+\K/ui', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        $at = 0;
        foreach ($parts as $part) {
            $out[] = [$part, $at];
            $at += mb_strlen($part);
        }

        return $out;
    }
}
