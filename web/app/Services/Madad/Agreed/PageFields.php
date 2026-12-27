<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

/**
 * What the other person types for one line, in a field for each thing: an amount, a percent, a day, an hour, or words. A line with a
 * value takes only another value, because its words say what the value is for (PageSays); a line without one takes other words.
 *
 * Nothing is guessed: what is not clear comes back with a sentence (NotClear). A question is no change. It goes to the owner as a
 * question, so "Can we do Tuesday?" never stands on a page that both agreed.
 *
 * @phpstan-import-type Line from Body
 * @phpstan-import-type Value from Body
 *
 * @phpstan-type Typed array{why?: string, money?: string, unit?: string, percent?: string, date?: string, time?: string, text?: string, group?: string, who?: string, offer?: string, only_if?: list<string>}
 */
final class PageFields
{
    /** Where a new line can stand, in the order they are offered. */
    public const GROUPS = ['price_dates', 'tasks', 'not_included'];

    /** What a form can send for a line, beside the list `only_if`. */
    public const NAMES = ['why', 'money', 'unit', 'percent', 'date', 'time', 'text', 'group', 'who', 'offer'];

    /** No list of words knows every way to ask, but whoever writes a question mark asks. */
    private const ASKS = '/[?\x{00bf}\x{037e}\x{055e}\x{061f}\x{1367}\x{203d}\x{2047}-\x{2049}\x{2753}\x{2754}\x{2e18}\x{2e2e}\x{fe16}\x{fe56}\x{ff1f}]/u';

    /**
     * The fields of [$line] with what stands in them now; none for a question that has a value and no offered answer: only words
     * could answer it, and its value alone would close it unanswered.
     *
     * @param  Line  $line
     * @return array<string, string>
     */
    public static function of(array $line, string $lang): array
    {
        $value = $line['value'] ?? [];
        $parts = array_fill_keys(array_merge(...array_map(array_keys(...), $line['offered'] ?? [])), '');
        if ($line['group'] === 'open' && $value !== [] && $parts === []) {
            return [];
        }
        foreach (['money', 'percent', 'date', 'time'] as $part) {
            if (isset($value[$part])) {
                $parts[$part] = $part === 'money' ? self::amount($value['money'], $value['unit']) : (string) $value[$part];
            }
        }
        unset($parts['unit']);

        return $parts !== [] ? $parts : ['text' => $line['text'][$lang] ?? $line['text']['en'] ?? array_values($line['text'] ?? [''])[0]];
    }

    /**
     * What stands in the fields when somebody opens the sheet of a line: what they asked for before, else what the line says now.
     * Which of the two kinds it is stays open until they choose.
     *
     * @return Typed
     */
    public static function typed(PageChanges $changes, string $which, string $lang): array
    {
        $line = self::line($changes->page, $which);
        $change = $line === null ? $changes->find($which) : $changes->ofLine($line['id']);
        $asked = [...(isset($change['why']) ? ['why' => $change['why']] : []), 'only_if' => $change['only_if'] ?? []];
        $value = static fn (array $value): array => array_map(strval(...), [...$value, ...(isset($value['money']) ? ['money' => self::amount($value['money'], $value['unit'])] : [])]);
        $in = static fn (array $words): string => $words[$lang] ?? $words['en'] ?? array_values($words)[0] ?? '';
        if ($line !== null) {
            $pick = isset($changes->picks[$line['id']]) ? array_find_key($line['offered'] ?? [], static fn (array $one): bool => Body::same($one, $changes->picks[$line['id']])) : null;

            // Of a percent and an amount only the one they changed: beside "40%" the old amount would be wrong.
            $alone = isset($line['value']['percent']) ? array_intersect_key(['percent' => ['money' => ''], 'money' => ['percent' => '']], $change['value'] ?? []) : [];

            return [...self::of($line, $lang), ...array_merge(...array_values($alone)), ...$value($change['value'] ?? []), ...(isset($change['text']) ? ['text' => $in($change['text'])] : []), ...$asked,
                ...(isset($line['offered']) ? ['offer' => $pick !== null ? (string) $pick : (isset($change['value']) ? 'other' : 'open')] : [])];
        }
        $added = is_array($change['line'] ?? null) ? $change['line'] : [];

        return [...array_filter(['group' => $added['group'] ?? '', 'who' => $added['who'] ?? '', 'text' => $in($added['label'] ?? $added['text'] ?? [])]), ...$value($added['value'] ?? []), ...$asked];
    }

    /**
     * The coins a new line can have, those of the page first.
     *
     * @return array<string, string> their names, by their sign
     */
    public static function units(Page $page, string $lang): array
    {
        $all = array_map(static fn (string|array $name): string => is_array($name) ? $name['other'] : $name, PageWords::table()['money'][$lang] ?? PageWords::table()['money']['en']);
        $here = array_fill_keys(array_filter(array_map(static fn (array $line): string => $line['value']['unit'] ?? '', $page->body()['points'])), 0);

        return [...array_intersect_key($all, $here), ...array_diff_key($all, $here)];
    }

    /** "4,500": the number of an amount without its coin. */
    public static function amount(int $coins, string $unit): string
    {
        return explode(' ', PageMoney::write($coins, $unit, 'en'))[0];
    }

    /**
     * [$changes] with what was typed for a line: [$which] is the number of a line of the page, the id of a change that adds one, or
     * empty for a new one.
     *
     * @param  Typed  $typed
     */
    public static function put(PageChanges $changes, string $which, array $typed, string $lang): PageChanges
    {
        $line = self::line($changes->page, $which);
        if ($line === null) {
            return self::added($changes, $which === '' ? null : $which, $typed, $lang);
        }
        $offered = $line['offered'] ?? [];
        if (isset($typed['offer']) && ctype_digit($typed['offer']) && isset($offered[(int) $typed['offer']])) {
            return $changes->withPick($line['id'], $offered[(int) $typed['offer']]);
        }
        if ($offered !== [] && ($typed['offer'] ?? 'other') === 'open') {
            return $changes->withPick($line['id'], null);
        }
        $new = self::changed($line, $typed, $lang);
        $pick = array_find($offered, static fn (array $one): bool => isset($new['value']) && Body::same($one, $new['value']));
        if ($pick !== null) {
            return $changes->withPick($line['id'], $pick); // one of the offered days, typed: it needs nobody's yes any more
        }

        return self::kept(static fn (): PageChanges => $changes->with(['kind' => 'change', ...self::why($typed), 'line' => $line['id'], ...$new]));
    }

    /**
     * [$changes] with the line [$which] taken out of the page.
     *
     * @param  Typed  $typed
     */
    public static function out(PageChanges $changes, string $which, array $typed): PageChanges
    {
        $line = self::line($changes->page, $which) ?? throw new Refused(Reason::UnknownLine);

        return self::kept(static fn (): PageChanges => $changes->with(['kind' => 'remove', ...self::why($typed), 'line' => $line['id']]));
    }

    /** [$changes] without the change [$id], and without those that were only for it. */
    public static function dropped(PageChanges $changes, string $id): PageChanges
    {
        return self::kept(static fn (): PageChanges => $changes->without($id));
    }

    /** [$changes] with the question of line [$which] open again. */
    public static function unpicked(PageChanges $changes, string $which): PageChanges
    {
        $line = self::line($changes->page, $which) ?? throw new Refused(Reason::UnknownLine);

        return self::kept(static fn (): PageChanges => $changes->withPick($line['id'], null));
    }

    /** @return Line|null the line of the page with the number [$which] */
    public static function line(Page $page, string $which): ?array
    {
        return ctype_digit($which) ? $page->body()['points'][(int) $which] ?? null : null;
    }

    public static function isQuestion(string $words): bool
    {
        return preg_match(self::ASKS, $words) === 1;
    }

    /**
     * Only what is another one now.
     *
     * @param  Line  $line
     * @param  Typed  $typed
     * @return array{value: Value}|array{text: array<string, string>}
     */
    private static function changed(array $line, array $typed, string $lang): array
    {
        $fields = self::of($line, $lang);
        if (array_key_exists('text', $fields)) {
            $text = self::words($typed['text'] ?? '');

            return $text === PageText::typed($fields['text']) ? throw new NotClear('same_line') : ['text' => [self::writtenIn($text, $lang) => $text]];
        }
        $value = $line['value'] ?? [];
        $new = [];
        foreach (array_keys($fields) as $part) {
            $is = self::part($part, $typed[$part] ?? '', $value['unit'] ?? '');
            // A part of a price has two fields, and one of them is enough.
            if ($is === null && ! (isset($value['percent']) && in_array($part, ['money', 'percent'], true))) {
                throw new NotClear(self::missing($part));
            }
            if ($is !== null && $is !== ($value[$part] ?? null)) {
                $new[$part] = $is;
            }
        }
        if (isset($new['money'], $value['percent'])) {
            // "40%, 2,500 SAR": nobody knows which of the two they meant.
            $new = isset($new['percent']) ? throw new NotClear('one_of_two') : $new;
        }

        return $new === [] ? throw new NotClear('same_line') : ['value' => [...$new, ...(isset($new['money']) ? ['unit' => $value['unit']] : [])]];
    }

    /** @param  Typed  $typed */
    private static function added(PageChanges $changes, ?string $id, array $typed, string $lang): PageChanges
    {
        if ($id !== null && ! is_array($changes->find($id)['line'] ?? null)) {
            throw new Refused(Reason::UnknownChange);
        }
        $group = in_array($typed['group'] ?? '', self::GROUPS, true) ? $typed['group'] : throw new NotClear('no_group');
        $words = self::words($typed['text'] ?? '');
        $who = $typed['who'] ?? '';
        if ($group === 'tasks' && $who === '') {
            throw new NotClear('no_who');
        }
        $value = [];
        foreach (['money', 'date', 'time'] as $part) {
            if (trim($typed[$part] ?? '') !== '') {
                $value[$part] = self::part($part, $typed[$part], $typed['unit'] ?? '');
            }
        }
        if (isset($value['money'])) {
            $value['unit'] = $typed['unit'] ?? '';
        }
        if ($group === 'price_dates' && $value === []) {
            throw new NotClear('no_value');
        }
        $line = ['group' => $group, ...($who === '' ? [] : ['who' => $who]), ($group === 'price_dates' ? 'label' : 'text') => [self::writtenIn($words, $lang) => $words], ...($value === [] ? [] : ['value' => $value])];

        return self::kept(static fn (): PageChanges => $changes->with(['kind' => 'add', ...self::why($typed), 'line' => $line], $id));
    }

    /** What was typed as the page keeps it; null when nothing was. */
    private static function part(string $part, string $typed, string $unit): int|string|null
    {
        $typed = PageText::plainDigits($typed);
        if ($typed === '') {
            return null;
        }
        if ($part === 'money') {
            try {
                return PageMoney::toCoins($typed, $unit);
            } catch (Refused) {
                throw new NotClear('bad_amount');
            }
        }
        if ($part === 'percent') {
            return preg_match('/^(\d{1,3}) ?[%\x{066a}]?$/uD', $typed, $found) === 1 && (int) $found[1] <= 100 ? (int) $found[1] : throw new NotClear('bad_percent');
        }

        return ($part === 'date' ? PageDay::isDay($typed) : PageDay::isTime($typed)) ? $typed : throw new NotClear(self::missing($part));
    }

    private static function missing(string $part): string
    {
        return ['money' => 'bad_amount', 'percent' => 'bad_percent', 'date' => 'bad_day', 'time' => 'bad_time'][$part];
    }

    /** Arabic or Urdu words that somebody types on the page in another language are read as what they are: كل is "all" here and "tomorrow" there. */
    private static function writtenIn(string $words, string $lang): string
    {
        return match (true) {
            in_array($lang, ['ar', 'ur'], true) || preg_match('/\p{Arabic}/u', $words) !== 1 => $lang,
            preg_match('/[ٹڈڑںےہھکگچپژی]/u', $words) === 1 => 'ur',
            default => 'ar',
        };
    }

    private static function words(string $typed): string
    {
        $words = (string) preg_replace('/[ \t]+/', ' ', PageText::typed(mb_scrub($typed)));

        return match (true) {
            $words === '' => throw new NotClear('no_words'),
            self::isQuestion($words) => throw new NotClear('is_question'),
            default => $words,
        };
    }

    /**
     * Which of the two it is, and on what it depends. Nobody presses for them: "we said" and "I want" are not the same.
     *
     * @param  Typed  $typed
     * @return array{why: string, only_if?: list<string>}
     */
    private static function why(array $typed): array
    {
        $only = $typed['only_if'] ?? [];

        return ['why' => in_array($typed['why'] ?? '', ['said', 'want'], true) ? $typed['why'] : throw new NotClear('no_kind'), ...($only === [] ? [] : ['only_if' => $only])];
    }

    /**
     * A list as it was changed; what the rules of a page refuse comes back as a sentence.
     *
     * @param  callable(): PageChanges  $put
     */
    public static function kept(callable $put): PageChanges
    {
        try {
            return $put();
        } catch (Refused $refused) {
            throw new NotClear(match ($refused->reason) {
                Reason::TooMuch => 'long',
                Reason::TooBig => 'too_big',
                Reason::WordsDiffer => 'only_words',
                Reason::PriceIsNeeded => 'price_needed',
                Reason::PartsAreMore => 'parts_more',
                Reason::EmptyPage => 'last_line',
                Reason::BadLine => 'no_who',
                default => throw $refused,
            });
        }
    }
}
