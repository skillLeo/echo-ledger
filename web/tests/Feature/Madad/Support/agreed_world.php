<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientTopic;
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
