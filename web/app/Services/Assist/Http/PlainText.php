<?php

declare(strict_types=1);

namespace App\Services\Assist\Http;

/**
 * The natural style's promise: one spoken paragraph of plain sentences (services/assist-relay/src/plain.rs). The
 * prompt asks for it first; a model that still writes a list, bold words or a heading has them turned into plain
 * sentences here, as the words stream, before anything reaches the card. An answer that followed the instruction goes
 * through as it is.
 *
 * What is changed: list marks at the start of a line ("- ", "* ", "• ", "1. ", "2) "), heading marks ("## "), the
 * "Say next:" label, `*` that mark words as bold or italic (not one between two digits, as in 2*3, nor one with spaces
 * on both sides), backticks, and line breaks, which join the lines into one paragraph (a line that ends without a full
 * stop gets one, and a new sentence starts with a capital when its first word is all lower case). The language-help
 * line ("Urdu: …", also written "- **Urdu:** …") stays last, on its own line, without its marks.
 *
 * services/assist-relay/tests/fixtures/plain_cases.json holds cases both copies must pass.
 */
final class PlainText
{
    private const LANGUAGE_LINES = ['Urdu:', 'Roman Urdu:', 'Arabic:'];

    private const SAY_NEXT = 'say next:';

    private const BULLETS = ['-', '*', '•', '+', '–', '—'];

    /** A sentence or clause already ends here: no full stop is added when the next line joins. */
    private const ENDS = ['.', '!', '?', '…', ':', ';', ',', '؟', '۔', '،', '؛'];

    /** A sentence ends here: the next one starts with a capital. */
    private const TERMINAL = ['.', '!', '?', '…', '؟', '۔'];

    /** Unicode white space, as Rust's char::is_whitespace. */
    private const SPACE = '[\s\p{Zs}\p{Zl}\p{Zp}\x{85}]';

    /** The start of the line, held until it is known whether it is a mark, a label or the language line. */
    private string $head = '';

    private bool $inLine = false;

    private bool $language = false;

    private bool $worded = false;

    private string $spaces = '';

    private bool $broken = false;

    private ?string $last = null;

    /** The character before the next one, spaces included (null at the start of a line). */
    private ?string $before = null;

    /** `*` held until the next character shows whether they mark words or stand between digits. */
    private string $stars = '';

    private ?string $starBefore = null;

    private bool $capital = false;

    /** The first word of a sentence this filter made, held until it is whole. */
    private string $word = '';

    private bool $marked = false;

    private bool $changed = false;

    /** What can't be said, made speakable, after the marks (SpokenText, the relay's src/spoken.rs). */
    private SpokenText $spoken;

    /** $language: the answer language as the prompt names it (English, Roman Urdu, Urdu, Arabic). */
    public function __construct(string $language = 'English')
    {
        $this->spoken = new SpokenText(SpokenText::scriptOf($language));
    }

    /** Whether a suggestion's words must be one plain paragraph: the natural style, and the Humanize rewrite. */
    public static function applies(string $kind, string $hint): bool
    {
        return match ($kind) {
            'humanize' => true,
            // More detail is spoken sentences at the natural level, bullets at the others (the relay's plain::applies).
            'translate' => false,
            default => $hint === 'natural',
        };
    }

    /** The whole of $text made plain. */
    public static function text(string $text): string
    {
        $plain = new self;

        return $plain->feed($text).$plain->finish();
    }

    /** Whether the model ignored the instruction and something was changed. */
    public function changed(): bool
    {
        return $this->changed || $this->spoken->changed();
    }

    /** The next chunk of the model's words; returns what may be sent now. */
    public function feed(string $chunk): string
    {
        $out = '';
        foreach (mb_str_split($chunk) as $c) {
            $this->push($c, $out);
        }

        return $this->spoken->feed($out);
    }

    /** At the end of the answer: what was still held. */
    public function finish(): string
    {
        $out = '';
        $this->closeHead($out);
        $this->settleStars(null, $out);
        $this->flushWord($out);
        $this->spaces = '';

        return $this->spoken->feed($out).$this->spoken->finish();
    }

    /** Whether `*` between $before and $next is kept: between two digits, or with spaces (or the line's ends) on both sides. */
    public static function keepsStar(?string $before, ?string $next): bool
    {
        $digit = fn (?string $c): bool => $c !== null && ctype_digit($c);
        $space = fn (?string $c): bool => $c === null || self::isSpace($c);

        return ($digit($before) && $digit($next)) || ($space($before) && $space($next));
    }

    private static function isSpace(string $c): bool
    {
        return preg_match('/^'.self::SPACE.'$/u', $c) === 1;
    }

    private static function trimStart(string $text): string
    {
        return (string) preg_replace('/^'.self::SPACE.'+/u', '', $text);
    }

    private function push(string $c, string &$out): void
    {
        if ($c === "\r") {
            return;
        }
        if ($c === "\n") {
            if (! $this->inLine && ! $this->language) {
                $this->closeHead($out);
            }
            $this->settleStars(null, $out);
            $this->flushWord($out);
            $this->before = null;
            if ($this->language) {
                $out .= "\n";

                return;
            }
            $this->endLine();

            return;
        }
        if ($this->inLine || $this->language) {
            $this->markOrChar($c, $out);

            return;
        }
        $this->head .= $c;
        $start = self::classify($this->head, false);
        if ($start !== null) {
            $this->begin($start, $out);
        }
    }

    private function closeHead(string &$out): void
    {
        if ($this->inLine || $this->language || $this->head === '') {
            return;
        }
        $this->begin(self::classify($this->head, true) ?? ['words', 0, false], $out);
    }

    /** @param  array{0: string, 1: int|string, 2: bool}  $start */
    private function begin(array $start, string &$out): void
    {
        $head = $this->head;
        $this->head = '';
        if ($start[0] === 'language') {
            $label = (string) $start[1];
            $this->language = true;
            if (self::trimStart($head) !== $label) {
                $this->changed = true;
            }
            if ($this->last !== null) {
                $out .= "\n";
            }
            $out .= $label;
            $this->last = $this->before = mb_substr($label, -1);

            return;
        }
        $this->inLine = true;
        $this->worded = false;
        if ($start[2]) {
            $this->changed = true;
            $this->marked = true;
            // Marks right after it (`**Say next:**`) close the label: they follow its last character.
            $skipped = substr($head, 0, (int) $start[1]);
            $this->before = $skipped === '' ? null : mb_substr($skipped, -1);
        }
        foreach (mb_str_split(substr($head, (int) $start[1])) as $c) {
            $this->markOrChar($c, $out);
        }
    }

    private function endLine(): void
    {
        if ($this->worded) {
            $this->broken = true;
        }
        $this->inLine = false;
        $this->worded = false;
        $this->spaces = '';
    }

    private function markOrChar(string $c, string &$out): void
    {
        if ($c === '`') {
            $this->changed = true;

            return;
        }
        if ($c === '*') {
            if ($this->stars === '') {
                $this->starBefore = $this->before;
            }
            $this->stars .= $c;

            return;
        }
        $this->settleStars($c, $out);
        $this->before = $c;
        $this->put($c, $out);
    }

    private function settleStars(?string $next, string &$out): void
    {
        if ($this->stars === '') {
            return;
        }
        $stars = $this->stars;
        $this->stars = '';
        if (self::keepsStar($this->starBefore, $next)) {
            foreach (mb_str_split($stars) as $star) {
                $this->put($star, $out);
            }
            $this->before = '*';
        } else {
            $this->changed = true;
        }
    }

    private function put(string $c, string &$out): void
    {
        if ($this->language) {
            $out .= $c;
            if (! self::isSpace($c)) {
                $this->last = $c;
            }

            return;
        }
        if (self::isSpace($c)) {
            $this->flushWord($out);
            if ($this->worded) {
                $this->spaces .= $c;
            }

            return;
        }
        if (! $this->worded) {
            $this->worded = true;
            if ($this->broken) {
                // A second line: it joins the paragraph as the next sentence.
                $this->broken = false;
                $this->changed = true;
                if ($this->last !== null && ! in_array($this->last, self::ENDS, true)) {
                    $out .= '.';
                    $this->last = '.';
                }
                $out .= ' ';
                $this->capital = $this->last !== null && in_array($this->last, self::TERMINAL, true);
            } elseif ($this->last === null && $this->marked) {
                $this->capital = true;
            }
        }
        $out .= $this->spaces;
        $this->spaces = '';
        $this->last = $c;
        if ($this->capital && preg_match('/^[\p{L}\p{N}]$/u', $c) === 1) {
            $this->word .= $c;

            return;
        }
        $this->flushWord($out);
        $out .= $c;
    }

    /** The held first word of a sentence: with a capital when it is all lower case (iOS stays iOS). */
    private function flushWord(string &$out): void
    {
        if ($this->word === '') {
            return;
        }
        $this->capital = false;
        $word = $this->word;
        $this->word = '';
        $first = mb_substr($word, 0, 1);
        if (preg_match('/^\p{Ll}$/u', $first) === 1 && preg_match('/\p{Lu}/u', $word) !== 1) {
            $this->changed = true;
            $out .= mb_strtoupper($first).mb_substr($word, 1);
        } else {
            $out .= $word;
        }
    }

    /** The start of a line with its marks taken off: the spaces, a list mark, and every `*`, `_` and backtick. */
    private static function bare(string $text): string
    {
        return str_replace(['*', '_', '`'], '', self::afterMark($text));
    }

    /** The start of a line after a list mark ("- ", "1. ") and the spaces after it; all of it when there is none. */
    private static function afterMark(string $text): string
    {
        $rest = $text;
        $chars = mb_str_split($rest);
        $first = $chars[0] ?? '';
        if (in_array($first, self::BULLETS, true)) {
            $after = substr($rest, strlen($first));
            if (preg_match('/^'.self::SPACE.'/u', $after) === 1) {
                $rest = self::trimStart($after);
            }
        } else {
            $digits = strspn($rest, '0123456789');
            if ($digits >= 1 && $digits <= 2 && in_array($rest[$digits] ?? '', ['.', ')'], true) && preg_match('/^'.self::SPACE.'/u', substr($rest, $digits + 1)) === 1) {
                $rest = self::trimStart(substr($rest, $digits + 1));
            }
        }

        return $rest;
    }

    /**
     * Where the "Say next:" label at the start of $text ends, in bytes, with its list mark and the `*`, `_` and
     * backticks in and right after it (`- **Say next:** …`).
     */
    private static function labelEnd(string $text): int
    {
        $rest = self::afterMark($text);
        $start = strlen($text) - strlen($rest);
        $seen = 0;
        $end = $start;
        $at = $start;
        foreach (mb_str_split($rest) as $c) {
            $mark = in_array($c, ['*', '_', '`'], true);
            if ($seen === strlen(self::SAY_NEXT) && ! $mark) {
                break;
            }
            if (! $mark) {
                $seen += strlen($c);
            }
            $at += strlen($c);
            $end = $at;
        }

        return $end;
    }

    /**
     * What the start of a line is: ['words', bytes to leave out, marked] or ['language', its label, false]; null while
     * it could still be a mark, the label or the language line. At the end of the line ($end), a start that is still
     * open is words (a mark alone is left out).
     *
     * @return array{0: string, 1: int|string, 2: bool}|null
     */
    private static function classify(string $head, bool $end): ?array
    {
        $text = self::trimStart($head);
        $lead = strlen($head) - strlen($text);
        if ($text === '') {
            return $end ? ['words', strlen($head), false] : null;
        }
        // The language line, also behind a list mark or in bold.
        $plain = self::bare($text);
        foreach (self::LANGUAGE_LINES as $label) {
            if (str_starts_with($plain, $label)) {
                return ['language', $label, false];
            }
        }
        $trimmed = self::trimStart($plain);
        $maybeLanguage = $trimmed === '';
        foreach (self::LANGUAGE_LINES as $label) {
            $maybeLanguage = $maybeLanguage || str_starts_with($label, $trimmed);
        }
        if ($maybeLanguage && ! $end && preg_match('/^[\p{L}\p{N}]+$/u', $text) !== 1) {
            return null;
        }
        $words = ['words', $lead, false];
        $marked = fn (int $len): array => ['words', $lead + $len, true];
        // The "Say next:" label, also behind a list mark or in bold or italic.
        $lower = mb_strtolower($plain);
        if (str_starts_with($lower, self::SAY_NEXT)) {
            // Held until the first character after the label's closing marks.
            $label = self::labelEnd($text);

            return $end || $label < strlen($text) ? $marked($label) : null;
        }
        if (! $end && $lower !== '' && str_starts_with(self::SAY_NEXT, $lower)) {
            return null;
        }
        $couldBeLabel = false;
        foreach (self::LANGUAGE_LINES as $prefix) {
            $couldBeLabel = $couldBeLabel || str_starts_with($prefix, $text);
        }
        $chars = mb_str_split($text);
        $first = $chars[0];
        $open = function (?string $next, int $len) use ($end, $marked, $words): ?array {
            if ($next === null) {
                return $end ? $marked($len) : null;
            }

            return self::isSpace($next) ? $marked($len + strlen($next)) : $words;
        };
        if (in_array($first, self::BULLETS, true)) {
            return $open($chars[1] ?? null, strlen($first));
        }
        if ($first === '#') {
            $hashes = strspn($text, '#');

            return $open($chars[$hashes] ?? null, $hashes);
        }
        if (ctype_digit($first)) {
            $digits = strspn($text, '0123456789');
            if ($digits > 2) {
                return $words;
            }
            $after = $text[$digits] ?? null;
            if ($after === null) {
                return $end ? $words : null;
            }
            if ($after !== '.' && $after !== ')') {
                return $words;
            }
            $space = $chars[$digits + 1] ?? null;
            if ($space === null) {
                return $end ? $words : null;
            }

            return self::isSpace($space) ? $marked($digits + 1 + strlen($space)) : $words;
        }
        if ($couldBeLabel && ! $end) {
            return null;
        }

        return $words;
    }
}
