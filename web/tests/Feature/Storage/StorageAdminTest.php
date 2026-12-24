<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\Plans;
use App\Filament\Admin\Pages\StorageAlertsSettings;
use App\Filament\Admin\Pages\StorageReports;
use App\Filament\Admin\Resources\Customers\Pages\ViewCustomer;
use App\Mail\StorageAlertMail;
use App\Models\AuditEvent;
use App\Models\Plan;
use App\Models\StaffRole;
use App\Models\StorageBonus;
use App\Models\User;
use App\Services\Accounts\EmailPreferences;
use App\Services\Storage\StorageAccount;
use App\Services\Storage\StorageAlertSettings;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\Feature\Storage\Support\StorageFixtures as St;

/*
| STO-B (docs/PLAN_STORAGE.md §6): the Plans form's storage fields, a customer's storage with bonus storage, their own
| limit and a reminder, the Storage alerts settings and the storage report. Sizes and counts only.
*/

beforeEach(function () {
    $this->provesOnSignIn = true; // admin changes ask Confirm it's you (Admin/AdminProofTest)
    Fx::fakeRecordingsDisk();
    Mail::fake();
});
afterEach(fn () => Fx::cleanupDisks());

function stoStaff(): User
{
    $staff = Fx::superAdmin();
    test()->actingAs($staff, 'web');
    Filament::setCurrentPanel('admin');

    return $staff;
}

it('makes and edits a plan with its storage limit, add-ons and days on the device', function () {
    stoStaff();

    Livewire::test(Plans::class)->callTableAction('create', null, [
        'key' => 'ultra', 'name' => 'Ultra', 'price_usd' => 0, 'storage_gb' => 50, 'addons_allowed' => false, 'full_device_days' => 14,
    ])->assertHasNoTableActionErrors();
    $plan = Plan::query()->where('key', 'ultra')->firstOrFail();
    expect($plan->storage_bytes)->toBe(50 * 1024 ** 3)->and($plan->addons_allowed)->toBeFalse()->and($plan->full_device_days)->toBe(14);

    Livewire::test(Plans::class)->callTableAction('edit', $plan, ['storage_gb' => '', 'addons_allowed' => true, 'full_device_days' => 0])->assertHasNoTableActionErrors();
    $plan->refresh();
    expect($plan->storage_bytes)->toBeNull()->and($plan->addons_allowed)->toBeTrue()->and($plan->full_device_days)->toBe(0);

    Livewire::test(Plans::class)->callTableAction('edit', $plan, ['full_device_days' => 15])->assertHasTableActionErrors(['full_device_days']);
    Livewire::test(Plans::class)->callTableAction('edit', $plan, ['storage_gb' => -1])->assertHasTableActionErrors(['storage_gb']);
});

it('raises Free to 2 GB and leaves Pro\'s 20 GB as it was, add-ons off on Free', function () {
    // Paid storage is never cut on deploy: Pro keeps its 20 GB until the owner decides otherwise.
    expect(Plan::free()->storage_bytes)->toBe(2 * 1024 ** 3)->and(Plan::free()->addons_allowed)->toBeFalse()
        ->and(Plan::query()->where('key', 'pro')->value('storage_bytes'))->toBe(20 * 1024 ** 3)
        ->and((bool) Plan::query()->where('key', 'pro')->value('addons_allowed'))->toBeTrue()
        ->and((int) Plan::query()->where('key', 'pro')->value('full_device_days'))->toBe(7);
});

it('shows a customer\'s storage in sizes only, and gives bonus storage with an end and a reason, logged', function () {
    $staff = stoStaff();
    $customer = Fx::user();
    St::plan($customer, 2 * 1024 ** 3);
    $session = St::recording($customer, 300 * St::MB, ['title' => 'Private board meeting']);
    St::screen($session, 2 * St::MB);

    Livewire::test(ViewCustomer::class, ['record' => $customer->id])
        ->assertSee('Storage')->assertSee('302 MB of 2 GB')->assertSee('Screen moments')->assertDontSee('Private board meeting')
        ->callAction('storageBonus', ['gb' => 1.5, 'until' => now()->addMonth()->format('Y-m-d H:i'), 'reason' => 'Launch week'])
        ->assertHasNoActionErrors()->assertNotified();

    $bonus = StorageBonus::query()->where('user_id', $customer->id)->sole();
    expect($bonus->bytes)->toBe((int) (1.5 * 1024 ** 3))->and($bonus->reason)->toBe('Launch week')->and($bonus->granted_by)->toBe($staff->id)
        ->and($bonus->expires_at)->not->toBeNull()
        ->and(app(StorageAccount::class)->totalBytes($customer->id))->toBe((int) (3.5 * 1024 ** 3))
        ->and(AuditEvent::query()->where('event', 'storage_bonus_given')->exists())->toBeTrue();

    Livewire::test(ViewCustomer::class, ['record' => $customer->id])->callAction('storageBonus', ['gb' => '', 'reason' => ''])
        ->assertHasActionErrors(['gb' => 'required', 'reason' => 'required']);
});

it('changes a customer\'s own storage limit and sends a reminder', function () {
    stoStaff();
    $customer = Fx::user();
    St::plan($customer, 10 * 1024 ** 3);
    St::recording($customer, 980 * St::MB);

    Livewire::test(ViewCustomer::class, ['record' => $customer->id])->callAction('storageLimit', ['gb' => '1'])->assertHasNoActionErrors();
    expect(app(StorageAccount::class)->totalBytes($customer->id))->toBe(1024 ** 3)->and($customer->fresh()->alert_level)->toBe('urgent');

    Livewire::test(ViewCustomer::class, ['record' => $customer->id])->callAction('storageReminder')->assertNotified('Reminder sent');
    Mail::assertQueued(StorageAlertMail::class, fn (StorageAlertMail $m): bool => $m->hasTo($customer->email) && $m->level === 'urgent');
    expect($customer->notifications()->where('dedupe_key', 'storage_alert')->exists())->toBeTrue();

    Livewire::test(ViewCustomer::class, ['record' => $customer->id])->callAction('storageLimit', ['gb' => 'none'])->assertHasNoActionErrors();
    expect(app(StorageAccount::class)->totalBytes($customer->id))->toBeNull()->and($customer->fresh()->alert_level)->toBeNull();
    Livewire::test(ViewCustomer::class, ['record' => $customer->id])->callAction('storageLimit', ['gb' => ''])->assertHasNoActionErrors();
    expect(app(StorageAccount::class)->totalBytes($customer->id))->toBe(10 * 1024 ** 3);
    Livewire::test(ViewCustomer::class, ['record' => $customer->id])->callAction('storageLimit', ['gb' => 'lots'])->assertHasActionErrors(['gb']);

    // Nothing to remind below every level.
    Livewire::test(ViewCustomer::class, ['record' => $customer->id])->callAction('storageReminder')->assertNotified('Their storage is not near full: nothing to remind');
});

it('sends a staff reminder by push only to someone who turned usage emails off', function () {
    stoStaff();
    $customer = Fx::user();
    St::plan($customer, 1024 ** 3);
    St::recording($customer, 980 * St::MB);
    EmailPreferences::set($customer, EmailPreferences::USAGE, false);

    Livewire::test(ViewCustomer::class, ['record' => $customer->id])->callAction('storageReminder')->assertNotified('Reminder sent');

    Mail::assertNotQueued(StorageAlertMail::class);
    expect($customer->notifications()->where('dedupe_key', 'storage_alert')->exists())->toBeTrue();
});

it('saves the Storage alerts settings and refuses levels out of order', function () {
    stoStaff();

    Livewire::test(StorageAlertsSettings::class)
        ->assertSet('data.percent_notice', 80)->assertSet('data.full_push_times', 3)->assertSet('data.quiet_timezone', 'Asia/Karachi')
        ->fillForm(['percent_notice' => 70, 'percent_warning' => 85, 'percent_urgent' => 97, 'urgent_push_times' => 4, 'urgent_push_per' => 'day',
            'quiet_on' => true, 'quiet_start' => '23:00', 'quiet_end' => '07:30', 'disk_percent' => 75, 'template_ur_full_subject' => 'اسٹوریج بھر گئی'])
        ->call('save')->assertHasNoFormErrors();

    $settings = app(StorageAlertSettings::class);
    expect($settings->percents())->toBe(['notice' => 70, 'warning' => 85, 'urgent' => 97, 'full' => 100])
        ->and($settings->count('urgent', 'push'))->toBe(['times' => 4, 'per' => 'day'])
        ->and($settings->quiet())->toBe(['on' => true, 'start' => '23:00', 'end' => '07:30', 'timezone' => 'Asia/Karachi'])
        ->and($settings->diskPercent())->toBe(75)
        ->and($settings->template('full', 'ur')['subject'])->toBe('اسٹوریج بھر گئی')
        ->and($settings->template('full', 'en')['subject'])->toBe('Storage full: new recordings can\'t be saved');

    Livewire::test(StorageAlertsSettings::class)->fillForm(['percent_notice' => 90, 'percent_warning' => 85])->call('save')->assertHasFormErrors(['percent_notice']);
    Livewire::test(StorageAlertsSettings::class)->fillForm(['quiet_start' => '25:00'])->call('save')->assertHasFormErrors(['quiet_start']);
});

it('stacks the Storage alerts fields on a phone and puts four in a row only on a wide screen (BW-72)', function () {
    stoStaff();

    // Levels, each level's How often and Quiet hours: one column on a phone, two from 640 px, four from 1024 px.
    $html = Livewire::test(StorageAlertsSettings::class)->html();
    expect($html)->not->toContain('--cols-default: repeat(4, minmax(0, 1fr))')
        ->and(substr_count($html, '--cols-lg: repeat(4, minmax(0, 1fr))'))->toBe(2 + count(\App\Services\Storage\StorageAlertSettings::LEVELS));
});

it('reports who is above each level and the disk, sizes only', function () {
    stoStaff();
    $near = Fx::user(['name' => 'Near Full']);
    St::plan($near, 100 * St::MB);
    St::recording($near, 92 * St::MB, ['title' => 'Secret title']);
    $full = Fx::user(['name' => 'All Full']);
    St::plan($full, 100 * St::MB);
    St::recording($full, 100 * St::MB);
    $fine = Fx::user(['name' => 'Plenty Left']);
    St::plan($fine, 100 * St::MB);
    St::recording($fine, 10 * St::MB);

    Livewire::test(StorageReports::class)
        ->assertSee('Server disk')->assertCanSeeTableRecords([$near, $full])->assertCanNotSeeTableRecords([$fine])->assertDontSee('Secret title')
        ->filterTable('level', 'full')->assertCanSeeTableRecords([$full])->assertCanNotSeeTableRecords([$near]);
});

/** A staff member whose own role grants only these permissions (two-step sign-in set, as /admin asks). */
function stoStaffWith(array $permissions): User
{
    $role = StaffRole::query()->create(['key' => 'sto-'.implode('-', str_replace('.', '_', $permissions)), 'name' => 'Storage test', 'permissions' => $permissions, 'is_system' => false]);
    $staff = Fx::user();
    $staff->forceFill(['staff_role_id' => $role->id, 'app_authentication_secret' => Fx::STAFF_TOTP_SECRET])->save();
    test()->actingAs($staff->fresh(), 'web');
    Filament::setCurrentPanel('admin');

    return $staff;
}

/** Two people above a level, one each side of a search. */
function stoNearFull(): array
{
    $near = Fx::user(['name' => 'Near Full', 'email' => 'near.full@example.test']);
    St::plan($near, 100 * St::MB);
    St::recording($near, 92 * St::MB);
    $other = Fx::user(['name' => 'Other Person', 'email' => 'other@example.test']);
    St::plan($other, 100 * St::MB);
    St::recording($other, 100 * St::MB);

    return [$near, $other];
}

it('shows names and emails, searchable, with a link to the customer, to staff who may see customers', function () {
    [$near, $other] = stoNearFull();
    stoStaffWith(['customers.view']);

    $this->get(StorageReports::getUrl(panel: 'admin'))->assertOk()->assertSee('Near Full')->assertSee('near.full@example.test');
    Livewire::test(StorageReports::class)
        ->assertTableColumnVisible('name')->assertTableColumnHidden('person')->assertCanSeeTableRecords([$near, $other])
        ->searchTable('near.full')->assertCanSeeTableRecords([$near])->assertCanNotSeeTableRecords([$other])
        ->assertSee(ViewCustomer::getUrl(['record' => $near], panel: 'admin'), false);
});

it('shows only counts and ids that name nobody to staff who see usage but not customers', function () {
    [$near, $other] = stoNearFull();
    stoStaffWith(['usage.view']);

    $page = $this->get(StorageReports::getUrl(panel: 'admin'))->assertOk()
        ->assertDontSee('Near Full')->assertDontSee('near.full@example.test')->assertDontSee('Other Person')->assertDontSee('other@example.test')
        ->assertSee(StorageReports::anonymousId($near->id))->assertSee(StorageReports::anonymousId($other->id));
    expect(StorageReports::anonymousId($near->id))->not->toContain((string) $near->id)->not->toBe(StorageReports::anonymousId($other->id));

    Livewire::test(StorageReports::class)
        ->assertTableColumnHidden('name')->assertTableColumnHidden('email')->assertTableColumnVisible('person')
        ->assertCanSeeTableRecords([$near, $other])
        ->assertDontSee(ViewCustomer::getUrl(['record' => $near], panel: 'admin'), false)
        // No search by name or email either: a search finds nobody's name.
        ->searchTable('near.full')->assertDontSee('Near Full');

    // Neither permission: no page.
    stoStaffWith(['plans.view']);
    $this->get(StorageReports::getUrl(panel: 'admin'))->assertForbidden();
});
