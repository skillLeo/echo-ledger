<?php

declare(strict_types=1);

namespace App\Services\Assist\Http;

/**
 * What can't be said, turned into what can (services/assist-relay/src/spoken.rs, step for step), after PlainText's
 * marks and as the words stream. It never changes words, numbers, names or facts: it only removes marks and turns
 * symbols into words.
 *
 * At the start of the answer: a label ("Answer:", "You could say:"), quotation marks around the whole answer, a
 * thinking sound ("Hmm,", "Um…") and a first sentence that only praises the question ("Great question!") go. In the
 * answer: dashes used as punctuation become commas, "3-4 weeks" becomes "3 to 4 weeks", a semicolon a full stop,
 * brackets commas, `&` "and", `30%` "30 percent", `~2` "about 2", `5+ years` "5 or more years", `→` "to", "e.g."
 * "for example", "i.e." "that is", "etc." "and so on", "vs." "versus", a markdown link its text, an emoji or a stage
 * direction ("(laughs)") nothing, and an ellipsis a comma (a full stop at the end). The language line stays as it is.
 */
final class SpokenText
{
    /** The words symbols become, by script: and, percent, about, or more, to (between numbers), to (an arrow). */
    private const WORDS = [
        'latin' => ['and', ' percent', 'about ', ' or more', ' to ', 'to'],
        'urdu' => ['اور', ' فیصد', 'تقریباً ', ' یا زیادہ', ' سے ', 'سے'],
        'arabic' => ['و', ' بالمئة', 'حوالي ', ' أو أكثر', ' إلى ', 'إلى'],
    ];

    /** The words that make "3-4" a range: a unit after it (the relay's UNITS). */
    private const UNITS = [
        'minute', 'minutes', 'hour', 'hours', 'day', 'days', 'week', 'weeks', 'month', 'months', 'year', 'years', 'sprint',
        'sprints', 'working', 'business', 'people', 'person', 'developers', 'engineers', 'screens', 'pages', 'times', 'percent',
        'lakh', 'crore', 'thousand', 'million', 'dollars', 'rupees', 'usd', 'pkr', 'orders', 'hafte', 'haftay', 'din',
        'mahine', 'saal', 'ghante', 'minat', 'log', 'منٹ', 'گھنٹے', 'گھنٹوں', 'دن', 'دنوں', 'ہفتے', 'ہفتوں', 'مہینے', 'مہینوں',
        'سال', 'لوگ', 'لاکھ', 'ہزار', 'فیصد', 'دقائق', 'ساعات', 'أيام', 'أسابيع', 'أشهر', 'سنوات', 'بالمئة',
    ];

    /** Scripted fillers taken off after a thinking sound (the relay's FILLERS). */
    private const FILLERS = ['yeah, so,', 'yeah, so ', 'yeah so ', 'right, so ', 'right so ', 'okay, so ', 'okay so ', 'ok, so ', 'ok so ', 'so yeah, '];

    private const LABELS = ['answer:', 'suggested answer:', 'suggestion:', 'response:', 'reply:', 'you could say:', 'me:'];

    private const PRAISE = [
        "that's a great question", "that's a good question", "that's an excellent question", "that's an interesting question",
        "that's a great point", "that's a good point", 'great question', 'good question', 'excellent question', 'interesting question',
        'what a great question', 'what a good question', 'great point', 'good point', 'thanks for asking', 'thanks for the question',
        'thank you for asking', 'thank you for the question',
    ];

    private const STAGE = ['laughs', 'laughing', 'smiles', 'smiling', 'pause', 'pauses', 'sighs', 'chuckles', 'laughter'];

    private const BRACKET_MAX = 200;

    private const NO = 0;

    private const UNDECIDED = -1;

    private ?string $start = '';

    private string $pending = '';

    private bool $language = false;

    private int $quotes = 0;

    private bool $sent = false;

    /** The last character sent as the model wrote it, and the part of the current word already sent. */
    private ?string $prev = null;

    private string $head = '';

    private bool $changed = false;

    /** The answer opened with a quotation mark: held until it is known whether a closing one ends the whole answer. */
    private bool $quoteHold = false;

    /** `latin`, `urdu` or `arabic`: the answer's script, for the words symbols become. */
    public function __construct(private readonly string $script = 'latin') {}

    /** The script of an answer language as the prompt names it (English, Roman Urdu, Urdu, Arabic). */
    public static function scriptOf(string $language): string
    {
        return match ($language) {
            'Urdu' => 'urdu',
            'Arabic' => 'arabic',
            default => 'latin',
        };
    }

    public function changed(): bool
    {
        return $this->changed;
    }

    public function feed(string $chunk): string
    {
        $out = '';
        foreach (self::chars($chunk) as $c) {
            $this->push($c, $out);
        }

        return $out;
    }

    public function finish(): string
    {
        $out = '';
        $this->endBody($out);

        return $out;
    }

    private function push(string $c, string &$out): void
    {
        if ($this->language) {
            $out .= $c;

            return;
        }
        if ($c === "\n") {
            $this->endBody($out);
            $out .= "\n";
            $this->language = true;

            return;
        }
        if ($this->quoteHold) {
            $this->pending .= $c;
            // A closing quotation mark with more after it: the quotes are part of the answer, not around it.
            $chars = self::chars($this->pending);
            for ($k = 1; $k < count($chars); $k++) {
                if ($chars[$k] === '"' || $chars[$k] === '”') {
                    if (array_filter(array_slice($chars, $k + 1), fn (string $x): bool => ! self::isSpace($x)) !== []) {
                        $this->quoteHold = false;
                        $this->emit($out);
                    }
                    break;
                }
            }

            return;
        }
        if ($this->start !== null) {
            $this->start .= $c;
            $rest = $this->settleStart(false);
            if ($rest !== null) {
                $this->start = null;
                $this->pending .= $rest;
                $this->emit($out);
            }

            return;
        }
        $this->pending .= $c;
        $this->emit($out);
    }

    private function settleStart(bool $end): ?string
    {
        $start = (string) $this->start;
        $rest = $start;
        $taken = false;
        // A quotation mark at the start: kept for now (it goes only when a closing one ends the whole answer).
        $quote = str_starts_with($rest, '"') ? '"' : (str_starts_with($rest, '“') ? '“' : null);
        if ($quote !== null) {
            $rest = substr($rest, strlen($quote));
        }
        $label = self::prefixOf($rest, self::LABELS, $end);
        if ($label === self::UNDECIDED) {
            return null;
        }
        if ($label > 0) {
            $rest = self::trimStart(substr($rest, $label));
            $taken = true;
        }
        $sound = self::thinking($rest, $end);
        if ($sound === self::UNDECIDED) {
            return null;
        }
        if ($sound > 0) {
            $rest = substr($rest, $sound);
            $taken = true;
            // A scripted filler right after it ("Hmm, yeah, so…").
            $filler = self::prefixOf($rest, self::FILLERS, $end);
            if ($filler === self::UNDECIDED) {
                return null;
            }
            if ($filler > 0) {
                $rest = self::trimStart(substr($rest, $filler));
            }
        }
        $praise = self::praise($rest, $end);
        if ($praise === self::UNDECIDED) {
            return null;
        }
        if ($praise > 0) {
            $rest = self::trimStart(substr($rest, $praise));
            $taken = true;
        }
        if ($quote !== null) {
            $this->quoteHold = true;
            if ($taken) {
                $this->changed = true;
            }

            return $quote.($taken ? self::capitalized($rest) : $rest);
        }
        if (! $taken) {
            return $start;
        }
        $this->changed = true;

        return self::capitalized($rest);
    }

    private function emit(string &$out): void
    {
        // An answer that opened with a quotation mark is held until it is known whether the quotes wrap it.
        if ($this->quoteHold) {
            return;
        }
        $cut = self::lastCut($this->pending, $this->head);
        if ($cut === null) {
            return;
        }
        $segment = substr($this->pending, 0, $cut);
        $this->pending = substr($this->pending, $cut);
        $text = $this->madeSpeakable($segment, false);
        if (preg_match('/'.self::SPACE.'(?!.*'.self::SPACE.')/us', $segment, $m, PREG_OFFSET_CAPTURE) === 1) {
            $this->head = self::trimStart(substr($segment, $m[0][1]));
        } else {
            $this->head .= $segment;
        }
        $chars = self::chars($segment);
        $this->prev = $chars === [] ? $this->prev : end($chars);
        $this->send($text, $segment, $out);
    }

    /** $segment made speakable, read after the last character sent (a rule may look one character back). */
    private function madeSpeakable(string $segment, bool $last): string
    {
        if ($this->sent && $this->prev !== null) {
            $text = self::transform($this->prev.$segment, $last, true, $this->script);
            if (str_starts_with($text, $this->prev)) {
                return substr($text, strlen($this->prev));
            }
        }

        return self::transform($segment, $last, $this->sent, $this->script);
    }

    private function endBody(string &$out): void
    {
        if ($this->start !== null) {
            $rest = $this->settleStart(true) ?? '';
            $this->start = null;
            $this->pending .= $rest;
        }
        $segment = $this->pending;
        $this->pending = '';
        // Quotation marks around the whole answer, and no other: both go.
        if ($this->quoteHold) {
            $this->quoteHold = false;
            $chars = self::chars(self::trimEnd($segment));
            $inner = array_slice($chars, 1);
            $last = end($inner);
            if (count($chars) > 1 && ($last === '"' || $last === '”') && count(array_filter($inner, self::isQuote(...))) === 1) {
                array_pop($inner);
                $segment = self::capitalized(self::trim(implode('', $inner)));
                $this->changed = true;
            }
        }
        $text = $this->madeSpeakable($segment, true);
        $this->send($text, $segment, $out);
    }

    private function send(string $text, string $segment, string &$out): void
    {
        if (! $this->sent) {
            $text = self::trimStart($text);
        }
        if ($text !== $segment) {
            $this->changed = true;
        }
        $this->sent = $this->sent || $text !== '';
        $this->quotes += count(array_filter(self::chars($text), self::isQuote(...)));
        $out .= $text;
    }

    /** @param  list<string>  $phrases */
    private static function prefixOf(string $text, array $phrases, bool $end): int
    {
        $lower = mb_strtolower($text);
        if (strlen($lower) !== strlen($text)) {
            return self::NO;
        }
        foreach ($phrases as $phrase) {
            if (str_starts_with($lower, $phrase)) {
                return strlen($phrase);
            }
        }
        if (! $end && $lower !== '' && array_filter($phrases, fn (string $p): bool => str_starts_with($p, $lower)) !== []) {
            return self::UNDECIDED;
        }
        if (! $end && $lower === '') {
            return self::UNDECIDED;
        }

        return self::NO;
    }

    private static function thinking(string $text, bool $end): int
    {
        preg_match('/^[A-Za-z]*/', $text, $m);
        $letters = $m[0];
        if ($letters === '') {
            return ! $end && $text === '' ? self::UNDECIDED : self::NO;
        }
        $lower = strtolower($letters);
        $sound = function (array $first, array $second) use ($lower): array {
            $chars = str_split($lower);
            $i = 0;
            $a = 0;
            while ($i < count($chars) && in_array($chars[$i], $first, true)) {
                $i++;
                $a++;
            }
            $b = 0;
            while ($i < count($chars) && in_array($chars[$i], $second, true)) {
                $i++;
                $b++;
            }

            return [$a > 0, $b > 0, $i === count($chars)];
        };
        $shapes = [$sound(['h'], ['m']), $sound(['u'], ['m']), $sound(['u'], ['h']), $sound(['e'], ['r', 'm'])];
        $full = array_filter($shapes, fn (array $s): bool => $s[0] && $s[1] && $s[2]) !== [] && $lower !== 'er';
        $partial = array_filter($shapes, fn (array $s): bool => $s[0] && $s[2]) !== [];
        $after = substr($text, strlen($letters));
        if ($after === '') {
            if ($end) {
                return $full ? strlen($text) : self::NO;
            }

            return $full || $partial ? self::UNDECIDED : self::NO;
        }
        if (! $full) {
            return self::NO;
        }
        $len = strlen($letters);
        $rest = $after;
        $marked = false;
        while (true) {
            $next = null;
            foreach ([',', '…', '.'] as $mark) {
                if (str_starts_with($rest, $mark)) {
                    $next = $mark;
                    break;
                }
            }
            if ($next !== null) {
                $len += strlen($next);
                $rest = substr($rest, strlen($next));
                $marked = true;

                continue;
            }
            $first = self::chars($rest)[0] ?? null;
            if ($first !== null && self::isSpace($first)) {
                $len += strlen($first);
                $rest = substr($rest, strlen($first));
                $marked = true;

                continue;
            }
            break;
        }
        if (! $marked) {
            return self::NO;
        }
        if ($rest === '' && ! $end) {
            return self::UNDECIDED;
        }

        return $len;
    }

    private static function praise(string $text, bool $end): int
    {
        $lower = mb_strtolower($text);
        if (strlen($lower) !== strlen($text)) {
            return self::NO;
        }
        foreach (self::PRAISE as $phrase) {
            if (str_starts_with($lower, $phrase)) {
                $after = substr($lower, strlen($phrase));
                if ($after !== '' && ($after[0] === '.' || $after[0] === '!')) {
                    return strlen($phrase) + 1;
                }

                return $after === '' && ! $end ? self::UNDECIDED : self::NO;
            }
        }
        if (! $end && ($lower === '' || array_filter(self::PRAISE, fn (string $p): bool => str_starts_with($p, $lower)) !== [])) {
            return self::UNDECIDED;
        }

        return self::NO;
    }

    private static function capitalized(string $text): string
    {
        preg_match("/^[\\p{L}\\p{N}'’]*/u", $text, $m);
        $chars = self::chars($text);
        $first = $chars[0] ?? null;
        if ($first !== null && self::isLower($first) && preg_match('/\p{Lu}/u', $m[0]) !== 1) {
            return mb_strtoupper($first).implode('', array_slice($chars, 1));
        }

        return $text;
    }

    /**
     * Whether a word may change once more follows it: a digit at its end, a mark a rule reads, or the start of "e.g.",
     * "i.e.", "etc." or "vs." (the relay's `unsettled`).
     */
    private static function unsettled(string $word): bool
    {
        $lower = mb_strtolower($word);
        foreach (['-', '—', '–', '&', '%', '+', '~', '≈', ';', '(', ')', '[', ']', '"', '“', '”', '…', '→', '>'] as $mark) {
            if (str_contains($lower, $mark)) {
                return true;
            }
        }
        if (preg_match('/[0-9]$/', $lower) === 1 || str_ends_with($lower, '..') || array_filter(self::chars($lower), self::isEmoji(...)) !== []) {
            return true;
        }
        // As written, in lower case (so "I" is settled at once).
        foreach (['e.g.', 'i.e.', 'etc.', 'vs.'] as $short) {
            if (str_starts_with($short, $word)) {
                return true;
            }
        }

        return false;
    }

    /** Where the pending words may be cut (the relay's `last_cut`). */
    private static function lastCut(string $pending, string $head): ?int
    {
        $cut = strlen($pending);
        while (true) {
            $open = self::openBracket(substr($pending, 0, $cut));
            if ($open !== null) {
                $cut = $open;
            }
            $trimmed = strlen(self::trimEnd(substr($pending, 0, $cut)));
            if ($trimmed === 0) {
                return null;
            }
            $before = substr($pending, 0, $trimmed);
            $start = preg_match('/'.self::SPACE.'(?!.*'.self::SPACE.')/us', $before, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] + strlen($m[0][0]) : 0;
            // A word that began in what was sent is read whole.
            $word = $start === 0 ? $head.$before : substr($pending, $start, $trimmed - $start);
            if (self::unsettled($word)) {
                $cut = $start;

                continue;
            }
            // A range ("3-4") waits for the whole word after it: only a unit makes it one.
            $prior = self::trimEnd(substr($pending, 0, $start));
            $previousStart = preg_match('/'.self::SPACE.'(?!.*'.self::SPACE.')/us', $prior, $pm, PREG_OFFSET_CAPTURE) === 1 ? $pm[0][1] + strlen($pm[0][0]) : 0;
            if ($start > 0 && preg_match('/^(?:[0-9]{1,3}-[0-9]{1,3}|[0-9]+\+)$/', substr($prior, $previousStart)) === 1) {
                $cut = $previousStart;

                continue;
            }

            return $trimmed;
        }
    }

    /** Where a bracket that is still open starts in $text (the relay's `open_bracket`). */
    private static function openBracket(string $text): ?int
    {
        $open = null;
        $openChar = 0;
        $offset = 0;
        $index = 0;
        foreach (self::chars($text) as $c) {
            if ($c === '(' || $c === '[') {
                $open = $offset;
                $openChar = $index;
            } elseif ($c === ')' || $c === ']') {
                $open = null;
            }
            if ($open !== null && $index - $openChar > self::BRACKET_MAX + 1) {
                $open = null;
            }
            $offset += strlen($c);
            $index++;
        }

        return $open;
    }

    public static function transform(string $text, bool $last, bool $continued = false, string $script = 'latin'): string
    {
        $s = self::chars($text);
        $s = self::links($s);
        $s = self::brackets($s, $continued);
        $s = self::dashes($s, $continued);
        $s = self::ranges($s, $script);
        $s = self::symbols($s, $last, $script);
        $s = self::semicolons($s);
        $s = self::ellipses($s, $last);
        $s = array_values(array_filter($s, fn (string $c): bool => ! self::isEmoji($c)));
        $out = self::tidy($s);

        return $last ? self::trimEnd($out) : $out;
    }

    /** @param  list<string>  $s */
    private static function startsAt(array $s, int $i, string $word): bool
    {
        $w = self::chars($word);
        if ($i + count($w) > count($s)) {
            return false;
        }
        foreach ($w as $j => $c) {
            if (mb_strtolower($s[$i + $j]) !== mb_strtolower($c)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $s
     * @return list<string>
     */
    private static function links(array $s): array
    {
        $out = [];
        $n = count($s);
        $i = 0;
        while ($i < $n) {
            if ($s[$i] === '[') {
                $close = null;
                for ($j = $i + 1; $j < $n; $j++) {
                    if ($s[$j] === ']') {
                        $close = $j;
                        break;
                    }
                }
                if ($close !== null && $close > $i + 1 && ($s[$close + 1] ?? null) === '(' && (self::startsAt($s, $close + 2, 'http://') || self::startsAt($s, $close + 2, 'https://'))) {
                    $end = null;
                    for ($j = $close + 2; $j < $n; $j++) {
                        if ($s[$j] === ')' || self::isSpace($s[$j])) {
                            $end = $j;
                            break;
                        }
                    }
                    if ($end !== null && $s[$end] === ')') {
                        array_push($out, ...array_slice($s, $i + 1, $close - $i - 1));
                        $i = $end + 1;

                        continue;
                    }
                }
            }
            $out[] = $s[$i];
            $i++;
        }

        return $out;
    }

    /**
     * @param  list<string>  $s
     * @return list<string>
     */
    private static function brackets(array $s, bool $continued): array
    {
        $out = [];
        $n = count($s);
        $i = 0;
        while ($i < $n) {
            $c = $s[$i];
            if ($c !== '(' && $c !== '[') {
                $out[] = $c;
                $i++;

                continue;
            }
            $closeChar = $c === '(' ? ')' : ']';
            $close = null;
            for ($j = $i + 1; $j < $n && $j - $i - 1 <= self::BRACKET_MAX; $j++) {
                if ($s[$j] === $closeChar || $s[$j] === $c) {
                    $close = $j;
                    break;
                }
            }
            if ($close === null || $s[$close] !== $closeChar || $close <= $i + 1) {
                $out[] = $c;
                $i++;

                continue;
            }
            $inner = implode('', array_slice($s, $i + 1, $close - $i - 1));
            if (in_array(mb_strtolower(self::trim($inner)), self::STAGE, true)) {
                while ($out !== [] && end($out) === ' ') {
                    array_pop($out);
                }
                $i = $close + 1;

                continue;
            }
            if ($c === '[') {
                $out[] = $c;
                $i++;

                continue;
            }
            while ($out !== [] && end($out) === ' ') {
                array_pop($out);
            }
            if ($continued || $out !== []) {
                $out[] = ',';
                $out[] = ' ';
            }
            array_push($out, ...self::chars(self::trim($inner)));
            $out[] = ',';
            $i = $close + 1;
        }

        return $out;
    }

    /**
     * @param  list<string>  $s
     * @return list<string>
     */
    private static function dashes(array $s, bool $continued): array
    {
        $out = [];
        $n = count($s);
        $i = 0;
        while ($i < $n) {
            $c = $s[$i];
            if (in_array($c, ['—', '–', '-'], true) && $i > 0 && $s[$i - 1] === ' ' && ($s[$i + 1] ?? null) === ' ' && ($continued || count($out) > 1)) {
                while ($out !== [] && end($out) === ' ') {
                    array_pop($out);
                }
                $out[] = ',';
                $out[] = ' ';
                $i += 2;

                continue;
            }
            if ($c === '—' && $i > 0 && self::isAlpha($s[$i - 1]) && isset($s[$i + 1]) && self::isAlpha($s[$i + 1])) {
                $out[] = ',';
                $out[] = ' ';
                $i++;

                continue;
            }
            $out[] = $c;
            $i++;
        }

        return $out;
    }

    /**
     * @param  list<string>  $s
     * @return list<string>
     */
    private static function ranges(array $s, string $script): array
    {
        $out = [];
        $n = count($s);
        $i = 0;
        while ($i < $n) {
            if (self::isDigit($s[$i]) && ($i === 0 || ! (self::isAlnum($s[$i - 1]) || in_array($s[$i - 1], ['-', '.', '/', ':'], true)))) {
                $a = self::digitsAt($s, $i);
                $dash = $i + $a;
                if ($a >= 1 && $a <= 3 && ($s[$dash] ?? null) === '-') {
                    $b = self::digitsAt($s, $dash + 1);
                    $after = $s[$dash + 1 + $b] ?? null;
                    // A unit after it ("3-4 weeks", "10-20%"): a score or a date stays as it is.
                    $unit = false;
                    if ($after === '%') {
                        $unit = true;
                    } elseif ($after === ' ') {
                        $word = '';
                        for ($j = $dash + 2 + $b; $j < $n && self::isAlpha($s[$j]); $j++) {
                            $word .= $s[$j];
                        }
                        $unit = in_array(mb_strtolower($word), self::UNITS, true);
                    }
                    if ($b >= 1 && $b <= 3 && $unit) {
                        array_push($out, ...array_slice($s, $i, $a), ...self::chars(self::WORDS[$script][4]), ...array_slice($s, $dash + 1, $b));
                        $i = $dash + 1 + $b;

                        continue;
                    }
                }
                array_push($out, ...array_slice($s, $i, $a));
                $i += $a;

                continue;
            }
            $out[] = $s[$i];
            $i++;
        }

        return $out;
    }

    /**
     * @param  list<string>  $s
     * @return list<string>
     */
    private static function symbols(array $s, bool $last, string $script): array
    {
        [$and, $percent, $about, $orMore, , $arrow] = self::WORDS[$script];
        $out = [];
        $n = count($s);
        $boundary = fn (int $i): bool => $i === 0 || ! self::isAlnum($s[$i - 1]);
        $i = 0;
        while ($i < $n) {
            $c = $s[$i];
            if ($c === '&' && $i > 0 && $s[$i - 1] === ' ' && ($s[$i + 1] ?? null) === ' ') {
                array_push($out, ...self::chars($and));
                // Arabic writes و joined to the next word.
                $i += $script === 'arabic' ? 2 : 1;

                continue;
            }
            if ($c === '%' && $i > 0 && (self::isDigit($s[$i - 1]) || $s[$i - 1] === ' ' && $i > 1 && self::isDigit($s[$i - 2]))) {
                if ($out !== [] && end($out) === ' ') {
                    array_pop($out);
                }
                array_push($out, ...self::chars($percent));
                $i++;

                continue;
            }
            if (($c === '~' || $c === '≈') && $boundary($i)) {
                $digit = ($s[$i + 1] ?? null) === ' ' ? $i + 2 : $i + 1;
                if (isset($s[$digit]) && self::isDigit($s[$digit])) {
                    array_push($out, ...self::chars($about));
                    $i = $digit;

                    continue;
                }
            }
            if (self::isDigit($c) && $boundary($i)) {
                $d = self::digitsAt($s, $i);
                if (($s[$i + $d] ?? null) === '+' && ($s[$i + $d + 1] ?? null) === ' ') {
                    array_push($out, ...array_slice($s, $i, $d));
                    // Urdu and Arabic say the unit first: "5 سال یا زیادہ", "5 سنوات أو أكثر".
                    $word = 0;
                    while (isset($s[$i + $d + 2 + $word]) && self::isAlpha($s[$i + $d + 2 + $word])) {
                        $word++;
                    }
                    if ($script !== 'latin' && $word > 0) {
                        array_push($out, ' ', ...array_slice($s, $i + $d + 2, $word), ...self::chars($orMore));
                        $i += $d + 2 + $word;

                        continue;
                    }
                    array_push($out, ...self::chars($orMore));
                    $i += $d + 1;

                    continue;
                }
                array_push($out, ...array_slice($s, $i, $d));
                $i += $d;

                continue;
            }
            if ($i > 0 && $s[$i - 1] === ' ') {
                if ($c === '→' && ($s[$i + 1] ?? null) === ' ') {
                    array_push($out, ...self::chars($arrow));
                    $i++;

                    continue;
                }
                if ($c === '-' && ($s[$i + 1] ?? null) === '>' && ($s[$i + 2] ?? null) === ' ') {
                    array_push($out, ...self::chars($arrow));
                    $i += 2;

                    continue;
                }
            }
            if ($boundary($i) && $script === 'latin') {
                $found = null;
                foreach (['e.g.' => 'for example', 'i.e.' => 'that is', 'vs.' => 'versus', 'etc.' => 'and so on'] as $from => $to) {
                    if (implode('', array_slice($s, $i, count(self::chars($from)))) === $from) {
                        $found = [$from, $to];
                        break;
                    }
                }
                if ($found !== null) {
                    array_push($out, ...self::chars($found[1]));
                    $len = count(self::chars($found[0]));
                    if ($found[0] === 'etc.') {
                        $next = null;
                        for ($j = $i + $len; $j < $n; $j++) {
                            if (! self::isSpace($s[$j])) {
                                $next = $s[$j];
                                break;
                            }
                        }
                        if ($next !== null && self::isUpper($next) || $next === null && $last) {
                            $out[] = '.';
                        }
                    }
                    $i += $len;

                    continue;
                }
            }
            $out[] = $c;
            $i++;
        }

        return $out;
    }

    /**
     * @param  list<string>  $s
     * @return list<string>
     */
    private static function semicolons(array $s): array
    {
        $out = [];
        $capital = false;
        $n = count($s);
        for ($i = 0; $i < $n; $i++) {
            $c = $s[$i];
            if ($c === ';') {
                $out[] = '.';
                $capital = true;

                continue;
            }
            if ($capital && self::isAlnum($c)) {
                $capital = false;
                $word = '';
                for ($j = $i; $j < $n && (self::isAlnum($s[$j]) || $s[$j] === "'" || $s[$j] === '’'); $j++) {
                    $word .= $s[$j];
                }
                if (self::isLower($c) && preg_match('/\p{Lu}/u', $word) !== 1) {
                    $out[] = mb_strtoupper($c);

                    continue;
                }
            } elseif ($capital && ! self::isSpace($c)) {
                $capital = false;
            }
            $out[] = $c;
        }

        return $out;
    }

    /**
     * @param  list<string>  $s
     * @return list<string>
     */
    private static function ellipses(array $s, bool $last): array
    {
        $out = [];
        $n = count($s);
        $i = 0;
        while ($i < $n) {
            $len = $s[$i] === '…' ? 1 : ($s[$i] === '.' && ($s[$i + 1] ?? null) === '.' && ($s[$i + 2] ?? null) === '.' ? 3 : 0);
            if ($len > 0 && $i > 0 && ! self::isSpace($s[$i - 1])) {
                $rest = array_slice($s, $i + $len);
                if (array_filter($rest, fn (string $c): bool => ! self::isSpace($c)) === []) {
                    if ($last) {
                        $out[] = '.';
                        $i += $len;

                        continue;
                    }
                } elseif (self::isSpace($rest[0])) {
                    $out[] = ',';
                    $i += $len;

                    continue;
                }
            }
            $out[] = $s[$i];
            $i++;
        }

        return $out;
    }

    private static function isEmoji(string $c): bool
    {
        $o = mb_ord($c);

        return ($o >= 0x1F300 && $o <= 0x1FAFF) || ($o >= 0x1F000 && $o <= 0x1F2FF) || ($o >= 0x2600 && $o <= 0x26FF)
            || ($o >= 0x2700 && $o <= 0x27BF) || $o === 0xFE0F || $o === 0x200D;
    }

    /** @param  list<string>  $s */
    private static function tidy(array $s): string
    {
        $out = [];
        foreach ($s as $c) {
            if ($c === ' ' && end($out) === ' ') {
                continue;
            }
            if (in_array($c, [',', '.', '!', '?'], true)) {
                while ($out !== [] && end($out) === ' ') {
                    array_pop($out);
                }
                if ($c !== ',' && end($out) === ',') {
                    array_pop($out);
                }
                if ($c === ',' && end($out) === ',') {
                    continue;
                }
            }
            $out[] = $c;
        }

        return implode('', $out);
    }

    /** @param  list<string>  $s */
    private static function digitsAt(array $s, int $i): int
    {
        $d = 0;
        while (isset($s[$i + $d]) && self::isDigit($s[$i + $d])) {
            $d++;
        }

        return $d;
    }

    /** @return list<string> */
    private static function chars(string $text): array
    {
        return $text === '' ? [] : mb_str_split($text);
    }

    /** Unicode white space, as Rust's char::is_whitespace. */
    private const SPACE = '[\s\p{Zs}\p{Zl}\p{Zp}\x{85}]';

    private static function isSpace(string $c): bool
    {
        return preg_match('/^'.self::SPACE.'$/u', $c) === 1;
    }

    private static function isAlnum(string $c): bool
    {
        return preg_match('/^[\p{L}\p{N}]$/u', $c) === 1;
    }

    private static function isAlpha(string $c): bool
    {
        return preg_match('/^\p{L}$/u', $c) === 1;
    }

    private static function isDigit(string $c): bool
    {
        return $c >= '0' && $c <= '9' && strlen($c) === 1;
    }

    private static function isLower(string $c): bool
    {
        return preg_match('/^\p{Ll}$/u', $c) === 1;
    }

    private static function isUpper(string $c): bool
    {
        return preg_match('/^\p{Lu}$/u', $c) === 1;
    }

    private static function isQuote(string $c): bool
    {
        return $c === '"' || $c === '“' || $c === '”';
    }

    private static function trimStart(string $text): string
    {
        return (string) preg_replace('/^'.self::SPACE.'+/u', '', $text);
    }

    private static function trimEnd(string $text): string
    {
        return (string) preg_replace('/'.self::SPACE.'+$/u', '', $text);
    }

    private static function trim(string $text): string
    {
        return self::trimEnd(self::trimStart($text));
    }
}
