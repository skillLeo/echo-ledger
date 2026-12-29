<?php

declare(strict_types=1);

namespace App\Services\Madad\Checking;

use App\Services\Madad\Agreed\Draft\Problem;
use App\Services\Madad\Agreed\Draft\TwoLanguages;
use App\Services\Madad\Agreed\PageDay;
use App\Services\Madad\Agreed\PageMoney;
use App\Services\Madad\Agreed\PageText;
use App\Services\Madad\Agreed\PageWords;
use App\Services\Madad\Agreed\Refused;
use Illuminate\Support\Str;

/**
 * What one press on "Check" makes of the owner's work. It takes only what the page offered: an answer by its number, a person by
 * their id, a day that is one. What somebody typed is never repaired.
 *
 * @phpstan-import-type Work from OwnerWork
 * @phpstan-import-type Typed from OwnerWork
 * @phpstan-import-type Value from \App\Services\Madad\Agreed\Draft\Point
 * @phpstan-import-type Checked from CheckPage
 */
final class Press
{
    private const LETTERS = 300;

    private const NAME_LETTERS = 80;

    /** Where the owner may write a line of their own. An open question has its own button. */
    public const GROUPS = ['price_dates', 'tasks', 'not_included', 'terms'];

    /** Which question a typed field answers: a day says nothing about the money. What is not here is answered only by its own tap. */
    private const ANSWERED_BY = [
        Problem::TwoReadings->value => ['money', 'percent'],
        Problem::WhichMoney->value => ['money', 'unit'],
        Problem::About->value => ['money', 'percent'],
        Problem::TwoDays->value => ['date'],
    ];

    /**
     * @param  Work  $work
     * @param  array<string, mixed>  $typed
     * @param  array<string, string>  $both  the fields whose two languages go together, with the language that was written for the owner; empty: none was (OwnerWords)
     * @return Work
     */
    public static function of(CheckPage $check, array $work, string $do, string $id, array $typed, array $both = []): array
    {
        return match ($do) {
            'pick', 'day', 'no_day', 'who', 'yes' => self::answered($check, $work, $do, $check->line($id), $typed),
            'right' => self::whole($check, $work, $check->line($id), $typed),
            'person' => [...$work, 'them' => self::name($typed['name'] ?? null)],
            'out' => self::out($check, $work, $check->line($id)),
            'back' => self::on($work, $check->line($id), ['out' => false]),
            'in_price', 'as_said' => self::priced($check, $work, $do === 'in_price', $check->line($id), $typed),
            'edit' => self::edited($check, $work, $check->line($id), $typed, $both),
            'add' => self::added($check, $work, $id, $typed, $both),
            'ask' => self::asked($check, $work, $id),
            'leave' => [...$work, 'left' => array_values(array_unique([...($work['left'] ?? []), self::offered($check, $id)]))],
            'typed' => [...$work, 'open' => ['what' => self::what($typed), 'typed' => self::half($typed)]],
            'close' => array_diff_key($work, ['open' => 0]),
            default => throw new CannotCheck('not_now'),
        };
    }

    /**
     * @param  Work  $work
     * @param  Checked  $line
     * @param  array<string, mixed>  $typed
     * @return Work
     */
    private static function answered(CheckPage $check, array $work, string $do, array $line, array $typed): array
    {
        $ask = is_string($typed['ask'] ?? null) ? $typed['ask'] : '';
        // Only a question that still waits: a page that was opened before does not answer it a second time.
        if (! in_array($ask, $line['open'], true)) {
            throw new CannotCheck('changed');
        }
        self::sawIt($check, $line, $typed[$do === 'pick' ? 'line' : 'is'] ?? null);
        $isDay = $ask === Problem::TwoDays->value;
        if ($do === 'pick') {
            $options = $check->options($line, $ask);
            $number = is_string($typed['n'] ?? null) && ctype_digit($typed['n']) ? (int) $typed['n'] : -1;
            $pick = $options[$number] ?? throw new CannotCheck('changed');
            // The answers can change while a page is open: a tap counts for the one that was read.
            if (isset($typed['is']) && $typed['is'] !== CheckPage::sign($pick)) {
                throw new CannotCheck('changed');
            }
            // A time belongs to its day, but one that the owner typed is theirs.
            $time = isset($pick['date']) ? self::ownTime($check, $line) : [];
            $change = ['value' => $ask === Problem::TwoAnswers->value ? self::answer($check, $line, $pick) : [...array_diff_key($line['value'], isset($pick['date']) ? ['time' => 0] : []), ...$pick, ...$time]];
        } elseif ($do === 'day' || $do === 'no_day') {
            $day = $do === 'day' ? PageText::plainDigits(is_string($typed['date'] ?? null) ? $typed['date'] : '') : null;
            if (! $isDay || ($day !== null && ! PageDay::isDay($day))) {
                throw new CannotCheck('bad_day', 'date');
            }
            $value = [...array_diff_key($line['value'], ['date' => 0, 'time' => 0]), ...($day === null ? [] : ['date' => $day, ...self::ownTime($check, $line)])];
            // "Go live" without a day says nothing. It is taken out, where its owner sees it, and never left as half a line.
            $isEmpty = $value === [] && $line['group'] === 'price_dates' && array_filter($line['text']) === [];
            $change = ['value' => $value, ...($isEmpty ? ['out' => true] : [])];
        } elseif ($do === 'who') {
            $who = $typed['who'] ?? null;
            if ($ask !== Problem::Who->value || ! in_array($who, ['me', 'them'], true)) {
                throw new CannotCheck('no_who');
            }
            $change = ['who' => $who];
        } elseif (in_array($ask, [Problem::Who->value, Problem::TwoDays->value, Problem::OfWhat->value, CheckPage::BROKEN], true)) {
            throw new CannotCheck('not_now'); // "yes" is no answer to these
        } else {
            $change = [];
        }

        return self::on($work, $line, [...$change, 'done' => [...array_diff($line['asked'], $line['open']), $ask]]);
    }

    /**
     * "Yes, that is right" to a whole line: every question of it that has one answer is answered with that one, and which they were is kept.
     * Those that have none, or two, stay open.
     *
     * @param  Work  $work
     * @param  Checked  $line
     * @param  array<string, mixed>  $typed
     * @return Work
     */
    private static function whole(CheckPage $check, array $work, array $line, array $typed): array
    {
        $parts = $check->parts($line);
        if ($parts === []) {
            throw new CannotCheck('changed');
        }
        self::sawIt($check, $line, $typed['is'] ?? '');
        $change = [];
        foreach ($parts as $ask => $answer) {
            if (is_array($answer)) {
                $change['value'] = [...array_diff_key($line['value'], ['date' => 0, 'time' => 0]), ...$answer, ...self::ownTime($check, $line)];
            } elseif ($ask === Problem::Who->value && is_string($answer)) {
                $change['who'] = $answer;
            }
        }
        $asks = array_keys($parts);

        return self::on($work, $line, [...$change, 'done' => [...array_diff($line['asked'], $line['open']), ...$asks], 'together' => $asks]);
    }

    /**
     * "It is in the price": what only a person can say of words like "the delivery is free". Another tap takes it away.
     *
     * @param  Work  $work
     * @param  Checked  $line
     * @param  array<string, mixed>  $typed
     * @return Work
     */
    private static function priced(CheckPage $check, array $work, bool $isIn, array $line, array $typed): array
    {
        if (! ($isIn ? CheckPage::canBeInPrice($line) : $line['gift'] === 'in_price')) {
            throw new CannotCheck('changed');
        }
        self::sawIt($check, $line, $typed['is'] ?? '');

        return self::on($work, $line, ['text' => $isIn ? $check->inPrice() : false]);
    }

    /**
     * A tap counts for what its page showed. A page from before the buttons said that has no word about it, and only the one for a whole
     * line needs it.
     *
     * @param  Checked  $line
     */
    private static function sawIt(CheckPage $check, array $line, mixed $seen): void
    {
        if ($seen !== null && (! is_string($seen) || ! hash_equals($check->seen($line), $seen))) {
            throw new CannotCheck('changed');
        }
    }

    /**
     * One of two whole answers: it brings all that the answers do not share, and nothing of the other one stays. What nobody
     * disputes stays, and so does what the owner typed or tapped, where this answer says nothing about it.
     *
     * @param  Checked  $line
     * @param  Value  $pick
     * @return Value
     */
    private static function answer(CheckPage $check, array $line, array $pick): array
    {
        [$heard, $between] = [$check->heard($line['id']), CheckPage::others($line['options'])];
        $settled = array_merge(...array_map(static fn (string $ask): array => self::ANSWERED_BY[$ask] ?? [], array_values(array_diff($line['asked'], $line['open']))));
        $stays = [];
        foreach ([['money', 'unit'], ['percent', 'of'], ['date'], ['time']] as $part) {
            $is = array_intersect_key($line['value'], array_flip($part));
            $isOwn = $is != array_intersect_key($heard, array_flip($part)) || array_intersect($settled, $part) !== [];
            $stays = $isOwn || array_intersect($between, $part) === [] ? [...$stays, ...$is] : $stays;
        }
        // An amount and a part of another price are one or the other, and a time belongs to its day unless the owner typed it.
        $stays = isset($pick['money']) || isset($pick['percent']) ? array_diff_key($stays, ['money' => 0, 'unit' => 0, 'percent' => 0, 'of' => 0]) : $stays;
        $stays = isset($pick['date']) ? [...array_diff_key($stays, ['time' => 0]), ...self::ownTime($check, $line)] : $stays;

        return [...$stays, ...$pick];
    }

    /**
     * @param  Checked  $line
     * @return array{time?: string} the time of a line when it is not the one of the call
     */
    private static function ownTime(CheckPage $check, array $line): array
    {
        $time = $line['value']['time'] ?? null;

        return $time === null || $time === ($check->heard($line['id'])['time'] ?? null) ? [] : ['time' => $time];
    }

    /**
     * What the owner did with a line of the call, beside what they did with it before.
     *
     * @param  Work  $work
     * @param  Checked  $line
     * @param  array<string, mixed>  $change
     * @return Work
     */
    private static function on(array $work, array $line, array $change): array
    {
        if ($line['mine']) {
            throw new CannotCheck('not_now');
        }
        $did = $work['lines'][$line['id']] ?? [];
        $did = ($did['mark'] ?? '') === $line['mark'] ? $did : [];
        $work['lines'][$line['id']] = array_filter([...$did, ...$change, 'mark' => $line['mark']], static fn (mixed $is): bool => $is !== false);
        if (isset($change['done'])) {
            $work['lines'][$line['id']]['done'] = array_values(array_unique($change['done']));
        }

        return $work;
    }

    /**
     * @param  Work  $work
     * @param  Checked  $line
     * @return Work
     */
    private static function out(CheckPage $check, array $work, array $line): array
    {
        $work = ($work['open']['what'] ?? null) === $line['id'] ? array_diff_key($work, ['open' => 0]) : $work;
        if (! $line['mine']) {
            return self::on($work, $line, ['out' => true]);
        }

        return [...$work, 'added' => array_values(array_filter($work['added'] ?? [], static fn (array $one): bool => $one['id'] !== $line['id']))];
    }

    /**
     * @param  Work  $work
     * @param  Checked  $line
     * @param  array<string, mixed>  $typed
     * @param  array<string, string>  $both
     * @return Work
     */
    private static function edited(CheckPage $check, array $work, array $line, array $typed, array $both): array
    {
        $label = $line['label'] === [] ? [] : self::words($check, $typed['label'] ?? $line['label'], $line['label'], 'label', $both);
        $value = self::value($line['value'], $typed, $line['group'] === 'price_dates' && $line['text'] === []);
        // Its name and an amount or a day say a price, and the name alone something free. Its place for words was empty, and it may stay so.
        $isEnough = (($line['group'] === 'price_dates' && $value !== []) || ($line['gift'] === 'said' && $label !== [])) && ! self::hasWords($line['text']) && ! self::hasWords($typed['text'] ?? []);
        $text = $line['text'] === [] || $isEnough ? $line['text'] : self::words($check, $typed['text'] ?? $line['text'], $line['text'], 'text', $both);
        $who = $line['who'] !== null || $line['group'] === 'tasks' ? self::who($typed['who'] ?? $line['who'], $line['group'] === 'tasks' && $line['who'] !== null) : null;
        // Which words are not the owner's own: how those speak to the person is still asked about.
        $written = array_filter([...$line['written'], ...($label === $line['label'] ? [] : ['label' => $both['label'] ?? '']), ...($text === $line['text'] ? [] : ['text' => $both['text'] ?? ''])]);
        $change = array_filter(['label' => $label === $line['label'] ? null : $label, 'text' => $text === $line['text'] ? null : $text, 'value' => $value == $line['value'] ? null : $value, 'who' => $who === $line['who'] ? null : $who], static fn (mixed $is): bool => $is !== null);
        if ($line['mine']) {
            $work['added'] = array_map(static fn (array $one): array => $one['id'] === $line['id'] ? array_filter([...$one, ...$change, 'written' => $written], static fn (mixed $is): bool => $is !== []) : $one, $work['added'] ?? []);

            return array_diff_key($work, ['open' => 0]);
        }
        $why = $typed['why'] ?? null;
        if ($change !== [] && ! in_array($why, ['said', 'want'], true)) {
            throw new CannotCheck('no_kind', 'why');
        }
        // An open question stays open when nothing was typed that answers this very question.
        $fields = isset($change['value']) ? CheckPage::others([$line['value'], $change['value']]) : [];
        $done = array_filter($line['asked'], static fn (string $ask): bool => $ask === Problem::TwoAnswers->value
            ? ($between = CheckPage::others($line['options'])) !== [] && array_diff($between, $fields) === []
            : array_intersect(self::ANSWERED_BY[$ask] ?? [], $fields) !== []);
        $done = isset($change['who']) ? [...$done, ...array_intersect($line['asked'], [Problem::Who->value])] : $done;
        $done = $change === [] ? [] : [...$done, ...array_intersect($line['asked'], [CheckPage::LOOK, CheckPage::CHANGED])];
        $change = $change === [] ? [] : [...$change, 'new' => $why === 'want', 'written' => $written ?: false];

        return array_diff_key(self::on($work, $line, [...$change, 'done' => [...array_diff($line['asked'], $line['open']), ...$done]]), ['open' => 0]);
    }

    /**
     * A line of the owner's own, also in place of something that was left out. The words of the call are never taken over for them.
     *
     * @param  Work  $work
     * @param  array<string, mixed>  $typed
     * @param  array<string, string>  $both
     * @return Work
     */
    private static function added(CheckPage $check, array $work, string $id, array $typed, array $both): array
    {
        $isRow = array_any($check->leftOut(), static fn (array $row): bool => $row['id'] === $id && $row['words'] !== null);
        $from = $isRow || str_starts_with($id, 'not_said:') ? ($isRow ? $id : self::offered($check, $id)) : 'new';
        $group = in_array($typed['group'] ?? null, self::GROUPS, true) ? $typed['group'] : throw new CannotCheck('no_group', 'group');
        $words = self::words($check, $typed['words'] ?? [], [], 'words', $both);
        $value = self::value([], $typed, false);
        $who = self::who($typed['who'] ?? null, $group === 'tasks');
        if ($group === 'price_dates' && $value === []) {
            throw new CannotCheck('no_value', 'money');
        }
        $work['added'][] = ['id' => self::newId(), 'group' => $group, 'from' => $from, ...($who === null ? [] : ['who' => $who]), ($group === 'price_dates' ? 'label' : 'text') => $words, ...(($both['words'] ?? '') === '' ? [] : ['written' => [$group === 'price_dates' ? 'label' : 'text' => $both['words']]]), ...($value === [] ? [] : ['value' => $value])];

        return array_diff_key($work, ['open' => 0]);
    }

    /**
     * "Ask James": a question of ours on the page, in our own fixed words.
     *
     * @param  Work  $work
     * @return Work
     */
    private static function asked(CheckPage $check, array $work, string $id): array
    {
        $languages = array_flip($check->languages());
        $line = ['id' => self::newId(), 'group' => 'open', 'from' => self::offered($check, $id), 'asks' => 'them'];
        $question = array_find($check->notSaid(), static fn (array $one): bool => 'not_said:'.$one['id'] === $id);
        if ($question !== null) {
            $line['text'] = array_intersect_key($question, $languages);
        } else {
            $names = $check->oldPoint()['names'] ?? throw new CannotCheck('changed');
            $line['label'] = array_intersect_key($names, $languages) ?: $names;
            $line['text'] = array_map(static fn (string $language): string => CheckWords::say($language, 'ask_day'), array_combine($check->languages(), $check->languages()));
        }
        $work['added'][] = $line;

        return $work;
    }

    /** The id of something that is offered at this moment. */
    private static function offered(CheckPage $check, string $id): string
    {
        $is = array_any($check->notSaid(), static fn (array $one): bool => 'not_said:'.$one['id'] === $id) || ($check->oldPoint()['id'] ?? null) === $id;

        return $is ? $id : throw new CannotCheck('changed');
    }

    // ---- What somebody typed ------------------------------------------------------------------------------------------

    private static function hasWords(mixed $by): bool
    {
        // An empty field of a form comes as null.
        return $by !== null && (! is_array($by) || array_any($by, static fn (mixed $text): bool => $text !== null && (! is_string($text) || trim(mb_scrub($text)) !== '')));
    }

    /**
     * Words by language. When only one language was written anew and nobody wrote the other one to go with it, that one would still
     * say the old thing: then only the new words stand on the page, and both read them.
     *
     * @param  array<string, string>  $was
     * @param  array<string, string>  $both
     * @return array<string, string>
     */
    private static function words(CheckPage $check, mixed $typed, array $was, string $field, array $both): array
    {
        $words = [];
        foreach (is_array($typed) ? array_intersect_key($typed, array_flip($check->languages())) : [] as $language => $text) {
            try {
                $text = is_string($text) ? (string) preg_replace('/[ \t]+/', ' ', PageText::typed(mb_scrub($text))) : '';
            } catch (Refused) {
                throw new CannotCheck('no_words', $field);
            }
            if (mb_strlen($text) > self::LETTERS) {
                throw new CannotCheck('long', $field);
            }
            if (PageWords::forbidden($text) !== []) {
                throw new CannotCheck('never_says', $field);
            }
            $words[$language] = $text;
        }
        $words = array_filter($words, static fn (string $text): bool => $text !== '');
        if ($words === []) {
            throw new CannotCheck('no_words', $field);
        }
        $new = array_filter($words, static fn (string $text, string $language): bool => $text !== ($was[$language] ?? ''), ARRAY_FILTER_USE_BOTH);
        if ($new === [] && count($words) === count($was)) {
            return $was;
        }
        $words = $new === [] || isset($both[$field]) || count($was) < 2 ? $words : $new;
        if (TwoLanguages::inLine([], $words, $check->names()) !== []) {
            throw new CannotCheck('languages', $field);
        }

        return $words;
    }

    /**
     * @param  Value  $value
     * @param  array<string, mixed>  $typed
     * @param  bool  $needsOne  the line says nothing without a value
     * @return Value
     */
    private static function value(array $value, array $typed, bool $needsOne): array
    {
        $is = static fn (string $field): ?string => is_string($typed[$field] ?? null) ? PageText::plainDigits($typed[$field]) : null;
        $isPart = isset($value['of']) || isset($value['percent']);
        $unit = is_string($typed['unit'] ?? null) ? $typed['unit'] : '';
        $isSame = static function (string $money) use ($value): bool {
            try {
                return isset($value['money'], $value['unit']) && PageMoney::toCoins($money, $value['unit']) === $value['money'];
            } catch (Refused) {
                return false;
            }
        };
        // Without a currency only an amount that was not touched stays: for another one nobody guesses it.
        if (! $isPart && ($money = $is('money')) !== null && ! ($unit === '' && $isSame($money))) {
            $value = array_diff_key($value, ['money' => 0, 'unit' => 0]);
            if ($money !== '') {
                if ($unit === '') {
                    throw new CannotCheck('which_unit', 'unit');
                }
                try {
                    $value = ['money' => PageMoney::toCoins($money, $unit), 'unit' => $unit, ...$value];
                } catch (Refused) {
                    throw new CannotCheck('bad_amount', 'money');
                }
            }
        }
        if ($isPart && ($percent = $is('percent')) !== null) {
            $value['percent'] = preg_match('/^(\d{1,3}) ?[%\x{066a}]?$/uD', $percent, $found) === 1 && (int) $found[1] > 0 && (int) $found[1] <= 100 ? (int) $found[1] : throw new CannotCheck('bad_percent', 'percent');
        }
        foreach (['date' => PageDay::isDay(...), 'time' => PageDay::isTime(...)] as $field => $isOne) {
            if (($part = $is($field)) !== null) {
                unset($value[$field]);
                if ($part !== '') {
                    $value[$field] = $isOne($part) ? $part : throw new CannotCheck($field === 'date' ? 'bad_day' : 'bad_time', $field);
                }
            }
        }

        return $value === [] && $needsOne ? throw new CannotCheck('no_value', 'money') : $value;
    }

    private static function who(mixed $who, bool $needsOne): ?string
    {
        return match (true) {
            in_array($who, ['me', 'them'], true) => $who,
            $needsOne => throw new CannotCheck('no_who', 'who'),
            default => null,
        };
    }

    private static function name(mixed $name): string
    {
        try {
            $name = is_string($name) ? PageText::typed(mb_scrub($name)) : '';
        } catch (Refused) {
            $name = '';
        }

        return $name === '' || mb_strlen($name) > self::NAME_LETTERS ? throw new CannotCheck('who_is_it', 'name') : $name;
    }

    /** @param  array<string, mixed>  $typed */
    private static function what(array $typed): string
    {
        $what = $typed['what'] ?? null;

        return is_string($what) && preg_match('/^[a-z0-9_:-]{1,80}$/iD', $what) === 1 ? $what : throw new CannotCheck('not_now');
    }

    /**
     * What is typed and not saved as a line yet. It is kept as it is, for its owner, and goes nowhere else.
     *
     * @param  array<string, mixed>  $typed
     * @return Typed
     */
    private static function half(array $typed): array
    {
        $text = static fn (mixed $is): string => is_string($is) ? Str::limit(mb_scrub($is), 1000, '') : '';
        $half = [];
        foreach (array_intersect_key($typed, array_flip(['label', 'text', 'words', 'money', 'unit', 'percent', 'date', 'time', 'who', 'why', 'group'])) as $field => $is) {
            $half[$field] = is_array($is) ? array_map($text, array_intersect_key($is, array_flip(CheckWords::LANGUAGES))) : $text($is);
        }

        return $half;
    }

    private static function newId(): string
    {
        return 'a'.bin2hex(random_bytes(8));
    }
}
