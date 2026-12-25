<?php

declare(strict_types=1);

use App\Services\Madad\ScreenBesideBest;

/*
| After a captioned call: what stood on the screen beside the best transcript (MA-12c). What differs is marked, and nothing
| that only is written, cut or timed another way.
*/

/** @return array<string, mixed> a line of the screen; [$more] stands in place of its fields */
function screenLine(int $at, string $text, array $more = []): array
{
    return [...['id' => "them-{$at}", 'side' => 'them', 'state' => 'clear', 'start_ms' => $at, 'end_ms' => $at + 3000, 'lang' => 'en', 'ears' => 2, 'shown' => ['text' => $text, 'from' => 'ear1'], 'facts' => []], ...$more];
}

/** @return array<string, mixed> a row of the transcript */
function bestPart(int $at, string $text, array $more = []): array
{
    return [...['channel' => 2, 'speaker' => 'Client', 'start_ms' => $at, 'end_ms' => $at + 3000, 'text' => $text, 'words' => []], ...$more];
}

/** One text as a person reads it: [what differs] in brackets, a dash where nothing stands. */
function asRead(?array $runs): string
{
    return $runs === null ? '—' : implode(' ', array_map(fn (array $run): string => $run[1] ? "[{$run[0]}]" : $run[0], $runs));
}

/** @return list<array{string, string, string|null}> only the rows that differ: the screen, the transcript, the note */
function different(?array $rows): array
{
    return array_values(array_map(fn (array $row): array => [asRead($row['screen']), asRead($row['best']), $row['note']], array_filter($rows ?? [], fn (array $row): bool => ! $row['same'])));
}

/** @return list<array{string, string, string|null}> the same for one line and one row of the transcript */
function between(string $screen, string $best, string $lang = 'en', array $facts = []): array
{
    return different(ScreenBesideBest::rows([screenLine(1000, $screen, ['lang' => $lang, 'facts' => $facts])], [bestPart(1000, $best, ['language' => $lang])]));
}

/** @return list<array<string, mixed>> the last record of every line of a story call */
function storyScreen(string $lang): array
{
    $last = [];
    foreach (file(dirname(__DIR__, 4)."/tools/madad-pretend-call/calls/story-{$lang}.jsonl", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $row) {
        $message = json_decode($row, true, flags: JSON_THROW_ON_ERROR);
        if (($message['type'] ?? null) === 'line.gone') {
            unset($last[$message['data']['line_id']]);
        } elseif (isset($message['data']['line']['id'])) {
            $last[$message['data']['line']['id']] = $message['data']['line'];
        }
    }

    return array_values($last);
}

/**
 * The same talk as another engine writes it: [$late] ms later, and cut every [$cut] words (0: where the captions cut it).
 *
 * @param  array<string, string>  $heard  what it heard in place of what
 * @return list<array<string, mixed>>
 */
function storyBest(array $screen, int $late = 0, int $cut = 0, array $heard = []): array
{
    $sides = [];
    foreach ($screen as $line) {
        $words = preg_split('/\s+/u', trim(strtr($line['shown']['text'], $heard))) ?: [];
        $each = ($line['end_ms'] - $line['start_ms']) / count($words);
        foreach ($words as $n => $word) {
            $from = (int) ($line['start_ms'] + $late + $n * $each);
            $sides[$line['side']][] = ['text' => $word, 'start_ms' => $from, 'end_ms' => (int) ($from + $each), 'line' => $line['id']];
        }
    }
    $out = [];
    foreach ($sides as $side => $words) {
        $pieces = $cut > 0 ? array_chunk($words, $cut) : [];
        foreach ($cut > 0 ? [] : $words as $word) {
            $pieces[$word['line']][] = $word;
        }
        foreach ($pieces as $piece) {
            $out[] = ['channel' => $side === 'me' ? 1 : 2, 'speaker' => $side === 'me' ? 'Me' : 'Client', 'start_ms' => $piece[0]['start_ms'], 'end_ms' => end($piece)['end_ms'],
                'text' => implode(' ', array_column($piece, 'text')), 'words' => $piece];
        }
    }
    usort($out, fn (array $a, array $b): int => $a['start_ms'] <=> $b['start_ms']);

    return $out;
}

it('finds nothing to mark when both heard the same, wherever and whenever the other one cuts it', function (string $lang): void {
    $screen = storyScreen($lang);
    foreach ([0, 400, -700, 1500] as $late) {
        foreach ([0, 3, 7, 19, 60] as $cut) {
            $rows = ScreenBesideBest::rows($screen, storyBest($screen, $late, $cut));
            expect(different($rows))->toBe([], "{$late} ms later, {$cut} words a row")->and(count($rows ?? []))->toBe(count($screen));
        }
    }
})->with(['en', 'ar', 'ur']);

it('shows exactly the three lines of a call in which something else was heard, and what kind of difference it is', function (string $lang, array $heard, array $rows): void {
    $screen = storyScreen($lang);
    foreach ([0, 5, 23] as $cut) {
        expect(different(ScreenBesideBest::rows($screen, storyBest($screen, 400, $cut, $heard))))->toBe($rows, "{$cut} words a row");
    }
})->with([
    'English' => ['en', ['likes' => 'loves', 'four thousand' => 'five thousand', 'partner' => 'father'], [
        ['It looks very good. My team [likes] it.', 'It looks very good. My team [loves] it.', null],
        ['So it’s [four] thousand for everything, the website and the app, right?', 'So it’s [five] thousand for everything, the website and the app, right?', 'fact'],
        ['Great. At nine I’ll show it to my [partner] here.', 'Great. At nine I’ll show it to my [father] here.', 'marked'],
    ]],
    'Arabic' => ['ar', ['فريقي' => 'عمي', '4,000' => '5,000', 'شريكي' => 'صديقي'], [
        ['يبدو رائعًا. وقد أعجب [فريقي.]', 'يبدو رائعًا. وقد أعجب [عمي.]', null],
        ['إذن [4,000] ريال لكل شيء، الموقع والتطبيق، صحيح؟', 'إذن [5,000] ريال لكل شيء، الموقع والتطبيق، صحيح؟', 'fact'],
        ['رائع. في الساعة التاسعة سأعرضه على [شريكي] هنا.', 'رائع. في الساعة التاسعة سأعرضه على [صديقي] هنا.', 'marked'],
    ]],
    'Urdu' => ['ur', ['ٹیم' => 'بہن', '4,000' => '5,000', 'ساتھی' => 'بھائی'], [
        ['بہت اچھا لگ رہا ہے۔ میری [ٹیم] کو بھی پسند آیا۔', 'بہت اچھا لگ رہا ہے۔ میری [بہن] کو بھی پسند آیا۔', null],
        ['تو سب کچھ [4,000] ریال میں، ویب سائٹ اور ایپ دونوں، ٹھیک ہے نا؟', 'تو سب کچھ [5,000] ریال میں، ویب سائٹ اور ایپ دونوں، ٹھیک ہے نا؟', 'fact'],
        ['زبردست۔ نو بجے میں اسے یہاں اپنے [ساتھی] کو دکھاؤں گا۔', 'زبردست۔ نو بجے میں اسے یہاں اپنے [بھائی] کو دکھاؤں گا۔', 'marked'],
    ]],
]);

it('does not call it a difference when only the writing differs', function (string $screen, string $best, string $lang = 'en'): void {
    expect(between($screen, $best, $lang))->toBe([])->and(between($best, $screen, $lang))->toBe([]);
})->with([
    'capitals and punctuation' => ['So, the PRICE is right!', 'so the price is right'],
    'a price in words' => ['The price is fifteen thousand riyals.', 'the price is 15,000 riyals'],
    'its sign' => ['It is $50 now', 'it is 50 dollars now'],
    'a percent' => ['We need 25% off', 'we need twenty five percent off'],
    'a space before the sign' => ['We need 25 % off', 'we need 25% off'],
    'a small number' => ['2 people came', 'two people came'],
    'from and to' => ['It takes 10-12 days', 'it takes 10 to 12 days'],
    'a time' => ['Call me at 3:30', 'call me at half past three'],
    'a short time' => ['Let’s go at 3pm', 'let us go at 3 pm'],
    'a short "not"' => ["I don't want it and I can't", 'I do not want it and I cannot'],
    'a short "is"' => ["It's okay, he's here", 'it is ok he is here'],
    'one word or two' => ['We follow-up every one', 'we follow up everyone'],
    'said twice' => ['No, no, no, we we can', 'no we can'],
    'sounds that are no words' => ['Um, we uh can. Hmm', 'we can'],
    'vowel signs and Arabic digits' => ['السعر خمستعش ألف ريال', 'السِّعر ١٥٬٠٠٠ ريال', 'ar'],
    'letters of the other keyboard' => ['قیمت پندرہ ہزار روپے ہے', 'قيمت ۱۵۰۰۰ روپے ہے۔', 'ur'],
    'Urdu in Latin letters' => ['theek hai main aaunga', 'thik hai main aunga', 'ur'],
]);

it('marks what does differ, and says so when it is a number, a date, a name or a "not"', function (string $screen, string $best, array $row, string $lang = 'en', array $facts = []): void {
    expect(between($screen, $best, $lang, $facts))->toBe([$row]);
})->with([
    'another price' => ['The price is 15,000 riyals.', 'the price is fifty thousand riyals', ['The price is [15,000] riyals.', 'the price is [fifty thousand] riyals', 'fact']],
    'another currency' => ['It is $50 now', 'it is €50 now', ['It is [$50] now', 'it is [€50] now', 'fact']],
    'no percent' => ['We need 25% off', 'we need 25 off', ['We need [25%] off', 'we need 25 off', 'fact']],
    'a decimal point' => ['Version 1.5 is out', 'version 15 is out', ['Version [1.5] is out', 'version [15] is out', 'fact']],
    'a small number' => ['2 people came', 'three people came', ['[2] people came', '[three] people came', 'fact']],
    'a digit said twice' => ['Room 4 4 7', 'room 4 7', ['Room [4] 4 7', 'room 4 7', 'fact']],
    'a lost "not"' => ['I can come', "I can't come", ['I can come', "I [can't] come", 'fact']],
    'a "not" in another place' => ['not Monday but Tuesday', 'Monday but not Tuesday', ['[not] Monday but Tuesday', 'Monday but [not] Tuesday', 'fact']],
    'another day' => ['We meet on Monday', 'we meet on Tuesday', ['We meet on [Monday]', 'we meet on [Tuesday]', 'fact']],
    'a name' => ['Good morning Khalid', 'good morning Walid', ['Good morning [Khalid]', 'good morning [Walid]', 'fact'], 'en', [['id' => 'f', 'kind' => 'name', 'state' => 'clear', 'in_shown' => [13, 19]]]],
    'Arabic' => ['السعر خمستعش ألف ريال', 'السعر خمسين ألف ريال', ['السعر [خمستعش] ألف ريال', 'السعر [خمسين] ألف ريال', 'fact'], 'ar'],
    'Urdu' => ['ہم کل نہیں آئیں گے', 'ہم کل آئیں گے', ['ہم کل [نہیں] آئیں گے', 'ہم کل آئیں گے', 'fact'], 'ur'],
    'eight and "get up" in Urdu' => ['آٹھ لوگ', 'اٹھ لوگ', ['[آٹھ] لوگ', '[اٹھ] لوگ', 'fact'], 'ur'],
    'a unit only one of them has: the same number, and still a word' => ['We pay 50', 'we pay 50 riyals', ['We pay 50', 'we pay 50 [riyals]', null]],
    'a word that sounds the same' => ["We'll see", 'well see', ["[We'll] see", '[well] see', null]],
    'two words said twice' => ['very very good', 'so so good', ['[very very] good', '[so so] good', null]],
]);

it('says that the captions had marked the place themselves, and only that place', function (): void {
    $asked = [['id' => 'f', 'kind' => 'percent', 'state' => 'ask', 'in_shown' => [10, 21]]];
    expect(between('They give 15% or 50%? off', 'they give 15% off', 'en', $asked))->toBe([['They give 15% [or 50%?] off', 'they give 15% off', 'marked']])
        ->and(between('They give 15% or 50%? off', 'they give 70% off', 'en', $asked)[0][2])->toBe('marked')
        // The open percent says nothing about the day behind it, which stood there as sure.
        ->and(between('They give 15% or 50%? on Monday', 'they give 15% on Tuesday', 'en', $asked)[0][2])->toBe('fact');
    // The places of a record are UTF-16 units: a sign of two of them comes first.
    $behind = [['id' => 'f', 'kind' => 'word', 'state' => 'unsure', 'in_shown' => [3, 10]]];
    expect(between('😀 partner here', '😀 father here', 'en', $behind)[0][2])->toBe('marked');
    foreach (['held', 'checking', 'unsure', 'not_checked', 'a state of tomorrow'] as $state) {
        expect(between('We pay 15,000', 'we pay 50,000', 'en', [['id' => 'f', 'kind' => 'number', 'state' => $state, 'in_shown' => [7, 13]]])[0][2])->toBe('marked');
    }
});

it('reads a price that one of them cut in two as one price', function (): void {
    $screen = [screenLine(0, 'So the price is fifteen', ['end_ms' => 2000]), screenLine(2100, 'thousand riyals for everything', ['end_ms' => 4000]), screenLine(4200, 'Okay, thank you', ['side' => 'me'])];
    $best = fn (string $price): array => [bestPart(400, "So the price is {$price} riyals for everything", ['end_ms' => 4400]), bestPart(4600, 'Okay, thank you.', ['channel' => 1])];
    expect(different(ScreenBesideBest::rows($screen, $best('15,000'))))->toBe([])
        ->and(array_column(different(ScreenBesideBest::rows($screen, $best('50,000'))), 2))->toContain('fact');
});

it('gives what only one of them has a row of its own, in its place', function (): void {
    $rows = ScreenBesideBest::rows(
        [screenLine(0, 'Good morning to you'), screenLine(12000, 'Send it'), screenLine(20000, 'Bye', ['translation' => ['lang' => 'ar', 'text' => 'مع السلامة', 'state' => 'settled']])],
        [bestPart(0, 'Good morning to you', ['speaker' => 'Ahmed']), bestPart(6000, 'I will send the contract'), bestPart(20000, 'Bye')]);
    expect(different($rows))->toBe([['—', '[I will send the contract]', null], ['[Send it]', '—', null]])
        ->and(array_column($rows, 'at'))->toBe([0, 6000, 12000, 20000])
        ->and(array_column($rows, 'speaker'))->toBe(['Ahmed', 'Client', null, 'Client'])
        ->and($rows[3]['translation'])->toBe(['text' => 'مع السلامة', 'lang' => 'ar'])->and($rows[1]['translation'])->toBeNull();
});

it('leaves out the loudspeaker heard again, unless somebody did say it', function (): void {
    $echo = screenLine(4000, 'Yes okay', ['side' => 'me', 'echo' => true]);
    $talk = [screenLine(0, 'Good morning'), $echo];
    expect(ScreenBesideBest::rows($talk, [bestPart(0, 'Good morning'), bestPart(9000, 'Hello', ['channel' => 1])]))->toHaveCount(2)
        ->and(different(ScreenBesideBest::rows($talk, [bestPart(0, 'Good morning'), bestPart(4000, 'Yes, okay.', ['channel' => 1])])))->toBe([]);
});

it('compares the whole talk when the transcript does not know the sides', function (): void {
    $screen = [screenLine(0, 'Good morning to you'), screenLine(4000, 'Hello sir', ['side' => 'me'])];
    $rows = ScreenBesideBest::rows($screen, [bestPart(0, 'Good morning to you', ['channel' => 1, 'speaker' => 'Speaker 1']), bestPart(4000, 'Hello sir', ['channel' => 1, 'speaker' => 'Speaker 2'])]);
    expect(different($rows))->toBe([])->and(array_column($rows, 'side'))->toBe(['them', 'me']);
    // With both sides in it, a word on the other side is a difference: somebody else said it.
    expect(different(ScreenBesideBest::rows($screen, [bestPart(0, 'Good morning to you', ['channel' => 1]), bestPart(4000, 'Hello sir')])))->toHaveCount(4);
});

it('stands records with holes in them, and refuses what is no call', function (): void {
    $holes = ScreenBesideBest::rows([[], 'x', ['shown' => ['text' => ' ']], ['shown' => ['text' => "Hel\xFFlo you"], 'facts' => ['x', ['in_shown' => ['a', 2]]]]], [null, ['text' => 5], ['text' => 'Hello him']]);
    expect(ScreenBesideBest::rows([], []))->toBe([])
        ->and($holes)->toHaveCount(1)->and(asRead($holes[0]['screen']))->toEndWith('[you]')->and(asRead($holes[0]['best']))->toBe('Hello [him]')
        ->and(ScreenBesideBest::rows([screenLine(0, str_repeat('word ', 400_001))], []))->toBeNull();
});

it('shows every word of both exactly once, whatever the other one heard', function (string $lang): void {
    mt_srand(20261225);
    $screen = storyScreen($lang);
    $all = fn (array $texts): array => array_count_values(preg_split('/\s+/u', trim(implode(' ', $texts)), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    for ($round = 0; $round < 60; $round++) {
        $best = [];
        foreach (storyBest($screen, mt_rand(-900, 1800), mt_rand(0, 25)) as $part) {
            $words = [];
            foreach (explode(' ', $part['text']) as $word) { // lost, heard otherwise, said twice, or as it was
                array_push($words, ...match (mt_rand(0, 11)) {
                    0 => [], 1 => ['مبلغ'], 2 => [$word, $word], 3 => ['15', $word], 4 => ['—'], default => [$word]
                });
            }
            if (mt_rand(0, 9) > 0) {
                $best[] = ['text' => implode(' ', $words), 'words' => mt_rand(0, 1) ? $part['words'] : []] + $part;
            }
        }
        $rows = ScreenBesideBest::rows($screen, $best) ?? [];
        $drawn = fn (string $side): array => array_map(fn (array $row): string => implode(' ', array_column($row[$side] ?? [], 0)), $rows);
        expect($all($drawn('screen')))->toEqual($all(array_map(fn (array $line): string => $line['shown']['text'], $screen)), "round {$round}")
            ->and($all($drawn('best')))->toEqual($all(array_column($best, 'text')), "round {$round}")
            ->and(array_column($rows, 'at'))->toBe(collect($rows)->pluck('at')->sort()->values()->all());
        foreach ($rows as $row) {
            expect($row['same'])->toBe(! in_array(true, array_column([...$row['screen'] ?? [], ...$row['best'] ?? []], 1), true));
        }
    }
})->with(['en', 'ar', 'ur']);

it('lays three hours of talk side by side at once', function (float $worse): void {
    $texts = array_map(fn (array $line): string => $line['shown']['text'], storyScreen('en'));
    $screen = $best = [];
    for ($n = 0; $n < 2000; $n++) {
        $text = $texts[$n % count($texts)];
        $screen[] = screenLine($n * 5400, $text, ['side' => $n % 2 ? 'me' : 'them', 'end_ms' => $n * 5400 + 4800]);
        $best[] = bestPart($n * 5400 + 300, $worse > 0 ? (string) preg_replace('/(\S+)/u', 'x$1', $text) : $text, ['channel' => $n % 2 ? 1 : 2, 'end_ms' => $n * 5400 + 5100]);
    }
    $work = fn (): float => (float) (($u = getrusage())['ru_utime.tv_sec'] + $u['ru_utime.tv_usec'] / 1e6);
    $before = $work();
    memory_reset_peak_usage();
    $held = memory_get_usage();
    $rows = ScreenBesideBest::rows($screen, $best);
    expect(count(different($rows)))->toBe($worse > 0 ? 2000 : 0)
        ->and($work() - $before)->toBeLessThan(4.0) // the work, not the clock: 0.2 s and 0.9 s here
        ->and(memory_get_peak_usage() - $held)->toBeLessThan(80_000_000);
})->with(['all heard alike' => [0.0], 'every word heard otherwise' => [1.0]]);
