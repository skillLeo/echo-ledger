<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\UpgradeRequestsPage;
use App\Filament\Admin\Resources\Customers\Pages\ListCustomers;
use App\Filament\Admin\Resources\Customers\Pages\ViewCustomer;
use App\Models\AuditEvent;
use App\Models\Plan;
use App\Models\StaffRole;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Entitlements\UpgradeRequests;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| QA-M01: approving a paid plan always gives it an end date. The date starts filled at a month from when the plan starts
| and is required; only staff who may change customers' plans can give a paid plan with no end date, and that is written
| in the activity log.
*/

beforeEach(function () {
    $this->provesOnSignIn = true;
    Mail::fake();
    $this->freezeTime();
    $this->ana = Fx::user(['name' => 'Ana', 'email' => 'ana@example.test']);
    Workspace::query()->whereKey($this->ana->current_workspace_id)->update(['plan_id' => Plan::free()->id]);
    $this->request = app(UpgradeRequests::class)->create($this->ana, (int) $this->ana->current_workspace_id, 'pro', null);
    Filament::setCurrentPanel('admin');
});

function billingStaff(): User
{
    $billing = Fx::superAdmin();
    $billing->forceFill(['is_super_admin' => false, 'staff_role_id' => StaffRole::query()->where('key', 'billing')->value('id')])->save();

    return $billing->fresh();
}

function anaWorkspace(): Workspace
{
    return Workspace::query()->findOrFail(test()->ana->current_workspace_id);
}

it('fills the end date at a month from now for a paid plan', function () {
    $this->actingAs(Fx::superAdmin(), 'web');

    Livewire::test(UpgradeRequestsPage::class)
        ->mountTableAction('approve', $this->request)
        ->assertTableActionDataSet(['until' => now()->addMonth()->format('Y-m-d H:i'), 'no_end_date' => false]);
});

it('needs an end date for a paid plan', function () {
    $this->actingAs(Fx::superAdmin(), 'web');

    Livewire::test(UpgradeRequestsPage::class)
        ->callTableAction('approve', $this->request, data: ['plan' => 'pro', 'until' => null])
        ->assertHasTableActionErrors(['until' => 'required']);

    expect($this->request->fresh()->status)->toBe('pending')
        ->and(anaWorkspace()->plan->key)->toBe('free');
});

it('ends the plan on the date given, and the hourly run puts the workspace back on the default plan', function () {
    $this->actingAs(Fx::superAdmin(), 'web');

    Livewire::test(UpgradeRequestsPage::class)
        ->callTableAction('approve', $this->request, data: ['plan' => 'pro', 'until' => now()->addMonth()->format('Y-m-d H:i')])
        ->assertHasNoTableActionErrors();

    expect(anaWorkspace()->plan->key)->toBe('pro')
        ->and(anaWorkspace()->plan_expires_at?->format('Y-m-d H:i'))->toBe(now()->addMonth()->format('Y-m-d H:i'));
    $this->travel(32)->days();
    $this->artisan('echoledger:end-plans')->assertSuccessful();
    expect(anaWorkspace()->plan->key)->toBe(Plan::defaultPlan()->key);
});

it('gives a paid plan with no end date only when an admin turns that on, and logs it', function () {
    $admin = Fx::superAdmin(['email' => 'boss@example.test']);
    $this->actingAs($admin, 'web');

    Livewire::test(UpgradeRequestsPage::class)
        ->callTableAction('approve', $this->request, data: ['plan' => 'pro', 'until' => null, 'no_end_date' => true])
        ->assertHasNoTableActionErrors();

    expect(anaWorkspace()->plan->key)->toBe('pro')
        ->and(anaWorkspace()->plan_expires_at)->toBeNull();
    $event = AuditEvent::query()->where('event', 'plan_no_end_date')->sole();
    expect($event->summary)->toContain('Pro')->toContain('ana@example.test')->toContain('no end date');
});

it('never shows the no end date switch to staff who cannot change customers\' plans', function () {
    $this->actingAs(billingStaff(), 'web');

    Livewire::test(UpgradeRequestsPage::class)
        ->mountTableAction('approve', $this->request)
        ->assertFormFieldIsHidden('no_end_date', 'mountedActionSchema0');

    // Sent anyway, it changes nothing: the date is still needed.
    Livewire::test(UpgradeRequestsPage::class)
        ->callTableAction('approve', $this->request, data: ['plan' => 'pro', 'until' => null, 'no_end_date' => true])
        ->assertHasTableActionErrors(['until' => 'required']);
    expect(anaWorkspace()->plan->key)->toBe('free')
        ->and(AuditEvent::query()->where('event', 'plan_no_end_date')->exists())->toBeFalse();
});

it('keeps a free plan without an end date', function () {
    $this->actingAs(Fx::superAdmin(), 'web');

    Livewire::test(UpgradeRequestsPage::class)
        ->mountTableAction('approve', $this->request)
        ->setTableActionData(['plan' => 'free', 'until' => null])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    expect(anaWorkspace()->plan->key)->toBe('free')->and(anaWorkspace()->plan_expires_at)->toBeNull()
        ->and(AuditEvent::query()->where('event', 'plan_no_end_date')->exists())->toBeFalse();
});

it('ends a paid plan a month after it starts when approved with no date and no choice of none', function () {
    app(UpgradeRequests::class)->approve($this->request, Fx::superAdmin(), 'pro', null);

    expect(anaWorkspace()->plan->key)->toBe('pro')
        ->and(anaWorkspace()->plan_expires_at?->toDateTimeString())->toBe(now()->addMonth()->toDateTimeString())
        ->and($this->request->fresh()->approved_until?->toDateTimeString())->toBe(now()->addMonth()->toDateTimeString());
    $this->withToken(Fx::token(Fx::device($this->ana)))->getJson('/api/me/entitlements')->assertOk()
        ->assertJsonPath('plan.expires_at', now()->addMonth()->toAtomString());
});

it('keeps no end date from the service only when asked', function () {
    app(UpgradeRequests::class)->approve($this->request, Fx::superAdmin(), 'pro', null, null, noEndDate: true);

    expect(anaWorkspace()->plan_expires_at)->toBeNull()
        ->and(AuditEvent::query()->where('event', 'plan_no_end_date')->exists())->toBeTrue();
});

it('logs a paid plan given with no end date from Change plan too, on a customer and for many', function () {
    $this->actingAs(Fx::superAdmin(['email' => 'boss@example.test']), 'web');
    $pro = Plan::query()->where('key', 'pro')->firstOrFail();
    $bob = Fx::user(['email' => 'bob@example.test']);

    Livewire::test(ViewCustomer::class, ['record' => $this->ana->id])->callAction('changePlan', ['plan_id' => $pro->id, 'until' => null]);
    Livewire::test(ListCustomers::class)->callTableBulkAction('changePlan', [$bob], ['plan_id' => $pro->id, 'until' => null]);

    $events = AuditEvent::query()->where('event', 'plan_no_end_date')->orderBy('id')->pluck('summary')->all();
    expect($events)->toHaveCount(2)
        ->and($events[0])->toContain('Pro')->toContain('ana@example.test')->toContain('boss@example.test')
        ->and($events[1])->toContain('bob@example.test');
});

it('logs nothing extra for Change plan with an end date, or to a free plan', function () {
    $this->actingAs(Fx::superAdmin(), 'web');

    Livewire::test(ViewCustomer::class, ['record' => $this->ana->id])
        ->callAction('changePlan', ['plan_id' => Plan::query()->where('key', 'pro')->value('id'), 'until' => now()->addMonth()->toDateTimeString()])
        ->callAction('changePlan', ['plan_id' => Plan::free()->id, 'until' => null]);

    expect(AuditEvent::query()->where('event', 'plan_no_end_date')->exists())->toBeFalse()
        ->and(AuditEvent::query()->where('event', 'plan_assigned')->count())->toBe(2);
});
