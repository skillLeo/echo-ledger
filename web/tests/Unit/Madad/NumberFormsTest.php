<?php

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;

/*
 * Every way to say a number (number_forms.json), written exactly as it was said. No form may show a wrong number without a mark, and none
 * may lose a number without one. The same check as services/madad-core/tests/number_forms.rs; tools/madad-bench/number_forms.py makes
 * the table and says what each answer means.
 */

/** @param  array{0: string, 1: mixed, 2: string|null}  $want */
function isSameNumber(Fact $got, array $want): bool
{
    [$kind, $value, $unit] = $want;
    $close = is_string($value) || is_string($got->value) ? $got->value === $value : abs($got->value - $value) < 0.006;

    return $got->kind === $kind && $close && $got->unit === $unit;
}

/**
 * 11 for eleven o'clock, 500 for 500 dollars, 21 for the twenty first: the right number, and nobody says what it is.
 *
 * @param  array{0: string, 1: mixed, 2: string|null}  $want
 */
function isNumberWithoutItsKind(Fact $got, array $want): bool
{
    [$kind, $value] = $want;
    if ($got->kind === $kind) {
        return $got->unit === null && isSameNumber($got, [$kind, $value, null]);
    }
    if ($got->kind !== 'number' || is_string($got->value)) {
        return false;
    }
    if (is_string($value)) {
        $said = $kind === 'date' ? explode('-', $value)[0] : $value;

        return ctype_digit($said) && (int) $said == $got->value;
    }

    return abs($value - $got->value * ($kind === 'time' ? 60 : 1)) < 0.006;
}

/**
 * What is wrong with a line: a sure number that nobody said, or a part of what was said is missing without a mark.
 *
 * @param  list<Fact>  $facts
 * @param  list<array{0: string, 1: mixed, 2: string|null}>  $said  what the form says
 * @param  list<array{0: string, 1: mixed, 2: string|null}>  $beside  what its frame says as well, a weekday
 */
function whatIsWrong(array $facts, array $said, array $beside): ?string
{
    // words that nobody could read stand there as they were heard, ثمن آلاف: no number is shown, so it asks
    $asks = fn (Fact $f): bool => $f->odd || $f->late || (is_string($f->value) && in_array($f->kind, ['amount', 'number', 'percent', 'duration'], true));
    $clear = array_filter($facts, fn (Fact $f): bool => ! $asks($f));
    $left = [...$said, ...$beside];
    foreach (['isSameNumber', 'isNumberWithoutItsKind'] as $fits) {
        foreach ($clear as $n => $got) {
            $at = array_find_key($left, fn (array $want): bool => $fits($got, $want));
            if ($at !== null) {
                unset($left[$at], $clear[$n]);
            }
        }
    }
    if ($clear !== []) {
        return 'wrong and sure';
    }
    $missing = count(array_filter(array_keys($left), fn (int $n): bool => $n < count($said)));

    return ! array_any($facts, $asks) && $left !== [] && $missing < count($said) ? 'lost' : null;
}

it('is never wrong and sure about a number that was heard rightly', function (string $talk) {
    $table = Book::table('number_forms');
    [$lines, $bad] = [0, []];
    foreach (array_filter($table['forms'], fn (array $form): bool => $form['talk'] === $talk) as $form) {
        $first = null;
        foreach ($form['said'] as [$words, $said]) {
            $facts = isset($form['fact']) ? [[$form['fact'][0], $said, $form['fact'][1]]] : $said;
            foreach ($table['frames'][$form['lang']][$form['frame']] as $frame) {
                $text = str_replace('{}', $words, $frame[0]);
                $got = KeyFacts::read($text, $form['lang']);
                $wrong = whatIsWrong($got, $facts, [...($frame[1] ?? []), ...($frame[2] ?? [])]);
                $first ??= $wrong === null ? null : "{$form['id']}: {$wrong}. {$text} => ".json_encode(array_map(fn (Fact $f): array => $f->row(), $got), JSON_UNESCAPED_UNICODE);
                $lines++;
            }
        }
        // a known mistake says why it stays in the table, and leaves its list when it is gone
        if (($first !== null) !== isset($table['known'][$form['id']])) {
            $bad[] = $first ?? "{$form['id']} is a known mistake that is gone";
        }
    }

    expect($bad)->toBe([])->and($lines)->toBeGreaterThan(4000);
})->with(['en', 'ar', 'ur', 'ur-Latn', 'ar-en', 'ur-en']);
