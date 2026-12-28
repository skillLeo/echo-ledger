<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFact;
use App\Models\ClientTopic;
use App\Models\User;
use App\Services\Madad\Agreed\Body;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\ProjectFacts;
use Illuminate\Support\Str;

require_once __DIR__.'/pack_world.php';
require_once __DIR__.'/page_world.php';

/*
| Pages after a call that both sides said yes to, beside what was said in calls (AG-12). Khalid is the person, James the other side;
| every name, price and day is invented.
*/

/**
 * A line of a page: agreedLine('price', $topic, ['money' => 500000, 'unit' => 'SAR'], 'Website'). With a topic it is as code wrote it from
 * words of a call; agreedTyped is the same line after a person changed it.
 *
 * @param  array<string, mixed>  $value
 * @param  array<string, mixed>  $more
 * @return array<string, mixed>
 */
function agreedLine(string $id, ClientTopic|string|null $topic, array $value = [], string $label = 'Website', array $more = []): array
{
    $line = array_filter(['id' => $id, 'group' => 'price_dates', 'topic' => $topic instanceof ClientTopic ? $topic->id : $topic, 'label' => ['en' => $label], 'value' => $value, ...$more],
        static fn (mixed $part): bool => $part !== null && $part !== []);

    return [...$line, ...($topic === null ? [] : ['made' => Body::mark($line)])];
}

/**
 * [$line] as it is after a person typed something else into it: its mark is that of the words before.
 *
 * @param  array<string, mixed>  $line
 * @param  array<string, mixed>  $now
 * @return array<string, mixed>
 */
function agreedTyped(array $line, array $now): array
{
    return array_filter([...$line, ...$now], static fn (mixed $part): bool => $part !== null && $part !== []);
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
