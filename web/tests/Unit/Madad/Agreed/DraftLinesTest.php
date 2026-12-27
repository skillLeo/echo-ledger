<?php

declare(strict_types=1);

use App\Services\Madad\Agreed\Body;
use App\Services\Madad\Agreed\Draft\OftenForgotten;
use App\Services\Madad\Agreed\Draft\PageLines;
use App\Services\Madad\Agreed\Draft\Point;
use App\Services\Madad\Agreed\Draft\Points;
use App\Services\Madad\Agreed\Draft\Problem;
use App\Services\Madad\Facts\Lines;

require_once __DIR__.'/Support/short_calls.php';

/*
 * The words of a line come from a model, so here are models that lie: a price in the words, a lost "not", another day, a name, a
 * sentence too many. None of that gets onto a page. Plain PHP: no database, no clock, no network.
 */

/**
 * One point of a call of two lines, as somebody wrote it.
 *
 * @param  array<string, mixed>  $of  what is not as usual: kind, quote, side, value, group, who, note, topic, yes
 * @param  array<string, array{label: string, text: string}>  $words  by language
 * @return array{lines: list<array<string, mixed>>, left_out: list<array<string, mixed>>}
 */
function draftLine(array $of, array $words): array
{
    $of += ['kind' => 'price', 'group' => 'price_dates', 'quote' => 'The website is 5,000 riyals', 'lang' => 'en', 'who' => null, 'value' => ['money' => 500000, 'unit' => 'SAR'], 'note' => [], 'topic' => [], 'asks' => [], 'options' => []];
    $lines = Lines::ofCall([['start_ms' => 0, 'end_ms' => 4000, 'speaker' => 'Me', 'language' => $of['lang'], 'words' => [], 'text' => $of['quote'].'.'], ['start_ms' => 5000, 'end_ms' => 7000, 'speaker' => 'Client', 'language' => 'en', 'words' => [], 'text' => 'Okay, agreed.']], null);
    $point = new Point('p1', $of['group'], $of['kind'], $of['who'], $of['topic'], null, $of['value'], [['L1', $of['quote']], ['L2', 'Okay, agreed.']], [$of['quote'], $of['lang']], 0, 4000, [0, 0], $of['group'] !== 'tasks', $of['note'], $of['asks'], $of['options']);
    $points = new ReflectionClass(Points::class)->newInstanceWithoutConstructor();
    $points->points = [$point];

    return PageLines::written($points, Points::call($lines, ['day' => '2027-01-05', 'countries' => ['SA'], 'private' => [], 'topics' => []]), ['p1' => $words], array_keys($words));
}

/** @return array{label: string, text: string} */
function line(string $label, string $text = ''): array
{
    return ['label' => $label, 'text' => $text];
}

const APP_NOT_IN_IT = ['kind' => 'scope', 'group' => 'not_included', 'quote' => 'The mobile app is not in this price', 'value' => []];
const SEND_ON_THURSDAY = ['kind' => 'promise', 'group' => 'tasks', 'who' => 'me', 'quote' => 'I will send the first pages on Thursday', 'value' => ['date' => '2027-01-07']];

it('takes a line that says what was said', function (array $of, array $words) {
    $draft = draftLine($of, $words);

    expect($draft['left_out'])->toBe([])->and($draft['lines'])->toHaveCount(1)
        ->and($draft['lines'][0]['label'])->toBe(array_map(fn (array $one): string => $one['label'], $words))
        ->and(Body::checked(PageLines::body($draft['lines'], ['p1']))['points'])->toHaveCount(1);
})->with([
    'a price' => [[], ['en' => line('Website', 'With all pages'), 'ar' => line('الموقع', 'مع كل الصفحات')]],
    'a price and a number that was said' => [['quote' => 'The website with 8 pages is 5,000 riyals'], ['en' => line('Website', '8 pages'), 'ar' => line('الموقع', '8 صفحات')]],
    'a price for each month' => [['quote' => 'Hosting is 5,000 riyals a month', 'note' => ['en' => 'each month', 'ar' => 'كل شهر', 'ur' => 'ہر ماہ']], ['en' => line('Hosting'), 'ar' => line('الاستضافة')]],
    'not in the price' => [APP_NOT_IN_IT, ['en' => line('Mobile app', 'Not in this price'), 'ur' => line('موبائل ایپ', 'اس قیمت میں شامل نہیں')]],
    'a promise with its day' => [SEND_ON_THURSDAY, ['en' => line('First pages', 'Send the first pages'), 'ar' => line('الصفحات الأولى', 'إرسال الصفحات الأولى')]],
    'one language' => [[], ['ur' => line('ویب سائٹ')]],
]);

it('leaves out a line that says more, less or something else', function (array $of, array $words, Problem $why) {
    $draft = draftLine($of, $words);

    expect($draft['lines'])->toBe([])->and(array_column($draft['left_out'], 'why'))->toBe([$why->value])
        ->and($draft['left_out'][0]['words'])->toBe($of['quote'] ?? 'The website is 5,000 riyals');
})->with([
    'another price in the words' => [[], ['en' => line('Website', '4,000 riyals'), 'ar' => line('الموقع', '4,000 ريال')], Problem::NoNumber],
    'an "if" nobody said' => [SEND_ON_THURSDAY, ['en' => line('First pages', 'Send them if you pay')], Problem::NewIf],
    'another day' => [SEND_ON_THURSDAY, ['en' => line('First pages', 'Send them on Friday')], Problem::NoDay],
    'a word a page never says' => [[], ['en' => line('Website', 'This is legally binding')], Problem::Forbidden],
    'a name nobody said' => [SEND_ON_THURSDAY, ['en' => line('First pages', 'Send them to Marlow')], Problem::OtherMeaning],
    'a weekday that is still a question' => [['value' => [], 'asks' => [Problem::TwoDays], 'options' => [['date' => '2027-01-07']]] + SEND_ON_THURSDAY, ['en' => line('First pages', 'Sent on Thursday')], Problem::NotWritten],
    'a tomorrow that is still a question' => [['value' => [], 'asks' => [Problem::TwoDays], 'options' => [['date' => '2027-01-06']], 'quote' => 'I will send the first pages tomorrow'] + SEND_ON_THURSDAY, ['en' => line('First pages', 'Sent tomorrow')], Problem::NotWritten],
    'a weekday beside a place' => [['kind' => 'place', 'group' => 'terms', 'value' => [], 'quote' => 'We meet in the office on Thursday'], ['en' => line('Meeting', 'In the office on Thursday')], Problem::NotWritten],
    'a weekday beside a place, in Arabic' => [['kind' => 'place', 'group' => 'terms', 'value' => [], 'quote' => 'نلتقي في المكتب يوم الخميس', 'lang' => 'ar'], ['ar' => line('الاجتماع', 'في المكتب يوم الخميس')], Problem::NotWritten],
    'a weekday beside a place, in Urdu' => [['kind' => 'place', 'group' => 'terms', 'value' => [], 'quote' => 'ہم جمعرات کو دفتر میں ملیں گے', 'lang' => 'ur'], ['ur' => line('ملاقات', 'جمعرات کو دفتر میں')], Problem::NotWritten],
    'a weekday that lost its "before"' => [['kind' => 'date', 'value' => [], 'quote' => 'We start before Thursday'], ['en' => line('Start', 'On Thursday')], Problem::NotWritten],
    'a weekday beside a price' => [['quote' => 'The website is 5,000 riyals on Thursday'], ['en' => line('Website', 'Paid on Thursday')], Problem::NotWritten],
    'a whole speech' => [[], ['en' => line('Website', str_repeat('very nice pages and ', 8))], Problem::NotWritten],
]);

it('asks about a line whose words are in doubt, never with the words that are wrong, and lets it out only after the tap', function (array $of, array $words, array $seen) {
    $draft = draftLine($of, $words);
    [$label, $text, $asks] = $seen;

    expect($draft['left_out'])->toBe([])->and($draft['lines'])->toHaveCount(1);
    $line = $draft['lines'][0];
    expect([$line['label'], $line['text'], $line['asks']])->toBe([$label, $text, array_column($asks, 'value')])
        ->and($line['value'])->toBe($of['value'] ?? ['money' => 500000, 'unit' => 'SAR'])->and($line['group'])->toBe($of['group'] ?? 'price_dates')
        ->and(PageLines::body([$line], ['p1'])['points'])->toBe([])
        ->and(Body::checked(PageLines::body([['asks' => []] + $line], ['p1']))['points'])->toHaveCount(1);
})->with([
    'another price in one language' => [[], ['en' => line('Website', 'All pages'), 'ar' => line('الموقع', '4,000 ريال')], [['en' => 'Website'], ['en' => 'All pages'], [Problem::Fits]]],
    'the price itself, in the words' => [[], ['en' => line('Website', '5,000 riyals')], [['en' => 'Website'], ['en' => ''], [Problem::MoreSaid]]],
    'the price in words' => [[], ['en' => line('Website', 'Five thousand riyals')], [['en' => 'Website'], ['en' => ''], [Problem::MoreSaid]]],
    'the price taken back' => [[], ['en' => line('Website', 'Price is not agreed')], [['en' => 'Website'], ['en' => ''], [Problem::MoreSaid]]],
    'a "not" is lost' => [APP_NOT_IN_IT, ['en' => line('Mobile app', 'In this price')], [['en' => 'Mobile app'], ['en' => ''], [Problem::MoreSaid]]],
    'a "not" is lost in one language' => [APP_NOT_IN_IT, ['en' => line('Mobile app', 'Not in this price'), 'ur' => line('موبائل ایپ', 'اس قیمت میں شامل ہے')], [['en' => 'Mobile app', 'ur' => 'موبائل ایپ'], ['en' => '', 'ur' => ''], [Problem::MoreSaid]]],
    'the languages say two things' => [['quote' => 'The website with 8 pages and 2 forms is 5,000 riyals'], ['en' => line('Website', '8 pages'), 'ar' => line('الموقع', '2 نموذج')], [['en' => 'Website', 'ar' => 'الموقع'], ['en' => '', 'ar' => ''], [Problem::MoreSaid]]],
    'a month' => [['kind' => 'condition', 'group' => 'terms', 'value' => [], 'quote' => 'The offer is valid until March'], ['en' => line('Offer', 'Valid until March')], [['en' => 'Offer'], ['en' => 'Valid until March'], [Problem::Fits]]],
    'one language is missing' => [[], ['en' => line('Website'), 'ar' => line('')], [['en' => 'Website'], ['en' => ''], [Problem::Fits]]],
    '"maybe" is lost' => [['kind' => 'promise', 'group' => 'tasks', 'who' => 'me', 'quote' => 'Maybe I can bring the photos', 'value' => [], 'asks' => [Problem::Maybe]], ['en' => line('Photos', 'Bring the photos')], [['en' => 'Photos'], ['en' => 'Bring the photos'], [Problem::Maybe]]],
]);

it('writes the thing beside its price by itself when the written line is no good', function () {
    $draft = draftLine(['topic' => ['en' => 'website', 'ar' => 'الموقع']], ['en' => line('Website', '4,000 riyals'), 'ar' => line('الموقع', '')]);

    expect($draft['left_out'])->toBe([])
        ->and($draft['lines'][0]['label'])->toBe(['en' => 'Website', 'ar' => 'الموقع'])
        ->and($draft['lines'][0]['text'])->toBe(['en' => '', 'ar' => ''])
        ->and($draft['lines'][0]['value'])->toBe(['money' => 500000, 'unit' => 'SAR']);
});

it('sends the writer the points and nothing else of the call', function () {
    foreach (shortCalls() as [$call]) {
        $points = shortCallPoints($call, lies: true);
        $sent = PageLines::sent($points->points, Points::call(shortLines($call), shortCallAbout($call)));
        $quotes = array_merge(...array_map(static fn (Point $point): array => array_column($point->proof, 1), $points->points) ?: [[]]);

        expect(array_merge(...array_map(static fn (array $one): array => array_column($one['quotes'], 'words'), $sent) ?: [[]]))->toBe($quotes);
        foreach ($sent as $one) {
            expect(array_keys($one))->toBe(['id', 'group', 'who', 'about', 'quotes', 'program_writes']);
        }
    }
});

/** What a careful writer makes of the sentences that cannot be copied, by the call and the quote's first words. */
const CAREFUL = [
    'short-en-03' => ['Sorry, not 1,200' => 'Maybe, check with the shop'],
    'short-en-06' => ['The printer is' => 'The rest when it comes'],
    'short-en-12' => ['Sorry, without' => 'Without the printer'],
    'short-en-16' => ['No, wait' => 'Cancelled'],
    'short-ur-Latn-6' => ['sorry, printer' => 'پرنٹر کے بغیر'],
];

it('brings every point of the made-up calls onto the page with an honest writer, and none with another value', function (array $call) {
    $language = str_starts_with($call['language'], 'ur') ? 'ur' : $call['language'];
    $points = shortCallPoints($call, lies: true);
    $about = Points::call(shortLines($call), shortCallAbout($call));
    $sent = PageLines::sent($points->points, $about);
    $written = honestLines($sent, [$language]);
    foreach ($sent as $one) {
        $careful = array_find(CAREFUL[$call['id']] ?? [], static fn (string $text, string $start): bool => str_starts_with($one['quotes'][0]['words'], $start));
        if ($careful !== null && ($one['program_writes'] === [] || str_contains($one['quotes'][0]['words'], 'without') || str_contains($one['quotes'][0]['words'], 'baghair'))) {
            $written[$one['id']][$language]['text'] = $careful;
        }
    }
    $draft = PageLines::written($points, $about, $written, [$language]);
    $draft = PageLines::checked($draft, allTheSame($draft['lines']), shortLines($call), $about);

    expect(array_column($draft['lines'], 'value', 'id'))->toBe(array_column(array_map(static fn (Point $point): array => ['id' => $point->id, 'value' => $point->value], $points->points), 'value', 'id'));
})->with(shortCalls());

it('keeps without a question only what the second reader calls the same', function () {
    $draft = draftLine([], ['en' => line('Website')]);
    $lines = Lines::ofCall([['start_ms' => 0, 'end_ms' => 4000, 'speaker' => 'Me', 'language' => 'en', 'words' => [], 'text' => 'The website is 5,000 riyals.'], ['start_ms' => 5000, 'end_ms' => 7000, 'speaker' => 'Client', 'language' => 'en', 'words' => [], 'text' => 'Maybe I bring the photos on Sunday.']], null);
    $call = Points::call($lines, ['day' => '2027-01-05', 'countries' => ['SA'], 'private' => [], 'topics' => []]);
    $none = ['missing' => [], 'work' => null, 'talked' => []];

    $asks = static fn (array $verdict): array => array_column(PageLines::checked($draft, [...$verdict, ...$none], $lines, $call)['lines'], 'asks');
    expect($asks(['same' => ['p1' => true]]))->toBe([[]])
        ->and($asks(['same' => ['p1' => false]]))->toBe([[Problem::Agreed->value]])
        ->and($asks(['same' => []]))->toBe([[Problem::Agreed->value]])
        ->and($asks(['same' => ['p1' => false], 'wrong' => ['p1']]))->toBe([])
        ->and(PageLines::checked($draft, ['same' => [], 'wrong' => ['p1'], ...$none], $lines, $call)['left_out'][0]['why'])->toBe(Problem::OtherMeaning->value);

    // What it misses is told to the owner, in our own words of the call; what nobody said, or what a line holds, is not.
    $missing = PageLines::checked($draft, allTheSame($draft['lines'], [['line' => 'L2', 'quote' => 'bring the photos on Sunday'], ['line' => 'L1', 'quote' => 'website is 5,000 riyals'], ['line' => 'L2', 'quote' => 'nine thousand'], ['line' => 'L9', 'quote' => 'x']]), $lines, $call);

    expect($missing['lines'])->toHaveCount(1)
        ->and(array_map(static fn (array $row): array => [$row['ref'], $row['words'], $row['why']], $missing['left_out']))->toBe([['L2', 'bring the photos on Sunday', Problem::Maybe->value]]);
});

it('gives a page only the lines the owner looked at and has answered', function () {
    $sure = draftLine([], ['en' => line('Website')])['lines'][0];
    $asked = ['id' => 'p2', 'asks' => [Problem::OneSide->value]] + $sure;

    expect(PageLines::body([$sure, $asked], [])['points'])->toBe([])
        ->and(array_column(PageLines::body([$sure, $asked], ['p1', 'p2'])['points'], 'id'))->toBe(['p1'])
        ->and(array_keys(PageLines::body([$sure], ['p1'])['points'][0]))->toBe(['id', 'group', 'label', 'value']);
});

it('asks for at most two things that nobody spoke of', function () {
    $work = 'website, app or software';

    expect(array_column(OftenForgotten::of($work, []), 'id'))->toBe(['content', 'changes'])
        ->and(array_column(OftenForgotten::of($work, ['content', 'hosting', 'nothing']), 'id'))->toBe(['changes', 'rest'])
        ->and(OftenForgotten::of($work, ['content', 'changes', 'hosting', 'rest']))->toBe([])
        ->and(OftenForgotten::of('a kind nobody knows', []))->toBe([])
        ->and(OftenForgotten::of(null, []))->toBe([]);
    foreach (OftenForgotten::kinds() as $questions) {
        expect(count(array_unique(array_column($questions, 'id'))))->toBe(count($questions));
        foreach ($questions as $question) {
            expect(array_keys(array_filter($question)))->toBe(['id', 'en', 'ar', 'ur']);
        }
    }
});

it('asks what else was said when code writes the thing in place of words that may not stand there', function (array $of, array $words, bool $isAsked) {
    $draft = draftLine($of + ['topic' => ['en' => 'photos', 'ar' => 'الصور', 'ur' => 'تصویریں']], $words);

    expect($draft['lines'])->toHaveCount(1)->and(array_first($draft['lines'][0]['text']))->toBe('')
        ->and(in_array(Problem::MoreSaid->value, $draft['lines'][0]['asks'], true))->toBe($isAsked);
})->with([
    'until a feast' => [['quote' => 'The photos are 5,000 riyals until Eid'], ['en' => line('Photos', 'Until Eid')], true],
    'from so many on' => [['quote' => 'The photos are 5,000 riyals for at least 20 photos'], ['en' => line('Photos', 'For at least 20 photos')], true],
    'the first hundred' => [['quote' => 'الصور بـ 5,000 ريال لأول 100 صورة', 'lang' => 'ar'], ['ar' => line('الصور', 'لأول 100 صورة')], true],
    'in the name of the thing' => [['quote' => 'The photos are 5,000 riyals until Eid'], ['en' => line('Photos until Eid')], true],
    'nobody wrote anything' => [['quote' => 'The photos are 5,000 riyals'], ['en' => line('')], false],
    'the thing alone' => [['quote' => 'The photos are 5,000 riyals'], ['en' => line('Photos')], false],
]);
