<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientTopic;
use App\Models\User;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Pack\CallPack;

require_once __DIR__.'/agreed_world.php';

/*
| Calls after a page that both sides said yes to (AG-12): what is known before each, what the other side says in it, and the right
| answer, written before anything ran. AgreedInTheNextCallTest keeps the packs of `services/madad-checks/data/page_calls.json` as the
| server makes them, and `services/madad-checks/tests/pages.rs` plays these calls with the real checks. Invented people and words only.
|
| A page is only quoted, so the answers of agreedCallsForLater() cannot be given yet. They keep their right answer, word for word, for
| the day on which a page confirms a value; until then the calls are played as they were before there were pages.
*/

/**
 * `cards` as in services/madad-checks/data/cases.json. `proof`: what the card opens, each a page by its name or a call by its quote.
 *
 * @return array<string, array{world: Closure(Client, array<string, ClientTopic>, CaptureSession): mixed, lines: list<list<string>>, cards: list<string>, proof: list<array{string, string}>}>
 */
function agreedCalls(): array
{
    $old = ['The website is 4,500 riyals.', 'offer website'];
    $price = fn (Client $file, ClientTopic $website, int $riyals, string $at = '2026-12-02 10:00', string $until = 'yes', Kind $kind = Kind::Confirm, ?CaptureSession $call = null): string => agreedYesPage($file, $call, [agreedLine('price', $website, agreedMoney($riyals))], $at, $until, $kind);
    $four = fn (CaptureSession $call, ClientTopic $website) => packDeal($call, $website, 60_000, 'Four thousand five hundred for the website.', 4500);
    // The launch stood on 14 January; James asked for the 18th, and Khalid accepted it.
    $launch = function (Client $file, ClientTopic $launch): string {
        $page = agreedYesPage($file, null, [agreedLine('day', $launch, ['date' => '2027-01-14'], 'Launch')], '2026-12-02 10:00', 'sent');
        $was = now();
        test()->travelTo(packTime('2026-12-02 11:00'));
        agreedDoor($file)->press($page, fn (Page $page, int $at) => $page->ask('them', $page->fingerprint(), [['id' => 'c1', 'line' => 'day', 'kind' => 'change', 'why' => 'want', 'value' => ['date' => '2027-01-18']]], 'James', 'press-of-james', $at));
        test()->travelTo(packTime('2026-12-02 12:00'));
        agreedDoor($file)->press($page, fn (Page $page, int $at) => $page->reply(['c1' => 'accept'], $page->standing(), $at));
        test()->travelTo($was);

        return $page;
    };
    // The same change on a page of its own, which code wrote from what was said in the next call.
    $newDay = fn (Client $file, ClientTopic $launch): array => array_map(fn (string $day, string $at): string => agreedYesPage($file, null, [agreedLine('day', $launch, ['date' => $day], 'Launch')], $at), ['2027-01-14', '2027-01-18'], ['2026-12-02 10:00', '2026-12-03 10:00']);
    $day = fn (string $words): array => [['them', $words, 'statement launch']];
    // A page as people make them: a price whose name says more, a day, who does what, what is not included, a question and a term.
    $usual = fn (Client $file, array $t): string => agreedYesPage($file, null, [
        agreedLine('price', $t['website'], agreedMoney(5000), 'Website, 8 pages'), agreedLine('day', $t['launch'], ['date' => '2027-01-18'], 'Launch'),
        agreedLine('t1', null, [], more: ['group' => 'tasks', 'who' => 'me', 'label' => [], 'text' => ['en' => 'Builds the website']]),
        agreedLine('t2', null, ['date' => '2027-01-03'], more: ['group' => 'tasks', 'who' => 'them', 'label' => [], 'text' => ['en' => 'Sends the photos for the website']]),
        agreedLine('n', null, [], more: ['group' => 'not_included', 'label' => [], 'text' => ['en' => 'Texts for the website']]),
        agreedLine('q', null, [], more: ['group' => 'open', 'label' => [], 'text' => ['en' => 'Who pays for the hosting of the website?']]),
        agreedLine('c', null, [], more: ['group' => 'terms', 'label' => [], 'text' => ['en' => 'Two free changes to the website']]),
    ], '2026-12-02 10:00');
    $typed = fn (array $line): Closure => fn (Client $file, array $t, CaptureSession $call) => [$price($file, $t['website'], 5000), agreedYesPage($file, null, [$line], '2026-12-03 10:00')];
    $summary = [['document', 'Summary, version 1. James said yes.']];
    // A number of pages stands in the words of its line, because a page has no other place for it. Words are only quoted.
    $pages = function (Client $file, string $says, CaptureSession $call): void {
        $count = packTopic($file, 'page-count', 'quantity', ['en' => 'Number of pages', 'ar' => 'عدد الصفحات', 'ur' => 'صفحات کی تعداد'], ['en' => ['pages'], 'ar' => ['صفحة', 'صفحات'], 'ur' => ['صفحات']], 'user');
        packDeal($call, $count, 60_000, 'Twenty pages.', 20, ['value' => ['kind' => 'number', 'value' => 20]]);
        agreedYesPage($file, null, [agreedLine('count', $count, [], 'Number of pages', ['text' => ['en' => $says]])], '2026-12-02 10:00');
    };
    $withTax = fn (Client $file, ClientTopic $website): string => agreedYesPage($file, null, [agreedLine('price', $website, agreedMoney(5000), more: ['note' => ['en' => 'without VAT']])], '2026-12-02 10:00');
    $signed = [['document', 'Agreement, version 1. James signed.']];
    // A deal of a call opens the offer and the yes to it.
    $said = [['call', 'Five thousand for the website.'], ['call', 'Yes, agreed.']];

    return [
        'old price, summary, English' => ['world' => fn (Client $file, array $t, CaptureSession $call) => [$four($call, $t['website']), $price($file, $t['website'], 5000)],
            'lines' => [['them', ...$old]], 'cards' => ['1: 1 website: 5000 SAR > 4500 SAR'], 'proof' => $summary],
        'old price, summary, Arabic' => ['world' => fn (Client $file, array $t, CaptureSession $call) => [$four($call, $t['website']), $price($file, $t['website'], 5000)],
            'lines' => [['them', 'الموقع بأربعة آلاف وخمسمئة ريال.', 'offer website']], 'cards' => ['1: 1 website: 5000 SAR > 4500 SAR'], 'proof' => $summary],
        'old price, summary, Urdu' => ['world' => fn (Client $file, array $t, CaptureSession $call) => [$four($call, $t['website']), $price($file, $t['website'], 5000)],
            'lines' => [['them', 'ویب سائٹ چار ہزار پانچ سو ریال کی ہے۔', 'offer website']], 'cards' => ['1: 1 website: 5000 SAR > 4500 SAR'], 'proof' => $summary],
        'signed, then "okay, then 4,500" in a call' => ['world' => fn (Client $file, array $t, CaptureSession $call) => [$price($file, $t['website'], 5000, '2026-11-30 10:00', kind: Kind::Agreement), $four($call, $t['website'])],
            'lines' => [['them', ...$old]], 'cards' => ['1: 1 website: 5000 SAR > 4500 SAR'], 'proof' => $signed],
        'signed, then a summary with less' => ['world' => fn (Client $file, array $t, CaptureSession $call) => [$price($file, $t['website'], 5000, kind: Kind::Agreement), $price($file, $t['website'], 4500, '2026-12-03 10:00')],
            'lines' => [['them', ...$old]], 'cards' => ['1: 1 website: 5000 SAR > 4500 SAR'], 'proof' => $signed],
        'a newer summary, the price of the older one' => ['world' => fn (Client $file, array $t, CaptureSession $call) => [$price($file, $t['website'], 4500), $price($file, $t['website'], 5500, '2026-12-03 10:00')],
            'lines' => [['them', ...$old]], 'cards' => ['1: 1 website: 5500 SAR > 4500 SAR'], 'proof' => $summary],
        'old day after an accepted change, English' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $launch($file, $t['launch']),
            'lines' => $day('The launch is on 14 January.'), 'cards' => ['1: 1 launch: 18-1-2027 > 14-1-2027'], 'proof' => [['document', 'Summary, version 2. James said yes.']]],
        'old day after an accepted change, Arabic' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $launch($file, $t['launch']),
            'lines' => $day('الإطلاق في 14 يناير.'), 'cards' => ['1: 1 launch: 18-1-2027 > 14-1-2027'], 'proof' => [['document', 'Summary, version 2. James said yes.']]],
        'old day after an accepted change, Urdu' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $launch($file, $t['launch']),
            'lines' => $day('لانچ 14 جنوری کو ہے۔'), 'cards' => ['1: 1 launch: 18-1-2027 > 14-1-2027'], 'proof' => [['document', 'Summary, version 2. James said yes.']]],
        'two prices on one page' => ['world' => fn (Client $file, array $t, CaptureSession $call) => agreedYesPage($file, null, [agreedLine('price', $t['website'], agreedMoney(5000)), agreedLine('logo', $t['logo'], agreedMoney(500), 'Logo')], '2026-12-02 10:00'),
            'lines' => [['them', 'The logo is 400 riyals.', 'offer logo']], 'cards' => ['1: 1 logo: 500 SAR > 400 SAR'], 'proof' => $summary],
        'a page that was only sent, over a deal of a call' => ['world' => fn (Client $file, array $t, CaptureSession $call) => [packDeal($call, $t['website'], 60_000, 'Five thousand for the website.', 5000), $price($file, $t['website'], 4000, until: 'sent')],
            'lines' => [['them', ...$old]], 'cards' => ['1: 1 website: 5000 riyal > 4500 riyal'], 'proof' => $said],
        'the pages are switched off' => ['world' => fn (Client $file, array $t, CaptureSession $call) => [packDeal($call, $t['website'], 60_000, 'Five thousand for the website.', 5000), $price($file, $t['website'], 5500), pageSwitch(false)],
            'lines' => [['them', ...$old]], 'cards' => ['1: 1 website: 5000 riyal > 4500 riyal'], 'proof' => $said],
        'the agreed price again' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $price($file, $t['website'], 5000),
            'lines' => [['them', 'The website is 5,000 riyals.', 'offer website']], 'cards' => [], 'proof' => []],
        'the agreed day again' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $newDay($file, $t['launch']),
            'lines' => $day('The launch is on 18 January.'), 'cards' => [], 'proof' => []],
        'the day of an accepted change again' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $launch($file, $t['launch']),
            'lines' => $day('The launch is on 18 January.'), 'cards' => [], 'proof' => []],
        'a draft' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $price($file, $t['website'], 5000, until: 'draft'), 'lines' => [['them', ...$old]], 'cards' => [], 'proof' => []],
        'only sent' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $price($file, $t['website'], 5000, until: 'sent'), 'lines' => [['them', ...$old]], 'cards' => [], 'proof' => []],
        'James said no' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $price($file, $t['website'], 5000, until: 'no'), 'lines' => [['them', ...$old]], 'cards' => [], 'proof' => []],
        'James asks for another price' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $price($file, $t['website'], 5000, until: 'changes'), 'lines' => [['them', ...$old]], 'cards' => [], 'proof' => []],
        'taken back' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $price($file, $t['website'], 5000, until: 'back'), 'lines' => [['them', ...$old]], 'cards' => [], 'proof' => []],
        'James said it, nobody agreed' => ['world' => fn (Client $file, array $t, CaptureSession $call) => packSaid($call, $t['website'], 60_000, 'I agreed to five thousand.', ['value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'SAR']]),
            'lines' => [['them', ...$old]], 'cards' => [], 'proof' => []],
        'the page of another client' => ['world' => function (Client $file, array $t, CaptureSession $call) use ($price): void {
            $other = Client::factory()->create(['user_id' => $file->user_id, 'workspace_id' => $file->workspace_id, 'name' => 'Sara', 'kind' => 'client']);
            $price($other, packTopic($other, 'website', 'price', ['en' => 'Website']), 5000);
        }, 'lines' => [['them', ...$old]], 'cards' => [], 'proof' => []],
        'the page of another person' => ['world' => function (Client $file, array $t, CaptureSession $call) use ($price): void {
            $other = Client::factory()->create(['user_id' => User::factory()->create()->id, 'name' => $file->name, 'kind' => 'client']);
            $price($other, packTopic($other, 'website', 'price', ['en' => 'Website']), 5000);
        }, 'lines' => [['them', ...$old]], 'cards' => [], 'proof' => []],
        'the older number of pages' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $pages($file, '25 pages', $call),
            'lines' => [['them', 'The website has 20 pages.', 'statement page-count']], 'cards' => ['1: 1 page-count: 25 > 20'], 'proof' => $summary],
        'the number of pages of a page again' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $pages($file, '25 pages', $call),
            'lines' => [['them', 'The website has 25 pages.', 'statement page-count']], 'cards' => [], 'proof' => []],
        'a number of pages that nobody can compare' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $pages($file, 'as many as the menu needs', $call),
            'lines' => [['them', 'The website has 25 pages.', 'statement page-count']], 'cards' => [], 'proof' => []],
        'another price, the page says without VAT' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $withTax($file, $t['website']),
            'lines' => [['them', ...$old]], 'cards' => ['1: 1 website: 5000 SAR > 4500 SAR'], 'proof' => $summary],
        'a late yes to the older price' => ['world' => function (Client $file, array $t, CaptureSession $call) use ($price): void {
            $late = $price($file, $t['website'], 5000, until: 'sent');
            $price($file, $t['website'], 5500, '2026-12-03 10:00');
            $was = now();
            test()->travelTo(packTime('2026-12-05 10:00'));
            agreedAnswer($file, $late, 'yes');
            test()->travelTo($was);
        }, 'lines' => [['them', 'The website is 5,000 riyals.', 'offer website']], 'cards' => ['1: 1 website: 5500 SAR > 5000 SAR'], 'proof' => $summary],
        'the owner gave the line of the price another name' => ['world' => fn (Client $file, array $t, CaptureSession $call) => [$price($file, $t['website'], 5000),
            agreedYesPage($file, null, [agreedLine('price', $t['website'], agreedMoney(300), 'Hosting')], '2026-12-03 10:00')], 'lines' => [['them', ...$old]], 'cards' => [], 'proof' => []],
        'a newer page has the price only in words' => ['world' => fn (Client $file, array $t, CaptureSession $call) => [$price($file, $t['website'], 5000),
            agreedYesPage($file, null, [agreedLine('price', $t['website'], [], 'Website', ['text' => ['en' => '4500 for everything']])], '2026-12-03 10:00')], 'lines' => [['them', 'The website is 5,000 riyals.', 'offer website']], 'cards' => [], 'proof' => []],
        'the page has no "a month" and its call had' => ['world' => fn (Client $file, array $t, CaptureSession $call) => [packDeal($call, $t['website'], 60_000, 'Five thousand a month.', 5000, ['value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'riyal', 'per' => 'month']]),
            $price($file, $t['website'], 5000, call: $call)], 'lines' => [['them', ...$old]], 'cards' => [], 'proof' => []],
        'its call was deleted for good' => ['world' => function (Client $file, array $t, CaptureSession $call) use ($price): void {
            $price($file, $t['website'], 5000, call: $call);
            $call->forceDelete();
        }, 'lines' => [['them', ...$old]], 'cards' => ['1: 1 website: 5000 SAR > 4500 SAR'], 'proof' => $summary],
        'its call was filed elsewhere' => ['world' => function (Client $file, array $t, CaptureSession $call) use ($price): void {
            $price($file, $t['website'], 5000, call: $call);
            $call->update(['client_id' => Client::factory()->create(['user_id' => $file->user_id, 'workspace_id' => $file->workspace_id, 'name' => 'Sara'])->id]);
        }, 'lines' => [['them', ...$old]], 'cards' => [], 'proof' => []],
        'old day, a newer page, English' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $newDay($file, $t['launch']),
            'lines' => $day('The launch is on 14 January.'), 'cards' => ['1: 1 launch: 18-1-2027 > 14-1-2027'], 'proof' => $summary],
        'old day, a newer page, Arabic' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $newDay($file, $t['launch']),
            'lines' => $day('الإطلاق في 14 يناير.'), 'cards' => ['1: 1 launch: 18-1-2027 > 14-1-2027'], 'proof' => $summary],
        'old day, a newer page, Urdu' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $newDay($file, $t['launch']),
            'lines' => $day('لانچ 14 جنوری کو ہے۔'), 'cards' => ['1: 1 launch: 18-1-2027 > 14-1-2027'], 'proof' => $summary],
        'old price, a page as people make them, English' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $usual($file, $t),
            'lines' => [['them', ...$old]], 'cards' => ['1: 1 website: 5000 SAR > 4500 SAR'], 'proof' => $summary],
        'old price, a page as people make them, Arabic' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $usual($file, $t),
            'lines' => [['them', 'الموقع بأربعة آلاف وخمسمئة ريال.', 'offer website']], 'cards' => ['1: 1 website: 5000 SAR > 4500 SAR'], 'proof' => $summary],
        'old price, a page as people make them, Urdu' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $usual($file, $t),
            'lines' => [['them', 'ویب سائٹ چار ہزار پانچ سو ریال کی ہے۔', 'offer website']], 'cards' => ['1: 1 website: 5000 SAR > 4500 SAR'], 'proof' => $summary],
        'old day, a page as people make them' => ['world' => fn (Client $file, array $t, CaptureSession $call) => $usual($file, $t),
            'lines' => $day('The launch is on 14 January.'), 'cards' => ['1: 1 launch: 18-1-2027 > 14-1-2027'], 'proof' => $summary],
        'the owner typed "New price" on a newer page' => ['world' => $typed(agreedLine('x', null, agreedMoney(4500), 'New price')),
            'lines' => [['them', ...$old]], 'cards' => [], 'proof' => []],
        'the owner typed "Total" on a newer page, and the older price again' => ['world' => $typed(agreedLine('x', null, agreedMoney(4500), 'Total')),
            'lines' => [['them', 'The website is 5,000 riyals.', 'offer website']], 'cards' => [], 'proof' => []],
        'a newer page has a first payment beside the name' => ['world' => fn (Client $file, array $t, CaptureSession $call) => [$price($file, $t['website'], 5000),
            agreedYesPage($file, null, [agreedLine('price', $t['website'], agreedMoney(2000), more: ['text' => ['en' => 'First payment']])], '2026-12-03 10:00')],
            'lines' => [['them', 'The website is 5,000 riyals.', 'offer website']], 'cards' => [], 'proof' => []],
    ];
}

/** @return array<string, string> the calls above whose right answer needs a value of a page, with the reason */
function agreedCallsForLater(): array
{
    return [
        ...array_fill_keys([
            'old price, summary, English',
            'old price, summary, Arabic',
            'old price, summary, Urdu',
            'signed, then "okay, then 4,500" in a call',
            'signed, then a summary with less',
            'a newer summary, the price of the older one',
            'old day after an accepted change, English',
            'old day after an accepted change, Arabic',
            'old day after an accepted change, Urdu',
            'two prices on one page',
            'the older number of pages',
            'another price, the page says without VAT',
            'a late yes to the older price',
            'its call was deleted for good',
            'old day, a newer page, English',
            'old day, a newer page, Arabic',
            'old day, a newer page, Urdu',
            'old price, a page as people make them, English',
            'old price, a page as people make them, Arabic',
            'old price, a page as people make them, Urdu',
            'old day, a page as people make them',
        ], 'The right price, day or number stands only on the page, and a page is only quoted.'),
        ...array_fill_keys([
            'the number of pages of a page again',
            'a number of pages that nobody can compare',
            'the page has no "a month" and its call had',
        ], 'The page says something newer than the call, and a page is only quoted: the check still knows the call alone.'),
    ];
}

/** The pack before the call [$name], as the server makes it; ids that are new in each run are counted. */
function agreedCallPack(string $name): array
{
    $file = agreedCallFile($name);
    $pack = str_replace($file->id, 'p_test', (string) json_encode(CallPack::of($file->fresh()), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $ids = [];
    $pack = preg_replace_callback('/\b[0-9a-hjkmnp-tv-z]{26}\b/', function (array $id) use (&$ids): string {
        return $ids[$id[0]] ??= 'id-'.(count($ids) + 1);
    }, $pack);

    return [...json_decode((string) $pack, true, flags: JSON_THROW_ON_ERROR), 'version' => 1, 'workspace_id' => 1, 'user_id' => 1];
}

/** The project of James as it is before the call [$name], and with [$ten] with ten agreed pages more, which say something else. */
function agreedCallFile(string $name, bool $ten = false): Client
{
    pageSwitch(true);
    test()->travelTo(packTime('2026-12-22 11:00'));
    $person = User::factory()->create(['name' => 'Khalid', 'timezone' => 'Asia/Riyadh']);
    $file = Client::factory()->create(['user_id' => $person->id, 'name' => 'James', 'kind' => 'client']);
    $topics = [
        'website' => packTopic($file, 'website', 'price', ['en' => 'Website', 'ar' => 'الموقع', 'ur' => 'ویب سائٹ'], ['en' => ['website', 'site'], 'ar' => ['الموقع'], 'ur' => ['ویب سائٹ']], 'user'),
        'launch' => packTopic($file, 'launch', 'date', ['en' => 'Launch', 'ar' => 'الإطلاق', 'ur' => 'لانچ'], ['en' => ['launch'], 'ar' => ['الإطلاق'], 'ur' => ['لانچ']], 'user'),
        'logo' => packTopic($file, 'logo', 'price', ['en' => 'Logo', 'ar' => 'الشعار', 'ur' => 'لوگو'], ['en' => ['logo'], 'ar' => ['الشعار'], 'ur' => ['لوگو']], 'user'),
    ];
    $call = packCall($file, '2026-12-01 15:00');
    if ($ten) {
        agreedTenPages($file, $topics, $call);
    }
    agreedCalls()[$name]['world']($file, $topics, $call);

    return $file;
}

/**
 * Every project that is compared with version 99, each with ten agreed pages: the one before each of the calls above, that of the tests
 * of the pack (doubts, promises, rules, a paper) and that of design picture 63.
 *
 * @return array<string, Closure(): Client>
 */
function agreedProjects(): array
{
    $calls = array_keys(agreedCalls());

    return [
        ...array_combine($calls, array_map(static fn (string $name): Closure => static fn (): Client => agreedCallFile($name, ten: true), $calls)),
        'the project of the tests of the pack' => static function (): Client {
            pageSwitch(true);
            $story = packStory();
            agreedTenPages($story['file'], $story['topics'], $story['calls']['first']);

            return $story['file'];
        },
        'the project of design picture 63' => static function (): Client {
            pageSwitch(true);
            $story = agreedStory();
            agreedTenPages($story['file'], $story['topics'], $story['calls']['first']);

            return $story['file'];
        },
    ];
}
