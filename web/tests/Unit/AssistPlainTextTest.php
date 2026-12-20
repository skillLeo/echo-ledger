<?php

declare(strict_types=1);

use App\Services\Assist\Http\PlainText;

/*
 * The natural style's promise in HTTP mode (services/assist-relay/src/plain.rs): a model's list, bold or heading made
 * one plain paragraph as the words stream, and an answer that followed the instruction left as it is. The cases are the
 * relay's own (services/assist-relay/tests/fixtures/plain_cases.json), so both transports show the same.
 */

/** @return array{unchanged: list<string>, changed: list<array{0: string, 1: string}>, changed_by_language: array<string, list<array{0: string, 1: string}>>} */
function plainCases(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 3).'/services/assist-relay/tests/fixtures/plain_cases.json'), true, flags: JSON_THROW_ON_ERROR);
}

/** $text in every split into two chunks, and word by word, gives the same as all at once. */
function plainOf(string $text, string $language = 'English'): string
{
    $first = new PlainText($language);
    $whole = $first->feed($text).$first->finish();
    $chars = mb_str_split($text);
    for ($at = 1; $at < count($chars); $at++) {
        $filter = new PlainText($language);
        $out = $filter->feed(implode('', array_slice($chars, 0, $at))).$filter->feed(implode('', array_slice($chars, $at))).$filter->finish();
        expect($out)->toBe($whole, "split at {$at} of {$text}");
    }
    $filter = new PlainText($language);
    $out = '';
    foreach (preg_split('/(?<=[\s\p{Zs}])/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $chunk) {
        $out .= $filter->feed($chunk);
    }
    expect($out.$filter->finish())->toBe($whole, "word by word: {$text}");

    return $whole;
}

it('leaves every paragraph that followed the instruction as it is, as the relay does', function () {
    foreach (plainCases()['unchanged'] as $text) {
        $filter = new PlainText;
        expect($filter->feed($text).$filter->finish())->toBe($text)
            ->and($filter->changed())->toBeFalse()
            ->and(plainOf($text))->toBe($text);
    }
});

it('turns every case of bullets, bold, headings, labels and marked language lines into what the relay shows', function () {
    foreach (plainCases()['changed'] as [$text, $plain]) {
        expect(plainOf($text))->toBe($plain);
        $filter = new PlainText;
        $filter->feed($text);
        $filter->finish();
        expect($filter->changed())->toBeTrue();
    }
});

it('gives an Urdu or Arabic answer its symbols in its own words, as the relay does', function () {
    foreach (plainCases()['changed_by_language'] as $language => $cases) {
        foreach ($cases as [$text, $plain]) {
            expect(plainOf($text, $language === 'urdu' ? 'Urdu' : 'Arabic'))->toBe($plain);
        }
    }
});

it('keeps a language label behind a list mark or in bold as its own last line', function (string $text, string $label) {
    $lines = explode("\n", plainOf($text));

    expect($lines)->toHaveCount(2)
        ->and($lines[0])->toBe('One month.')
        ->and($lines[1])->toStartWith("{$label} ")->not->toContain('*')->not->toContain('-');
})->with([
    ["One month.\n- Urdu: وہ نوٹس پیریڈ پوچھ رہی ہیں۔", 'Urdu:'],
    ["One month.\n**Urdu:** وہ نوٹس پیریڈ پوچھ رہی ہیں۔", 'Urdu:'],
    ["One month.\n- **Roman Urdu:** Woh notice period pooch rahi hain.", 'Roman Urdu:'],
]);

it('applies to the natural style and its rewrites, and the Humanize rewrite', function () {
    expect(PlainText::applies('answer', 'natural'))->toBeTrue()
        ->and(PlainText::applies('help_now', 'natural'))->toBeTrue()
        ->and(PlainText::applies('regenerate', 'natural'))->toBeTrue()
        ->and(PlainText::applies('humanize', 'full'))->toBeTrue()
        ->and(PlainText::applies('detailed', 'natural'))->toBeTrue()
        ->and(PlainText::applies('detailed', 'full'))->toBeFalse()
        ->and(PlainText::applies('translate', 'natural'))->toBeFalse();
    foreach (['keywords', 'outline', 'full'] as $level) {
        expect(PlainText::applies('answer', $level))->toBeFalse();
    }
});
