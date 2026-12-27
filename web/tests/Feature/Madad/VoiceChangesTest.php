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

/**
 * Plays the person: what he said plainly (want.changes) has one button and he presses it; what is in doubt (want.asks) he leaves
 * as it is, or he answers it as the message says.
 *
 * @return array{0: SaidChanges, 1: list<string>, 2: list<string>} at the end, the lines he was asked about, and all that was left out
 */
function voicePlayed(array $message, bool $isAnswered): array
{
    $answers = $asked = [];
    for ($n = 0; $n < 20 && ($said = voiceSaid($message, $answers))->asks !== []; $n++) {
        foreach (voiceAsks($said) as $line => $ask) {
            expect(count($ask->choices))->toBeLessThanOrEqual(2)->and($message['first'])->toContain($ask->said)->and($asked)->not->toContain($line);
            $asked[] = $line;
            $pick = $isAnswered ? $message['pick'][$line] ?? null : null;
            if (isset($message['want']['changes'][$line])) {
                expect($ask->choices)->toHaveCount(1);
                $answers[$ask->id] = $ask->choices['a']['typed'];

                continue;
            }
            $answers[$ask->id] = match (true) {
                $pick === null => SaidChanges::STAYS,
                str_starts_with($pick, 'write:') => [array_key_first($ask->fields) => substr($pick, 6)],
                default => array_find($ask->choices, static fn (array $choice): bool => in_array($pick, $choice['typed'], true) || ($pick === 'out' && isset($choice['typed'][SaidChanges::OUT])))['typed'] ?? throw new RuntimeException("Nobody can press {$pick}: ".json_encode($ask->choices, JSON_UNESCAPED_UNICODE)),
            };
        }
    }

    return [$said, $asked, $said->left];
}

it('makes only the changes he said, asks about each, and shows what it left out', function (array $message): void {
    expect(voiceList(voiceSaid($message)->list))->toBe([]);

    [$said, $asked, $left] = voicePlayed($message, false);
    $want = $message['want'];
    ksort($want['changes']);
    sort($asked);
    $lines = [...array_keys($want['changes']), ...$want['asks']];
    sort($lines);
    expect(voiceList($said->list))->toBe($want['changes'])->and($asked)->toBe($lines)->and($said->question !== '')->toBe($want['question'] ?? false);
    foreach ($want['left'] as $piece) {
        expect(implode("\n", $left))->toContain($piece);
    }
})->with('messages');

it('has no wrong number after he answered what it asked', function (array $message): void {
    if ($message['want']['asks'] === []) {
        expect($message)->not->toHaveKey('after');

        return;
    }
    $want = $message['after'];
    ksort($want);

    expect(voiceList(voicePlayed($message, true)[0]->list))->toBe($want);
})->with('messages');

/** Nothing he says goes into the list by itself: presses the only button of each question until none is left. */
function voicePressed(array $message, ?PageChanges $list = null, string $lang = 'en'): SaidChanges
{
    $answers = [];
    $had = voiceList($list ?? PageChanges::none(voicePage()));
    expect(voiceList(voiceSaid($message, [], $list, $lang)->list))->toBe($had);
    while (($said = voiceSaid($message, $answers, $list, $lang))->asks !== []) {
        expect($said->asks[0]->choices)->toHaveCount(1);
        $answers[$said->asks[0]->id] = $said->asks[0]->choices['a']['typed'];
    }

    return $said;
}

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
    $both = voicePressed(voiceHeard($words, $points));
    [$live, $price] = $both->list->changes;
    expect(voiceList($both->list))->toBe(['live' => '2027-01-18', 'price' => '5500 SAR'])->and($price['only_if'])->toBe([$live['id']]);

    $doubt = voiceHeard($words, $points, 'If you go live on Monday the 25th, I pay 5,500.');
    expect(voiceList(voiceSaid($doubt)->list))->toBe([])->and(array_keys(voiceAsks(voiceSaid($doubt))))->toBe(['live']);
    $stays = voiceSaid($doubt, ['p0' => SaidChanges::STAYS]);
    expect(voiceList($stays->list))->toBe([])->and($stays->asks)->toBe([])->and($stays->left)->toBe([$words]);
    $asks = voiceSaid($doubt, ['p0' => ['date' => '2027-01-18']])->asks;
    expect($asks)->toHaveCount(1)->and($asks[0]->needs)->toBe(['Go live: Monday 18 January 2027']);
    $picked = voiceSaid($doubt, ['p0' => ['date' => '2027-01-18'], 'p1' => $asks[0]->choices['a']['typed']]);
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

it('asks before it takes a value, whatever stands around it in what either of them heard', function (string $line, string $words, string $first, ?string $second): void {
    foreach (array_unique([[$first, $second ?? $first], [$second ?? $first, $first]], SORT_REGULAR) as [$one, $other]) {
        $said = voiceSaid(voiceHeard(sprintf($words, $one), [voicePoint($line, mb_trim(sprintf($words, $one), '.۔'))], sprintf($words, $other)));
        expect(voiceList($said->list))->toBe([])->and($said->asks)->toHaveCount(1);
    }
})->with([
    'now or not' => ['0', 'The price is %s 4,500.', 'now', 'not'],
    'can or can not' => ['0', 'I %s pay 4,500.', 'can', 'can not'],
    'a day, now or not' => ['2', 'Go live should %s be on Monday the 18th.', 'now', 'not'],
    'a percent, now or not' => ['1', 'The first payment should %s be 40%%.', 'now', 'not'],
    'Arabic, became or not' => ['0', 'السعر %s 4500 ريال.', 'صار', 'مو'],
    'Urdu, a not at the end' => ['0', 'قیمت 4500 ریال ہونی چاہیے%s۔', '', ' نہیں'],
    'somebody else wants it' => ['0', '%s want 4,500.', 'They', null],
    'an if that one of them lost' => ['0', 'The price should be 4,500%s.', '', ' if you start tomorrow'],
    'another line that one of them heard' => ['0', 'The %s should be 4,500.', 'price', 'first payment'],
    'a month' => ['0', 'The price should be 4,500 %s.', 'per month', null],
    'a month, one word' => ['0', 'The price should be 4,500%s.', '/month', null],
    'at least' => ['0', 'The price should be %s 4,500.', 'at least', null],
    'a sign' => ['0', 'The price should be 4,500%s', '+', null],
    'with a tax' => ['0', 'The price should be 4,500 %s.', 'plus VAT', null],
    'Arabic, a month' => ['0', 'السعر لازم يكون 4500 ريال %s.', 'في الشهر', null],
    'Urdu, a month' => ['0', 'قیمت 4500 ریال %s ہونی چاہیے۔', 'ماہانہ', null],
    'until a day' => ['2', 'Go live %s Monday the 18th.', 'before', null],
    'Urdu, until a day' => ['2', 'ویب سائٹ 18 جنوری %s چاہیے۔', 'تک', null],
    'the price of something else' => ['0', 'The price for the %s should be 4,500.', 'logo', null],
    'each day' => ['0', 'The price should be 4,500 %s.', 'a day', null],
    'a part of it' => ['0', 'I pay 4,500 %s.', 'of it', null],
    'a part of the old one' => ['0', 'I pay 4,500 %s 5,000.', 'of the', null],
    'Arabic, each day' => ['0', 'السعر يكون 4500 ريال %s.', 'في اليوم', null],
    'Arabic, today' => ['0', 'السعر يكون 4500 ريال %s.', 'اليوم', null],
    'Urdu, each day' => ['0', 'قیمت 4500 ریال %s ہونی چاہیے۔', 'فی دن', null],
    'Urdu, in the price' => ['0', 'قیمت %s 4500 ریال کر دیں۔', 'میں', null],
    'a day beside a price' => ['0', 'The price should be 4,500 %s.', 'on Monday', null],
    'an amount beside it that stands on the page' => ['0', 'The price should be 4,500 %s 800.', 'and', null],
]);

it('gives no button for an amount that he wants less or more by', function (string $words, string $line = '0'): void {
    $said = voiceSaid(voiceHeard($words, [voicePoint($line, mb_trim($words, '.۔'))]));

    expect(voiceList($said->list))->toBe([])->and($said->asks)->toHaveCount(1)->and($said->asks[0]->choices)->toBe([])
        ->and($said->asks[0]->fields[$line === '0' ? 'money' : 'percent'])->toBe($line === '0' ? '5,000' : '50');
})->with([
    ['The price should be 3,000 less.'], ['Reduce the price by 3,000.'], ['The price should be 4,000 more.'], ['Take 3,000 off the price.'], ['The first payment should be 30% less.', '1'],
    ['قیمت 3000 ریال کم کر دیں۔'], ['نقص السعر 3000 ريال.'], ['Price 3,000 riyal kam kar dein.'],
]);

it('gives the button when he says to which amount, and shows the words that are in no change', function (): void {
    $message = voiceHeard('Please reduce the price to 4,500 per month.', [voicePoint('0', 'reduce the price to 4,500')]);
    $said = voiceSaid($message);
    expect(voiceList($said->list))->toBe([])->and(array_column($said->asks[0]->choices, 'says'))->toBe(['4,500 SAR']);

    $picked = voiceSaid($message, ['p0' => $said->asks[0]->choices['a']['typed']]);
    expect(voiceList($picked->list))->toBe(['price' => '4500 SAR'])->and(implode("\n", $picked->left))->toContain('per month');
});

it('has one button for what is said plainly, and leaves nothing out', function (string $line, string $words, string $want, ?string $second = null): void {
    $said = voicePressed(voiceHeard($words, [voicePoint($line, mb_trim($words, '.۔'))], $second));

    expect(array_values(voiceList($said->list)))->toBe([$want])->and([$said->asks, $said->left])->toBe([[], []]);
})->with([
    ['0', 'The price should be 4,500 riyals, not 5,000.', '4500 SAR'], ['0', 'Please change the price of the website to 4,500.', '4500 SAR'], ['0', 'We agreed on 4,500 for the website.', '4500 SAR'], ['0', 'I want to pay 4,500 riyals.', '4500 SAR'],
    ['0', 'The price should be 4,500.', '4500 SAR', 'The price shall be four thousand five hundred'], ['1', 'The first payment is 40%.', '40%'], ['2', 'The website should go live on Monday the 18th.', '2027-01-18'],
    ['0', 'السعر يكون 4500 ريال لو سمحت.', '4500 SAR'], ['1', 'الدفعة الأولى تكون 40%.', '40%'], ['2', 'الإطلاق يوم الاثنين 18 يناير.', '2027-01-18'],
    ['0', 'ویب سائٹ کی قیمت 4500 ریال ہونی چاہیے۔', '4500 SAR'], ['2', 'ویب سائٹ پیر 18 جنوری کو چاہیے۔', '2027-01-18'], ['0', 'Qeemat 4,500 riyal honi chahiye.', '4500 SAR'],
]);

it('is asked in Urdu which of the two is meant by a not between them', function (): void {
    $said = voiceSaid(voiceHeard('پہلی ادائیگی چالیس فیصد نہیں پچاس۔', [voicePoint('1', 'پہلی ادائیگی چالیس فیصد')]));

    expect(voiceList($said->list))->toBe([])->and($said->asks)->toHaveCount(1);
});

it('keeps every letter of his words', function (string $first, string $second, array $says): void {
    $said = voiceSaid(voiceHeard($first, [voicePoint('4', mb_trim($first, '.۔'))], $second), lang: 'ar');

    expect(array_column($said->asks[0]->choices, 'says'))->toBe($says);
})->with([
    'an end in Urdu' => ['ٹیکس کی تصدیق خط سے بتائے گی۔', 'ٹیکس کی تصدیق خود سے بتائے گی۔', ['ٹیکس کی تصدیق خط سے بتائے گی', 'ٹیکس کی تصدیق خود سے بتائے گی']],
    'a beginning in Arabic' => ['تأكيد الضريبة بالبريد.', 'تأكيد الضريبة بالبرق.', ['تأكيد الضريبة بالبريد', 'تأكيد الضريبة بالبرق']],
]);

it('knows no yes by voice, wherever the model points with it', function (string $words, string $line): void {
    $said = voiceSaid(voiceHeard($words, [voicePoint($line, mb_trim($words, '.۔'))]));

    expect(voiceList($said->list))->toBe([])->and($said->asks)->toBe([])->and($said->left)->toBe([$words]);
})->with(['Tell him I said yes.', 'I agree to everything.', 'قل له إني موافق.', 'ان سے کہہ دیں میں نے ہاں کر دی۔'])->with(['4', '6']);

it('takes his own change back when he says that it stays as the page has it', function (): void {
    $before = PageChanges::none(voicePage())->with(['kind' => 'change', 'why' => 'want', 'line' => 'price', 'value' => ['money' => 450000, 'unit' => 'SAR']])->with(['kind' => 'change', 'why' => 'want', 'line' => 'live', 'value' => ['date' => '2027-01-20']]);
    expect(voiceList(voicePressed(voiceHeard('The price should be 5,000.', [voicePoint('0', 'The price should be 5,000')]), $before)->list))->toBe(['live' => '2027-01-20']);

    $message = voiceHeard('Honestly the price should be 5,000 after all.', [voicePoint('0', 'the price should be 5,000')]);
    $asked = voiceSaid($message, list: $before);
    expect(voiceList($asked->list))->toBe(['live' => '2027-01-20', 'price' => '4500 SAR'])->and(array_column($asked->asks[0]->choices, 'says'))->toBe(['5,000 SAR']);
    expect(voiceList(voiceSaid($message, ['p0' => $asked->asks[0]->choices['a']['typed']], $before)->list))->toBe(['live' => '2027-01-20'])
        ->and(voiceList(voiceSaid($message, ['p0' => SaidChanges::STAYS], $before)->list))->toBe(['live' => '2027-01-20', 'price' => '4500 SAR']);
});

it('shows what went away with a change that he took back', function (): void {
    $before = PageChanges::none(voicePage())->with(['kind' => 'change', 'why' => 'want', 'line' => 'price', 'value' => ['money' => 450000, 'unit' => 'SAR']]);
    $before = $before->with(['kind' => 'change', 'why' => 'want', 'line' => 'live', 'value' => ['date' => '2027-01-20'], 'only_if' => [$before->changes[0]['id']]]);
    $said = voiceSaid(voiceHeard('The price should be 5,000.', [voicePoint('0', 'The price should be 5,000')]), list: $before);

    expect(voiceList($said->list))->toBe(['live' => '2027-01-20', 'price' => '4500 SAR'])->and($said->asks)->toHaveCount(1);

    $back = voicePressed(voiceHeard('The price should be 5,000.', [voicePoint('0', 'The price should be 5,000')]), $before);
    expect(voiceList($back->list))->toBe([])->and($back->left)->toBe(['Go live: Wednesday 20 January 2027']);
});

it('asks about a value with an "if" in the next sentence, and shows it when he takes the value', function (): void {
    $message = voiceHeard('The price should be 4,500. But only if you start on time.', [voicePoint('0', 'The price should be 4,500')]);
    $said = voiceSaid($message);
    expect(voiceList($said->list))->toBe([])->and(array_column($said->asks[0]->choices, 'says'))->toBe(['4,500 SAR']);

    $picked = voiceSaid($message, ['p0' => ['money' => '4500']]);
    expect(voiceList($picked->list))->toBe(['price' => '4500 SAR'])->and($picked->left)->toBe(['But only if you start on time.']);
});

it('puts nothing into the list by itself, whatever is said before or behind it', function (string $line, string $words, string $first, ?string $second = null): void {
    $said = voiceSaid(voiceHeard($first, [voicePoint($line, $words)], $second));
    expect(voiceList($said->list))->toBe([])->and(count($said->asks))->toBe(1);

    $rest = trim(str_replace($words, '', $first), ' .۔');
    $picked = voiceSaid(voiceHeard($first, [voicePoint($line, $words)], $second), ['p0' => $said->asks[0]->choices['a']['typed']]);
    expect($rest === '' ? '' : implode("\n", $picked->left))->toContain($rest);
})->with([
    ['0', 'The price should be 4,500', 'The price should be 4,500. Per month.'], ['0', 'The price should be 4,500', 'The price should be 4,500. Plus VAT.'], ['0', 'The price should be 4,500', 'The price should be 4,500. I did not say that.'],
    ['0', 'The price should be 4,500', 'The price should be 4,500. Leave the price as it is.'], ['0', 'The price should be 4,500', 'I do not mean this. The price should be 4,500.'], ['1', 'The first payment should be 40%', 'The first payment should be 40%. At least.'],
    ['2', 'Go live on Monday the 18th', 'Go live on Monday the 18th. No later.'], ['0', 'السعر لازم يكون 4500 ريال', 'السعر لازم يكون 4500 ريال. لا خليه مثل ما هو.'], ['0', 'قیمت 4500 ریال ہونی چاہیے', 'قیمت 4500 ریال ہونی چاہیے۔ نہیں رہنے دیں۔'],
    ['0', 'Qeemat 4,500 riyal ho', 'Qeemat 4,500 riyal ho. Rehne dein.'], ['0', 'The price should be 4,500 a site', 'The price should be 4,500 a site.'], ['0', 'قیمت فی ویب سائٹ 4500 ریال ہے', 'قیمت فی ویب سائٹ 4500 ریال ہے۔'],
    ['0', 'The price should be 4,500', 'The price should be 4,500.', 'The price should be 4,500 per month.'],
]);

it('says in the question what a change hangs on', function (string $first, string $live, string $price): void {
    $message = voiceHeard($first, [voicePoint('2', $live), voicePoint('0', $price, needs: [0])]);
    $day = voiceSaid($message);
    expect(voiceList($day->list))->toBe([])->and(array_keys(voiceAsks($day)))->toBe(['live']);

    $asks = voiceSaid($message, ['p0' => $day->asks[0]->choices['a']['typed']]);
    expect(voiceList($asks->list))->toBe(['live' => '2027-01-18'])->and($asks->asks)->toHaveCount(1)->and($asks->asks[0]->needs)->toBe(['Go live: Monday 18 January 2027'])
        ->and(voiceList(voicePressed($message)->list))->toBe(['live' => '2027-01-18', 'price' => '4500 SAR'])->and(voicePressed($message)->left)->toBe([]);
})->with([
    ['If you go live on Monday the 18th, I pay 4,500.', 'go live on Monday the 18th', 'I pay 4,500'], ['I pay 4,500 if you go live on Monday the 18th.', 'go live on Monday the 18th', 'I pay 4,500'], ['I pay 4,500 only if you go live on Monday the 18th.', 'go live on Monday the 18th', 'I pay 4,500'],
    ['إذا الإطلاق يوم الاثنين 18 يناير، أدفع 4500 ريال.', 'الإطلاق يوم الاثنين 18 يناير', 'أدفع 4500 ريال'], ['اگر ویب سائٹ پیر 18 جنوری کو ہو تو قیمت 4500 ریال ہو۔', 'ویب سائٹ پیر 18 جنوری', 'قیمت 4500 ریال'],
    ['Agar website Monday 18 January ko ho, price 4,500 riyal ho.', 'website Monday 18 January', 'price 4,500 riyal'],
]);

it('leaves two changes out, and shows them, when one is asked unless the other comes', function (string $first, string $live, string $price, ?string $second = null): void {
    $said = voiceSaid(voiceHeard($first, [voicePoint('2', $live), voicePoint('0', $price, needs: [0])], $second));

    expect(voiceList($said->list))->toBe([])->and($said->asks)->toBe([])->and($said->left)->toContain($first);
})->with([
    ['Unless you go live on Monday the 18th, I pay 4,500.', 'go live on Monday the 18th', 'I pay 4,500'], ['I pay 4,500 unless you go live on Monday the 18th.', 'go live on Monday the 18th', 'I pay 4,500'],
    ['I pay 4,500 even if you go live on Monday the 18th.', 'go live on Monday the 18th', 'I pay 4,500'], ['If you do not go live on Monday the 18th, I pay 4,500.', 'go live on Monday the 18th', 'I pay 4,500'],
    ['إلا إذا الإطلاق يوم الاثنين 18 يناير، أدفع 4500 ريال.', 'الإطلاق يوم الاثنين 18 يناير', 'أدفع 4500 ريال'], ['اگر ویب سائٹ پیر 18 جنوری کو نہ ہو تو قیمت 4500 ریال ہو۔', 'ویب سائٹ پیر 18 جنوری', 'قیمت 4500 ریال'],
    ['If you go live on Monday the 18th, I pay 4,500.', 'go live on Monday the 18th', 'I pay 4,500', 'Unless you go live on Monday the 18th, I pay 4,500.'],
    ['Unless you go live on Monday the 18th, I pay 4,500.', 'go live on Monday the 18th', 'I pay 4,500', 'If you go live on Monday the 18th, I pay 4,500.'],
]);

it('asks for a price that hangs on a day which stands on the page, and shows the "if"', function (): void {
    $said = voicePressed(voiceHeard('If you go live on 14 January, I pay 4,500.', [voicePoint('2', 'go live on 14 January'), voicePoint('0', 'I pay 4,500', needs: [0])]));

    expect(voiceList($said->list))->toBe(['price' => '4500 SAR'])->and($said->left)->toBe(['If you go live on 14 January, I pay 4,500.']);
});

it('has no button for an amount when one of the two heard another money', function (string $first, string $second): void {
    foreach ([[$first, $second], [$second, $first]] as [$one, $other]) {
        $said = voiceSaid(voiceHeard($one, [voicePoint('0', mb_trim($one, '.۔'))], $other));
        expect(voiceList($said->list))->toBe([])->and($said->asks)->toHaveCount(1)->and($said->asks[0]->choices)->toBe([]);
    }
})->with([
    ['The price should be 4,500.', 'The price should be 4,500 dollars.'], ['السعر يكون 4500.', 'السعر يكون 4500 دولار.'], ['قیمت 4500 ہونی چاہیے۔', 'قیمت 4500 روپے ہونی چاہیے۔'],
    'the number of the page' => ['The price is 5,000.', 'The price is 5,000 dollars.'],
]);

it('keeps the day he typed for a line of which he says the percent', function (): void {
    $typed = static fn (array $value): PageChanges => PageChanges::none(voicePage())->with(['kind' => 'change', 'why' => 'want', 'line' => 'first', 'value' => $value]);
    $message = voiceHeard('The first payment should be 50%.', [voicePoint('1', 'The first payment should be 50%')]);

    $day = $typed(['date' => '2027-01-10']);
    $said = voiceSaid($message, list: $day);
    expect(voiceList($said->list))->toBe(voiceList($day))->and($said->asks)->toBe([]);

    $both = voicePressed($message, $typed(['percent' => 40, 'date' => '2027-01-10']));
    expect(voiceList($both->list))->toBe(voiceList($day));
    expect(voiceList(voicePressed($message, $typed(['percent' => 40, 'date' => '2027-01-05']))->list))->toBe([]);
});

it('keeps what a change was only for when he says another amount', function (string $amount): void {
    $before = PageChanges::none(voicePage())->with(['kind' => 'change', 'why' => 'want', 'line' => 'live', 'value' => ['date' => '2027-01-20']]);
    $before = $before->with(['kind' => 'change', 'why' => 'want', 'line' => 'price', 'value' => ['money' => 450000, 'unit' => 'SAR'], 'only_if' => [$before->changes[0]['id']]]);
    $message = voiceHeard("The price should be {$amount}.", [voicePoint('0', "The price should be {$amount}")]);
    $said = voicePressed($message, $before);

    expect(voiceSaid($message, list: $before)->asks[0]->needs)->toBe(['Go live: Wednesday 20 January 2027'])
        ->and(voiceList($said->list))->toBe(['live' => '2027-01-20', 'price' => str_replace(',', '', $amount).' SAR'])->and($said->list->ofLine('price')['only_if'])->toBe([$before->changes[0]['id']]);
})->with(['4,600', '4,500']);

it('puts on the button what he says as the page has it, when another part of the line is new', function (array $typed, string $words, string $want): void {
    $before = PageChanges::none(voicePage())->with(['kind' => 'change', 'why' => 'want', 'line' => 'first', 'value' => $typed]);
    $said = voicePressed(voiceHeard($words, [voicePoint('1', mb_trim($words, '.۔'))]), $before);

    expect(voiceList($said->list))->toBe(['first' => $want]);
})->with([
    'the percent of the page' => [['percent' => 40], 'The first payment should be 50% on 18 January.', '2027-01-18'], 'in Arabic' => [['percent' => 40], 'الدفعة الأولى تكون 50% يوم 18 يناير.', '2027-01-18'],
    'in Urdu' => [['percent' => 40], 'پہلی ادائیگی 50 فیصد 18 جنوری کو ہو۔', '2027-01-18'], 'the day of the page' => [['date' => '2027-01-10'], 'The first payment should be 40% on 5 January 2027.', '40%'],
]);

it('shows him in "I write it" what he typed before, and not what he does not say', function (): void {
    $before = PageChanges::none(voicePage())->with(['kind' => 'change', 'why' => 'want', 'line' => 'first', 'value' => ['date' => '2027-01-10']]);
    $said = voiceSaid(voiceHeard('The first payment should be 40%.', [voicePoint('1', 'The first payment should be 40%')]), list: $before);

    expect($said->asks[0]->fields)->toBe(['percent' => '40', 'date' => '2027-01-10']);
});

it('shows a day or an amount that it could not take, whichever of the two heard it', function (string $first, ?string $second, string $piece, string $line = '1'): void {
    $picked = voicePressed(voiceHeard($first, [voicePoint($line, mb_trim($first, '.۔'))], $second));

    expect($picked->list->changes)->toHaveCount(1)->and(implode("\n", $picked->left))->toContain($piece);
})->with([
    ['The first payment should be 40% in February.', null, 'February'], ['The first payment should be 40% next week.', null, 'next week'], ['الدفعة الأولى تكون 40% في فبراير.', null, 'فبراير'], ['پہلی ادائیگی 40 فیصد فروری میں ہو۔', null, 'فروری'],
    ['The first payment should be 40%.', 'The first payment should be 40% on 18 January.', '18 January'], ['الدفعة الأولى تكون 40%.', 'الدفعة الأولى تكون 40% يوم 18 يناير.', '18 يناير'], ['پہلی ادائیگی 40 فیصد ہو۔', 'پہلی ادائیگی 40 فیصد 18 جنوری کو ہو۔', '18 جنوری'],
    ['The price should be 4,500.', 'I do not mean this. The price should be 4,500.', 'I do not mean this.', '0'], ['السعر لازم يكون 4500 ريال.', 'لا أقصد هذا. السعر لازم يكون 4500 ريال.', 'لا أقصد هذا.', '0'],
    ['The price should be 4,500. Thank you.', 'The price should be 4,500. Thank you. Only if you go live on Monday the 18th.', 'Only if you go live on Monday the 18th.', '0'],
]);

it('shows the month of a new line that has no day', function (): void {
    $words = 'Hosting costs 300 riyals in March.';
    $said = voicePressed(voiceHeard($words, [voicePoint('', 'Hosting costs 300 riyals in March', 'add', group: 'price_dates', about: 'Hosting')]));

    expect($said->list->changes)->toHaveCount(1)->and(implode("\n", $said->left))->toContain('March');
});

it('lets him say whether a day that stands beside a line is for it', function (string $first, string $words, string $lang = 'en'): void {
    $message = voiceHeard($first, [voicePoint('1', $words)]);
    $said = voiceSaid($message);
    expect($said->list->changes)->toBe([])->and($said->asks)->toHaveCount(1)->and(array_column($said->asks[0]->choices, 'typed'))->toBe([['percent' => '40'], ['percent' => '40', 'date' => '2027-01-18']]);

    $without = voiceSaid($message, ['p0' => $said->asks[0]->choices['a']['typed']]);
    expect(voiceList($without->list))->toBe(['first' => '40%'])->and(implode('', $without->left))->toContain('18');
    expect(voiceList(voiceSaid($message, ['p0' => $said->asks[0]->choices['b']['typed']])->list))->toBe(['first' => '40%|2027-01-18']);
})->with([
    ['The first payment should be 40%. I am away on Monday the 18th.', 'The first payment should be 40%'], ['The first payment should be 40. I am away on Monday the 18th.', 'The first payment should be 40'], ['The first payment should be 40% on Monday the 18th.', 'The first payment should be 40%'],
    ['The first payment should be 40%. I mean on 18 January.', 'The first payment should be 40%'], ['الدفعة الأولى تكون 40% يوم 18 يناير.', 'الدفعة الأولى تكون 40%'], ['پہلی ادائیگی 40 فیصد ہو۔ میں 18 جنوری کو باہر ہوں۔', 'پہلی ادائیگی 40 فیصد'],
]);

it('loses neither the second words for a line nor a second question', function (): void {
    $two = voicePressed(voiceHeard('Khalid confirms the VAT by phone. And Khalid sends the VAT number too.', [voicePoint('4', 'confirms the VAT by phone'), voicePoint('4', 'sends the VAT number too')]));
    expect(voiceList($two->list))->toBe(['vat' => 'confirms the VAT by phone'])->and($two->left)->toBe(['And Khalid sends the VAT number too.']);

    foreach ([[voicePoint('0', 'the price be 4,500'), voicePoint('2', 'go live on Monday the 18th')], [voicePoint('0', 'the price be 4,500')]] as $points) {
        $asked = voiceSaid([...voiceHeard('Can the price be 4,500? Can we go live on Monday the 18th?', $points), 'question' => 'Can the price be 4,500?']);
        expect($asked->list->changes)->toBe([])->and($asked->asks)->toBe([])->and($asked->question.implode('', $asked->left))->toContain('Can the price be 4,500?')->toContain('Can we go live on Monday the 18th?');
    }
});

it('offers no amount for a percent that only the second one heard', function (): void {
    $said = voiceSaid(voiceHeard('The price should be 4,500.', [voicePoint('0', 'The price should be 4,500')], 'The price should be 40%.'));

    expect(array_column($said->asks[0]->choices, 'says'))->not->toContain('40 SAR');
});

it('shows beside a question without a button what only the second one heard', function (): void {
    $said = voiceSaid(voiceHeard('The first payment should be 50%.', [voicePoint('1', 'The first payment should be 50%')], 'The first payment should be 50% on 18 January.'));

    expect($said->list->changes)->toBe([])->and($said->asks)->toHaveCount(1)->and($said->asks[0]->choices)->toBe([])->and(implode('', $said->left))->toContain('18 January');
});

it('gives both buttons when the two heard two values, also when one of them stands on the page', function (string $line, string $first, string $second, array $typed, array $lists): void {
    $before = PageChanges::none(voicePage());
    $before = $typed === [] ? $before : $before->with(['kind' => 'change', 'why' => 'want', 'line' => pageBody()['points'][(int) $line]['id'], 'value' => $typed]);
    foreach ([[$first, $second, $lists], [$second, $first, array_reverse($lists)]] as [$one, $other, $wants]) {
        $message = voiceHeard($one, [voicePoint($line, mb_trim($one, '.۔'))], $other);
        $said = voiceSaid($message, list: $before);
        expect(voiceList($said->list))->toBe(voiceList($before))->and($said->asks)->toHaveCount(1)->and($said->asks[0]->choices)->toHaveCount(2);
        foreach (array_values($said->asks[0]->choices) as $n => $choice) {
            expect(voiceList(voiceSaid($message, ['p0' => $choice['typed']], $before)->list))->toBe($wants[$n]);
        }
    }
})->with([
    ['1', 'The first payment should be 15% on 18 January.', 'The first payment should be 50% on 18 January.', [], [['first' => '15%|2027-01-18'], ['first' => '2027-01-18']]], ['1', 'الدفعة الأولى تكون 15% يوم 18 يناير.', 'الدفعة الأولى تكون 50% يوم 18 يناير.', [], [['first' => '15%|2027-01-18'], ['first' => '2027-01-18']]],
    ['0', 'The price should be 15,000.', 'The price should be 5,000.', ['money' => 450000, 'unit' => 'SAR'], [['price' => '15000 SAR'], []]], ['0', 'قیمت 15000 ریال ہو۔', 'قیمت 5000 ریال ہو۔', ['money' => 450000, 'unit' => 'SAR'], [['price' => '15000 SAR'], []]],
    ['2', 'Go live on 14 January.', 'Go live on 15 January.', ['date' => '2027-01-20'], [[], ['live' => '2027-01-15']]],
]);

it('binds two changes only by one plain "if" that stands before what it asks for', function (string $first, array $points): void {
    $said = voiceSaid(voiceHeard($first, $points));

    expect($said->list->changes)->toBe([])->and($said->asks)->toBe([])->and(implode(' ', $said->left))->toBe($first);
})->with([
    'two prices, each with its own' => ['If you go live on Monday the 18th, I pay 4,500. If the first payment is 40%, I pay 4,600.', [voicePoint('2', 'go live on Monday the 18th'), voicePoint('0', 'I pay 4,500', needs: [0]), voicePoint('1', 'the first payment is 40%'), voicePoint('0', 'I pay 4,600', needs: [2])]],
    'one price with and one without' => ['The price should be 4,500. If you go live on Monday the 18th, the price should be 4,600.', [voicePoint('0', 'The price should be 4,500'), voicePoint('2', 'go live on Monday the 18th'), voicePoint('0', 'the price should be 4,600', needs: [1])]],
    'the wrong way round' => ['You go live on Monday the 18th if I pay 4,500.', [voicePoint('2', 'go live on Monday the 18th'), voicePoint('0', 'I pay 4,500', needs: [0])]],
    'in Arabic' => ['الإطلاق يوم الاثنين 18 يناير إذا السعر 4500 ريال.', [voicePoint('2', 'الإطلاق يوم الاثنين 18 يناير'), voicePoint('0', 'السعر 4500 ريال', needs: [0])]],
]);

it('offers this day and the one a year later for a day of today or of the page without a year', function (string $words, array $typed, array $lists, string $today = '2027-01-05', string $line = '1'): void {
    $id = pageBody()['points'][(int) $line]['id'];
    $before = $typed === [] ? PageChanges::none(voicePage()) : PageChanges::none(voicePage())->with(['kind' => 'change', 'why' => 'want', 'line' => $id, 'value' => $typed]);
    $message = Heard::of($words, $words, [voicePoint($line, mb_trim($words, '.۔'))]);
    $of = static fn (array $answers): SaidChanges => SaidChanges::of($before, $message, $answers, 'james', 'en', $today);

    expect($of([])->list->isSame($before))->toBeTrue()->and($of([])->asks)->toHaveCount(1);
    expect(array_map(static fn (array $choice): array => voiceList($of(['p0' => $choice['typed']])->list), array_values($of([])->asks[0]->choices)))->toBe($lists);
})->with([
    ['The first payment should be 40% on 5 January.', ['date' => '2027-01-10'], [['first' => '40%'], ['first' => '40%|2028-01-05']]], ['الدفعة الأولى تكون 40% يوم 5 يناير.', ['date' => '2027-01-10'], [['first' => '40%'], ['first' => '40%|2028-01-05']]],
    ['پہلی ادائیگی 40 فیصد 5 جنوری کو ہو۔', ['date' => '2027-01-10'], [['first' => '40%'], ['first' => '40%|2028-01-05']]], ['Pehli payment 40% 5 January ko ho.', [], [['first' => '40%'], ['first' => '40%|2028-01-05']]],
    'the year is said' => ['The first payment should be 40% on 5 January 2028.', ['date' => '2027-01-10'], [['first' => '40%|2028-01-05']]],
    'next year' => ['The first payment should be 40% on 5 January next year.', [], [['first' => '40%'], ['first' => '40%|2028-01-05']], '2027-01-20'],
    'the year in words' => ['Go live on 5 January twenty twenty-eight.', [], [['live' => '2027-01-05'], ['live' => '2028-01-05']], '2027-01-05', '2'],
    'this month or the next' => ['The first payment should be 40% on the 5th.', [], [['first' => '40%'], ['first' => '40%|2027-02-05']]],
    'today or in a week' => ['The first payment should be 40% on Tuesday.', [], [['first' => '40%'], ['first' => '40%|2027-01-12']]],
    'this Thursday or the next' => ['Go live next Thursday.', ['date' => '2027-01-20'], [['live' => '2027-01-07'], []], '2027-01-05', '2'],
    'today or in a month' => ['Go live on the 14th.', ['date' => '2027-01-20'], [[], ['live' => '2027-02-14']], '2027-01-14', '2'],
]);

it('reads each of the two alone, so nobody loses a day that has two words', function (string $one, string $other): void {
    foreach ([[$one, $other, ['2027-01-18', '2027-01-19']], [$other, $one, ['2027-01-19', '2027-01-18']]] as [$first, $second, $days]) {
        $said = voiceSaid(voiceHeard($first, [voicePoint('2', mb_trim($first, '.۔'))], $second));
        expect($said->list->changes)->toBe([])->and(array_column(array_values($said->asks[0]->choices), 'typed'))->toBe([['date' => $days[0]], ['date' => $days[1]]]);
    }
})->with([
    ['Go live on Monday the 18th.', 'Go live on Tuesday the 19th.'], ['Go live on Monday 18 January.', 'Go live on Tuesday 19 January.'], ['الإطلاق يوم الاثنين 18 يناير.', 'الإطلاق يوم الثلاثاء 19 يناير.'],
    ['لانچ پیر 18 جنوری کو ہو۔', 'لانچ منگل 19 جنوری کو ہو۔'], ['Launch Monday 18 January ko ho.', 'Launch Tuesday 19 January ko ho.'],
]);

it('gives no button when the two heard two things beside the words, and shows both', function (string $first, string $second, array $point, array $pieces): void {
    $said = voiceSaid(voiceHeard($first, [$point], $second));
    expect($said->list->changes)->toBe([])->and($said->asks)->toHaveCount(1)->and($said->asks[0]->choices)->toBe([]);

    $stays = voiceSaid(voiceHeard($first, [$point], $second), ['p0' => SaidChanges::STAYS]);
    foreach ($pieces as $piece) {
        expect(implode("\n", $said->left))->toContain($piece)->and(implode("\n", $stays->left))->toContain($piece);
    }
})->with([
    ['The first payment should be 40% on 15 January.', 'The first payment should be 40% on 18 January.', voicePoint('1', 'The first payment should be 40%'), ['15 January', '18 January']],
    ['The first payment should be 40%. I mean on 15 January.', 'The first payment should be 40%. I mean on 18 January.', voicePoint('1', 'The first payment should be 40%'), ['15 January', '18 January']],
    ['الدفعة الأولى تكون 40% يوم 15 يناير.', 'الدفعة الأولى تكون 40% يوم 18 يناير.', voicePoint('1', 'الدفعة الأولى تكون 40%'), ['15 يناير', '18 يناير']],
    ['The price should be 4,500. No wait, 4,800.', 'The price should be 4,500. No wait, 4,900.', voicePoint('0', 'The price should be 4,500'), ['4,800', '4,900']],
    ['Go live on 18 January. No wait, 20 January.', 'Go live on 18 January. No wait, 28 January.', voicePoint('2', 'Go live on 18 January'), ['20 January', '28 January']],
    ['Khalid sends the photos on 15 January.', 'Khalid sends the photos on 18 January.', voicePoint('', 'sends the photos', 'add', group: 'tasks', who: 'khalid'), ['15 January', '18 January']],
]);

it('shows the other words of the second one, also when the first has as many', function (string $first, string $second, string $piece): void {
    $message = voiceHeard($first, [voicePoint('0', mb_trim($first, '.۔'))], $second);
    $said = voiceSaid($message, ['p0' => ['money' => '4500']]);

    expect(voiceList($said->list))->toBe(['price' => '4500 SAR'])->and(implode("\n", $said->left))->toContain($piece);
})->with([
    ['So okay the price should be 4,500.', 'The price should be over 4,500.', 'over 4,500'], ['The price should be exactly 4,500.', 'The price should be at least 4,500.', 'at least 4,500'],
    ['طيب السعر يكون 4500 ريال.', 'السعر يكون فوق 4500 ريال.', 'فوق 4500'], ['اچھا قیمت 4500 ریال ہو۔', 'قیمت تقریباً 4500 ریال ہو۔', 'تقریباً 4500'],
]);

it('takes no day without the price it was for when the page has that price already', function (string $first, array $points, array $typed): void {
    $before = $typed === [] ? PageChanges::none(voicePage()) : PageChanges::none(voicePage())->with(['kind' => 'change', 'why' => 'want', 'line' => 'price', 'value' => $typed]);
    $said = voiceSaid(voiceHeard($first, $points), list: $before);

    expect($said->list->isSame($before))->toBeTrue()->and($said->asks)->toBe([])->and($said->left)->toBe([$first]);
})->with([
    ['I pay 5,000 if you go live on Monday the 18th.', [voicePoint('2', 'you go live on Monday the 18th'), voicePoint('0', 'I pay 5,000', needs: [0])], []],
    ['I pay 5,000 if you go live on Monday the 18th.', [voicePoint('2', 'you go live on Monday the 18th'), voicePoint('0', 'I pay 5,000', needs: [0])], ['money' => 450000, 'unit' => 'SAR']],
    ['The first payment is 50% on 5 January 2027 if you go live on Monday the 18th.', [voicePoint('2', 'you go live on Monday the 18th'), voicePoint('1', 'The first payment is 50% on 5 January 2027', needs: [0])], []],
]);

it('shows every fact that only the second one heard, and the second half of a sentence', function (string $first, string $second, array $point, string $piece): void {
    $said = voiceSaid(voiceHeard($first, [$point], $second));
    $picked = voiceSaid(voiceHeard($first, [$point], $second), ['p0' => array_first($said->asks[0]->choices)['typed']]);

    expect($picked->list->changes)->toHaveCount(1)->and(implode("\n", $picked->left))->toContain($piece);
})->with([
    ['The price should be 4,500. Go live is fine.', 'The price should be 4,500. Go live is fine on Monday the 18th.', voicePoint('0', 'The price should be 4,500'), 'Monday the 18th'],
    ['Khalid confirms the VAT by phone.', 'Khalid confirms the VAT by phone on Monday the 18th.', voicePoint('4', 'confirms the VAT by phone'), 'Monday the 18th'],
    ['Khalid sends the photos.', 'Khalid sends the photos on Monday the 18th.', voicePoint('', 'sends the photos', 'add', group: 'tasks', who: 'khalid'), 'Monday the 18th'],
    ['The price should be 4,500 okay.', 'The price should be at least 4,500 okay.', voicePoint('0', 'The price should be 4,500'), 'at least'],
]);

it('shows the second words for a line that stand in the same sentence', function (): void {
    $two = voicePressed(voiceHeard('Khalid confirms the VAT by phone and sends the VAT number too.', [voicePoint('4', 'confirms the VAT by phone'), voicePoint('4', 'sends the VAT number too')]));

    expect(voiceList($two->list))->toBe(['vat' => 'confirms the VAT by phone'])->and($two->left)->toBe(['sends the VAT number too']);
});

it('keeps a change beside a question about the same line, and the question too', function (string $first, string $change, string $question): void {
    $said = voicePressed(voiceHeard($first, [voicePoint('0', $change), voicePoint('0', mb_trim($question, '?؟'))]));

    expect(voiceList($said->list))->toBe(['price' => '4500 SAR'])->and($said->left)->toBe([$question]);
})->with([
    ['The price should be 4,500. Can I pay the price in two parts?', 'The price should be 4,500', 'Can I pay the price in two parts?'], ['السعر يكون 4500 ريال. ممكن أدفع السعر على دفعتين؟', 'السعر يكون 4500 ريال', 'ممكن أدفع السعر على دفعتين؟'],
]);

it('keeps what the page says on a button when he had typed something else', function (string $line, string $first, array $typed, array $lists): void {
    $id = pageBody()['points'][(int) $line]['id'];
    $before = PageChanges::none(voicePage())->with(['kind' => 'change', 'why' => 'want', 'line' => $id, 'value' => $typed]);
    $message = voiceHeard($first, [voicePoint($line, mb_trim($first, '.۔'))]);
    $said = voiceSaid($message, list: $before);
    expect($said->list->isSame($before))->toBeTrue()->and($said->asks)->toHaveCount(1);

    $offered = array_map(static fn (array $choice): array => voiceList(voiceSaid($message, ['p0' => $choice['typed']], $before)->list), array_values($said->asks[0]->choices));
    expect($offered)->toBe($lists);
})->with([
    ['0', 'The price should be 5,000, not 4,500.', ['money' => 450000, 'unit' => 'SAR'], [[], ['price' => '4500 SAR']]],
    ['0', 'Change the price from 4,500 to 5,000.', ['money' => 450000, 'unit' => 'SAR'], [['price' => '4500 SAR'], []]],
    ['0', 'السعر 5000 ريال مو 4500 ريال.', ['money' => 450000, 'unit' => 'SAR'], [[], ['price' => '4500 SAR']]],
    ['0', 'قیمت 5000 ریال ہو، 4500 نہیں۔', ['money' => 450000, 'unit' => 'SAR'], [[], ['price' => '4500 SAR']]],
    ['0', 'Price 5,000 riyal ho, 4,500 nahi.', ['money' => 450000, 'unit' => 'SAR'], [[], ['price' => '4500 SAR']]],
    ['1', 'The first payment should be 50%, not 40.', ['percent' => 40], [[], ['first' => '40%']]],
]);

it('gives no button when the two heard three values, also when one of them stands on the page', function (string $line, string $first, string $second): void {
    $message = voiceHeard($first, [voicePoint($line, mb_trim($first, '.۔'))], $second);
    $said = voiceSaid($message);

    expect($said->list->changes)->toBe([])->and($said->asks)->toHaveCount(1)->and($said->asks[0]->choices)->toBe([])->and($said->asks[0]->said)->toBe($first);
    expect($said->left)->toContain($second)->and(voiceSaid($message, ['p0' => SaidChanges::STAYS])->left)->toContain($second);
})->with([
    ['0', 'The price should be 4,500, no wait, 4,800.', 'The price should be 4,500, no wait, 5,000.'], ['1', 'The first payment should be 40%, no wait, 30%.', 'The first payment should be 40%, no wait, 50%.'],
    ['0', 'السعر 4500 ريال، لا، 4800 ريال.', 'السعر 4500 ريال، لا، 5000 ريال.'], ['0', 'قیمت 4500 ریال، نہیں، 4800 ریال ہو۔', 'قیمت 4500 ریال، نہیں، 5000 ریال ہو۔'],
    ['0', 'Price 4,500 riyal, nahi, 4,800 riyal ho.', 'Price 4,500 riyal, nahi, 5,000 riyal ho.'],
]);

it('never puts a value of the one beside a value of the other, and shows what no button has before and after the tap', function (string $line, string $first, string $second, string $words, array $lists): void {
    $message = voiceHeard($first, [voicePoint($line, $words)], $second);
    $said = voiceSaid($message);
    expect($said->list->changes)->toBe([])->and($said->asks)->toHaveCount(1)->and($said->left)->toContain($second);

    $after = array_map(static fn (array $choice): SaidChanges => voiceSaid($message, ['p0' => $choice['typed']]), array_values($said->asks[0]->choices));
    expect(array_map(static fn (SaidChanges $one): array => voiceList($one->list), $after))->toBe($lists);
    foreach ([...$after, voiceSaid($message, ['p0' => SaidChanges::STAYS])] as $one) {
        expect($one->left)->toContain($second);
    }
})->with([
    ['1', 'The first payment should be 40% on Friday.', 'The first payment should be 30% in February.', 'The first payment should be 40% on Friday', [['first' => '40%|2027-01-08']]],
    ['1', 'الدفعة الأولى تكون 40% يوم 18 يناير.', 'الدفعة الأولى تكون 30% في فبراير.', 'الدفعة الأولى تكون 40% يوم 18 يناير', [['first' => '40%|2027-01-18']]],
    ['1', 'پہلی ادائیگی 40 فیصد 18 جنوری کو ہو۔', 'پہلی ادائیگی 30 فیصد فروری میں ہو۔', 'پہلی ادائیگی 40 فیصد 18 جنوری کو ہو', [['first' => '40%|2027-01-18']]],
    ['1', 'Pehli payment 40% 18 January ko ho.', 'Pehli payment 30% February mein ho.', 'Pehli payment 40% 18 January ko ho', [['first' => '40%|2027-01-18']]],
    'a day that can be two' => ['2', 'Go live on Tuesday.', 'Go live in February.', 'Go live on Tuesday', [['live' => '2027-01-05'], ['live' => '2027-01-12']]],
    'the day stands beside the words' => ['1', 'The first payment should be 40% Monday 18 January.', 'The first payment should be 14% 18 January.', 'The first payment should be 40%', []],
    'only the second has a day' => ['1', 'The first payment should be 40%.', 'The first payment should be 30% on 18 January.', 'The first payment should be 40%', [['first' => '40%']]],
]);

it('offers both whole readings and no other pair', function (): void {
    $message = voiceHeard('The first payment should be 40% on 15 January.', [voicePoint('1', 'The first payment should be 40% on 15 January')], 'The first payment should be 14% on 18 January.');

    expect(array_column(array_values(voiceSaid($message)->asks[0]->choices), 'typed'))->toBe([['percent' => '40', 'date' => '2027-01-15'], ['percent' => '14', 'date' => '2027-01-18']]);
});

it('offers a day of the page that stands beside the words when he had typed another one', function (string $first, string $words, string $day): void {
    $before = PageChanges::none(voicePage())->with(['kind' => 'change', 'why' => 'want', 'line' => 'first', 'value' => ['date' => '2027-01-10']]);
    $of = static fn (array $answers): SaidChanges => SaidChanges::of($before, Heard::of($first, $first, [voicePoint('1', $words)]), $answers, 'james', 'en', '2027-01-04');
    $offered = array_map(static fn (array $choice): array => voiceList($of(['p0' => $choice['typed']])->list), array_values($of([])->asks[0]->choices));

    expect($offered)->toBe([['first' => '40%|2027-01-10'], ['first' => $day]]);
})->with([
    ['The first payment should be 40% on 5 January.', 'The first payment should be 40%', '40%'], ['الدفعة الأولى تكون 40% يوم 5 يناير.', 'الدفعة الأولى تكون 40%', '40%'],
    ['پہلی ادائیگی 40 فیصد 5 جنوری کو ہو۔', 'پہلی ادائیگی 40 فیصد', '40%'], ['Pehli payment 40% 5 January ko ho.', 'Pehli payment 40%', '40%'],
    'the day of another line' => ['The first payment should be 40% on 14 January.', 'The first payment should be 40%', '40%|2027-01-14'],
]);

it('takes no day without what it was for when he speaks on the day that the page has', function (string $first, array $points): void {
    $of = static fn (string $today): SaidChanges => SaidChanges::of(PageChanges::none(voicePage()), Heard::of($first, $first, $points), [], 'james', 'en', $today);

    foreach (['2027-01-04', '2027-01-05'] as $today) {
        expect($of($today)->list->changes)->toBe([])->and($of($today)->asks)->toBe([])->and($of($today)->left)->toBe([$first]);
    }
})->with([
    ['The first payment is 50% on 5 January if you go live on Monday the 18th.', [voicePoint('2', 'you go live on Monday the 18th'), voicePoint('1', 'The first payment is 50% on 5 January', needs: [0])]],
    ['أدفع يوم 5 يناير إذا الإطلاق يوم الاثنين 18 يناير.', [voicePoint('2', 'الإطلاق يوم الاثنين 18 يناير'), voicePoint('1', 'أدفع يوم 5 يناير', needs: [0])]],
]);

it('shows what the second one heard when a button has only a part of it, before and after the tap', function (string $first, string $second, array $points, int $buttons): void {
    $message = voiceHeard($first, $points, $second);
    $said = voiceSaid($message);
    $sentence = (string) array_last(array_filter(array_map(mb_trim(...), preg_split('/(?<=[.۔])\s/u', $second) ?: []), static fn (string $one): bool => ! str_contains($first, $one)));
    expect($said->list->changes)->toBe([])->and($said->asks)->toHaveCount(1)->and($said->asks[0]->choices)->toHaveCount($buttons)->and($said->left)->toContain($sentence);

    foreach ([...array_column($said->asks[0]->choices, 'typed'), SaidChanges::STAYS] as $answer) {
        expect(voiceSaid($message, ['p0' => $answer])->left)->toContain($sentence);
    }
})->with([
    'a day that nobody can read' => ['The first payment should be 40% on Friday the 18th.', 'The first payment should be 14% on Friday.', [voicePoint('1', 'The first payment should be 40%')], 1],
    'in Arabic' => ['الدفعة الأولى تكون 40% يوم الجمعة 18 يناير.', 'الدفعة الأولى تكون 14% يوم الجمعة.', [voicePoint('1', 'الدفعة الأولى تكون 40%')], 1],
    'in Urdu' => ['پہلی ادائیگی 40 فیصد جمعہ 18 جنوری کو ہو۔', 'پہلی ادائیگی 14 فیصد جمعہ کو ہو۔', [voicePoint('1', 'پہلی ادائیگی 40 فیصد')], 1],
    'in Latin letters' => ['Pehli payment 40% jumma 18 January ko ho.', 'Pehli payment 14% jumma ko ho.', [voicePoint('1', 'Pehli payment 40%')], 1],
    'a new price' => ['Hosting costs 300 riyals on Friday the 18th.', 'Hosting costs 3,000 riyals on Friday.', [voicePoint('', 'costs 300 riyals', 'add', group: 'price_dates', about: 'Hosting')], 1],
    'an hour' => ['Khalid calls at 5.', 'Khalid calls at 9.', [voicePoint('', 'calls', 'add', group: 'tasks', who: 'khalid')], 1],
    'a second sentence' => ['Go live on 18 January. No, go live in February.', 'Go live on 18 January. No, go live in March.', [voicePoint('2', 'Go live on 18 January'), voicePoint('2', 'go live in February')], 1],
    'a second sentence that nobody points at' => ['Go live on 18 January. No, on February.', 'Go live on 18 January. No, on March.', [voicePoint('2', 'Go live on 18 January')], 1],
    'a second sentence in Arabic' => ['الإطلاق يوم 18 يناير. لا، الإطلاق في فبراير.', 'الإطلاق يوم 18 يناير. لا، الإطلاق في مارس.', [voicePoint('2', 'الإطلاق يوم 18 يناير'), voicePoint('2', 'الإطلاق في فبراير')], 1],
]);

it('puts on the button of each what that one heard: its words, its amount and its day', function (string $first, string $second, array $point, array $buttons): void {
    $said = voiceSaid(voiceHeard($first, [$point], $second));
    expect($said->list->changes)->toBe([])->and($said->left)->toBe([]);

    expect(array_map(static fn (array $choice): array => array_values(array_intersect_key($choice['typed'], ['text' => 0, 'money' => 0, 'date' => 0])), array_values($said->asks[0]->choices)))->toBe($buttons);
    foreach (array_column($said->asks[0]->choices, 'typed') as $typed) {
        expect(voiceSaid(voiceHeard($first, [$point], $second), ['p0' => $typed])->left)->toBe([]);
    }
})->with([
    ['Khalid sends 15 designs.', 'Khalid sends 50 designs.', voicePoint('', 'sends 15 designs', 'add', group: 'tasks', who: 'khalid'), [['sends 15 designs'], ['sends 50 designs']]],
    ['خالد يرسل 3 تصاميم يوم 18 يناير.', 'خالد يرسل 8 تصاميم يوم 19 يناير.', voicePoint('', 'يوم 18 يناير', 'add', group: 'tasks', who: 'khalid', about: 'يرسل 3 تصاميم'), [['يرسل 3 تصاميم', '2027-01-18'], ['يرسل 8 تصاميم', '2027-01-19']]],
    ['Hosting for 3 sites costs 300 riyals.', 'Hosting for 8 sites costs 3,000 riyals.', voicePoint('', 'costs 300 riyals', 'add', group: 'price_dates', about: 'Hosting for 3 sites'), [['Hosting for 3 sites', '300'], ['Hosting for 8 sites', '3000']]],
    ['Hosting costs 300 riyals.', 'Posting costs 3,000 riyals.', voicePoint('', 'costs 300 riyals', 'add', group: 'price_dates', about: 'Hosting'), [['Hosting', '300'], ['Posting', '3000']]],
]);

it('shows an hour that a new line has no place for', function (): void {
    $message = voiceHeard('Khalid calls on 18 January at five.', [voicePoint('', 'calls on 18 January at five', 'add', group: 'tasks', who: 'khalid', about: 'calls')]);
    expect(voiceSaid($message)->asks[0]->choices)->not->toBe([]);
    foreach (array_column(voiceSaid($message)->asks[0]->choices, 'typed') as $typed) {
        expect(implode(' ', voiceSaid($message, ['p0' => $typed])->left))->toContain('at five');
    }
});

it('shows what the second one heard of a change that nobody asks about any more', function (string $first, string $second, array $points, string $shown): void {
    $message = voiceHeard($first, $points, $second);
    expect(implode(' ', voiceSaid($message, ['p0' => SaidChanges::STAYS])->left))->toContain($shown);
})->with([
    'a price that hung on the day' => ['If you go live on 18 January, I pay 4,500.', 'If you go live on 18 January, I pay 4,800.', [voicePoint('2', 'go live on 18 January'), voicePoint('0', 'I pay 4,500', needs: [0])], '4,800'],
    'a share that hung on the day' => ['If you go live on 18 January, the first payment is 40%.', 'If you go live on 18 January, the first payment is 14%.', [voicePoint('2', 'go live on 18 January'), voicePoint('1', 'the first payment is 40%', needs: [0])], '14%'],
    'in Arabic' => ['إذا كان الإطلاق يوم 18 يناير، أدفع 4500.', 'إذا كان الإطلاق يوم 18 يناير، أدفع 4800.', [voicePoint('2', 'الإطلاق يوم 18 يناير'), voicePoint('0', 'أدفع 4500', needs: [0])], '4800'],
    'in Urdu' => ['اگر لانچ 18 جنوری کو ہو تو میں 4500 دوں گا۔', 'اگر لانچ 18 جنوری کو ہو تو میں 4800 دوں گا۔', [voicePoint('2', 'لانچ 18 جنوری کو'), voicePoint('0', 'میں 4500 دوں گا', needs: [0])], '4800'],
    'in Latin letters' => ['Agar launch 18 January ko ho to main 4,500 dunga.', 'Agar launch 18 January ko ho to main 4,800 dunga.', [voicePoint('2', 'launch 18 January ko'), voicePoint('0', 'main 4,500 dunga', needs: [0])], '4,800'],
    'a thing that he only agrees to' => ['The price should be 4,500 and I agree Khalid sends 3 designs.', 'The price should be 4,500 and I agree Khalid sends 8 designs.', [voicePoint('0', 'The price should be 4,500'), voicePoint('', 'sends 3 designs', 'add', group: 'tasks', who: 'khalid')], '8 designs'],
]);

it('shows a month that only the second one heard, also one that can be another word', function (string $first, string $second, string $words, string $shown): void {
    $message = voiceHeard($first, [voicePoint('2', $words)], $second);
    $said = voiceSaid($message);
    expect($said->asks)->toHaveCount(1);
    foreach ([[], ['p0' => SaidChanges::STAYS], ...array_map(static fn (array $typed): array => ['p0' => $typed], array_column($said->asks[0]->choices, 'typed'))] as $answers) {
        expect(voiceSaid($message, $answers)->left)->toContain($shown);
    }
})->with([
    'no month in the first' => ['Launch 18 January ko ho. Photos jaldi aayengi.', 'Launch 18 January ko ho. Photos March mein aayengi.', 'Launch 18 January ko ho', 'Photos March mein aayengi.'],
    'another month, and another day before it' => ['Launch 20 January ko ho. Photos February mein aayengi.', 'Launch Monday 18 ko ho. Photos March mein aayengi.', 'Launch 20 January ko ho', 'Photos March mein aayengi.'],
    'in English' => ['Go live on 14 January. No, on February.', 'Go live on Monday the 18th. No, on March.', 'Go live on 14 January', 'No, on March.'],
]);

it('puts no day on a button when he goes on to a weekday with its date: that is one day, and not two', function (string $first, string $words, array $buttons): void {
    $message = voiceHeard($first, [voicePoint('2', $words)]);
    $said = voiceSaid($message);
    expect(array_column(array_column($said->asks[0]->choices, 'typed'), 'date'))->toBe($buttons)->and($said->asks[0]->said)->toBe($first);
    foreach ([SaidChanges::STAYS, ['date' => '2027-01-20']] as $answer) {
        expect($buttons !== [] || in_array($first, voiceSaid($message, ['p0' => $answer])->left, true))->toBeTrue();
    }
})->with([
    'a day that does not exist' => ['Go live on 20 January, no wait, Friday the 18th.', 'Go live on 20 January', []],
    'the same date with another weekday' => ['Go live on 18 January, no wait, Friday the 18th.', 'Go live on 18 January', []],
    'in Arabic' => ['الإطلاق يوم 18 يناير، لا، يوم الجمعة 18 يناير.', 'الإطلاق يوم 18 يناير', []],
    'in Urdu' => ['لانچ 18 جنوری کو ہو، نہیں، جمعہ 18 جنوری کو۔', 'لانچ 18 جنوری کو', []],
    'in Latin letters' => ['Launch 18 January ko ho, nahi, jumma 18 January ko.', 'Launch 18 January ko', []],
    'the same day again' => ['Go live on 18 January, so on Monday the 18th.', 'Go live on 18 January', ['2027-01-18']],
]);

it('asks without a button when a weekday with its date behind it is another day, and never puts the day of the page there', function (string $first, array $point, ?string $second = null): void {
    foreach ([PageChanges::none(voicePage()), PageChanges::none(voicePage())->with(['kind' => 'change', 'why' => 'want', 'line' => 'first', 'value' => ['percent' => 30, 'date' => '2027-01-10']])] as $had) {
        $message = voiceHeard($first, [$point], $second);
        $said = voiceSaid($message, [], $had);
        expect($said->list->isSame($had))->toBeTrue()->and($said->asks)->toHaveCount(1)->and($said->asks[0]->choices)->toBe([])
            ->and($said->asks[0]->said)->toContain($point['words'], '18');
    }
})->with([
    'a share' => ['The first payment should be 40% on 18 January. I am away on Wednesday the 20th.', voicePoint('1', 'The first payment should be 40% on 18 January')],
    'the share that is there already' => ['The first payment should be 50% on 18 January. I am away on Wednesday the 20th.', voicePoint('1', 'The first payment should be 50% on 18 January')],
    'in one sentence' => ['The first payment should be 40% on Monday the 18th, because I am away on Friday the 22nd.', voicePoint('1', 'The first payment should be 40% on Monday the 18th')],
    'a day that does not exist' => ['The first payment should be 50% on 18 January, no, Friday the 20th.', voicePoint('1', 'The first payment should be 50% on 18 January')],
    'only the second one heard the weekday' => ['The first payment should be 40% on 18 January. I am away on the 20th.', voicePoint('1', 'The first payment should be 40% on 18 January'), 'The first payment should be 40% on 18 January. I am away on Wednesday the 20th.'],
    'in Arabic' => ['الدفعة الأولى 40% يوم 18 يناير. أنا مسافر يوم الأربعاء 20 يناير.', voicePoint('1', 'الدفعة الأولى 40% يوم 18 يناير')],
    'in Urdu' => ['پہلی ادائیگی 50 فیصد 18 جنوری کو ہو۔ میں بدھ 20 جنوری کو باہر ہوں۔', voicePoint('1', 'پہلی ادائیگی 50 فیصد 18 جنوری کو ہو')],
    'in Latin letters' => ['Pehli payment 50% 18 January ko ho. Main budh 20 January ko bahar hoon.', voicePoint('1', 'Pehli payment 50% 18 January ko ho')],
    'a new price' => ['Hosting costs 300 riyals on 18 January. I am away on Wednesday the 20th.', voicePoint('', 'costs 300 riyals on 18 January', 'add', group: 'price_dates', about: 'Hosting')],
    'a new task' => ['Khalid sends the photos on 18 January. I am away on Wednesday the 20th.', voicePoint('', 'sends the photos on 18 January', 'add', group: 'tasks', who: 'khalid', about: 'sends the photos')],
]);

it('puts the day of the page on no button when he said a date with it that does not exist', function (string $first, array $point, ?string $second = null): void {
    $typed = PageChanges::none(voicePage())->with(['kind' => 'change', 'why' => 'want', 'line' => 'first', 'value' => ['percent' => 30, 'date' => '2027-01-10']]);
    foreach ([PageChanges::none(voicePage()), $typed] as $had) {
        $said = voiceSaid(voiceHeard($first, [$point], $second), [], $had);
        expect($said->list->isSame($had))->toBeTrue()->and($said->asks)->toHaveCount(1)->and($said->asks[0]->choices)->toBe([])->and($said->asks[0]->said)->toBe($first);
    }
})->with([
    'a weekday that nobody can count' => ['The first payment should be 40% on the last Friday of January.', voicePoint('1', 'The first payment should be 40% on the last Friday of January')],
    'two weekdays' => ['The first payment should be 40% on Friday or Monday.', voicePoint('1', 'The first payment should be 40% on Friday or Monday')],
    'two weekdays, and the share is there already' => ['The first payment should be 50% on Friday or Monday.', voicePoint('1', 'The first payment should be 50% on Friday or Monday')],
    'two weekdays in Arabic' => ['الدفعة الأولى 40% يوم الجمعة أو الاثنين.', voicePoint('1', 'الدفعة الأولى 40% يوم الجمعة أو الاثنين')],
    'two weekdays in Urdu' => ['پہلی ادائیگی 40 فیصد جمعہ یا پیر کو ہو۔', voicePoint('1', 'پہلی ادائیگی 40 فیصد جمعہ یا پیر کو ہو')],
    'two weekdays in Latin letters' => ['Pehli payment 40% jumma ya peer ko ho.', voicePoint('1', 'Pehli payment 40% jumma ya peer ko ho')],
    'the second one heard a good day' => ['The first payment should be 50% on Friday the 18th.', voicePoint('1', 'The first payment should be 50% on Friday the 18th'), 'The first payment should be 50% on 18 January.'],
    'a share' => ['The first payment should be 40% on Friday the 18th.', voicePoint('1', 'The first payment should be 40% on Friday the 18th')],
    'the share that is there already' => ['The first payment should be 50% on Friday the 18th.', voicePoint('1', 'The first payment should be 50% on Friday the 18th')],
    'in Arabic' => ['الدفعة الأولى 40% يوم الجمعة 18 يناير.', voicePoint('1', 'الدفعة الأولى 40% يوم الجمعة 18 يناير')],
    'in Urdu' => ['پہلی ادائیگی 40 فیصد جمعہ 18 جنوری کو ہو۔', voicePoint('1', 'پہلی ادائیگی 40 فیصد جمعہ 18 جنوری کو ہو')],
    'in Latin letters' => ['Pehli payment 40% jumma 18 January ko ho.', voicePoint('1', 'Pehli payment 40% jumma 18 January ko ho')],
]);
