<?php

use App\Stt\EngineNames;

it('reads a model that closed as the one that answers for it, and leaves every other name alone', function () {
    expect(EngineNames::current('universal-3-5-pro'))->toBe('assemblyai-stt-3-7')
        ->and(EngineNames::current('universal-2'))->toBe('universal-2')
        ->and(EngineNames::current('universal-3-6-pro'))->toBe('universal-3-6-pro');
});

it('keeps the order of a list and names each model once', function (mixed $saved, array $read) {
    expect(EngineNames::currentList($saved))->toBe($read);
})->with([
    'a closed name' => [['universal-3-5-pro', 'universal-2'], ['assemblyai-stt-3-7', 'universal-2']],
    'the old and the new name' => [['universal-2', 'universal-3-5-pro', 'assemblyai-stt-3-7'], ['universal-2', 'assemblyai-stt-3-7']],
    'blanks and other values' => [['', ' universal-2 ', null, 7], ['universal-2']],
    'no list' => ['universal-2', []],
    'nothing saved' => [null, []],
]);
