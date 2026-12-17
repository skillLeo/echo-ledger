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
 * "Say next:" label, every `*` and backtick, and line breaks, which join the lines into one paragraph (a line that ends
 * without a full stop gets one). The language-help line ("Urdu: …") stays last, on its own line, as it is.
 */
final class PlainText
{
    private const LANGUAGE_LINES = ['Urdu:', 'Roman Urdu:', 'Arabic:'];

    private const SAY_NEXT = 'say next:';

    private const BULLETS = ['-', '*', '•', '+', '–', '—'];

    /** A sentence already ends here: no full stop is added when the next line joins. */
    private const ENDS = ['.', '!', '?', '…', ':', ';', ',', '؟'];

    private const TERMINAL = ['.', '!', '?', '…', '؟'];

    /** The start of the line, held until it is known whether it is a mark, a label or the language line. */
    private string $head = '';

    private bool $inLine = false;

    private bool $language = false;

    private bool $worded = false;

    private string $spaces = '';

    private bool $broken = false;

    private ?string $last = null;

    private bool $capital = false;

    private bool $marked = false;

    private bool $changed = false;

    /** Whether a suggestion's words must be one plain paragraph: the natural style, and the Humanize rewrite. */
    public static function applies(string $kind, string $hint): bool
    {
        return match ($kind) {
            'humanize' => true,
            'detailed', 'translate' => false,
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
        return $this->changed;
    }

    /** The next chunk of the model's words; returns what may be sent now. */
    public function feed(string $chunk): string
    {
        $out = '';
        foreach (mb_str_split($chunk) as $c) {
            $this->push($c, $out);
        }

        return $out;
    }

    /** At the end of the answer: what was still held. */
    public function finish(): string
    {
        $out = '';
        $this->closeHead($out);
        $this->spaces = '';

        return $out;
    }

    private function push(string $c, string &$out): void
    {
        if ($c === "\r") {
            return;
        }
        if ($this->language) {
            if ($c === '*' || $c === '`') {
                $this->changed = true;
            } else {
                $out .= $c;
            }

            return;
        }
        if ($c === "\n") {
            if (! $this->inLine) {
                $this->closeHead($out);
            }
            if ($this->language) {
                $out .= "\n";

                return;
            }
            $this->endLine();

            return;
        }
        if ($this->inLine) {
            $this->word($c, $out);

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
        if ($this->inLine || $this->head === '') {
            return;
        }
        $this->begin(self::classify($this->head, true) ?? ['words', 0, false], $out);
    }

    /** @param  array{0: string, 1: int, 2: bool}  $start */
    private function begin(array $start, string &$out): void
    {
        $head = $this->head;
        $this->head = '';
        if ($start[0] === 'language') {
            $this->language = true;
            if ($this->last !== null) {
                $out .= "\n";
            }
            $out .= ltrim($head);

            return;
        }
        $this->inLine = true;
        $this->worded = false;
        if ($start[2]) {
            $this->changed = true;
            $this->marked = true;
        }
        foreach (mb_str_split(substr($head, $start[1])) as $c) {
            $this->word($c, $out);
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

    private function word(string $c, string &$out): void
    {
        if ($c === '*' || $c === '`') {
            $this->changed = true;

            return;
        }
        if (preg_match('/^\s$/u', $c) === 1) {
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
        if ($this->capital && preg_match('/^[\p{L}\p{N}]$/u', $c) === 1) {
            $this->capital = false;
            $upper = mb_strtoupper($c);
            if ($upper !== $c) {
                $this->changed = true;
            }
            $out .= $upper;
        } else {
            $out .= $c;
        }
        $this->last = $c;
    }

    /**
     * What the start of a line is: ['words', bytes to leave out, marked] or ['language', 0, false]; null while it
     * could still be a mark, the label or the language line. At the end of the line ($end), a start that is still open
     * is words (a mark alone is left out).
     *
     * @return array{0: string, 1: int, 2: bool}|null
     */
    private static function classify(string $head, bool $end): ?array
    {
        $text = ltrim($head);
        $lead = strlen($head) - strlen($text);
        if ($text === '') {
            return $end ? ['words', strlen($head), false] : null;
        }
        $words = ['words', $lead, false];
        $marked = fn (int $len): array => ['words', $lead + $len, true];
        foreach (self::LANGUAGE_LINES as $prefix) {
            if (str_starts_with($text, $prefix)) {
                return ['language', 0, false];
            }
        }
        $lower = mb_strtolower($text);
        if (str_starts_with($lower, self::SAY_NEXT)) {
            return $marked(strlen(self::SAY_NEXT));
        }
        $couldBeLabel = str_starts_with(self::SAY_NEXT, $lower);
        foreach (self::LANGUAGE_LINES as $prefix) {
            $couldBeLabel = $couldBeLabel || str_starts_with($prefix, $text);
        }
        $chars = mb_str_split($text);
        $first = $chars[0];
        $open = function (?string $next, int $len) use ($end, $marked, $words): ?array {
            if ($next === null) {
                return $end ? $marked($len) : null;
            }

            return preg_match('/^\s$/u', $next) === 1 ? $marked($len + strlen($next)) : $words;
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

            return preg_match('/^\s$/u', $space) === 1 ? $marked($digits + 1 + strlen($space)) : $words;
        }
        if ($couldBeLabel && ! $end) {
            return null;
        }

        return $words;
    }
}
