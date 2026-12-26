<?php

declare(strict_types=1);

use App\Services\Madad\Agreed\Draft\Points;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Found;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Lines;
use Illuminate\Support\Carbon;

/*
| The short made-up calls of tools/madad-facts, handed to the rules of a page as a finished call is: their lines, and the facts
| that passed the gates of the reading. What a model claims comes from the answers written by hand, and with [$lies] from
| everything that must never be believed as well.
*/

/** @return array<string, array{0: array<string, mixed>}> */
function shortCalls(): array
{
    $calls = [];
    foreach (glob(dirname(__DIR__, 6).'/tools/madad-facts/short/open/*.json') ?: [] as $file) {
        $call = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $calls[$call['id'].' '.$call['about']] = [$call];
    }

    return $calls;
}

/** @return list<Line> */
function shortLines(array $call): array
{
    $me = $call['recording'] === 'one_channel' ? $call['speaker_me'] : 'Me';
    $other = $call['recording'] === 'one_channel' ? ($me === 'Speaker A' ? 'Speaker B' : 'Speaker A') : 'Client';

    return Lines::ofCall(array_map(static fn (array $line): array => [...$line, 'start_ms' => $line['at_ms'], 'speaker' => $line['who'] === 'me' ? $me : $other,
        'language' => explode('-', $call['language'])[0], 'words' => []], $call['lines']), $call['recording'] === 'one_channel' ? $me : null);
}

/**
 * The facts as the project's door gives them after the reading.
 *
 * @param  list<array<string, mixed>>  $claimed  rows of the sheet
 * @return list<array<string, mixed>>
 */
function shortRead(array $call, array $claimed): array
{
    $claims = array_map(static fn (array $one): Claim => new Claim('L'.$one['n'], $one['quote'], $one['kind'], ($one['status'] ?? 'offered') === 'said' ? 'said' : 'offered', topic: $one['topic'],
        topicWords: $call['topics'][$one['topic']]['names'], yesRef: isset($one['yes']) ? 'L'.$one['yes']['n'] : null, yesQuote: $one['yes']['quote'] ?? null), $claimed);
    $found = Gates::run('call', shortLines($call), $claims, Carbon::parse($call['start']))->facts;

    return array_map(static fn (Found $fact, int $n): array => [
        ...array_intersect_key($fact->columns(), array_flip(['kind', 'value', 'status', 'said_by', 'quote', 'answer', 'start_ms'])),
        'id' => 'f'.($n + 1), 'topic_id' => $fact->topic, 'line' => $fact->quote->line->index, 'replaced' => false, 'verdict' => null,
    ], $found, array_keys($found));
}

function shortCallPoints(array $call, bool $lies = false): Points
{
    $country = ['SAR' => 'SA', 'PKR' => 'PK', 'AED' => 'AE', 'KWD' => 'KW'][$call['currency']];

    return Points::of(shortRead($call, [...$call['facts'], ...$lies ? $call['traps'] : []]), shortLines($call), [
        'day' => substr($call['start'], 0, 10), 'countries' => [$country], 'private' => [], 'topics' => array_map(static fn (array $topic): array => array_fill_keys(['en', 'ar', 'ur'], $topic['names'][0]), $call['topics']),
    ]);
}

/** What the points of a short call are measured against (Points::of). */
function shortCallAbout(array $call): array
{
    return ['day' => substr($call['start'], 0, 10), 'countries' => [['SAR' => 'SA', 'PKR' => 'PK', 'AED' => 'AE', 'KWD' => 'KW'][$call['currency']]], 'private' => [], 'topics' => []];
}

/**
 * Lines as an honest writer writes them: the thing beside a value, else the words as they were said.
 *
 * @param  list<array<string, mixed>>  $sent  PageLines::sent
 * @param  list<string>  $languages
 * @return array<string, array<string, array{label: string, text: string}>>
 */
function honestLines(array $sent, array $languages): array
{
    return array_combine(array_column($sent, 'id'), array_map(static fn (array $point): array => array_fill_keys($languages, ['label' => array_first($point['about']) ?? 'It', 'text' => $point['program_writes'] === [] ? $point['quotes'][0]['words'] : '']), $sent));
}

/** @return array{same: array<string, bool>, missing: list<array{line: string, quote: string}>, work: null, talked: list<string>} a second reader that finds everything right */
function allTheSame(array $lines, array $missing = []): array
{
    return ['same' => array_fill_keys(array_column($lines, 'id'), true), 'missing' => $missing, 'work' => null, 'talked' => []];
}
