<?php

declare(strict_types=1);

use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\ToConfirm;

/*
 * What a person should check after a call: the best transcript beside the captions that stood on the screen. All calls
 * here are invented. Three of them, in English, Arabic and Urdu, stand in to-confirm-calls.json.
 */

/**
 * Lines as a transcript keeps them. Every word lasts half a second, so the third word of a line at 7000 is said at 8000.
 *
 * @param  list<array{int, int, string}>  $lines  channel, start, words
 * @return list<array<string, mixed>>
 */
function toConfirmRows(array $lines, string $language = 'en', int $late = 0): array
{
    return array_map(static function (array $line) use ($language, $late): array {
        [$channel, $start, $text] = $line;
        $words = [];
        foreach (explode(' ', $text) as $n => $word) {
            $words[] = ['text' => $word, 'start_ms' => $start + $late + 500 * $n, 'end_ms' => $start + $late + 500 * ($n + 1), 'confidence' => 0.9];
        }

        return ['channel' => $channel, 'start_ms' => $start + $late, 'end_ms' => $start + $late + 500 * count($words), 'text' => $text, 'words' => $words, 'language' => $language];
    }, $lines);
}

/**
 * The record of a caption (docs/MADAD_CONTRACT.md, 4) with its facts.
 *
 * @param  list<array{string, string, string}>  $facts  kind, its words on the screen, state
 * @return array<string, mixed>
 */
function toConfirmRecord(string $side, int $start, string $text, array $facts, string $language = 'en'): array
{
    $units = static fn (string $part): int => intdiv(strlen(mb_convert_encoding($part, 'UTF-16LE', 'UTF-8')), 2);
    $rows = [];
    foreach ($facts as [$kind, $words, $state]) {
        $from = $units(strstr($text, $words, true));
        $rows[] = ['kind' => $kind, 'state' => $state, 'in_shown' => [$from, $from + $units($words)]];
    }

    $open = array_values(array_diff(array_column($facts, 2), ['clear']));

    return ['side' => $side, 'state' => $open[0] ?? 'clear', 'start_ms' => $start, 'end_ms' => $start + 500 * count(explode(' ', $text)), 'lang' => $language,
        'heard' => ['text' => $text], 'shown' => ['text' => $text, 'from' => 'ear1'], 'facts' => $rows];
}

/** @return array<string, array<string, mixed>> */
function toConfirmCalls(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/to-confirm-calls.json'), true, 512, JSON_THROW_ON_ERROR)['calls'];
}

/** @return array<string, array{string, string, int}> every call, as every kind of better transcript, on time and 400 ms late */
function toConfirmHearings(): array
{
    $all = [];
    foreach (toConfirmCalls() as $language => $call) {
        foreach (array_keys($call['best']) as $form) {
            foreach ([0, 400] as $late) {
                $all["{$language}, {$form}, {$late} ms late"] = [$language, $form, $late];
            }
        }
    }

    return $all;
}

/**
 * The points in short: kind, screen, best, why.
 *
 * @param  array<mixed>  $best
 * @param  array<mixed>  $live
 * @return list<array{string, string|null, string|null, string}>
 */
function toConfirmShort(array $best, array $live): array
{
    return array_map(static fn (array $p): array => [$p['kind'], $p['screen'], $p['best'], $p['why']], ToConfirm::points($best, $live));
}

it('finds exactly the three planted mistakes at the right second', function (string $language) {
    $call = toConfirmCalls()[$language];
    $live = $call['screen'];
    foreach ($call['mistakes'] as $line => $words) {
        $live[(int) $line][2] = $words;
    }
    $points = array_map(static fn (array $p): array => array_combine(['side', 'at_ms', 'kind', 'screen', 'best', 'why'], $p), $call['points']);

    expect(ToConfirm::points(toConfirmRows($call['best']['in words'], $language), toConfirmRows($live, $language)))->toBe($points);
})->with(['en', 'ar', 'ur']);

it('finds the same three however the best transcript cuts and writes them', function (string $language, string $form, int $late) {
    $call = toConfirmCalls()[$language];
    $live = $call['screen'];
    foreach ($call['mistakes'] as $line => $words) {
        $live[(int) $line][2] = $words;
    }
    $points = ToConfirm::points(toConfirmRows($call['best'][$form], $language, $late), toConfirmRows($live, $language));

    expect(array_map(static fn (array $p): array => [$p['side'], $p['kind'], $p['screen'], $p['why']], $points))
        ->toBe(array_map(static fn (array $p): array => [$p[0], $p[2], $p[3], $p[5]], $call['points']));
})->with(toConfirmHearings());

it('shows nothing for a call without a mistake', function (string $language, string $form, int $late) {
    $call = toConfirmCalls()[$language];

    expect(ToConfirm::points(toConfirmRows($call['best'][$form], $language, $late), toConfirmRows($call['screen'], $language)))->toBe([]);
})->with(toConfirmHearings());

it('works without the times of the words, and then plays from the start of the line', function () {
    $plain = static fn (array $rows): array => array_map(static fn (array $row): array => array_diff_key($row, ['words' => 0]), $rows);
    $call = toConfirmCalls()['en'];
    $live = $call['screen'];
    $live[1][2] = $call['mistakes']['1'];
    foreach ($call['best'] as $best) {
        expect(ToConfirm::points($plain(toConfirmRows($best)), $plain(toConfirmRows($call['screen']))))->toBe([])
            ->and(array_column(ToConfirm::points($plain(toConfirmRows($best)), $plain(toConfirmRows($live))), 'at_ms'))->toBe([7000]);
    }
});

it('keeps the five that matter most of eight mistakes, the larger difference first', function () {
    $best = [[2, 0, 'The app costs 300 riyals.'], [2, 4000, 'The website costs 5,000 riyals.'], [2, 8000, 'We pay 50% first.'], [2, 12000, 'We start on 30 March.'],
        [2, 16000, 'Let us meet at 4:50 there.'], [2, 20000, 'We need two weeks.'], [2, 24000, "We can't come."], [2, 28000, 'We expect 40 people.']];
    $live = [[2, 0, 'The app costs 200 riyals.'], [2, 4000, 'The website costs 9,000 riyals.'], [2, 8000, 'We pay 15% first.'], [2, 12000, 'We start on 13 March.'],
        [2, 16000, 'Let us meet at 4:15 there.'], [2, 20000, 'We need three weeks.'], [2, 24000, 'We can come.'], [2, 28000, 'We expect 14 people.']];

    expect(toConfirmShort(toConfirmRows($best), toConfirmRows($live)))->toBe([
        ['amount', '9,000 riyals', '5,000 riyals', 'differs'], ['amount', '200 riyals', '300 riyals', 'differs'], ['percent', '15%', '50%', 'differs'],
        ['date', '13 March', '30 March', 'differs'], ['time', '4:15', '4:50', 'differs'],
    ]);
});

it('puts how long before "not", "not" before other numbers, and codes last', function () {
    $best = [[1, 0, 'Please call 0551234567.'], [1, 4000, 'We expect 40 people.'], [1, 8000, "We can't come."], [1, 12000, 'We need two weeks.']];
    $live = [[1, 0, 'Please call 0551234667.'], [1, 4000, 'We expect 14 people.'], [1, 8000, 'We can come.'], [1, 12000, 'We need three weeks.']];

    expect(array_column(ToConfirm::points(toConfirmRows($best), toConfirmRows($live)), 'kind'))->toBe(['duration', 'not', 'number', 'code']);
});

it('puts what was never cleared before a larger difference of the same kind', function () {
    $live = [
        toConfirmRecord('them', 0, 'The website costs 9,000 riyals.', [['amount', '9,000 riyals', 'clear']]),
        toConfirmRecord('them', 6000, 'The app costs 200 riyals.', [['amount', '200 riyals', 'ask']]),
    ];
    $best = toConfirmRows([[2, 0, 'The website costs 5,000 riyals.'], [2, 6000, 'The app costs 300 riyals.']]);

    expect(toConfirmShort($best, $live))->toBe([
        ['amount', '200 riyals', '300 riyals', 'was never cleared'], ['amount', '9,000 riyals', '5,000 riyals', 'differs'],
    ]);
});

it('takes two prices that changed places as two points', function () {
    $best = toConfirmRows([[2, 0, 'It is 500 now and 300 later.']]);
    $live = toConfirmRows([[2, 0, 'It is 300 now and 500 later.']]);

    expect(toConfirmShort($best, $live))->toBe([['number', '300', '500', 'differs'], ['number', '500', '300', 'differs']]);
});

it('takes a price said twice and heard wrong once as one point', function () {
    $best = toConfirmRows([[2, 0, 'It is 500 riyals, yes, 500 riyals.']]);
    $live = toConfirmRows([[2, 0, 'It is 500 riyals, yes, 900 riyals.']]);

    expect(toConfirmShort($best, $live))->toBe([['amount', '900 riyals', '500 riyals', 'differs']]);
});

it('asks for the year of a date when only one of the two has it, and counts nothing as wrong for it', function (string $language, string $year, string $none, string $said, string $short) {
    $rows = static fn (string $text): array => toConfirmRows([[2, 0, $text]], $language);

    expect(toConfirmShort($rows($year), $rows($none)))->toBe([['date', $short, $said, 'differs']])
        ->and(toConfirmShort($rows($none), $rows($year)))->toBe([['date', $said, $short, 'differs']])
        ->and(toConfirmShort($rows($year), $rows($year)))->toBe([])
        ->and(toConfirmShort($rows($none), $rows($none)))->toBe([]);
    $clear = [toConfirmRecord('them', 0, $none, [['date', $short, 'clear']], $language)];
    expect(ToConfirm::counts($rows($year), $clear))->toBe([['language' => $language, 'clear_checked' => 1, 'clear_wrong' => 0]]);
})->with([
    'en' => ['en', 'We finish on 21 August 2026 for good', 'We finish on 21 August for good', '21 August 2026', '21 August'],
    'ar' => ['ar', 'ننتهي يوم 21 أغسطس 2026 من العمل', 'ننتهي يوم 21 أغسطس من العمل', 'يوم 21 أغسطس 2026', 'يوم 21 أغسطس'],
    'ur' => ['ur', 'کام 21 اگست 2026 کو ختم ہے', 'کام 21 اگست کو ختم ہے', '21 اگست 2026', '21 اگست'],
]);

it('asks for a year behind its word too, as for a number that only one has', function (string $language, string $year, string $none) {
    $rows = static fn (string $text): array => toConfirmRows([[2, 0, $text]], $language);

    expect(toConfirmShort($rows($year), $rows($none)))->toBe([['number', null, '2026', 'only in the transcript']])
        ->and(toConfirmShort($rows($none), $rows($year)))->toBe([['number', '2026', null, 'only on the screen']]);
})->with([
    'ar' => ['ar', 'ننتهي يوم 21 أغسطس سنة 2026 من العمل', 'ننتهي يوم 21 أغسطس من العمل'],
    'ur' => ['ur', 'کام 21 اگست سن 2026 کو ختم ہے', 'کام 21 اگست کو ختم ہے'],
]);

it('puts a year that only one has behind every real difference', function () {
    $days = ['21 August', '3 May', '15 January', '9 June', '11 March'];
    $rows = static fn (string $year, string $weeks, string $pay): array => toConfirmRows([
        ...array_map(static fn (string $day, int $n): array => [2, 20_000 * $n, "We finish on {$day}{$year} for good"], $days, array_keys($days)),
        [2, 200_000, "It takes {$weeks} weeks"], [2, 220_000, "We {$pay} pay for that"],
    ]);

    $short = toConfirmShort($rows(' 2026', 'three', "can't"), $rows('', 'two', 'can'));
    expect($short)->toHaveCount(5)
        ->and(array_column($short, 0))->toBe(['duration', 'not', 'date', 'date', 'date'])
        ->and($short[2])->toBe(['date', '21 August', '21 August 2026', 'differs']);
});

it('asks for no year that the transcript itself was not sure of, where the captions were clear', function () {
    $best = toConfirmRows([[2, 0, 'We finish on 21 August 2026 for good']]);
    $best[0]['words'][5]['confidence'] = 0.1;

    expect(ToConfirm::points($best, [toConfirmRecord('them', 0, 'We finish on 21 August for good', [['date', '21 August', 'clear']])]))->toBe([])
        ->and(ToConfirm::points($best, [toConfirmRecord('them', 0, 'We finish on 21 August for good', [['date', '21 August', 'not_checked']])]))->toHaveCount(1);
});

it('says when a price stands on one side only', function () {
    $with = toConfirmRows([[2, 0, 'The website is 500 riyals for you.']]);
    $without = toConfirmRows([[2, 0, 'The website is a good deal for you.']]);

    expect(ToConfirm::points($without, $with))->toBe([['side' => 'them', 'at_ms' => 1500, 'kind' => 'amount', 'screen' => '500 riyals', 'best' => null, 'why' => 'only on the screen']])
        ->and(ToConfirm::points($with, $without))->toBe([['side' => 'them', 'at_ms' => 1500, 'kind' => 'amount', 'screen' => null, 'best' => '500 riyals', 'why' => 'only in the transcript']]);
});

it('takes "no, no, no" as one no', function (string $many, string $one, string $language) {
    expect(ToConfirm::points(toConfirmRows([[1, 0, $many]], $language), toConfirmRows([[1, 0, $one]], $language)))->toBe([]);
})->with([['No, no. No, that is fine.', 'No, that is fine.', 'en'], ['لا، لا، هذا تمام.', 'لا، هذا تمام.', 'ar'], ['نہیں نہیں۔ ٹھیک ہے۔', 'نہیں۔ ٹھیک ہے۔', 'ur']]);

it('reads a line of digits in the language of the lines around it', function () {
    $live = [toConfirmRecord('them', 0, '50%', [['percent', '50%', 'clear']]), toConfirmRecord('them', 1000, 'ندفع هذا أولا', [], 'ar')];

    expect(ToConfirm::counts(toConfirmRows([[2, 0, 'خمسين بالمئة ندفع هذا أولا']], 'ar'), $live))->toBe([['language' => 'ar', 'clear_checked' => 1, 'clear_wrong' => 0]]);
});

it('finds the one "not" that is lost among others', function () {
    $best = toConfirmRows([[1, 0, "I don't know. We can't pay now. It is not ready."]]);
    $live = toConfirmRows([[1, 0, "I don't know. We can pay now. It is not ready."]]);

    expect(ToConfirm::points($best, $live))->toBe([['side' => 'me', 'at_ms' => 2000, 'kind' => 'not', 'screen' => null, 'best' => "can't", 'why' => 'only in the transcript']]);
});

it('keeps the last price of the captions beside its partner when a "not" behind it is lost', function (string $best, string $live, string $price, string $not, string $language) {
    $best = toConfirmRows([[2, 0, $best]], $language);
    $live = [toConfirmRecord('them', 0, $live, [['amount', $price, 'clear']], $language)];

    expect(toConfirmShort($best, $live))->toBe([['not', null, $not, 'only in the transcript']])
        // The price was right; only the "not" was wrong.
        ->and(ToConfirm::counts($best, $live))->toBe([['language' => $language, 'clear_checked' => 2, 'clear_wrong' => 1]]);
})->with([
    ['4,200 dirhams is not enough.', '4,200 dirhams is enough.', '4,200 dirhams', 'not', 'en'],
    ['السعر 4,200 درهم ما يكفي.', 'السعر 4,200 درهم يكفي.', '4,200 درهم', 'ما', 'ar'],
    ['ہم 4,200 درہم سے نیچے نہیں جا سکتے۔', 'ہم 4,200 درہم سے نیچے جا سکتے ہیں۔', '4,200 درہم', 'نہیں', 'ur'],
]);

// What is no point. Each of these turns red when its rule is taken out.

it('shows nothing for the same value written another way', function (string $best, string $live, string $language) {
    expect(ToConfirm::points(toConfirmRows([[2, 0, $best]], $language), toConfirmRows([[2, 0, $live]], $language)))->toBe([]);
})->with([
    'money in words' => ['It costs 15,000 riyals.', 'It costs fifteen thousand riyals.', 'en'],
    'the name and the code of a currency' => ['It costs SAR 15,000 now.', 'It costs 15,000 riyals now.', 'en'],
    'an hour' => ['It takes 60 minutes.', 'It takes one hour.', 'en'],
    'weeks and days' => ['It takes 14 days.', 'It takes two weeks.', 'en'],
    'a full hour' => ['Can we talk at 3:00?', 'Can we talk at three?', 'en'],
    'Arabic digits' => ['الموقع ١٥٬٠٠٠ ريال', 'الموقع خمستعش ألف ريال', 'ar'],
    'Urdu digits' => ['ویب سائٹ ۱۵٬۰۰۰ ریال کی ہے', 'ویب سائٹ پندرہ ہزار ریال کی ہے', 'ur'],
]);

it('shows nothing for a fact the best transcript confirms, also under a red line', function (string $state) {
    $live = [toConfirmRecord('them', 0, 'The website costs 5,000 riyals.', [['amount', '5,000 riyals', $state]])];

    expect(ToConfirm::points(toConfirmRows([[2, 0, 'The website costs 5,000 riyals.']]), $live))->toBe([]);
})->with(['clear', 'checking', 'ask', 'not_checked']);

it('shows nothing for a value the captions corrected themselves', function () {
    $best = toConfirmRows([[2, 0, 'The website costs 5,000 riyals.']]);

    expect(ToConfirm::points($best, toConfirmRows([[2, 0, 'The website costs 9,000 riyals, 5,000 riyals.']])))->toBe([])
        // The other way round the wrong one stood there last.
        ->and(toConfirmShort($best, toConfirmRows([[2, 0, 'The website costs 5,000 riyals, 9,000 riyals.']])))->toBe([['amount', '9,000 riyals', null, 'only on the screen']]);
});

it('shows nothing for a soft fact that one side leaves out', function () {
    $with = toConfirmRows([[2, 0, 'It takes a week or so.']]);
    $without = toConfirmRows([[2, 0, 'It takes a while or so.']]);

    expect(ToConfirm::points($with, $without))->toBe([])->and(ToConfirm::points($without, $with))->toBe([])
        ->and(toConfirmShort(toConfirmRows([[2, 0, 'It takes three weeks.']]), $with))->toBe([['duration', 'a week', 'three weeks', 'differs']]);
});

it('shows nothing where the best transcript is unsure and the captions were clear', function (string $said) {
    $live = toConfirmRows([[2, 0, 'The website costs 5,000 riyals.']]);
    $line = toConfirmRows([[2, 0, $said]]);
    $word = $line;
    $line[0]['uncertain'] = true;
    $word[0]['words'][3]['confidence'] = 0.2;

    expect(ToConfirm::points($line, $live))->toBe([])->and(ToConfirm::points($word, $live))->toBe([])
        // Captions that were unsure themselves are worth a second look.
        ->and(ToConfirm::points($line, [['uncertain' => true] + $live[0]]))->toHaveCount(1);
})->with(['another price' => 'The website costs 9,000 riyals.', 'no price' => 'The website costs nice deals.']);

it('shows nothing where the other transcript was not running', function () {
    $best = toConfirmRows([[2, 0, 'The website costs 5,000 riyals.'], [2, 60000, 'We pay 50% first.']]);

    expect(ToConfirm::points($best, toConfirmRows([[2, 60000, 'We pay 50% first.']])))->toBe([])
        // Silence on this side while the other side's captions ran is a loss.
        ->and(toConfirmShort($best, toConfirmRows([[1, 0, 'Good, thank you very much.'], [2, 60000, 'We pay 50% first.']])))->toBe([['amount', null, '5,000 riyals', 'only in the transcript']]);
});

it('shows nothing where the other line cannot be read', function (string $text, ?string $language, array $more) {
    $line = [[...toConfirmRows([[2, 0, $text]])[0], 'words' => [], 'language' => $language, ...$more]];
    $price = toConfirmRows([[2, 0, 'یہ پندرہ ہزار ریال کا ہے۔']], 'ur');

    expect(ToConfirm::points($line, $price))->toBe([])->and(ToConfirm::points($price, $line))->toBe([]);
})->with([
    'Hindi letters' => ['यह पंद्रह हज़ार रियाल का है', 'ur', []],
    'another language' => ['Das kostet fünfzehntausend Rial', 'de', []],
    'flagged' => ['[unclear: wrong script, re-transcribe]', null, ['flag' => 'wrong_script']],
]);

// The records of the captions.

it('says that the question on the screen was never answered', function () {
    $live = [toConfirmRecord('them', 0, 'I can pay 15% or 50%? first.', [['percent', '15% or 50%?', 'ask']])];

    expect(toConfirmShort(toConfirmRows([[2, 0, 'I can pay 50% first.']]), $live))->toBe([['percent', '15% or 50%?', '50%', 'was never cleared']]);
});

it('says that a "not" only one ear heard was never cleared, when the best transcript has it', function () {
    $live = [toConfirmRecord('me', 0, 'We can pay today.', [['not', 'can', 'ask']])];

    expect(toConfirmShort(toConfirmRows([[1, 0, "We can't pay today."]]), $live))->toBe([['not', 'can', "can't", 'was never cleared']])
        ->and(ToConfirm::points(toConfirmRows([[1, 0, 'We can pay today.']]), $live))->toBe([]);
});

it('reads the record of a caption as the contract writes it', function () {
    $line = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/docs/madad-samples/line.settled.json'), true, 512, JSON_THROW_ON_ERROR)['data']['line'];
    $best = static fn (string $text): array => [['channel' => 2, 'start_ms' => 256300, 'end_ms' => 259500, 'text' => $text, 'words' => [], 'language' => 'ar']];

    expect(ToConfirm::points($best('إذن تسعة آلاف ريال لكل شيء'), [$line]))->toBe([
        ['side' => 'them', 'at_ms' => 256300, 'kind' => 'amount', 'screen' => 'سبعة آلاف ريال', 'best' => 'تسعة آلاف ريال', 'why' => 'was never cleared'],
    ])->and(ToConfirm::points($best('إذن 7,000 ريال لكل شيء'), [$line]))->toBe([]);
});

it('lays everybody beside everybody when one microphone heard them all', function () {
    $best = toConfirmRows([[1, 0, 'The website costs 5,000 riyals.'], [2, 4000, 'We pay 50% first.']]);
    $voices = [['speaker' => 'Speaker 1'] + $best[0], ['speaker' => 'Speaker 2'] + $best[1]];
    $live = toConfirmRows([[1, 0, 'The website costs 5,000 riyals.'], [1, 4000, 'We pay 15% first.']]);
    $records = [toConfirmRecord('both', 0, 'The website costs 5,000 riyals.', []), toConfirmRecord('both', 4000, 'We pay 15% first.', [])];

    foreach ([[$voices, $live], [$best, $records]] as [$heard, $shown]) {
        expect(ToConfirm::points($heard, $shown))->toBe([['side' => 'both', 'at_ms' => 5000, 'kind' => 'percent', 'screen' => '15%', 'best' => '50%', 'why' => 'differs']]);
    }
});

// The counts.

it('counts for each language how many clear facts were checked and how many were wrong', function () {
    $live = [
        toConfirmRecord('them', 0, 'The website costs 9,000 riyals.', [['amount', '9,000 riyals', 'clear']]),
        toConfirmRecord('them', 6000, 'We pay 50% on Friday.', [['percent', '50%', 'clear'], ['weekday', 'Friday', 'clear']]),
        toConfirmRecord('them', 12000, 'The app costs 200 riyals.', [['amount', '200 riyals', 'ask']]),
        toConfirmRecord('me', 18000, 'الموقع خمستعش ألف ريال', [['amount', 'خمستعش ألف ريال', 'clear']], 'ar'),
        toConfirmRecord('me', 24000, 'We start on 13 March.', [['date', '13 March', 'clear']]),
        toConfirmRecord('me', 30000, 'We need three weeks.', [['duration', 'three weeks', 'clear']]),
    ];
    $best = [...toConfirmRows([[2, 0, 'The website costs 5,000 riyals.'], [2, 6000, 'We pay 50% on Friday.'], [2, 12000, 'The app costs 300 riyals.'], [1, 24000, 'We start on 30 March.'], [1, 30000, 'We need three weeks.']]),
        ...toConfirmRows([[1, 18000, 'الموقع ١٥٬٠٠٠ ريال']], 'ar')];
    $best[3]['uncertain'] = $best[4]['uncertain'] = true; // the date and the weeks: an unsure hearing checks nothing, right or wrong

    expect(ToConfirm::counts($best, $live))->toBe([
        ['language' => 'ar', 'clear_checked' => 1, 'clear_wrong' => 0],
        ['language' => 'en', 'clear_checked' => 3, 'clear_wrong' => 1],
    ]);
});

it('counts a "not" that is missing in a clear line as checked and wrong', function (string $said, string $shown, string $word, string $language) {
    $best = toConfirmRows([[2, 0, $said]], $language);
    $counts = static fn (array $facts): array => ToConfirm::counts($best, [toConfirmRecord('them', 0, $shown, $facts, $language)]);

    expect($counts([]))->toBe([['language' => $language, 'clear_checked' => 1, 'clear_wrong' => 1]])
        // With a red line there the captions said themselves that they were not sure.
        ->and($counts([['not', $word, 'ask']]))->toBe([])->and($counts([['word', $word, 'unsure']]))->toBe([])
        ->and(ToConfirm::counts([['uncertain' => true] + $best[0]], [toConfirmRecord('them', 0, $shown, [], $language)]))->toBe([])
        ->and(ToConfirm::counts($best, toConfirmRows([[2, 0, $shown]], $language)))->toBe([]);
})->with([
    ['I do not agree.', 'I do agree.', 'agree', 'en'],
    ['أنا ما أوافق على هذا.', 'أنا أوافق على هذا.', 'أوافق', 'ar'],
    ['میں اس سے متفق نہیں ہوں۔', 'میں اس سے متفق ہوں۔', 'متفق', 'ur'],
]);

it('counts nothing for plain captions, which never said "clear"', function () {
    $rows = toConfirmRows([[2, 0, 'The website costs 5,000 riyals.']]);

    expect(ToConfirm::counts($rows, $rows))->toBe([]);
});

it('knows whether most lines can be compared at all', function (array $texts, bool $can) {
    $rows = array_map(static fn (array $line, int $n): array => ['text' => $line[1], 'language' => $line[0], 'start_ms' => 1000 * $n, 'end_ms' => 1000 * $n + 900], $texts, array_keys($texts));

    expect(ToConfirm::readable($rows))->toBe($can);
})->with([
    'ours' => [[['en', 'Hello.'], ['ar', 'السعر ألف'], ['ur', 'ہزار روپے'], ['ur-Latn', 'hazar rupay'], ['en', '50%']], true],
    'nobody said a word' => [[], true],
    'one line in Hindi letters of three' => [[['en', 'Hello.'], ['ur', 'कीमत 25000'], ['en', 'Good.']], true],
    'one of two' => [[['en', 'Hello.'], ['ur', 'कीमत 25000']], true],
    'two of three' => [[['en', 'Hello.'], ['ur', 'कीमत 25000'], ['ur', 'रुपये है']], false],
    'French' => [[['fr', 'Le site coûte 50000 euros.']], false],
]);

it('takes a line that was heard in the wrong letters for one that cannot be compared', function () {
    expect(ToConfirm::readable([['text' => 'Hello.', 'language' => 'en', 'flag' => 'wrong_script']]))->toBeFalse()
        ->and(ToConfirm::readable([['shown' => ['text' => 'Hello.'], 'lang' => 'en']]))->toBeTrue();
});

it('takes empty and broken lines without a word', function () {
    $rows = toConfirmRows([[2, 0, 'The website costs 5,000 riyals.']]);
    $broken = [null, 'text', [], ['text' => ''], ['text' => ['x']], ['channel' => 2, 'text' => "\xff 5,000 riyals", 'words' => [null, ['text' => null]], 'facts' => [null, ['kind' => 'amount']]]];

    expect(ToConfirm::points([], []))->toBe([])->and(ToConfirm::points($rows, []))->toBe([])->and(ToConfirm::points([], $rows))->toBe([])
        ->and(ToConfirm::points($rows, $broken))->toBe([])->and(ToConfirm::counts($broken, $broken))->toBe([]);
});

it('takes less work for a call of three hours than reading each of its lines once', function () {
    $talk = [
        ['en', 'so I think that part is quite all right for the whole team', 'so I think that part is quite all right for the whole team'],
        ['en', 'the website is %s riyals and we start on 15 January', 'The website is %s riyals, and we start on January 15th.'],
        ['ar', 'يعني أعتقد هذا مناسب جدا لكل الفريق عندنا هنا', 'يعني أعتقد هذا مناسب جدا لكل الفريق عندنا هنا'],
        ['ur', 'میرے خیال میں یہ ہماری پوری ٹیم کے لیے ٹھیک ہے', 'میرے خیال میں یہ ہماری پوری ٹیم کے لیے ٹھیک ہے۔'],
    ];
    $live = $best = [];
    for ($n = 0; $n < 2000; $n++) {
        [$language, $shown, $heard] = $talk[$n % 4];
        $price = number_format(15000 + $n);
        // No pause anywhere: the whole call is one piece.
        $row = ['channel' => $n % 7 < 4 ? 2 : 1, 'start_ms' => 5400 * $n, 'end_ms' => 5400 * ($n + 1), 'language' => $language];
        $live[] = ['text' => sprintf($shown, $n === 1001 ? '99,000' : $price)] + $row;
        $best[] = ['text' => sprintf($heard, $price), 'start_ms' => $row['start_ms'] + 400, 'end_ms' => $row['end_ms'] + 400] + $row;
    }
    // Measured against the reader on the same lines, in the time of this process alone: a slow or busy machine is slow at both.
    $used = static fn (): float => ($u = getrusage())['ru_utime.tv_sec'] + $u['ru_utime.tv_usec'] / 1e6;
    $before = $used();
    foreach ([...$best, ...$live] as $row) {
        KeyFacts::read($row['text'], $row['language']);
    }
    $reading = $used() - $before;
    $points = ToConfirm::points($best, $live);
    $comparing = $used() - $before - $reading;

    expect(array_column($points, 'screen'))->toBe(['99,000 riyals'])->and($comparing)->toBeLessThan($reading);
});
