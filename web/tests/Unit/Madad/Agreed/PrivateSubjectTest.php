<?php

declare(strict_types=1);

use App\Services\Madad\Agreed\Draft\PrivateSubject;
use App\Services\Madad\Agreed\Draft\WhatNow;
use App\Services\Madad\Agreed\PageWords;

/*
 * A call about health, a court case or bank codes never gets a summary marked. The 360 invented calls and the single lines of
 * private_calls.json are judged here and by the call window (desktop/src/madad/now/private.test.ts): a new mistake becomes a row there
 * first. Plain PHP: no database, no clock, no network.
 */

/** @return array<string, mixed> */
function privateCalls(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/Support/private_calls.json'), true, flags: JSON_THROW_ON_ERROR);
}

/** @return array{0: string, 1: string} what is marked for a call in which a price was named */
function markedFor(array $lines): array
{
    return WhatNow::for(['lines' => $lines, 'price' => [500000, 'SAR'], 'date' => true, 'about' => PrivateSubject::of($lines)]);
}

it('marks no summary for a private call, and hardly ever holds back another one', function () {
    $calls = privateCalls()['calls'];
    $isKept = static fn (array $call): bool => markedFor($call['lines'])[0] === 'keep';
    $ids = static fn (array $some): array => array_values(array_column($some, 'id'));

    expect($calls)->toHaveCount(360)
        ->and($ids(array_filter($calls, static fn (array $call): bool => $call['private'] && ! $isKept($call))))->toBe([])
        ->and(count($ids(array_filter($calls, static fn (array $call): bool => ! $call['private'] && $isKept($call)))))->toBeLessThanOrEqual(3);
    foreach (['en', 'ar', 'ur'] as $lang) {
        $own = array_filter($calls, static fn (array $call): bool => str_starts_with($call['id'], $lang));
        expect($own)->toHaveCount(120)->and(array_filter($own, static fn (array $call): bool => $call['private']))->toHaveCount(60);
    }
});

it('finds what one line, or two of them, are about', function (array $row) {
    $lines = array_map(static fn (string $text): array => ['side' => 'me', 'text' => $text, 'lang' => $row['lang']], (array) $row['text']);
    expect(PrivateSubject::of($lines))->toBe($row['about'], implode(' / ', (array) $row['text']));
})->with(static fn (): array => array_map(static fn (array $row): array => [$row], array_column(privateCalls()['lines'], null, 'id')));

it('has every word once, for its own language, in a table that the page knows', function () {
    $table = PageWords::table()['private_subjects'];
    expect(array_keys($table))->toBe(['about', ...WhatNow::PRIVATE_SUBJECTS, 'beginnings', 'codes', 'digits', 'two_digits', 'tens', 'with_a_number', 'number_of', 'other_things', 'reads']);
    foreach (array_intersect_key($table, array_flip([...WhatNow::PRIVATE_SUBJECTS, 'codes', 'digits', 'two_digits', 'tens', 'with_a_number', 'number_of', 'other_things'])) as $name => $lists) {
        foreach (array_filter($lists, is_array(...)) as $lang => $words) {
            expect(array_unique($words))->toHaveCount(count($words), "{$name} {$lang}");
            foreach ($words as $word) {
                $name === 'with_a_number' && preg_match('/\pL/u', $word) !== 1 ? null : expect(preg_match('/\p{Arabic}/u', $word) === 1)->toBe(in_array($lang, ['ar', 'ur'], true), "{$name} {$lang}: {$word}");
            }
        }
    }
});

it('reads a call of three hours in a moment', function () {
    $lines = [];
    foreach (range(1, 30) as $_) { // five times as many calls as at first, so as many lines as then
        foreach (privateCalls()['calls'] as $call) {
            PrivateSubject::of($call['lines']) !== null ? null : array_push($lines, ...$call['lines']);
        }
    }
    expect(count($lines))->toBeGreaterThan(10000);
    $from = hrtime(true);
    expect(PrivateSubject::of($lines))->toBeNull();
    expect((hrtime(true) - $from) / 1e9)->toBeLessThan(4.0);
});
