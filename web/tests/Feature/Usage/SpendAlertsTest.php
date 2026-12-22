<?php

declare(strict_types=1);

use App\Mail\CostAlertMail;
use App\Mail\SpendAlertMail;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\SettingsRepository;
use App\Services\Usage\CostAlerts;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * The hourly spend alert (usage:spend-alerts): the super admins hear, at most once in 24 hours each, of a customer
 * spending far above their usual day and of the server's last 24 hours past its daily budget. A number and sums only.
 */

/** A row of [$user] (in their workspace with no person, when [$noPerson]) costing [$usd], written [$daysAgo] days before today at 01:00, dated [$datedEarlier] days before that. */
function spent(User $user, float $usd, int $daysAgo = 0, int $datedEarlier = 0, bool $noPerson = false): void
{
    $written = Carbon::now()->startOfDay()->subDays($daysAgo)->addHour();
    UsageLedgerEntry::query()->withoutGlobalScopes()->forceCreate([
        'workspace_id' => $user->current_workspace_id, 'user_id' => $noPerson ? null : $user->id, 'source' => UsageLedgerEntry::SOURCE_SERVER,
        'report_id' => (string) Str::ulid(), 'use_case' => 'live_assist', 'provider' => 'anthropic', 'model' => 'claude-sonnet-5-5',
        'duration_ms' => 0, 'channels' => 1, 'billed_ms' => 0, 'unit_price_usd' => 0, 'cost_usd' => $usd, 'billable' => true,
        'occurred_at' => $written->copy()->subDays($datedEarlier), 'created_at' => $written, 'updated_at' => $written,
    ]);
}

/** @return list<SpendAlertMail> */
function spendMails(): array
{
    return Mail::queued(SpendAlertMail::class)->all();
}

beforeEach(function () {
    Mail::fake();
    // A quarter past noon: the rows of today (at one) are in the last 24 hours, yesterday's are not.
    $this->travelTo(Carbon::now()->startOfDay()->addHours(12)->addMinutes(15));
    $this->admin = Fx::superAdmin(['email' => 'boss@example.test']);
    $this->staff = Fx::user(['email' => 'staff@example.test']);
});

it('tells the super admins once of a customer spending far above their usual day, by number only', function () {
    $ana = Fx::user(['name' => 'Ana Big', 'email' => 'ana@example.test']);
    foreach (range(1, 7) as $day) {
        spent($ana, 1.0, $day);
    }
    spent($ana, 8.0);

    $this->artisan('usage:spend-alerts')->assertSuccessful();
    $this->artisan('usage:spend-alerts')->assertSuccessful();

    $mails = spendMails();
    expect($mails)->toHaveCount(1)->and($mails[0]->hasTo('boss@example.test'))->toBeTrue()
        ->and($mails[0]->line())->toBe("Customer #{$ana->id} has spent \$8.00 in the last 24 hours. Their daily average over the 7 days before is \$1.00.");
    $notices = $this->admin->notifications()->get();
    expect($notices)->toHaveCount(1)->and($this->staff->notifications()->count())->toBe(0)->and($ana->notifications()->count())->toBe(0)
        ->and((string) json_encode($notices[0]->data).$mails[0]->line())->not->toContain('Ana')->not->toContain('ana@example.test');
});

it('stays quiet under the multiple and the minimum, and counts spend when the server wrote it, not a report\'s date', function () {
    // The config file's own values are read (not only the defaults in SpendAlerts).
    expect(config('usage_alerts'))->toMatchArray(['multiple' => 5.0, 'history_days' => 7, 'min_usd' => 5.0]);
    $steady = Fx::user();
    foreach (range(1, 7) as $day) {
        spent($steady, 2.0, $day);
    }
    spent($steady, 9.0);
    spent(Fx::user(), 4.0);
    $new = Fx::user();
    spent($new, 6.0);
    // A device may date its report up to 35 days back: it is still spend of today.
    $backdated = Fx::user();
    spent($backdated, 6.0, datedEarlier: 3);

    $this->artisan('usage:spend-alerts')->assertSuccessful();

    expect(array_map(fn (SpendAlertMail $m): ?int => $m->customer, spendMails()))->toBe([$new->id, $backdated->id]);
});

it('tells once when the server passes the daily budget, from the setting or the monthly budget alert', function () {
    $customer = Fx::user();
    foreach (range(1, 7) as $day) {
        spent($customer, 3.0, $day);
    }
    spent($customer, 6.0);
    config(['usage_alerts.daily_usd' => 10]);
    $this->artisan('usage:spend-alerts')->assertSuccessful();
    expect(spendMails())->toBe([]);

    spent($customer, 5.0, noPerson: true); // counts for the server's day, not for a customer
    $this->artisan('usage:spend-alerts')->assertSuccessful();
    $this->artisan('usage:spend-alerts')->assertSuccessful();
    expect(spendMails())->toHaveCount(1)->and(spendMails()[0]->customer)->toBeNull()
        ->and(spendMails()[0]->line())->toBe('The server has spent $11.00 in the last 24 hours. The daily budget is $10.00.');

    // A day and half an hour later (the first alert's 24 hours are over), with the monthly budget alert spread over the month.
    config(['usage_alerts.daily_usd' => null]);
    $this->travelTo(Carbon::now()->addDay()->addMinutes(30));
    app(SettingsRepository::class)->set(CostAlerts::SETTING, 4 * Carbon::now()->daysInMonth);
    spent($customer, 4.5);
    $this->artisan('usage:spend-alerts')->assertSuccessful();
    expect(spendMails())->toHaveCount(2)->and(spendMails()[1]->line())->toBe('The server has spent $4.50 in the last 24 hours. The daily budget is $4.00.');
});

it('runs every hour and carries the monthly budget alert, which no longer runs after every ledger row', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e): bool => str_contains((string) $e->command, 'usage:spend-alerts'));
    expect($event?->expression)->toBe('0 * * * *');

    app(SettingsRepository::class)->set(CostAlerts::SETTING, 10);
    spent(Fx::user(), 9.0);
    Mail::assertNotQueued(CostAlertMail::class);

    $this->artisan('usage:spend-alerts')->assertSuccessful();
    Mail::assertQueued(CostAlertMail::class, fn (CostAlertMail $m): bool => $m->hasTo('boss@example.test') && $m->level === 80);
});

it('tries again next hour when an alert could not be sent', function () {
    $customer = Fx::user();
    spent($customer, 7.0);
    $fake = Mail::getFacadeRoot();
    Mail::swap(new class
    {
        public function to(mixed ...$users): never
        {
            throw new RuntimeException('The mail server is down.');
        }
    });
    $this->artisan('usage:spend-alerts')->assertFailed();

    Mail::swap($fake);
    $this->artisan('usage:spend-alerts')->assertSuccessful();
    expect(spendMails())->toHaveCount(1)->and(spendMails()[0]->customer)->toBe($customer->id);
});
