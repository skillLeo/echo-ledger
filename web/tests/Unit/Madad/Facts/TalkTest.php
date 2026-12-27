<?php

declare(strict_types=1);

use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Lines;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Support/gate_world.php';

/*
| How people talk about a price, a day and what is in it: more than two thousand invented lines in English, Arabic, Urdu and
| Roman Urdu (Support/talk_cases.json and talk_cases_more.json, no file above 1 MiB). One row: "w" what it shows, "l" the language the engine names, "t" the lines, "c"
| the claims [line, quote, kind, words for the topic, line of the yes, quote of the yes, topic], "x" the fact that must come
| out ("-" none, "+" any), "on" the day of the call where it matters, "s" what it is when it is no call: the lines of a
| document or a web page stand on one page, a voice note is spoken. A row marked "open" still comes out wrong: that number may only go down.
*/

const TALK_STILL_OPEN = 13;

/** @return array<string, list<array<string, mixed>>> the rows by what they show */
function talkRows(): array
{
    static $groups = [];
    $files = ['talk_cases.json', 'talk_cases_more.json'];
    $rows = fn (string $file): array => json_decode((string) file_get_contents(__DIR__.'/Support/'.$file), true, flags: JSON_THROW_ON_ERROR);
    foreach ($groups === [] ? array_merge(...array_map($rows, $files)) : [] as $n => $row) {
        $groups[$row['w']][] = ['n' => $n + 1, ...$row];
    }

    return $groups;
}

/**
 * Whether the right fact comes out, whatever word a refusal has; else what came out.
 *
 * @param  array<string, mixed>  $row
 */
function talkMiss(array $row): ?string
{
    $claims = array_map(fn (array $claim): Claim => new Claim($claim[0], $claim[1], $claim[2], 'offered', topic: $claim[6] ?? 'T1', topicWords: $claim[3] ?? [], yesRef: $claim[4] ?? null, yesQuote: $claim[5] ?? null), $row['c']);
    $isPage = in_array($row['s'] ?? 'call', ['document', 'web'], true);
    $lines = $isPage ? gatePage($row['t'], []) : Lines::ofCall(gateSegments($row['t'], $row['l'] ?: null));
    $outcome = gateOutcome(Gates::run($row['s'] ?? 'call', $lines, $claims, isset($row['on']) ? Carbon::parse($row['on']) : null));
    $facts = implode(' | ', array_filter(explode(' | ', $outcome), fn (string $part): bool => preg_match('/^(?:said|offered|accepted) /', $part) === 1));
    $isRight = match ($row['x']) {
        '-' => $facts === '',
        '+' => $facts !== '',
        default => $facts === $row['x'],
    };

    return $isRight ? null : "row {$row['n']}: ".implode(' / ', array_map(fn (string|array $line): string => is_array($line) ? $line[0] : $line, $row['t']))." → {$outcome}, not {$row['x']}";
}

it('hears what people mean', function (string $what) {
    $wrong = array_values(array_filter(array_map(talkMiss(...), array_filter(talkRows()[$what], fn (array $row): bool => ! ($row['open'] ?? false)))));

    expect($wrong)->toBe([]);
})->with(fn (): array => array_keys(talkRows()));

it('has no more open rows than before, and no open row that is right by now', function () {
    $open = array_filter(array_merge(...array_values(talkRows())), fn (array $row): bool => $row['open'] ?? false);

    expect(count($open))->toBeLessThanOrEqual(TALK_STILL_OPEN)
        ->and(array_values(array_filter($open, fn (array $row): bool => talkMiss($row) === null)))->toBe([]);
});

it('keeps a price that may be for each month and asks for it, and is sure when that was said right at it', function (string $said, string $price, string $lang, bool $isSure) {
    $lines = Lines::ofCall(gateSegments([$said], $lang));
    $passed = Gates::run('call', $lines, [new Claim('L1', $price, 'price', 'offered', topic: 'T1', topicWords: [])]);

    expect($passed->facts)->toHaveCount(1)->and($passed->facts[0]->isSure())->toBe($isSure);
})->with([
    ['me: The lamps are seventy riyals, every month.', 'seventy riyals', 'en', false],
    ['me: The photos are 700 riyals, per year', '700 riyals', 'en', false],
    ['me: الصور بـ 700 ريال، كل شهر', '700 ريال', 'ar', false],
    ['me: تصویریں 700 ریال، ماہانہ', '700 ریال', 'ur', false],
    ['me: The care is 700 riyals a month', '700 riyals', 'en', true],
    ['me: The care is 700 riyals per month, the lamps are free', '700 riyals', 'en', true],
    ['me: الصيانة بـ 700 ريال شهريا', '700 ريال شهريا', 'ar', true],
]);
