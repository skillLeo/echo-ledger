<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFact;
use App\Models\ClientTopic;
use App\Models\User;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\OpenPoints;
use App\Services\Madad\Pack\BeforeCall;
use App\Services\Madad\Pack\CallPack;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\People;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\TwoValues;
use Illuminate\Support\Str;

require_once __DIR__.'/pack_world.php';
require_once __DIR__.'/page_world.php';

/*
| Pages after a call that both sides said yes to, beside what was said in calls (AG-12). Khalid is the person, James the other side;
| every name, price and day is invented.
*/

/**
 * A line of a page: agreedLine('price', $topic, ['money' => 500000, 'unit' => 'SAR'], 'Website').
 *
 * @param  array<string, mixed>  $value
 * @param  array<string, mixed>  $more
 * @return array<string, mixed>
 */
function agreedLine(string $id, ClientTopic|string|null $topic, array $value = [], string $label = 'Website', array $more = []): array
{
    return array_filter(['id' => $id, 'group' => 'price_dates', 'topic' => $topic instanceof ClientTopic ? $topic->id : $topic, 'label' => ['en' => $label], 'value' => $value, ...$more],
        static fn (mixed $part): bool => $part !== null && $part !== []);
}

/** @return array<string, mixed> 5,000 SAR as a page keeps it */
function agreedMoney(int $riyals): array
{
    return ['money' => $riyals * 100, 'unit' => 'SAR'];
}

/**
 * A page with these lines, made from [$call] at [$at] of the clock in Riyadh and, unless [$until] says otherwise, answered with yes
 * one hour later. [$until] is 'draft', 'sent', 'changes', 'no', 'back' or 'yes'.
 *
 * @param  list<array<string, mixed>>  $points
 */
function agreedYesPage(Client $file, ?CaptureSession $call, array $points, string $at, string $until = 'yes', Kind $kind = Kind::Confirm): string
{
    $was = now();
    test()->travelTo(packTime($at));
    $door = agreedDoor($file);
    $page = $door->addPage(['title' => ['en' => 'New website'], 'call' => ['day' => '2026-12-01', 'time' => '15:12', 'zone' => 'Asia/Riyadh'],
        'people' => [['id' => 'me', 'name' => ['en' => 'Khalid']], ['id' => 'them', 'name' => ['en' => 'James']]], 'points' => $points], 'me', ['them'], $kind, $call?->id);
    if ($until !== 'draft') {
        // Whoever asks for a signature signs first.
        $door->press($page, fn (Page $page, int $at) => [$kind === Kind::Agreement ? $page->sign('me', $page->fingerprint(), 'Khalid', Str::random(12), $at, codeOk: true) : null, $page->send($page->fingerprint(), $at)]);
    }
    if (! in_array($until, ['draft', 'sent'], true)) {
        test()->travelTo(packTime($at)->addHour());
        agreedAnswer($file, $page, $until, $kind);
    }
    test()->travelTo($was);

    return $page;
}

/** What James (or, for 'back', Khalid) presses on [$page] now. */
function agreedAnswer(Client $file, string $page, string $what, Kind $kind = Kind::Confirm): void
{
    agreedDoor($file)->press($page, fn (Page $page, int $at) => match ($what) {
        'yes' => $kind === Kind::Agreement ? $page->sign('them', $page->fingerprint(), 'James', Str::random(12), $at, codeOk: true) : $page->yes('them', $page->fingerprint(), 'James', Str::random(12), $at),
        'no' => $page->no('them', $page->fingerprint(), 'talk first', Str::random(12), $at),
        'changes' => $page->ask('them', $page->fingerprint(), [['id' => 'c1', 'line' => $page->body()['points'][0]['id'], 'kind' => 'change', 'why' => 'want', 'value' => agreedMoney(4500)]], 'James', Str::random(12), $at),
        'back' => $page->takeBack($at),
    });
}

function agreedDoor(Client $file): ProjectFacts
{
    return ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id);
}

/**
 * The story of design pictures 62 and 63: a price from a call on 1 December, a summary whose day James changed on 5 January, the
 * agreement that both signed after it, and 4,500 in a call five days later. The clock stands on 12 January 2027.
 *
 * @return array{person: User, file: Client, topics: array<string, ClientTopic>, calls: array<string, CaptureSession>, summary: string, agreement: string, later: ClientFact}
 */
function agreedStory(?User $person = null, array $more = []): array
{
    test()->travelTo(packTime('2027-01-12 11:00'));
    $person ??= User::factory()->create(['name' => 'Khalid', 'timezone' => 'Asia/Riyadh']);
    $file = Client::factory()->create(['user_id' => $person->id, 'name' => 'James · Harbor Foods', 'kind' => 'client', ...$more]);
    $topics = [
        'website' => packTopic($file, 'website', 'price', ['en' => 'Website price', 'ar' => 'سعر الموقع', 'ur' => 'ویب سائٹ کی قیمت']),
        'live' => packTopic($file, 'go-live', 'date', ['en' => 'Go live', 'ar' => 'الإطلاق', 'ur' => 'لانچ']),
        'logo' => packTopic($file, 'logo-payment', 'promise', ['en' => 'Logo payment', 'ar' => 'دفعة الشعار', 'ur' => 'لوگو کی ادائیگی']),
        'pages' => packTopic($file, 'page-count', 'quantity', ['en' => 'Number of pages', 'ar' => 'عدد الصفحات', 'ur' => 'صفحات کی تعداد']),
    ];
    $calls = ['first' => packCall($file, '2026-12-01 15:00'), 'second' => packCall($file, '2027-01-05 15:00'), 'third' => packCall($file, '2027-01-10 10:00')];
    packDeal($calls['first'], $topics['website'], 872_000, 'Five thousand riyals for the website.', 5000);
    packDeal($calls['first'], $topics['pages'], 550_000, 'Twenty pages.', 20, ['value' => ['kind' => 'number', 'value' => 20]]);
    packSaid($calls['second'], $topics['live'], 300_000, 'We go live on Thursday the fourteenth.', ['status' => 'accepted', 'said_by' => 'me', 'value' => ['kind' => 'weekday', 'value' => 'thursday', 'due' => '2027-01-14'],
        'answer' => ['said_by' => 'them', 'quote' => 'Yes, agreed.', 'start_ms' => 304_000, 'end_ms' => 305_000]]);

    $title = ['en' => 'New website for Harbor Foods', 'ar' => 'موقع جديد لشركة هاربور فودز', 'ur' => 'ہاربر فوڈز کی نئی ویب سائٹ'];
    $names = [['id' => 'me', 'name' => ['en' => 'Khalid', 'ar' => 'خالد', 'ur' => 'خالد']], ['id' => 'them', 'name' => ['en' => 'James', 'ar' => 'جيمس', 'ur' => 'جیمز']]];
    $label = static fn (string $topic): array => ['label' => $topics[$topic]->names];
    $points = [
        agreedLine('price', $topics['website'], agreedMoney(5000), more: $label('website')),
        agreedLine('live', $topics['live'], ['date' => '2027-01-14'], more: $label('live')),
        agreedLine('logo', $topics['logo'], ['date' => '2027-01-15'], more: ['group' => 'tasks', 'who' => 'them', 'text' => ['en' => 'Pays for the logo', 'ar' => 'يدفع ثمن الشعار', 'ur' => 'لوگو کی رقم دیں گے'], ...$label('logo')]),
    ];
    $door = agreedDoor($file);
    $body = ['title' => $title, 'call' => ['day' => '2027-01-05', 'time' => '15:00', 'zone' => 'Asia/Riyadh'], 'people' => $names, 'points' => $points];
    test()->travelTo(packTime('2027-01-05 15:31'));
    $summary = $door->addPage($body, 'me', ['them'], Kind::Confirm, $calls['second']->id);
    $door->press($summary, fn (Page $page, int $at) => $page->send($page->fingerprint(), $at));
    test()->travelTo(packTime('2027-01-05 15:36'));
    $door->press($summary, fn (Page $page, int $at) => $page->ask('them', $page->fingerprint(), [['id' => 'c1', 'line' => 'live', 'kind' => 'change', 'why' => 'want', 'value' => ['date' => '2027-01-18']]], 'James', Str::random(12), $at));
    test()->travelTo(packTime('2027-01-05 15:40'));
    $door->press($summary, fn (Page $page, int $at) => $page->reply(['c1' => 'accept'], $page->standing(), $at));

    test()->travelTo(packTime('2027-01-05 16:10'));
    $agreement = $door->addPage([...$body, 'points' => $door->page($summary)->agreedBody()['points']], 'me', ['them'], Kind::Agreement, $calls['second']->id);
    $door->press($agreement, fn (Page $page, int $at) => [$page->sign('me', $page->fingerprint(), 'Khalid', Str::random(12), $at, codeOk: true), $page->send($page->fingerprint(), $at)]);
    test()->travelTo(packTime('2027-01-05 16:22'));
    agreedAnswer($file, $agreement, 'yes', Kind::Agreement);
    test()->travelTo(packTime('2027-01-12 11:00'));
    $later = packSaid($calls['third'], $topics['website'], 60_000, 'Can we say four thousand five hundred?', ['status' => 'offered', 'said_by' => 'them', 'verdict' => 'right', 'confirmed_at' => now(), 'value' => ['kind' => 'amount', 'value' => 4500, 'unit' => 'riyal']]);

    return compact('person', 'file', 'topics', 'calls', 'summary', 'agreement', 'later');
}

/**
 * Ten pages that both sides said yes to, one an agreement that both signed, and on one more James asks for another price. Each says
 * something else than the calls did: other prices, days and tasks of the same things, lines that a person typed, a line under a wrong
 * name, a price only in words. [$call] is the call that some of them are from.
 *
 * @param  array<string, ClientTopic>  $topics  the things of the calls
 */
function agreedTenPages(Client $file, array $topics, CaptureSession $call): void
{
    $website = $topics['website'];
    $other = $topics['logo'];
    $pages = [
        [agreedLine('a', $website, agreedMoney(7100))],
        [agreedLine('a', $website, agreedMoney(7200)), agreedLine('b', $other, agreedMoney(700), 'Logo')],
        [agreedLine('a', $website, ['date' => '2027-01-29'], 'Launch')],
        [agreedLine('a', $website, agreedMoney(7300), more: ['note' => ['en' => 'without VAT']])],
        [agreedLine('a', null, agreedMoney(7400), 'New price')],
        [agreedLine('a', $other, agreedMoney(7500), 'Website')],
        [agreedLine('a', $website, [], more: ['text' => ['en' => '7600 for everything']])],
        [agreedLine('a', $other, ['date' => '2026-12-23'], more: ['group' => 'tasks', 'who' => 'them', 'text' => ['en' => 'Pays for the logo'], 'label' => ['en' => 'Logo']])],
        [agreedLine('a', $website, agreedMoney(7700)), agreedLine('b', null, [], more: ['group' => 'not_included', 'label' => [], 'text' => ['en' => 'The website, 7,800']])],
    ];
    foreach ($pages as $n => $lines) {
        agreedYesPage($file, $n % 3 === 0 ? $call : null, $lines, '2026-12-'.(10 + $n).' 09:00');
    }
    agreedYesPage($file, $call, [agreedLine('a', $website, agreedMoney(7900))], '2026-12-19 09:00', kind: Kind::Agreement);
    agreedYesPage($file, null, [agreedLine('a', $website, agreedMoney(8000))], '2026-12-20 09:00', 'changes');
}

/**
 * Everything that the calls of [$file] say, through each door that gives it to somebody: the pack of the next call, the page before it,
 * the facts, the deals, the questions and People & projects. The quote of a page and its names are left out, and every id that is new in
 * a run is counted, so two runs can be compared letter by letter.
 *
 * @return array<string, string> each as JSON
 */
function agreedKnowledge(Client $file): array
{
    $file = $file->fresh();
    $known = Known::of($file);
    $pack = CallPack::of($file);
    $names = array_values(array_filter($pack['names'] ?? [], static fn (array $name): bool => preg_match('/^n-(yes|page)\d+$/', $name['id']) === 0));
    $all = [
        // The number of a pack is the moment of the last change; its format is asked for elsewhere.
        'pack' => [...array_diff_key($pack, ['page' => 0]), 'names' => $names, 'version' => 1, 'pack' => ''],
        'before' => array_diff_key(BeforeCall::of($file), ['agreed_page' => 0]),
        'topics' => array_values($known->topics), 'facts' => $known->facts, 'doubts' => $known->doubts, 'replaced' => $known->replaced, 'deals' => array_values($known->deals),
        'promises' => $known->promises(), 'open' => (new OpenPoints($known->facts))->all(now()->toDateString()), 'question' => TwoValues::ask($known),
        'counts' => ProjectFacts::countsFor((int) $file->workspace_id, (int) $file->user_id), 'person' => People::one($file), 'people' => People::all((int) $file->workspace_id, (int) $file->user_id),
    ];
    $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
    [$ids, $rows] = [[], ['c' => [], 'k' => []]];

    return array_map(static function (mixed $one) use (&$ids, &$rows, $flags): string {
        $says = (string) preg_replace('/"(workspace_id|user_id)":\d+/', '"$1":1', (string) json_encode($one, $flags));
        // The name of a contact and of a word carries the number of its row, and on MariaDB these count on from test to test.
        $says = (string) preg_replace_callback('/"n-([ck])(\d+)"/', static function (array $row) use (&$rows): string {
            $rows[$row[1]][$row[2]] ??= count($rows[$row[1]]) + 1;

            return "\"n-{$row[1]}{$rows[$row[1]][$row[2]]}\"";
        }, $says);

        return (string) preg_replace_callback('/\b[0-9a-hjkmnp-tv-z]{26}\b/', static function (array $id) use (&$ids): string {
            return $ids[$id[0]] ??= 'id-'.(count($ids) + 1);
        }, $says);
    }, $all);
}
