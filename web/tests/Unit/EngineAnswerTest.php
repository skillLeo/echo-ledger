<?php

declare(strict_types=1);

use App\Stt\Exceptions\ProviderJobFailed;
use App\Stt\Support\EngineAnswer;
use Illuminate\Support\Sleep;

/* What counts as an engine's transcript, and what is a broken answer (App\Stt\Support\EngineAnswer). */

it('takes words, and a clear "nothing was said", as an answer', function (mixed $list, mixed $text) {
    expect(EngineAnswer::holdsWords($list, $text))->toBeTrue();
})->with([
    'words' => [[['text' => 'hello']], 'hello'],
    'words, no whole text' => [[['text' => 'hello']], null],
    'silence' => [[], ''],
    'silence, spaces only' => [[], " \n"],
    'silence, no whole text' => [[], null],
    'silence, no list' => [null, ''],
]);

it('does not take an answer without its words for a silent recording', function (mixed $list, mixed $text) {
    expect(EngineAnswer::holdsWords($list, $text))->toBeFalse();
})->with([
    'neither field' => [null, null],
    'text, but no words' => [null, 'hello'],
    'text, but an empty list' => [[], 'hello'],
    'a list that is not one' => ['hello', null],
]);

it('reads a broken answer again after a moment', function () {
    Sleep::fake();
    $answers = [[], ['words' => ['hello']]];

    expect(EngineAnswer::read('Soniox', function () use (&$answers): array {
        return array_shift($answers);
    }, fn (array $a): bool => isset($a['words'])))->toBe(['words' => ['hello']]);
    Sleep::assertSleptTimes(1);
});

it('says the engine failed when the answer stays broken, without its words', function () {
    Sleep::fake();
    $reads = 0;
    $read = function () use (&$reads): array {
        $reads++;

        return ['text' => 'a private sentence'];
    };

    expect(fn () => EngineAnswer::read('Soniox', $read, fn (): bool => false))
        ->toThrow(ProviderJobFailed::class, 'Soniox sent an answer without a readable transcript.');
    expect($reads)->toBe(EngineAnswer::READS);
});

it('does not wait for an engine that has no answer yet', function () {
    Sleep::fake();

    expect(EngineAnswer::read('ElevenLabs', fn (): ?array => null, fn (): bool => false))->toBeNull();
    Sleep::assertNeverSlept();
});
