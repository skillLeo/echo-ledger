<?php

declare(strict_types=1);

use App\Services\Assist\AssistPrepBuild;

/*
| The answers a person wrote in a preparation (AssistPrepBuild::withOwnAnswers()): whatever our AI returns, each is there once, at its own question.
*/

it('keeps every own answer at its own question', function (array $was, array $ai, array $then) {
    $row = fn (string $line): array => ['q' => strtok($line, '|'), 'why' => '', 'answer' => strtok('|'), 'type' => '', 'own' => strtok('|') === 'me'];
    $result = AssistPrepBuild::withOwnAnswers(['questions' => array_map($row, $ai), 'summary' => 'x'], array_map($row, $was));

    expect(array_map(fn (array $q): string => $q['q'].'|'.$q['answer'].($q['own'] ? '|me' : ''), $result['questions']))->toBe($then)->and($result['summary'])->toBe('x');
})->with([
    'our AI answers the second with the words of the first' => [['A?|Yes.|me', 'B?|No, never.|me'], ['B?|Yes.'], ['A?|Yes.|me', 'B?|No, never.|me']],
    'the same words at two questions, both left out' => [['A?|Yes.|me', 'B?|Yes.|me'], ['C?|Yes.'], ['A?|Yes.|me', 'B?|Yes.|me']],
    'the same question twice' => [['A?|One.|me', 'A?|Two.|me'], ['A?|x'], ['A?|One.|me', 'A?|Two.|me']],
    'the same question twice, returned twice' => [['A?|One.|me', 'A?|Two.|me'], ['A?|x', 'A?|y'], ['A?|One.|me', 'A?|Two.|me']],
    'in Urdu' => [['قیمت کیا ہے؟|نو ہزار۔|me'], ['کب؟|کل۔'], ['قیمت کیا ہے؟|نو ہزار۔|me', 'کب؟|کل۔']],
    'the place it had is beyond the end' => [['A?|a', 'B?|b', 'C?|Mine.|me'], [], ['C?|Mine.|me']],
    'nothing of one\'s own' => [['A?|a'], ['B?|b'], ['B?|b']],
    'nothing before' => [[], ['B?|b'], ['B?|b']],
]);
