<?php

declare(strict_types=1);

use App\Services\Madad\Answering\FairAnswer;

/*
| What becomes of the text for the other side when the owner sends it (docs/MADAD_API.md, AG-09): a sentence of the app may never say
| something else than what was chosen, and a text that is right is never touched.
*/

/** @param  array<string, array{0: string, 1: string}>  $changes  the name and the asked value, by id */
function readySentences(array $changes): array
{
    $what = static fn (string $name, string $value): string => "\u{2068}".implode(': ', array_filter([$name, $value]))."\u{2069}";

    return array_map(static fn (array $one): array => ['accept' => $what(...$one).' is fine.', 'keep' => 'I would like to keep this: '.$what($one[0], 'OLD').'.', 'offer' => ($one[0] === '' ? '' : "\u{2068}{$one[0]}\u{2069}: ").'I can offer :new.'], $changes);
}

/** @param  array<string, array{0: string, 1?: string, 2?: string}>  $chosen  the answer, the offer as the page writes it, and as it was typed */
function readyNow(array $sentences, array $chosen): array
{
    $with = static fn (string $id, string $new): string => str_replace(':new', "\u{2068}{$new}\u{2069}", $sentences[$id][$chosen[$id][0]]);

    return array_combine(array_keys($chosen), array_map(static fn (string $id, array $one): array => ['how' => $one[0], 'says' => $with($id, $one[1] ?? ''), 'typed' => $with($id, $one[2] ?? $one[1] ?? '')], array_keys($chosen), $chosen));
}

it('leaves a text alone that says what was chosen, however the offer was typed', function (string $own) {
    $all = readySentences(['a' => ['Website', '4,000 SAR'], 'b' => ['', '40%'], 'c' => ['', '20%']]);
    $now = readyNow($all, ['a' => ['offer', '4,800 SAR', '4800 SAR'], 'b' => ['offer', '45%'], 'c' => ['offer', '25%']]);
    $text = $now['a']['typed'].' '.$now['b']['says'].' '.$now['c']['says'].$own;
    expect(FairAnswer::follow($text, $all, $now, 500))->toBe($text);
})->with(['', ' Thank you!', "\n\nThank you!"]);

it('writes a text of its own again from the last choice, each change once', function () {
    $all = readySentences(['a' => ['Website', '4,000 SAR'], 'b' => ['', '40%'], 'c' => ['', '20%']]);
    $was = readyNow($all, ['a' => ['accept'], 'b' => ['offer', '45%'], 'c' => ['offer', '25%']]);
    $now = readyNow($all, ['a' => ['keep'], 'b' => ['offer', '46%'], 'c' => ['offer', '26%']]);
    $text = implode(' ', array_column([$was['b'], $was['c'], $was['a']], 'says'));
    expect(FairAnswer::follow($text, $all, $now, 500))->toBe($now['a']['says'].' '.$now['b']['says'].' '.$now['c']['says']);
    // What was taken out stays out.
    expect(FairAnswer::follow($was['a']['says'], $all, $now, 500))->toBe($now['a']['says']);
});

it('says no to a text with other words in it when one of its sentences does not fit', function (string $stale) {
    $all = readySentences(['a' => ['Website', '4,000 SAR'], 'b' => ['', '40%']]);
    $now = readyNow($all, ['a' => ['keep'], 'b' => ['offer', '45%']]);
    expect(FairAnswer::follow('Hello. '.$stale.' Bye.', $all, $now, 500))->toBeNull()
        ->and(FairAnswer::follow('Hello. '.$now['a']['says'].' Bye.', $all, $now, 500))->toBe('Hello. '.$now['a']['says'].' Bye.')
        ->and(FairAnswer::follow('Only my own words.', $all, $now, 500))->toBe('Only my own words.');
})->with([
    'the other answer' => "\u{2068}Website: 4,000 SAR\u{2069} is fine.",
    'another offer' => "I can offer \u{2068}44%\u{2069}.",
    'an offer for what stays' => "\u{2068}Website\u{2069}: I can offer \u{2068}45%\u{2069}.",
]);

it('takes a name for a name, also when it looks like the place of an offer', function () {
    $all = readySentences(['a' => ['Page :new', '4,000 SAR'], 'b' => ['(.*) $1 \\', '1 SAR']]);
    $now = ['a' => ['how' => 'offer', 'says' => "\u{2068}Page :new\u{2069}: I can offer \u{2068}5 SAR\u{2069}.", 'typed' => ''], 'b' => ['how' => 'keep', 'says' => $all['b']['keep'], 'typed' => $all['b']['keep']]];
    expect(FairAnswer::follow("\u{2068}Page :new\u{2069}: I can offer \u{2068}4 SAR\u{2069}. ".$all['b']['accept'], $all, $now, 500))->toBe($now['b']['says'].' '.$now['a']['says']);
});
