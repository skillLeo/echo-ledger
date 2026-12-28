<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\ClientFact;
use App\Models\User;
use App\Services\ActivityFeed;
use App\Services\InterfaceFlags;
use App\Services\Madad\Agreed\AgreedDays;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Pack\CallPack;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Support/agreed_world.php';

/*
| The bell of a day that stands on a page both sides said yes to (AG-12): once, on that day, in the daytime of its owner, with no
| name, no price and no word of the page.
*/

beforeEach(function (): void {
    madadOpen(base_path('routes/madad'));
    test()->travelTo(packTime('2027-01-08 11:00'));
    pageSwitch(true);
    madadFlag(InterfaceFlags::MD_SIGN, true);
    Mail::fake();
    Queue::fake();
    $this->person = User::factory()->create(['timezone' => 'Asia/Riyadh']);
    $this->file = Client::factory()->create(['user_id' => $this->person->id, 'name' => 'James · Harbor Foods']);
    $this->website = packTopic($this->file, 'website', 'price', ['en' => 'Website']);
    $this->design = packTopic($this->file, 'design', 'promise', ['en' => 'First design']);
    $this->task = fn (string $day, string $who = 'me'): array => [agreedLine('design', $this->design, ['date' => $day], 'First design', ['group' => 'tasks', 'who' => $who, 'text' => ['en' => 'Shows the first design']]),
        agreedLine('price', $this->website, agreedMoney(5000))];
    $this->bells = fn (?User $user = null) => ($user ?? $this->person)->notifications()->get()->filter(fn (DatabaseNotification $one): bool => ActivityFeed::kindOf($one) === ActivityFeed::PAGE_WAITS)->values();
    $this->ring = fn (string $at): int => tap(app(AgreedDays::class), fn () => test()->travelTo(packTime($at)))->ring();
});

it('does not ring for a signed page while signing is switched off: it would lead nowhere', function (bool $isOn) {
    madadFlag(InterfaceFlags::MD_SIGN, $isOn);
    $page = agreedYesPage($this->file, null, ($this->task)('2027-01-10'), '2027-01-05 15:00', kind: Kind::Agreement);
    expect(($this->ring)('2027-01-10 09:25'))->toBe((int) $isOn)->and(array_map(fn ($one): string => (string) json_encode($one->data, JSON_UNESCAPED_SLASHES), ($this->bells)()->all()))->each->toContain("/madad/pages/{$page}/send");
})->with(['on' => true, 'off' => false]);

it('rings once on the day, in the daytime, and leads to the page', function () {
    $page = agreedYesPage($this->file, null, ($this->task)('2027-01-10'), '2027-01-05 15:00');
    expect([($this->ring)('2027-01-09 12:25'), ($this->ring)('2027-01-10 00:25'), ($this->ring)('2027-01-10 07:25')])->toBe([0, 0, 0])
        ->and([($this->ring)('2027-01-10 08:25'), ($this->ring)('2027-01-10 09:25')])->toBe([1, 0]);
    // Also when the server forgot that it has looked, and on the day after.
    Cache::flush();
    expect([($this->ring)('2027-01-10 10:25'), ($this->ring)('2027-01-11 10:25')])->toBe([0, 0]);

    $bell = ($this->bells)();
    expect($bell)->toHaveCount(1)->and(json_encode($bell[0]->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))->toContain("/madad/pages/{$page}/answer")->toContain('A day that you both agreed on is today')
        ->not->toContain('James')->not->toContain('Harbor')->not->toContain('design')->not->toContain('5,000')->not->toContain('5000');
    Mail::assertNothingOutgoing();
});

it('rings by the clock of the owner', function () {
    $this->person->forceFill(['timezone' => 'America/New_York'])->save();
    agreedYesPage($this->file, null, ($this->task)('2027-01-10'), '2027-01-05 15:00');
    // 08:25 in Riyadh is 00:25 in New York.
    expect([($this->ring)('2027-01-10 08:25'), ($this->ring)('2027-01-10 15:25'), ($this->ring)('2027-01-10 16:25')])->toBe([0, 0, 1]);
});

it('says nothing of a page that is not agreed, of an open question, or while the pages are switched off', function (string $until) {
    agreedYesPage($this->file, null, ($this->task)('2027-01-10'), '2027-01-05 15:00', $until);
    expect(($this->ring)('2027-01-10 09:25'))->toBe(0)->and(($this->bells)())->toHaveCount(0);
})->with(['draft', 'sent', 'changes', 'no', 'back']);

it('says nothing when the switch is off, when its owner leaves, when the task is done, or when a newer page has another day', function (Closure $then) {
    agreedYesPage($this->file, null, ($this->task)('2027-01-10'), '2027-01-05 15:00');
    $then->call($this);
    expect(($this->ring)('2027-01-10 09:25'))->toBe(0)->and(($this->bells)())->toHaveCount(0);
})->with([
    'switch off' => [fn () => pageSwitch(false)],
    'owner leaves' => [fn () => $this->person->forceFill(['deletes_at' => now()->addDays(7)])->save()],
    'suspended' => [fn () => $this->person->forceFill(['suspended_at' => now()])->save()],
    'done' => [fn () => packSaid(packCall($this->file, '2027-01-07 10:00'), $this->design, 60_000, 'I showed you the first design.', ['said_by' => 'me', 'outcome' => 'kept', 'verdict' => 'right', 'confirmed_at' => now()])],
    'another day' => [fn () => agreedYesPage($this->file, null, ($this->task)('2027-01-20'), '2027-01-07 15:00')],
    'call moved' => [function () {
        $call = packCall($this->file, '2027-01-06 10:00');
        DB::table('client_agreements')->update(['capture_session_id' => $call->id]);
        $call->update(['client_id' => Client::factory()->create(['user_id' => $this->person->id, 'workspace_id' => $this->file->workspace_id])->id]);
    }],
    'project deleted' => [fn () => $this->file->delete()],
]);

it('still rings when a program heard that it was done or called off, and nobody has looked at that', function (array $heard) {
    agreedYesPage($this->file, null, ($this->task)('2027-01-10'), '2027-01-05 15:00');
    $fact = packSaid(packCall($this->file, '2027-01-07 10:00'), $this->design, 60_000, 'I showed you the first design.', ['said_by' => 'me', ...$heard]);
    expect(array_column(CallPack::of($this->file->fresh())['due'] ?? [], 'due'))->toBe(['2027-01-10'])->and(($this->ring)('2027-01-10 09:25'))->toBe(1);

    // The person said Right: then it is over.
    $fact->update(['verdict' => 'right', 'confirmed_at' => now()]);
    expect(CallPack::of($this->file->fresh())['due'] ?? [])->toBe([]);
})->with(['done' => [['outcome' => 'kept']], 'called off' => [['value' => ['kind' => 'scope', 'value' => 'cancelled']]]]);

it('rings once for a day that stands on the summary and on the agreement, and goes on when one page cannot be read', function () {
    agreedYesPage($this->file, null, ($this->task)('2027-01-10'), '2027-01-05 15:00');
    $signed = agreedYesPage($this->file, null, ($this->task)('2027-01-10'), '2027-01-05 17:00', kind: Kind::Agreement);
    $other = User::factory()->create(['timezone' => 'Asia/Riyadh']);
    $broken = Client::factory()->create(['user_id' => $other->id]);
    $theirs = agreedYesPage($broken, null, [agreedLine('live', packTopic($broken, 'go-live', 'date', ['en' => 'Go live']), ['date' => '2027-01-10'], 'Go live')], '2027-01-05 15:00');
    DB::table('client_agreement_events')->where('agreement_id', $theirs)->where('what', 'yes')->update(['hash' => str_repeat('0', 64)]);

    expect(($this->ring)('2027-01-10 09:25'))->toBe(1)->and(($this->bells)())->toHaveCount(1)->and(json_encode(($this->bells)()[0]->data, JSON_UNESCAPED_SLASHES))->toContain("/madad/pages/{$signed}/send")
        ->and(($this->bells)($other))->toHaveCount(0)->and(ClientFact::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('looks once an hour, only while Madad is open', function () {
    app()->forgetInstance(Schedule::class);
    expect(collect(app(Schedule::class)->events())->sole(fn (ScheduledEvent $event): bool => $event->description === 'madad-agreed-days')->expression)->toBe('25 * * * *');
    config(['madad.open' => false]);
    app()->forgetInstance(Schedule::class);
    expect(collect(app(Schedule::class)->events())->filter(fn (ScheduledEvent $event): bool => $event->description === 'madad-agreed-days'))->toHaveCount(0);
});
