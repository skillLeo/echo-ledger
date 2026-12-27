<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\ClientFact;
use App\Models\User;
use App\Services\Madad\AfterCall;
use App\Services\Madad\Pack\BeforeCall;
use App\Services\Madad\Pack\CallPack;
use App\Services\Madad\People;
use App\Services\Madad\Reading\CallReader;
use Illuminate\Support\Arr;

require_once __DIR__.'/Support/two_prices.php';

/*
| Code does not decide alone which of two prices a thing has. A model can give the price of a table for the printer to the
| printer, and no list of words finds every such sentence. So a price that is there stays, and another one for the same thing waits
| for the person ("Two prices. Which one is right?"): in no pack, no comparison and no sentence. Only a line that names the old price
| itself changes it without a question. PriceStaysTest tries the same with many more sentences.
*/

/** Sentences about another thing, and some about the thing itself: the model gives the price of each to the thing. */
const OTHER_PRICES = [
    'en' => [
        'printer' => ['A spare drum for the printer is 340 riyals.', 'A small table for the printer is 340 riyals.', 'One drum for the printer is 340 riyals.', 'A spare part for the printer is 340 riyals.',
            'A course for the printer is 340 riyals.', 'The cable for the printer is 340 riyals.', 'A visit for the printer is 340 riyals.', 'A nice small table for the printer is 340 riyals.',
            'A cheap small table for the printer is 340 riyals.', 'A really small table for the printer is 340 riyals.', 'A simple table for the printer is 340 riyals.',
            'This week for the printer it is 340 riyals.', 'The first week for the printer is 340 riyals.', 'One piece is 340 riyals.',
            'This table for the printer is 340 riyals.', 'Each table for the printer is 340 riyals.', 'Every table for the printer is 340 riyals.', 'The first table for the printer is 340 riyals.',
            'This part for the printer is 340 riyals.', 'Each room for the printer is 340 riyals.', 'Every line for the printer is 340 riyals.', 'The first code for the printer is 340 riyals.',
            'That table for the printer is 340 riyals.', 'This page for the printer is 340 riyals.', 'Two courses for the printer is 340 riyals.', 'A nice, small table for the printer is 340 riyals.',
            // Said as if it corrected something, and still about another thing.
            'Sorry, this table for the printer is 340 riyals.', 'No, the table for the printer is 340 riyals.', 'But we can do a table for the printer for 340 riyals.', 'Actually, that one for the printer is 340 riyals.',
            'I can do this for the printer for 340 riyals.', 'Now it is 340 riyals for a table for the printer.'],
        'website' => ['A page for the website is 340 riyals.', 'An extra page for the website is 340 riyals.', 'One page for the website is 340 riyals.', 'A new section for the website is 340 riyals.'],
    ],
    'ar' => [
        'printer' => ['ورق الطابعة سعره 340 ريال.', 'غرفة الطابعة 340 ريال.', 'دورة على الطابعة 340 ريال.', '340 ريال لصفحة للطابعة.', 'دورة كاملة على الطابعة 340 ريال.', 'صفحة وحدة للطابعة 340 ريال.',
            'آسف، هذي للطابعة 340 ريال.', 'لا، طاولة الطابعة 340 ريال.'],
        'website' => ['صفحة للموقع 340 ريال.'],
    ],
    'ur' => [
        'printer' => ['پرنٹر کے لیے ایک کیبل 340 ریال کی ہے۔', 'پرنٹر کا کور 340 ریال کا ہے۔', 'پرنٹر کے لیے ایک کورس 340 ریال کا ہے۔', 'پرنٹر کا ڈبہ 340 ریال کا ہے۔', 'ایک کیبل پرنٹر کے لیے 340 ریال کی ہے۔',
            'ایک اور کیبل پرنٹر کے لیے 340 ریال کی ہے۔', 'یہ کیبل پرنٹر کے لیے 340 ریال کی ہے۔', 'میری کیبل پرنٹر کے لیے 340 ریال کی ہے۔', 'ایک بہت اچھی کیبل پرنٹر کے لیے 340 ریال کی ہے۔', 'ایک صفحہ پرنٹر کے لیے 340 ریال کا ہے۔',
            'ہم ایک کیبل پرنٹر کے لیے 340 ریال میں دیتے ہیں۔', 'احمد پرنٹر کے لیے 340 ریال مانگ رہا ہے۔', 'احمد پرنٹر کے لیے 340 ریال بتا رہا ہے۔', 'ایک پیس 340 ریال کا ہے۔', 'سوری، یہ کیبل پرنٹر کے لیے 340 ریال کی ہے۔'],
        'website' => ['ویب سائٹ کا ایک صفحہ 340 ریال کا ہے۔'],
        'app' => ['ٹریننگ ایپ کے لیے 340 ریال۔'],
    ],
    'ur-Latn' => [
        'printer' => ['printer ke liye ek cable 340 riyal ki hai.', 'ek cable printer ke liye 340 riyal ki hai.', 'ek aur cable printer ke liye 340 riyal ki hai.', 'ye cable printer ke liye 340 riyal ki hai.',
            'meri cable printer ke liye 340 riyal ki hai.', 'ek bohat achi cable printer ke liye 340 riyal ki hai.', 'hum ek cable printer ke liye 340 riyal mein dete hain.', 'Ahmed printer ke liye 340 riyal maang raha hai.',
            'Ahmed printer ke liye 340 riyal leta hai.', 'Ahmed printer ke liye 340 riyal bol raha hai.', 'Ahmed printer ke liye 340 riyal kehta hai.', 'ek piece 340 riyal ka hai.', 'nahi, ye cable printer ke liye 340 riyal ki hai.'],
        'website' => ['website ka ek page 340 riyal ka hai.'],
    ],
];

/**
 * Reads the story of every sentence in a file of its own and gives back those after which the 1,200 does not stand as it should.
 *
 * @param  Closure(array<string, mixed>, string, string, string): void  $story  the file, the thing, the language, the sentence
 * @return list<string>
 */
function pricedWrong(string $language, Closure $story, string $expected, bool $isDeal = false, bool $isOneLine = false): array
{
    $user = User::factory()->create();
    $wrong = [];
    foreach (OTHER_PRICES[$language] as $thing => $sentences) {
        foreach ($sentences as $sentence) {
            $file = pricedFile($user);
            $story($file, $thing, $language, $sentence);
            $rows = pricedRows($file);
            $pack = pricedPack($file, $thing);
            $is = in_array("{$thing} {$expected}", $rows, true)
                && array_diff($rows, ["{$thing} {$expected}", '- 340 offered', "{$thing} 340 offered waits"]) === []
                && $pack === ['deal' => $isDeal ? 1200 : null, 'last' => $isDeal ? null : 1200]
                // The other price is in nothing that the call or a sentence is made of. One sentence with both of them is the proof of the first.
                && preg_match('/"value":340\b'.($isOneLine ? '' : '|\b340 ').'/u', (string) json_encode([CallPack::of($file['client']), Arr::except(BeforeCall::of($file['client']), 'which')], JSON_UNESCAPED_UNICODE)) === 0
                // One that waits is asked about.
                && (pricedAsked($file) !== null) === in_array("{$thing} 340 offered waits", $rows, true);
            // A sentence in which somebody else asks for the money proves no price at all: neither of the two is kept.
            $is = $is || ($isOneLine && $rows === [] && preg_match('/مانگ رہا|maang raha/u', $sentence) === 1);
            if (! $is) {
                $wrong[] = $sentence.' → '.implode(', ', $rows).' | the pack: '.json_encode($pack).' | asked: '.json_encode(pricedAsked($file));
            }
        }
    }

    return $wrong;
}

it('keeps the price of a thing whatever a model gives it later in the call', function (string $language) {
    expect(pricedWrong($language, fn (array $file, string $thing, string $lang, string $sentence) => pricedCall($file, $thing, $lang, [PRICED[$thing]['costs'][$lang], 'them: '.PRICED_WELL[$lang], $sentence],
        [[0, PRICED_1200[$lang]], [2, OTHER_340[$lang]]]), '1200 offered'))->toBe([]);
})->with(array_keys(OTHER_PRICES));

it('keeps it when the other price was named first', function (string $language) {
    expect(pricedWrong($language, fn (array $file, string $thing, string $lang, string $sentence) => pricedCall($file, $thing, $lang, [$sentence, 'them: '.PRICED_WELL[$lang], PRICED[$thing]['costs'][$lang]],
        [[0, OTHER_340[$lang]], [2, PRICED_1200[$lang]]]), '1200 offered'))->toBe([]);
})->with(array_keys(OTHER_PRICES));

it('keeps one that the other side said yes to', function (string $language) {
    expect(pricedWrong($language, fn (array $file, string $thing, string $lang, string $sentence) => pricedCall($file, $thing, $lang, [PRICED[$thing]['costs'][$lang], 'them: '.PRICED_YES[$lang], $sentence],
        [[0, PRICED_1200[$lang], 1], [2, OTHER_340[$lang]]]), '1200 accepted'))->toBe([])
        ->and(pricedWrong($language, fn (array $file, string $thing, string $lang, string $sentence) => pricedCall($file, $thing, $lang, [$sentence, 'them: '.PRICED_WELL[$lang], PRICED[$thing]['costs'][$lang], 'them: '.PRICED_YES[$lang]],
            [[0, OTHER_340[$lang]], [2, PRICED_1200[$lang], 3]]), '1200 accepted'))->toBe([]);
})->with(array_keys(OTHER_PRICES));

it('keeps the deal of an earlier call', function (string $language) {
    expect(pricedWrong($language, function (array $file, string $thing, string $lang, string $sentence): void {
        pricedCall($file, $thing, $lang, [PRICED[$thing]['costs'][$lang], 'them: '.PRICED_YES[$lang]], [[0, PRICED_1200[$lang], 1]], daysAgo: 40);
        pricedDoor($file)->confirm(pricedDoor($file)->waiting()[0]['id']);
        test()->travel(1)->seconds();
        pricedCall($file, $thing, $lang, [$sentence.' '.PRICED_WELL[$lang]], [[0, OTHER_340[$lang]]], daysAgo: -1);
    }, '1200 agreed right', isDeal: true))->toBe([]);
})->with(array_keys(OTHER_PRICES));

it('keeps it when both prices are in one line of the call', function (string $language, string $between) {
    expect(pricedWrong($language, fn (array $file, string $thing, string $lang, string $sentence) => pricedCall($file, $thing, $lang, [rtrim(PRICED[$thing]['costs'][$lang], '.۔').$between.lcfirst($sentence)],
        [[0, PRICED_1200[$lang]], [0, OTHER_340[$lang]]]), '1200 offered', isOneLine: $between === ', '))->toBe([]);
})->with(array_keys(OTHER_PRICES))->with(['two sentences' => '. ', 'one sentence' => ', ']);

it('keeps the price of a thing where nobody sees that the next one is for something else', function (bool $isFirst, bool $hasYes) {
    $cases = json_decode((string) file_get_contents(__DIR__.'/Support/other_things.json'), true, flags: JSON_THROW_ON_ERROR)['cases'];
    $user = User::factory()->create();
    $wrong = [];
    foreach ($cases as [$language, $thing, $costs, $well, $other, $words]) {
        $file = pricedFile($user);
        preg_match('/\\d,\\d{3} \\S+/u', $costs, $price);
        $price = trim($price[0], '.۔');
        $value = (int) str_replace(',', '', $price);
        $answer = 'them: '.($hasYes ? PRICED_YES[$language] : $well);
        $own = $isFirst ? 2 : 0;
        pricedCall($file, $thing, $language, $isFirst ? [$other, "them: {$well}", $costs, $answer] : [$costs, $answer, $other], [$hasYes ? [$own, $price, $own + 1] : [$own, $price], [$isFirst ? 0 : 2, $words]]);
        $rows = pricedRows($file);
        $is = in_array("{$thing} {$value} ".($hasYes ? 'accepted' : 'offered'), $rows, true) && array_intersect($rows, ['- 340 offered', "{$thing} 340 offered waits"]) !== [] && count($rows) === 2 && pricedPack($file, $thing)['last'] === $value;
        $is ?: $wrong[] = $other.' → '.implode(', ', $rows);
    }

    expect($wrong)->toBe([])->and(count($cases))->toBe(37);
})->with(['it comes later' => false, 'it comes first' => true])->with(['no yes' => false, 'a yes' => true]);

/** Lines that name the old price as gone: it is replaced and nobody is asked. */
const CHANGES_IT = [
    'en' => ['Not 1,200 but 1,000 riyals.', 'It is not 1,200, it is 1,000 riyals.', '1,000 riyals instead of 1,200.', 'The printer is not 1,200 but 1,000 riyals.', 'The price of the printer is not 1,200, it is 1,000 riyals.', 'Sorry, not 1,200, 1,000 riyals.', 'Not twelve hundred but 1,000 riyals.', 'The printer is 1,000 riyals instead of 1,200.'],
    'ar' => ['مو 1200، 1000 ريال.', '1000 ريال بدل 1200.', 'الطابعة مو 1200، 1000 ريال.', 'الطابعة 1000 ريال بدل 1200.'],
    'ur' => ['1200 نہیں، 1000 ریال۔', '1200 کی بجائے 1000 ریال۔', 'پرنٹر 1200 نہیں، 1000 ریال کا ہے۔', 'پرنٹر 1200 کی بجائے 1000 ریال کا ہے۔'],
    'ur-Latn' => ['1200 nahi, 1000 riyal.', '1200 ki bajaye 1000 riyal.', 'printer 1200 nahi, 1000 riyal ka hai.'],
];

/** Right changes that do not name the old price, so nobody can tell them from the price of another thing: they wait, and the person is asked once. */
const CHANGES_THAT_WAIT = [
    'en' => ['Sorry, the printer is 1,000 riyals.', 'No, the printer is 1,000 riyals.', 'Actually, the printer is 1,000 riyals.', 'I mean 1,000 riyals.', 'Sorry, 1,000 riyals.', 'I can do 1,000 riyals instead.', 'I can do 1,000 riyals.', 'But for you, 1,000 riyals.', 'We can do the printer for 1,000 riyals instead.', "Okay, let's say 1,000 riyals.", 'Wait, it is 1,000 riyals plus tax.', 'For you I make it 1,000 riyals.', 'Sorry. The printer is 1,000 riyals.',
        'The printer is 1,000 riyals.', 'The printer is 1,000 riyals now.', 'The printer is 1,000 riyals today.', 'My boss says 1,000 riyals for the printer.', 'Fine, my friend, the printer costs you 1,000 riyals.', 'With the discount the printer is 1,000 riyals.',
        'No, 1,000 riyals, I forgot the discount.', 'Sorry, the invoice for the printer is 1,000 riyals.', 'The new price for the printer is 1,000 riyals.', 'I will take 200 off, so 1,000 riyals for the printer.'],
    'ar' => ['آسف، الطابعة 1000 ريال.', 'لا، سعر الطابعة 1000 ريال.', 'آسف، 1000 ريال.', 'قصدي 1000 ريال.', 'عشانك 1000 ريال.', 'خليها 1000 ريال.',
        'الطابعة 1000 ريال.', 'الطابعة صارت بعد الخصم 1000 ريال.', 'المدير وافق على 1000 ريال للطابعة.', 'السعر الجديد للطابعة 1000 ريال.'],
    'ur' => ['سوری، پرنٹر 1000 ریال کا ہے۔', 'نہیں، پرنٹر کی قیمت 1000 ریال ہے۔', 'معاف کیجیے، 1000 ریال۔', 'لیکن آپ کے لیے 1000 ریال۔', 'سوری، 1000 ریال۔',
        'پرنٹر 1000 ریال کا ہے۔', 'رعایت کے بعد پرنٹر 1000 ریال کا ہے۔', 'پرنٹر کی نئی قیمت 1000 ریال ہے۔', 'باس نے کہا پرنٹر 1000 ریال میں دے دو۔'],
    'ur-Latn' => ['sorry, printer 1000 riyal ka hai.', 'nahi, printer 1000 riyal ka hai.', 'lekin aap ke liye 1000 riyal.', 'sorry, 1000 riyal.', 'mera matlab 1000 riyal.',
        'printer 1000 riyal ka hai.', 'discount ke baad printer 1000 riyal ka hai.', 'printer ki nayi qeemat 1000 riyal hai.', 'boss ne kaha printer 1000 riyal mein de do.'],
];

const PRICED_1000 = ['en' => '1,000 riyals', 'ar' => '1000 ريال', 'ur' => '1000 ریال', 'ur-Latn' => '1000 riyal'];

/** @return array<string, list<string>> what stands in the file after each of these sentences behind the price of 1,200 */
function pricedAfter(string $language, array $sentences): array
{
    $user = User::factory()->create();
    $rows = [];
    foreach ($sentences as $sentence) {
        $file = pricedFile($user);
        pricedCall($file, 'printer', $language, [PRICED['printer']['costs'][$language], 'them: '.PRICED_WELL[$language], $sentence], [[0, PRICED_1200[$language]], [2, PRICED_1000[$language]]]);
        $rows[$sentence] = [...pricedRows($file), 'the pack: '.pricedPack($file, 'printer')['last'], 'asked: '.implode(' ', pricedAsked($file) ?? [])];
    }

    return $rows;
}

it('replaces the price without a question when the line names the old one', function (string $language) {
    expect(array_filter(pricedAfter($language, CHANGES_IT[$language]), fn (array $rows): bool => $rows !== ['printer 1000 offered', 'the pack: 1000', 'asked: ']))->toBe([]);
})->with(array_keys(CHANGES_IT));

it('lets every other new price wait, also a right one', function (string $language) {
    $rows = pricedAfter($language, CHANGES_THAT_WAIT[$language]);
    expect(array_filter($rows, fn (array $rows): bool => ! in_array($rows, [['printer 1200 offered', 'printer 1000 offered waits', 'the pack: 1200', 'asked: 1000 1200'],
        // Where the words around it name something else too, the price stands alone without a thing; and the gates let no price
        // through that a third person says, or that is only a part of the sum.
        ['printer 1200 offered', '- 1000 offered', 'the pack: 1200', 'asked: '], ['printer 1200 offered', 'the pack: 1200', 'asked: ']], true)))->toBe([]);
})->with(array_keys(CHANGES_THAT_WAIT));

/** The two prices in one call: what stands there after it, and what the person is asked. */
function pricedPair(?array $file = null, string $second = 'This table for the printer is 340 riyals.', array $prices = [[0, '1,200 riyals'], [2, '340 riyals']], string $well = 'Good.'): array
{
    $file ??= pricedFile(User::factory()->create());

    return [$file, pricedCall($file, 'printer', 'en', ['The printer is 1,200 riyals.', "them: {$well}", $second], $prices)];
}

function pricedOf(array $file, int $value): ClientFact
{
    return ClientFact::acrossPeople()->where('client_id', $file['client']->id)->where('kind', 'price')->get()->filter(fn (ClientFact $fact): bool => $fact->value['value'] === $value && $fact->source_type !== 'user')->sole();
}

function pricedPick(array $file, int $value): ?string
{
    test()->travel(1)->seconds();
    $fact = pricedOf($file, $value);

    return pricedDoor($file)->choose($fact->topic_id, $fact->id);
}

it('keeps the price that is there whatever order the calls are read in', function () {
    // The newer call is read first, and then an old one that gives the printer another price.
    [$file] = pricedPair(prices: [[0, '1,200 riyals']]);
    pricedCall($file, 'printer', 'en', ['This table for the printer is 340 riyals.'], [[0, '340 riyals']], daysAgo: 90);
    expect(pricedRows($file))->toBe(['printer 340 offered waits', 'printer 1200 offered'])->and(pricedPack($file, 'printer')['last'])->toBe(1200)->and(pricedAsked($file))->toBe([1200, 340]);

    // A plain sentence of another call decides nothing either: only the person does.
    pricedCall($file, 'printer', 'en', ['The printer is 900 riyals.'], [[0, '900 riyals']], daysAgo: 3);
    expect(pricedPack($file, 'printer')['last'])->toBe(1200)->and(pricedAsked($file))->toBe([900, 1200]);
});

it('adds nothing twice and asks nothing again when a call is read again', function () {
    [$file, $call] = pricedPair();
    $before = pricedRows($file);
    pricedCall($file, 'printer', 'en', ['The printer is 1,200 riyals.', 'them: Good.', 'This table for the printer is 340 riyals.'], [[0, '1,200 riyals'], [2, '340 riyals']], again: $call['session']);
    expect(pricedRows($file))->toBe($before)->toBe(['printer 1200 offered', 'printer 340 offered waits']);

    // They say which one is right; the same call read once more changes nothing about that.
    pricedPick($file, 1200);
    test()->travel(1)->minutes();
    pricedCall($file, 'printer', 'en', ['The printer is 1,200 riyals.', 'them: Good.', 'This table for the printer is 340 riyals.'], [[0, '1,200 riyals'], [2, '340 riyals']], again: $call['session']);
    expect(pricedPack($file, 'printer'))->toBe(['deal' => null, 'last' => 1200])->and(pricedAsked($file))->toBeNull();
});

it('compares the prices of a long call that is read in parts', function () {
    $file = pricedFile(User::factory()->create());
    $session = CaptureSession::factory()->create(['user_id' => $file['user']->id, 'client_id' => $file['client']->id, 'workspace_id' => $file['client']->workspace_id, 'started_at' => now()->subDay(), 'ended_at' => now()->subHours(21)]);
    $said = array_fill(0, 2000, 'Good.');
    [$said[3], $said[1990]] = ['This table for the printer is 340 riyals.', 'The printer is 1,200 riyals.'];
    $transcript = factsTranscript($session);
    $transcript->update(['segments' => array_map(static fn (string $text, int $n): array => ['channel' => 1, 'speaker' => 'Me', 'start_ms' => $n * 5000, 'end_ms' => $n * 5000 + 3000, 'text' => $text], $said, array_keys($said))]);
    $door = pricedDoor($file);
    $source = ['source_type' => 'call', 'capture_session_id' => $session->id, 'transcript_id' => $transcript->id, 'happened_at' => $session->started_at];
    $with = ['text_hash' => 'x', 'reader' => 'kf-1', 'prompt' => 'p-1'];
    $taken = $door->takeToRead($source, $with);
    pricedSaved($file, $session, $taken, 'printer', [[3, '340 riyals']], last: false);
    expect(pricedRows($file))->toBe(['printer 340 offered']);

    pricedSaved($file, $session, $taken, 'printer', [[1990, '1,200 riyals']], first: false);
    expect(pricedRows($file))->toBe(['printer 340 offered waits', 'printer 1200 offered']);
});

it('takes the answer of the person: the right price stays an offer when nobody said yes, and the same press twice is one', function (int $right, int $wrong) {
    [$file] = pricedPair();
    $stands = pricedPick($file, $right);
    expect($stands)->toBe(pricedOf($file, $right)->id)->and(pricedPick($file, $right))->toBe($stands)->and(pricedOf($file, $right)->only(['status', 'verdict', 'proof_state', 'replaced_at']))->toBe(['status' => 'offered', 'verdict' => 'right', 'proof_state' => 'ok', 'replaced_at' => null])
        ->and(pricedOf($file, $wrong)->replaced_by)->toBe($stands)->and(ClientFact::acrossPeople()->where('client_id', $file['client']->id)->count())->toBe(2)
        ->and(pricedPack($file, 'printer'))->toBe(['deal' => null, 'last' => $right])->and(pricedAsked($file))->toBeNull()
        // Too late for the other one.
        ->and(pricedPick($file, $wrong))->toBeNull();

    // A later call with another price is news, and they are asked again.
    pricedCall($file, 'printer', 'en', ['The printer is 900 riyals.'], [[0, '900 riyals']], daysAgo: -1);
    expect(pricedAsked($file))->toBe([900, $right])->and(pricedPack($file, 'printer')['last'])->toBe($right);
})->with(['the first one' => [1200, 340], 'the one that waited' => [340, 1200]]);

it('makes a deal of the answer where somebody said yes', function () {
    [$file] = pricedPair(second: 'The printer is 900 riyals.', prices: [[0, '1,200 riyals', 1], [2, '900 riyals']], well: 'Okay, agreed.');
    expect(pricedRows($file))->toBe(['printer 1200 accepted', 'printer 900 offered waits'])->and(pricedAsked($file))->toBe([900, 1200]);
    pricedPick($file, 1200);
    expect(pricedPack($file, 'printer'))->toBe(['deal' => 1200, 'last' => null])->and(pricedAsked($file))->toBeNull();
});

it('shows a yes to another price after the call and lets it wait: "Right" makes it the deal, and the old price is behind it', function () {
    [$file] = pricedPair(prices: [[0, '1,200 riyals']]);
    $second = pricedCall($file, 'printer', 'en', ['The printer is 900 riyals.', 'them: Okay, agreed.'], [[0, '900 riyals', 1]], daysAgo: 2);
    $learned = AfterCall::of($second['session'], $file['client']->fresh())['learned'];
    expect(array_map(fn (array $fact): string => $fact['status'].' '.$fact['value']['value'], $learned))->toBe(['accepted 900'])
        ->and(pricedPack($file, 'printer'))->toBe(['deal' => null, 'last' => 1200])->and(pricedAsked($file))->toBe([900, 1200])
        // Asked about once, and in no other words.
        ->and(BeforeCall::of($file['client']->fresh())['open'])->each->not->toHaveKey('what', 'yes_waits');

    expect(pricedDoor($file)->confirm($learned[0]['id']))->toBeTrue()->and(pricedPack($file, 'printer'))->toBe(['deal' => 900, 'last' => null])->and(pricedAsked($file))->toBeNull();
});

it('shows an offer that waits only where the person is asked about it', function () {
    [$file, $call] = pricedPair();
    expect(AfterCall::of($call['session'], $file['client']->fresh())['learned'])->toBe([])
        ->and(json_encode(People::one($file['client']->fresh())['topics']))->not->toContain('"value":340')
        ->and(pricedDoor($file)->counts()['open'])->toBe(1)->and(array_column(pricedDoor($file)->facts(), 'quote'))->toBe(['The printer is 1,200 riyals.']);
});

it('makes no change of what the other side says about our price', function () {
    $file = pricedFile(User::factory()->create());
    pricedCall($file, 'printer', 'en', ['The printer is 1,200 riyals.', 'them: I can do 900 riyals for the printer instead.'], [[0, '1,200 riyals'], [1, '900 riyals']]);
    expect(pricedPack($file, 'printer')['last'])->toBe(1200)->and(pricedRows($file)[0])->toBe('printer 1200 offered');
});

it('changes a price of an earlier call only when the line names the thing and the old price', function (string $line, array $rows, string $price = '1,000 riyals') {
    [$file] = pricedPair(prices: [[0, '1,200 riyals']]);
    pricedCall($file, 'printer', 'en', [$line], [[0, $price]], daysAgo: 2);
    expect(pricedRows($file))->toBe($rows)->and(pricedAsked($file) === null)->toBe(! str_contains(end($rows), 'waits'));
})->with([
    'the thing' => ['Sorry, the printer is 1,000 riyals.', ['printer 1200 offered', 'printer 1000 offered waits']],
    'the old price' => ['The printer is not 1,200 but 1,000 riyals.', ['printer 1200 offered', 'printer 1000 offered']],
    'the old price in words' => ['The printer is one thousand riyals instead of twelve hundred.', ['printer 1200 offered', 'printer 1000 offered'], 'one thousand riyals'],
    'the old price without the thing' => ['Not 1,200 but 1,000 riyals.', ['printer 1200 offered', '- 1000 offered']],
    'another old price' => ['The printer is not 1,500 but 1,000 riyals.', ['printer 1200 offered', 'printer 1000 offered waits']],
    'nothing' => ['The printer is 1,000 riyals.', ['printer 1200 offered', 'printer 1000 offered waits']],
]);

it('gives the thing its price when the call with the first one goes to another file or is deleted for good, and not while it is in Trash', function (string $how) {
    [$file, $first] = pricedPair(prices: [[0, '1,200 riyals']]);
    pricedCall($file, 'printer', 'en', ['The printer is 900 riyals.'], [[0, '900 riyals']], daysAgo: 2);
    expect(pricedAsked($file))->toBe([900, 1200]);

    $first['session']->delete();
    expect(pricedPack($file, 'printer')['last'])->toBeNull();
    if ($how === 'back') {
        $first['session']->restore();
        expect(pricedPack($file, 'printer')['last'])->toBe(1200)->and(pricedAsked($file))->toBe([900, 1200]);

        return;
    }
    $how === 'moved' ? pricedDoor($file)->forgetCall($first['session']->id) : $first['session']->forceDelete();
    expect(pricedPack($file, 'printer')['last'])->toBe(900)->and(pricedAsked($file))->toBeNull();
})->with(['back', 'moved', 'deleted']);

it('does not take the place of a price whose line is corrected at that moment', function () {
    [$file, $first] = pricedPair(prices: [[0, '1,200 riyals']]);
    $transcript = $first['session']->finalTranscript;
    // The line is edited, and nobody has looked at it yet when the next call is saved.
    pricedDoor($file)->wordsChanged($first['session']->id, $transcript->id);
    expect(pricedPack($file, 'printer')['last'])->toBeNull();
    pricedCall($file, 'printer', 'en', ['This table for the printer is 340 riyals.'], [[0, '340 riyals']], daysAgo: 2);
    expect(pricedRows($file))->toBe(['printer 1200 offered waiting', 'printer 340 offered waits'])->and(pricedAsked($file))->toBeNull();

    app(CallReader::class)->lookAgain(pricedDoor($file), $file['client'], $file['user'], $first['session'], $transcript->fresh());
    expect(pricedRows($file))->toBe(['printer 1200 offered', 'printer 340 offered waits'])->and(pricedAsked($file))->toBe([340, 1200]);
});

it('still asks after the words of the price that waits were corrected, and hides it while they are looked at', function (string $now, array $rows, ?array $asked) {
    [$file] = pricedPair(prices: [[0, '1,200 riyals']]);
    $second = pricedCall($file, 'printer', 'en', ['This table for the printer is 340 riyals.'], [[0, '340 riyals']], daysAgo: 2);
    $transcript = $second['session']->finalTranscript;
    $transcript->update(['segments' => [[...$transcript->segments[0], 'text' => $now]]]);
    pricedDoor($file)->wordsChanged($second['session']->id, $transcript->id);
    expect(pricedRows($file))->toBe(['printer 1200 offered', 'printer 340 offered gone'])->and(pricedAsked($file))->toBeNull();

    app(CallReader::class)->lookAgain(pricedDoor($file), $file['client'], $file['user'], $second['session'], $transcript->fresh());
    expect(pricedRows($file))->toBe($rows)->and(pricedAsked($file))->toBe($asked)->and(pricedPack($file, 'printer')['last'])->toBe(1200);
})->with([
    'the same price' => ['Well, this table for the printer is 340 riyals.', ['printer 1200 offered', 'printer 340 offered waits'], [340, 1200]],
    'another one' => ['This table for the printer is 350 riyals.', ['printer 1200 offered', 'printer 340 offered gone', 'printer 350 offered waits'], [350, 1200]],
    'no price any more' => ['This table for the printer is nice.', ['printer 1200 offered', 'printer 340 offered gone'], null],
]);

/** Two calls: a yes to the price of the table that the model gave to the printer, and then one to the price of the printer. The second one waits. */
function pricedTwoYeses(string $second = 'The printer is 1,200 riyals.', bool $hasYes = true): array
{
    $file = pricedFile(User::factory()->create());
    $answer = $hasYes ? 'them: Okay, agreed.' : 'them: Good.';
    $calls = [pricedCall($file, 'printer', 'en', ['This table for the printer is 340 riyals.', $answer], [$hasYes ? [0, '340 riyals', 1] : [0, '340 riyals']], daysAgo: 9)];
    $calls[] = pricedCall($file, 'printer', 'en', [$second, $answer], [$hasYes ? [0, '1,200 riyals', 1] : [0, '1,200 riyals']], daysAgo: 5);

    return [$file, $calls];
}

it('gives the thing the price that waited when the other one is not important, whatever the person knew', function (bool $hasYes, bool $isRight) {
    [$file] = pricedTwoYeses(hasYes: $hasYes);
    $status = $hasYes ? 'accepted' : 'offered';
    expect(pricedRows($file))->toBe(["printer 340 {$status}", "printer 1200 {$status} waits"])->and(pricedAsked($file))->toBe([1200, 340]);
    test()->travel(1)->seconds();
    $isRight ? pricedDoor($file)->confirm(pricedOf($file, 340)->id) : null;
    test()->travel(1)->seconds();

    // Pressed twice it is one answer.
    foreach ([1, 2] as $press) {
        expect(pricedDoor($file)->notImportant(pricedOf($file, 340)->id))->toBeTrue()
            ->and(pricedOf($file, 1200)->only(['proof_state', 'status', 'verdict', 'replaced_at']))->toBe(['proof_state' => 'ok', 'status' => $status, 'verdict' => null, 'replaced_at' => null], "press {$press}")
            ->and(pricedPack($file, 'printer')['last'])->toBe(1200)->and(pricedAsked($file))->toBeNull();
    }
})->with(['a yes to both' => true, 'no yes' => false])->with(['at once' => false, 'after "Right"' => true]);

it('takes "Not important" back with "Right", and the other price waits again', function (bool $hasYes) {
    [$file] = pricedTwoYeses(hasYes: $hasYes);
    pricedDoor($file)->notImportant(pricedOf($file, 340)->id);
    test()->travel(1)->seconds();
    expect(pricedDoor($file)->confirm(pricedOf($file, 340)->id))->toBeTrue()
        ->and(pricedOf($file, 1200)->only(['proof_state', 'replaced_at', 'verdict']))->toBe(['proof_state' => 'changed', 'replaced_at' => null, 'verdict' => null])
        ->and(array_values(array_filter(pricedPack($file, 'printer'))))->toBe([340])->and(pricedAsked($file))->toBeNull();
})->with(['a yes to both' => true, 'no yes' => false]);

it('keeps the price that stands when the one that waits is not important', function () {
    [$file] = pricedTwoYeses(hasYes: false);
    expect(pricedDoor($file)->notImportant(pricedOf($file, 1200)->id))->toBeTrue()->and(pricedPack($file, 'printer')['last'])->toBe(340)->and(pricedAsked($file))->toBeNull();

    // Both are not important: nothing is left, and the next price that is said is the one the thing has.
    pricedDoor($file)->notImportant(pricedOf($file, 340)->id);
    pricedCall($file, 'printer', 'en', ['The printer is 900 riyals.'], [[0, '900 riyals']], daysAgo: 1);
    expect(pricedPack($file, 'printer')['last'])->toBe(900)->and(pricedAsked($file))->toBeNull();
});

it('asks about the next two when three were there and one is not important', function () {
    [$file] = pricedTwoYeses(hasYes: false);
    pricedCall($file, 'printer', 'en', ['The printer is 900 riyals.', 'them: Okay, agreed.'], [[0, '900 riyals', 1]], daysAgo: 1);
    pricedDoor($file)->notImportant(pricedOf($file, 340)->id);
    // The one with a yes goes in front of one that was only offered; of the other one nothing is lost either.
    expect(pricedRows($file))->toBe(['printer 340 offered not_important', 'printer 1200 offered waits', 'printer 900 accepted'])->and(pricedPack($file, 'printer')['last'])->toBe(900)->and(pricedAsked($file))->toBe([900, 1200]);
});

it('does not hurry while the words of a third price are looked at, and gives the price then', function () {
    [$file, $calls] = pricedTwoYeses(hasYes: false);
    pricedDoor($file)->wordsChanged($calls[0]['session']->id, $calls[0]['session']->finalTranscript->id);
    $third = pricedCall($file, 'printer', 'en', ['The printer is 900 riyals.'], [[0, '900 riyals']], daysAgo: 1);
    pricedDoor($file)->notImportant(pricedOf($file, 900)->id);
    expect(pricedPack($file, 'printer')['last'])->toBeNull();

    app(CallReader::class)->lookAgain(pricedDoor($file), $file['client'], $file['user'], $calls[0]['session'], $calls[0]['session']->finalTranscript->fresh());
    expect(pricedPack($file, 'printer')['last'])->toBe(340)->and(pricedAsked($file))->toBe([1200, 340])->and($third['session']->exists)->toBeTrue();
});

it('keeps "Not important" when the call is read again', function () {
    [$file, $calls] = pricedTwoYeses();
    pricedDoor($file)->notImportant(pricedOf($file, 340)->id);
    test()->travel(1)->minutes();
    pricedCall($file, 'printer', 'en', ['This table for the printer is 340 riyals.', 'them: Okay, agreed.'], [[0, '340 riyals', 1]], again: $calls[0]['session']);
    pricedCall($file, 'printer', 'en', ['The printer is 1,200 riyals.', 'them: Okay, agreed.'], [[0, '1,200 riyals', 1]], again: $calls[1]['session']);
    expect(pricedRows($file))->toBe(['printer 340 accepted not_important', 'printer 1200 accepted'])->and(pricedPack($file, 'printer')['last'])->toBe(1200)->and(pricedAsked($file))->toBeNull();
});

/** The person types [$typed] in place of the price [$of]. */
function pricedFix(array $file, int $of, int $typed): ?string
{
    test()->travel(1)->seconds();

    return pricedDoor($file)->fix(pricedOf($file, $of)->id, "{$typed} riyals", ['kind' => 'amount', 'value' => $typed, 'unit' => 'riyal'], 'en', 'kf-1');
}

it('still asks about the other price when one of the two is fixed, and what was typed stands meanwhile', function (int $of, int $other, bool $hasYes) {
    [$file] = pricedTwoYeses(hasYes: $hasYes);
    $typed = pricedFix($file, $of, 350);
    expect(pricedAsked($file))->toEqualCanonicalizing([350, $other])->and(pricedOf($file, $other)->only(['proof_state', 'replaced_at', 'verdict']))->toBe(['proof_state' => 'changed', 'replaced_at' => null, 'verdict' => null])
        ->and(array_values(array_filter(pricedPack($file, 'printer'))))->toBe([350])
        // A deal is only sure when no later yes waits.
        ->and(pricedPack($file, 'printer')['deal'])->toBe($hasYes && $of === 1200 ? 350 : null)
        // Twice is once.
        ->and(pricedFix($file, $of, 350))->toBe($typed);

    // Either answer ends it.
    pricedPick($file, $other);
    expect(pricedAsked($file))->toBeNull()->and(array_filter(pricedPack($file, 'printer')))->toBe([$hasYes ? 'deal' : 'last' => $other]);
})->with(['the one that stands' => [340, 1200], 'the one that waits' => [1200, 340]])->with(['a yes to both' => true, 'no yes' => false]);

it('gives the thing the price that waited when what was typed is not important any more', function () {
    [$file] = pricedTwoYeses(hasYes: false);
    pricedDoor($file)->notImportant((string) pricedFix($file, 340, 350));
    expect(pricedPack($file, 'printer')['last'])->toBe(1200)->and(pricedAsked($file))->toBeNull();
});

it('asks nothing when the same price was typed', function () {
    [$file] = pricedTwoYeses(hasYes: false);
    pricedFix($file, 340, 1200);
    expect(pricedPack($file, 'printer')['last'])->toBe(1200)->and(pricedAsked($file))->toBeNull();
});

it('keeps the deal while a price that waits beside it is fixed, and asks', function (bool $hasYes) {
    $file = pricedFile(User::factory()->create());
    pricedCall($file, 'printer', 'en', ['The printer is 1,200 riyals.', 'them: Okay, agreed.'], [[0, '1,200 riyals', 1]], daysAgo: 9);
    pricedCall($file, 'printer', 'en', ['This table for the printer is 340 riyals.', $hasYes ? 'them: Okay, agreed.' : 'them: Good.'], [$hasYes ? [0, '340 riyals', 1] : [0, '340 riyals']], daysAgo: 5);
    // They said that 1,200 is right after the call with the other price, and type only then.
    pricedDoor($file)->confirm(pricedOf($file, 1200)->id);
    pricedFix($file, 340, 350);
    expect(pricedOf($file, 1200)->only(['status', 'proof_state', 'replaced_at']))->toBe(['status' => 'agreed', 'proof_state' => 'ok', 'replaced_at' => null])->and(pricedAsked($file))->toBe([350, 1200]);
    $hasYes ?: expect(pricedPack($file, 'printer')['deal'])->toBe(1200);
})->with(['a yes to it' => true, 'no yes' => false]);

it('knows nothing of the price in the file of somebody else', function () {
    [$file] = pricedPair(prices: [[0, '1,200 riyals']]);
    foreach ([pricedFile($file['user']), pricedFile(User::factory()->create())] as $other) {
        pricedCall($other, 'printer', 'en', ['The printer is 900 riyals.'], [[0, '900 riyals']]);
        expect(pricedRows($other))->toBe(['printer 900 offered'])->and(pricedAsked($other))->toBeNull();
    }
    expect(pricedRows($file))->toBe(['printer 1200 offered']);
});

it('puts the question off for a day when they say "Later"', function () {
    [$file] = pricedPair();
    pricedDoor($file)->askedAbout(pricedOf($file, 340)->topic_id);
    expect(pricedAsked($file))->toBeNull()->and(pricedPack($file, 'printer')['last'])->toBe(1200);
    test()->travel(1)->days();
    expect(pricedAsked($file))->toBe([340, 1200]);
});

it('compares only sums that a thing costs: the same price is no other one, and a month is', function (string $second, string $words, array $rows) {
    [$file] = pricedPair(prices: [[0, '1,200 riyals']]);
    pricedCall($file, 'printer', 'en', [$second], [[0, $words]], daysAgo: 2);
    expect(pricedRows($file))->toBe(['printer 1200 offered', ...$rows]);
})->with([
    'said again' => ['The printer is 1,200 riyals.', '1,200 riyals', ['printer 1200 offered']],
    'said without its money' => ['The printer is 1,200.', '1,200', ['printer 1200 offered']],
    'for a month' => ['The printer is 1,200 riyals a month.', '1,200 riyals a month', ['printer 1200 offered waits']],
]);
