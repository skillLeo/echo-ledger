<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\ServerUsage;
use App\Models\StaffRole;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\Accounts\WebProof;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\Usage\CompanyBalances;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/../../Support/alarm_mails.php';

/*
| The prepaid money at AssemblyAI and Soniox (usage:balances): the last balance that was written down, less what the server's
| ledger and our own tests spent there since. One mail while there is still enough for the customers, one when it is filled up.
*/

/** A row of the ledger: [$usd] at [$provider], written [$minutes] minutes from now. */
function boughtAt(string $provider, float $usd, User $user, int $minutes = 0, bool $billable = true): void
{
    $at = Carbon::now()->addMinutes($minutes);
    UsageLedgerEntry::query()->withoutGlobalScopes()->forceCreate([
        'workspace_id' => $user->current_workspace_id, 'user_id' => $user->id, 'source' => UsageLedgerEntry::SOURCE_SERVER,
        'report_id' => (string) Str::ulid(), 'use_case' => 'final_transcript', 'provider' => $provider, 'model' => null,
        'duration_ms' => 0, 'channels' => 1, 'billed_ms' => 0, 'unit_price_usd' => 0, 'cost_usd' => $usd, 'billable' => $billable,
        'occurred_at' => $at, 'created_at' => $at, 'updated_at' => $at,
    ]);
}

beforeEach(function (): void {
    config(['echoledger.alerts.email' => 'owner@example.test']);
    $this->travelTo(Carbon::parse('2027-03-01 10:00:00'));
    $this->user = Fx::user();
});

it('takes what customers and our tests spent since from the balance that was written down', function (): void {
    boughtAt('assemblyai', 5, $this->user, minutes: -10); // before: it is in the balance already
    $this->artisan('usage:balances assemblyai --is=39.76')->assertSuccessful();
    boughtAt('assemblyai', 2.5, $this->user, minutes: 30);
    boughtAt('assemblyai', 9, $this->user, minutes: 30, billable: false);
    boughtAt('soniox', 3, $this->user, minutes: 30);
    $this->travel(1)->hours();

    $this->artisan('usage:balances assemblyai --tests=1.26')->assertSuccessful()
        ->expectsOutput('AssemblyAI: about US$36.00 left. Written down: US$39.76 on 1 Mar 2027 10:00 UTC, today. Since then: customers US$2.50, our tests US$1.26.');
    // All tests together, so that the same number said twice counts one time.
    $this->artisan('usage:balances assemblyai --tests=1.26')->expectsOutputToContain('about US$36.00 left');
    expect(alarmMails())->toBe([]);
});

it('sends one mail when the money gets low, and one when it is filled up again', function (string $company, string $name, float $before, float $spent): void {
    $this->artisan("usage:balances {$company} --is={$before}")->assertSuccessful();
    $this->artisan('usage:balances')->assertSuccessful();
    expect(alarmMails())->toBe([]);

    boughtAt($company, $spent, $this->user, minutes: 1);
    foreach (range(1, 30) as $hour) {
        $this->travel(1)->hours();
        $this->artisan('usage:balances')->assertSuccessful();
        $this->artisan('echoledger:alarms')->assertSuccessful();
    }
    expect(alarmMails())->toHaveCount(1);
    $mail = alarmMails()[0];
    expectThreeLines($mail);
    $left = number_format($before - $spent, 2);
    expect($mail['to'])->toBe('owner@example.test')
        ->and($mail['subject'])->toEndWith(": the money at {$name} is getting low")
        ->and($mail['lines'][0])->toBe("What is broken: The money at {$name} is getting low: about US\${$left} is left.")
        ->and($mail['lines'][1])->toStartWith('What the customer sees: Nothing yet.')
        ->and($mail['lines'][2])->toContain("Please add money at {$name}")->toEndWith('Only you can pay.');

    $this->artisan("usage:balances {$company} --is=50")->assertSuccessful();
    $this->artisan('usage:balances')->assertSuccessful();
    expect(alarmMails())->toHaveCount(2);
    expectThreeLines(alarmMails()[1]);
    expect(alarmMails()[1]['subject'])->toBe(str_replace('Problem', 'Over', $mail['subject']));
})->with([
    'AssemblyAI at 20' => ['assemblyai', 'AssemblyAI', 20.5, 0.5],
    'Soniox at 8' => ['soniox', 'Soniox', 8.01, 0.02],
]);

it('says in the mail that the last number is old when it is older than 14 days', function (int $days, bool $old): void {
    $this->artisan('usage:balances soniox --is=9')->assertSuccessful();
    $this->travel($days)->days();
    $this->travel(1)->minutes();
    boughtAt('soniox', 2, $this->user);
    $this->artisan('usage:balances')->assertSuccessful();
    expect(alarmMails())->toHaveCount(1);
    expectThreeLines(alarmMails()[0]);
    expect(str_contains(alarmMails()[0]['lines'][2], "The last number that somebody read there is {$days} days old"))->toBe($old);
})->with(['13 days' => [13, false], '14 days and a minute' => [14, true], '20 days' => [20, true]]);

it('is quiet a cent above the mark', function (): void {
    $this->artisan('usage:balances assemblyai --is=20.01')->assertSuccessful();
    $this->artisan('usage:balances soniox --is=8.01')->assertSuccessful();
    $this->artisan('usage:balances')->assertSuccessful();
    expect(alarmMails())->toBe([]);
});

it('tells the super admins too, each address one time', function (): void {
    Fx::superAdmin(['email' => 'boss@example.test']);
    $this->artisan('usage:balances soniox --is=7.5')->assertSuccessful();
    expect(array_column(alarmMails(), 'to'))->toBe(['owner@example.test', 'boss@example.test']);
});

it('is not closed by hand: it is over when the money is there', function (): void {
    $this->artisan('usage:balances soniox --is=7.5')->assertSuccessful();
    preg_match('/Problem ([0-9A-F]{4})/', alarmMails()[0]['subject'], $number);
    $this->artisan("echoledger:alarms --done={$number[1]}")->assertFailed();
    expect(alarmMails())->toHaveCount(1);
});

it('writes into the log, and in no mail, that nobody knows the balance of a company in use', function (): void {
    app(CredentialVault::class)->put('assemblyai', 'api_key', 'invented');
    Log::spy();
    $this->artisan('usage:balances')->assertSuccessful()->expectsOutputToContain('AssemblyAI: not known')->expectsOutputToContain('Soniox: not known');
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $line): bool => str_contains($line, 'AssemblyAI') && str_contains($line, 'usage:balances assemblyai --is='));
    expect(alarmMails())->toBe([]);
});

it('counts from the time that the balance was read, in the time zone of the site', function (): void {
    app(SettingsRepository::class)->set('display.timezone', 'Asia/Karachi');
    boughtAt('assemblyai', 1, $this->user, minutes: -30); // 14:30 in Karachi
    boughtAt('assemblyai', 2, $this->user, minutes: -10); // 14:50
    $this->artisan('usage:balances', ['company' => 'assemblyai', '--is' => '30', '--at' => '2027-03-01 14:40'])->assertSuccessful()
        ->expectsOutputToContain('about US$28.00 left. Written down: US$30.00 on 1 Mar 2027 14:40 PKT, today.');
});

it('refuses what is no balance and changes nothing', function (array $said): void {
    $this->artisan('usage:balances', ['company' => 'assemblyai', '--is' => '30'])->assertSuccessful();
    $this->artisan('usage:balances', $said)->assertFailed();
    expect(app(SettingsRepository::class)->get('balances.assemblyai')['usd'])->toEqual(30);
})->with([
    'a word' => [['company' => 'assemblyai', '--is' => 'much']],
    'below nothing' => [['company' => 'assemblyai', '--is' => '-3']],
    'no end' => [['company' => 'assemblyai', '--is' => 'INF']],
    'tomorrow' => [['company' => 'assemblyai', '--is' => '10', '--at' => 'tomorrow']],
    'no time' => [['company' => 'assemblyai', '--is' => '10', '--at' => 'nonsense']],
    'a time without a balance' => [['company' => 'assemblyai', '--at' => '09:00']],
    'no company' => [['--is' => '10']],
    'another company' => [['company' => 'groq', '--is' => '10']],
    'tests as a word' => [['company' => 'assemblyai', '--tests' => 'some']],
    'tests of a balance that nobody wrote down' => [['company' => 'soniox', '--tests' => '1']],
]);

it('takes the number from the admin panel, with the time that it was read, and says what is left', function (): void {
    boughtAt('soniox', 1.5, $this->user, minutes: -30);
    boughtAt('soniox', 0.5, $this->user, minutes: -120);
    $this->actingAs(Fx::superAdmin(['email' => 'boss@example.test']), 'web');
    WebProof::remember();
    Filament::setCurrentPanel('admin');
    Livewire::test(ServerUsage::class)->mountAction('moneyLeft')->assertMountedActionModalSee('Soniox: not known')
        ->setActionData(['company' => 'soniox', 'usd' => 9.4, 'at' => '2027-03-01 09:00'])->callMountedAction()->assertHasNoActionErrors()->assertNotified('Balance saved');
    expect(app(CompanyBalances::class)->left('soniox'))->toMatchArray(['usd' => 7.9, 'read' => 9.4, 'customers' => 1.5]);
    // Nobody waits for a mail on the page: it goes with the next minute's run.
    expect(alarmMails())->toBe([]);
    $this->artisan('echoledger:alarms')->assertSuccessful();
    expect(array_unique(array_column(alarmMails(), 'subject')))->toHaveCount(1);

    Livewire::test(ServerUsage::class)->callAction('moneyLeft', ['company' => 'soniox', 'usd' => 40])->assertHasNoActionErrors();
    $this->artisan('echoledger:alarms')->assertSuccessful();
    expect(alarmMails())->toHaveCount(4)->and(alarmMails()[3]['subject'])->toContain('Over ');
});

it('takes the time in the zone of whoever writes it down, also where it is later than in UTC', function (): void {
    $this->actingAs(Fx::superAdmin(['email' => 'boss@example.test', 'timezone' => 'Asia/Karachi']), 'web');
    WebProof::remember();
    Filament::setCurrentPanel('admin');
    // The time that stands there is now. A limit in the page would be in UTC, five hours behind, and the browser would refuse it.
    Livewire::test(ServerUsage::class)->mountAction('moneyLeft')->assertMountedActionModalDontSeeHtml('max="2027')
        ->setActionData(['company' => 'soniox', 'usd' => 30])->callMountedAction()->assertHasNoActionErrors();
    expect(app(CompanyBalances::class)->left('soniox')['at']->toDateTimeString())->toBe('2027-03-01 10:00:00');

    Livewire::test(ServerUsage::class)->callAction('moneyLeft', ['company' => 'soniox', 'usd' => 31, 'at' => '2027-03-01 14:00'])->assertHasNoActionErrors();
    expect(app(CompanyBalances::class)->left('soniox')['at']->toDateTimeString())->toBe('2027-03-01 09:00:00');
    Livewire::test(ServerUsage::class)->callAction('moneyLeft', ['company' => 'soniox', 'usd' => 32, 'at' => '2027-03-01 15:30'])->assertHasActionErrors(['at']);
    expect(app(CompanyBalances::class)->left('soniox')['read'])->toBe(31.0);
});

it('lets nobody write a number down who may not change settings, and none that is no balance', function (): void {
    $billing = Fx::user(['email' => 'billing@example.test']);
    $billing->forceFill(['staff_role_id' => StaffRole::query()->where('key', 'billing')->value('id')])->save();
    $this->actingAs($billing, 'web');
    Filament::setCurrentPanel('admin');
    Livewire::test(ServerUsage::class)->assertActionHidden('moneyLeft');

    $this->actingAs(Fx::superAdmin(['email' => 'boss@example.test']), 'web');
    WebProof::remember();
    Livewire::test(ServerUsage::class)->callAction('moneyLeft', ['company' => 'groq', 'usd' => -1, 'at' => '2027-03-02 09:00'])->assertHasActionErrors(['company', 'usd', 'at']);
    expect(app(CompanyBalances::class)->left('soniox'))->toBeNull();
});

it('looks every hour', function (): void {
    $events = array_filter(app(Schedule::class)->events(), fn ($event): bool => str_contains((string) $event->command, 'usage:balances'));
    expect($events)->toHaveCount(1)->and(array_values($events)[0]->expression)->toBe('35 * * * *');
});
