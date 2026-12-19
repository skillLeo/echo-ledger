<?php

declare(strict_types=1);

use App\Services\Assist\Http\Origin;
use App\Services\Assist\Http\Prompt\PromptBuilder;
use App\Services\Assist\Http\Prompt\Transcript;

/*
 * The shared prompt vectors (services/assist-relay/tests/fixtures/prompt_vectors.json): HTTP mode builds each case and
 * gives the relay's `expected`, byte for byte, so both transports send the same prompt (plan V23-05).
 */

/** @return list<array<string, mixed>> */
function assistPromptVectors(): array
{
    $file = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/services/assist-relay/tests/fixtures/prompt_vectors.json'), true, flags: JSON_THROW_ON_ERROR);

    return $file['cases'];
}

it('builds every shared vector byte for byte as the relay does', function (array $case) {
    $transcript = Transcript::fromConfig();
    foreach ($case['turns'] as $turn) {
        $transcript->push($turn);
    }
    $o = $case['origin'];
    $origin = match ($o['kind']) {
        'answer' => Origin::answer((string) $o['turn_id'], (string) $o['question']),
        'help_now' => Origin::helpNow($o['turn_id'] ?? null, (string) $o['question']),
        default => Origin::rewrite((string) $o['kind'], $o['turn_id'] ?? null, (string) $o['question'], (string) $o['previous'], $o['language'] ?? null),
    };

    $text = PromptBuilder::shipped()->build($case['call'], $transcript, $origin, (string) $case['scope'])->text();

    expect($text)->toBe($case['expected']);
})->with(fn (): array => array_combine(array_column(assistPromptVectors(), 'name'), array_map(fn (array $c): array => [$c], assistPromptVectors())));
