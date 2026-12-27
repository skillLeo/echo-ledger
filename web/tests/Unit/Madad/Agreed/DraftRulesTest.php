<?php

declare(strict_types=1);

use App\Services\Madad\Agreed\Draft\PointGate;
use App\Services\Madad\Agreed\Draft\PossibleDays;
use App\Services\Madad\Agreed\Draft\Problem;
use App\Services\Madad\Agreed\Draft\TwoLanguages;
use App\Services\Madad\Agreed\Draft\WhatNow;
use App\Services\Madad\KeyFacts\Book;

/*
 * The rules that prepare a page after a call pass the four groups of the shared table agreed_page.json that belong to them,
 * and the rows of draft_cases.json: what people really say (maybe, inshallah, "yes, but", a day that can be two days, an order
 * to the machine). A new mistake becomes a row first. Plain PHP: no database, no clock, no network.
 */

/** @return array<string, array{0: array<string, mixed>}> */
function draftRows(string $group, bool $shared = true): array
{
    $table = $shared ? Book::table('agreed_page') : json_decode((string) file_get_contents(__DIR__.'/Support/draft_cases.json'), true, flags: JSON_THROW_ON_ERROR);
    $rows = $table[$group];
    $cases = [];
    foreach ($rows['cases'] ?? $rows as $row) {
        $cases[trim($row['id'].' '.($row['name'] ?? $row['note'] ?? ''))] = [isset($rows['call']) ? ['call' => $rows['call'], ...$row] : $row];
    }

    return $cases;
}

/** @return list<string> what the gate says about the point of a row */
function draftProblems(array $row): array
{
    return array_map(static fn (Problem $problem): string => $problem->value, PointGate::problems($row['point'], $row['call']));
}

it('finds the days that words can mean', function (array $row) {
    expect(PossibleDays::of($row['text'], $row['lang'], $row['call_day']))->toBe($row['days']);
})->with([...draftRows('possible_days'), ...draftRows('possible_days', shared: false)]);

it('chooses the button that is marked after a call', function (array $row) {
    expect(WhatNow::for($row['call']))->toBe([$row['choice'], $row['reason']]);
})->with([...draftRows('recommend'), ...draftRows('recommend', shared: false)]);

it('lets only what was said onto a page', function (array $row) {
    expect(draftProblems($row))->toBe($row['problems']);
})->with([...draftRows('gates'), ...draftRows('gates', shared: false)]);

it('sees when two languages do not say the same', function (array $row) {
    expect(TwoLanguages::differ($row['first'], $row['first_lang'], $row['second'], $row['second_lang']) === [])->toBe($row['same'])
        ->and(TwoLanguages::differ($row['second'], $row['second_lang'], $row['first'], $row['first_lang']) === [])->toBe($row['same']);
})->with([...draftRows('two_languages'), ...draftRows('two_languages', shared: false)]);

it('names every reason in the three languages of a page', function () {
    foreach (Problem::cases() as $problem) {
        expect(array_keys(array_filter($problem->words(), static fn (string $text): bool => trim($text) !== '')))->toBe(['en', 'ar', 'ur']);
        foreach ($problem->words() as $text) {
            expect(preg_match('/\b(AI|gate|quote|claim|null)\b/i', $text))->toBe(0);
        }
    }
});
