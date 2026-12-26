<?php

declare(strict_types=1);

use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageChanges;
use App\Services\Madad\Agreed\PageMoney;
use App\Services\Madad\Voice\Ask;
use App\Services\Madad\Voice\Heard;
use App\Services\Madad\Voice\SaidChanges;

/*
| What a spoken message changes on a page after a call (docs/MADAD_API.md, AG-08b), without a server: what two pretend engines
| heard, where a pretend model points, and what may come of it. The thirty messages and their right answers are in
| Support/voice_messages.json; they were written before the code. Invented people and words only.
*/

require_once __DIR__.'/Support/page_world.php';

const VOICE_DAY = '2027-01-05';

function voicePage(string $body = 'website'): Page
{
    return Page::saved([pageBody($body)], [], 'khalid', ['james'], Kind::Confirm);
}

/** @return array<string, array<string, mixed>> */
function voiceMessages(): array
{
    return array_column(json_decode((string) file_get_contents(__DIR__.'/Support/voice_messages.json'), true, flags: JSON_THROW_ON_ERROR)['messages'], null, 'id');
}

/** @param  array<string, array<string, string>>  $answers */
function voiceSaid(array $message, array $answers = [], ?PageChanges $list = null, string $lang = 'en'): SaidChanges
{
    return SaidChanges::of($list ?? PageChanges::none(voicePage()), Heard::of($message['first'], $message['second'], $message['points'], $message['question'] ?? ''), $answers, 'james', $lang, VOICE_DAY);
}

/** @return array<string, string> what the list changes, by the line of the page, as the messages write it */
function voiceList(PageChanges $list): array
{
    $says = [];
    foreach ($list->changes as $change) {
        $line = is_array($change['line']) ? 'new' : $change['line'];
        $from = is_array($change['line']) ? $change['line'] : $change;
        $value = $from['value'] ?? [];
        $parts = [...array_values($from['text'] ?? $from['label'] ?? []), ...array_values(array_intersect_key($from, ['who' => 0])),
            ...(isset($value['money']) ? [(string) ($value['money'] / 10 ** PageMoney::places($value['unit'])).' '.$value['unit']] : []),
            ...(isset($value['percent']) ? [$value['percent'].'%'] : []), ...array_values(array_intersect_key($value, ['date' => 0, 'time' => 0]))];
        $says[$line] = $change['kind'] === 'remove' ? 'out' : implode('|', $parts);
    }
    foreach ($list->picks as $line => $value) {
        $says[$line] = implode('|', $value);
    }
    ksort($says);

    return $says;
}

/** @return array<string, Ask> the questions, by the line of the page */
function voiceAsks(SaidChanges $said): array
{
    $ids = array_column(pageBody()['points'], 'id');

    return array_combine(array_map(static fn (Ask $ask): string => $ask->which === '' ? 'new' : $ids[(int) $ask->which], $said->asks), $said->asks);
}

dataset('messages', fn (): array => array_map(static fn (array $message): array => [$message], voiceMessages()));

it('makes only the changes he said, asks where it is not sure, and shows what it left out', function (array $message): void {
    $said = voiceSaid($message);
    $want = $message['want'];
    ksort($want['changes']);

    expect(voiceList($said->list))->toBe($want['changes'])
        ->and(array_keys(voiceAsks($said)))->toBe($want['asks'])
        ->and($said->question !== '')->toBe($want['question'] ?? false);
    foreach ($want['left'] as $piece) {
        expect(implode("\n", $said->left))->toContain($piece);
    }
    foreach ($said->asks as $ask) {
        expect(count($ask->choices))->toBeLessThanOrEqual(2)->and($message['first'])->toContain($ask->said);
    }
})->with('messages');

it('has no wrong number after he answered what it asked', function (array $message): void {
    if ($message['want']['asks'] === []) {
        expect($message)->not->toHaveKey('after');

        return;
    }
    $answers = [];
    foreach (voiceAsks(voiceSaid($message)) as $line => $ask) {
        $pick = $message['pick'][$line] ?? null;
        $answers[$ask->id] = match (true) {
            $pick === null => SaidChanges::STAYS,
            str_starts_with($pick, 'write:') => [array_key_first($ask->fields) => substr($pick, 6)],
            default => array_find($ask->choices, static fn (array $choice): bool => in_array($pick, $choice['typed'], true) || ($pick === 'out' && isset($choice['typed'][SaidChanges::OUT])))['typed'] ?? throw new RuntimeException("Nobody can press {$pick}: ".json_encode($ask->choices, JSON_UNESCAPED_UNICODE)),
        };
    }
    $after = voiceSaid($message, $answers);
    $want = $message['after'];
    ksort($want);

    expect($after->asks)->toBe([])->and(voiceList($after->list))->toBe($want);
})->with('messages');

/** @param  list<int>  $needs */
function voicePoint(string $line, string $words, string $do = 'change', array $needs = [], string $group = '', string $who = '', string $about = '', string $why = 'want'): array
{
    return ['line' => $line, 'words' => $words, 'about' => $about, 'do' => $do, 'why' => $why, 'needs' => $needs, 'group' => $group, 'who' => $who];
}

/** What both ears heard, or each its own, and where the model points. */
function voiceHeard(string $first, array $points, ?string $second = null): array
{
    return ['first' => $first, 'second' => $second ?? $first, 'points' => $points];
}

it('takes no change from words that take it back, leave it open, or were heard in two ways', function (string $first, ?string $second, array $points, array $asks, array $choices): void {
    $said = voiceSaid(voiceHeard($first, $points, $second));

    expect(voiceList($said->list))->toBe([])->and(array_keys(voiceAsks($said)))->toBe($asks)
        ->and($said->asks === [] ? [] : array_column($said->asks[0]->choices, 'says'))->toBe($choices);
})->with([
    'a not' => ["Don't change the price to 4,500.", null, [voicePoint('0', 'the price to 4,500')], ['price'], ['4,500 SAR']],
    'a not that one ear lost' => ['The price is not 4,500.', 'The price is now 4,500.', [voicePoint('0', 'The price is not 4,500')], ['price'], ['4,500 SAR']],
    'a not in Urdu' => ['قیمت 4500 نہیں ہونی چاہیے۔', null, [voicePoint('0', 'قیمت 4500')], ['price'], ['4,500 SAR']],
    'a maybe' => ['Maybe the price could be 4,500.', null, [voicePoint('0', 'the price could be 4,500')], ['price'], ['4,500 SAR']],
    'another price behind it' => ['The price should be 4,500. No, 4,800.', null, [voicePoint('0', 'The price should be 4,500')], ['price'], ['4,500 SAR', '4,800 SAR']],
    'another day behind it' => ['Go live on Monday the 18th. No, on Friday the 22nd.', null, [voicePoint('2', 'Monday the 18th')], ['live'], []],
    'a number that only the second ear heard' => ['The price should be lower.', 'The price should be 4,500.', [voicePoint('0', 'The price should be lower')], ['price'], []],
    'without the thousand' => ['Make it four and a half.', null, [voicePoint('0', 'Make it four and a half')], ['price'], ['4,500 SAR', '4.50 SAR']],
    'an hour is no percent' => ['The first payment comes at five.', null, [voicePoint('1', 'at five')], ['first'], []],
    'another money' => ['The price should be 4,500 dollars.', null, [voicePoint('0', 'The price should be 4,500 dollars')], ['price'], []],
    'two days, one for each ear' => ['Go live on Monday the 18th.', 'Go live on Monday the 25th.', [voicePoint('2', 'Monday the 18th')], ['live'], ['Monday 18 January 2027', 'Monday 25 January 2027']],
    'words, one for each ear' => ['Khalid confirms the VAT by email.', 'Khalid confirms the flat by email.', [voicePoint('4', 'confirms the VAT by email')], ['vat'], ['confirms the VAT by email', 'confirms the flat by email']],
    'a line that goes' => ['Take the VAT away.', null, [voicePoint('4', 'Take the VAT away', 'remove')], ['vat'], ['']],
    'who does it' => ['Somebody sends the photos.', null, [voicePoint('', 'sends the photos', 'add', group: 'tasks', who: 'james')], ['new'], ['Khalid Al Amri · sends the photos', 'James Carter · sends the photos']],
]);

it('takes no point at a line that is not there or at words he did not say, and shows the number', function (array $point): void {
    $said = voiceSaid(voiceHeard('The price should be 4,500.', [$point]));

    expect(voiceList($said->list))->toBe([])->and($said->asks)->toBe([])->and($said->left)->toBe(['The price should be 4,500.']);
})->with([
    'no such line' => [voicePoint('44', 'The price should be 4,500')],
    'other words' => [voicePoint('0', 'The price should be 3,000')],
    'a group that is ours' => [voicePoint('', 'The price should be 4,500', 'add', group: 'terms')],
]);

it('keeps a price with the day it was for, and gives neither when the day is in doubt', function (): void {
    $words = 'If you go live on Monday the 18th, I pay 5,500.';
    $points = [voicePoint('2', 'Monday the 18th'), voicePoint('0', 'I pay 5,500', needs: [0])];
    $both = voiceSaid(voiceHeard($words, $points));
    [$live, $price] = $both->list->changes;
    expect(voiceList($both->list))->toBe(['live' => '2027-01-18', 'price' => '5500 SAR'])->and($price['only_if'])->toBe([$live['id']]);

    $doubt = voiceHeard($words, $points, 'If you go live on Monday the 25th, I pay 5,500.');
    expect(voiceList(voiceSaid($doubt)->list))->toBe([])->and(array_keys(voiceAsks(voiceSaid($doubt))))->toBe(['live']);
    $stays = voiceSaid($doubt, ['p0' => SaidChanges::STAYS]);
    expect(voiceList($stays->list))->toBe([])->and($stays->asks)->toBe([])->and($stays->left)->toBe([$words]);
    $picked = voiceSaid($doubt, ['p0' => ['date' => '2027-01-18']]);
    expect(voiceList($picked->list))->toBe(['live' => '2027-01-18', 'price' => '5500 SAR'])->and($picked->list->changes[1]['only_if'])->toBe([$picked->list->changes[0]['id']]);
});

it('tells him when the page has no place for a number he said', function (): void {
    $said = voiceSaid(voiceHeard('I pay the first payment of 2,000 riyals on Friday.', [voicePoint('1', '2,000 riyals on Friday')]));

    expect(voiceList($said->list))->toBe([])->and($said->left)->toBe(['I pay the first payment of 2,000 riyals on Friday.'])->and(array_keys(voiceAsks($said)))->toBe(['first']);
});

it('says nothing about a price that stands there already', function (): void {
    $said = voiceSaid(voiceHeard('The price is 5,000 riyals, that is right.', [voicePoint('0', 'The price is 5,000 riyals')]));

    expect([$said->list->changes, $said->asks, $said->left, $said->question])->toBe([[], [], [], '']);
});

it('goes on from the list he had, and takes what he typed instead of a button', function (): void {
    $before = PageChanges::none(voicePage())->with(['kind' => 'change', 'why' => 'want', 'line' => 'live', 'value' => ['date' => '2027-01-20']]);
    $message = voiceHeard('The price should be 4,500.', [voicePoint('0', 'The price should be 4,500')], 'The price should be 4,050.');

    $typed = voiceSaid($message, ['p0' => ['money' => '4,320']], $before);
    expect(voiceList($typed->list))->toBe(['live' => '2027-01-20', 'price' => '4320 SAR'])->and($typed->asks)->toBe([]);
    $wrong = voiceSaid($message, ['p0' => ['money' => 'a lot']], $before);
    expect(voiceList($wrong->list))->toBe(['live' => '2027-01-20'])->and($wrong->asks[0]->note)->toBe('bad_amount')->and($wrong->asks[0]->fields)->toBe(['money' => 'a lot']);
});

it('is never wrong about a number that the two ears heard in two ways', function (): void {
    $wrong = [];
    foreach ([['4,500', '4,050'], ['4,500', '45,000'], ['4,550', '4,500'], ['6,000', '7,000'], ['5,015', '5,050'], ['3,000', '3,003']] as [$one, $other]) {
        foreach (['The price should be %s.' => '0', 'السعر لازم يكون %s ريال.' => '0', 'قیمت %s ریال ہونی چاہیے۔' => '0'] as $words => $line) {
            foreach ([[$one, $other], [$other, $one]] as [$first, $second]) {
                $said = voiceSaid(voiceHeard(sprintf($words, $first), [voicePoint($line, rtrim(sprintf($words, $first), '.۔'))], sprintf($words, $second)));
                if ($said->list->changes !== [] || count($said->asks) !== 1) {
                    $wrong[] = "{$first} / {$second}: {$words}";
                }
            }
        }
    }
    expect($wrong)->toBe([]);
});
