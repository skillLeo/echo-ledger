<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\ApiCredentials;
use App\Filament\Admin\Pages\Staff;
use App\Filament\Admin\Resources\Customers\Pages\ListCustomers;
use App\Filament\Admin\Resources\Customers\Pages\ViewCustomer;
use App\Models\Plan;
use App\Models\StaffRole;
use App\Services\Accounts\WebProof;
use App\Services\CredentialVault;
use Filament\Facades\Filament;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The admin panel asks "Confirm it's you" (a code from the authenticator app: every member of staff has two-step
| sign-in on) before it saves API keys or makes a new secret, gives, changes or takes away a staff role or a
| permission, or changes a customer's plan, suspends, restores or deletes their account or turns off their two-step
| sign-in. Once given, this browser is not asked again for 10 minutes (WebProof).
*/

beforeEach(function () {
    Filament::setCurrentPanel('admin');
    $this->admin = Fx::superAdmin();
    $this->actingAs($this->admin, 'web');
    $this->customer = Fx::user(['email' => 'customer@example.test']);
});

/** The admin's current authenticator code (each works once), or one that is wrong. */
function adminCode(bool $right = true): string
{
    $code = app(Google2FA::class)->getCurrentOtp(Fx::STAFF_TOTP_SECRET);

    return $right ? $code : ($code === '000000' ? '111111' : '000000');
}

it('asks for the code before it saves API keys, and saves nothing without the right one', function () {
    $key = str_repeat('k', 40);
    $page = Livewire::test(ApiCredentials::class)->assertSee('Code from your authenticator app');

    $page->fillForm(['assemblyai__api_key' => $key])->call('save')->assertHasErrors(['data.proof']);
    $page->fillForm(['assemblyai__api_key' => $key, 'proof' => adminCode(right: false)])->call('save')->assertHasErrors(['data.proof']);
    expect(app(CredentialVault::class)->get('assemblyai', 'api_key'))->toBeNull()->and(WebProof::fresh())->toBeFalse();

    $page->fillForm(['assemblyai__api_key' => $key, 'proof' => adminCode()])->call('save')->assertHasNoErrors();
    expect(app(CredentialVault::class)->get('assemblyai', 'api_key'))->toBe($key)->and(WebProof::fresh())->toBeTrue();

    // For the next 10 minutes the field is gone and a save needs no code.
    Livewire::test(ApiCredentials::class)->assertDontSee('Code from your authenticator app')
        ->fillForm(['openai__api_key' => str_repeat('o', 40)])->call('save')->assertHasNoErrors();
    expect(app(CredentialVault::class)->get('openai', 'api_key'))->toBe(str_repeat('o', 40));
});

it('asks for it before a new secret is made', function () {
    app(CredentialVault::class)->put('assemblyai', 'webhook_secret', 'previous-webhook-secret-0000');
    $page = Livewire::test(ApiCredentials::class)
        ->call('mountAction', 'generate_assemblyai_webhook_secret', [], ['schemaComponent' => 'form.assemblyai__webhook_secret'])
        ->call('callMountedAction')->assertHasActionErrors(['proof' => 'required']);
    expect(app(CredentialVault::class)->get('assemblyai', 'webhook_secret'))->toBe('previous-webhook-secret-0000');

    $page->fillForm(['proof' => adminCode()])->call('callMountedAction')->assertNotified('New secret generated and stored');
    expect(app(CredentialVault::class)->get('assemblyai', 'webhook_secret'))->not->toBe('previous-webhook-secret-0000');
});

it('asks for it before a staff role is given, changed or taken away', function () {
    $support = StaffRole::query()->where('key', 'support')->value('id');

    Livewire::test(Staff::class)->callTableAction('addStaff', null, ['email' => 'customer@example.test', 'staff_role_id' => $support])
        ->assertHasTableActionErrors(['proof' => 'required']);
    expect($this->customer->fresh()->staff_role_id)->toBeNull();

    Livewire::test(Staff::class)->callTableAction('addStaff', null, ['email' => 'customer@example.test', 'staff_role_id' => $support, 'proof' => adminCode()])
        ->assertHasNoTableActionErrors();
    $this->travel(11)->minutes();
    expect($this->customer->fresh()->staff_role_id)->toBe($support);

    // 10 minutes on, it asks again: to change the role, and to take it away.
    $admin = StaffRole::query()->where('key', 'admin')->value('id');
    Livewire::test(Staff::class)->callTableAction('changeRole', $this->customer->fresh(), ['staff_role_id' => $admin])->assertHasTableActionErrors(['proof' => 'required']);
    Livewire::test(Staff::class)->callTableAction('removeStaff', $this->customer->fresh())->assertHasTableActionErrors(['proof' => 'required']);
    expect($this->customer->fresh()->staff_role_id)->toBe($support);
});

it('asks for it before a permission box changes, then changes the box that was clicked', function () {
    $role = StaffRole::query()->where('key', 'support')->firstOrFail();
    expect($role->permissions)->not->toContain('audit.view');

    $page = Livewire::test(Staff::class)->call('togglePermission', $role->id, 'audit.view')->assertActionMounted('confirmItsYou');
    expect($role->fresh()->permissions)->not->toContain('audit.view');

    $page->fillForm(['proof' => adminCode(right: false)])->callMountedAction()->assertHasActionErrors(['proof']);
    expect($role->fresh()->permissions)->not->toContain('audit.view');

    $page->fillForm(['proof' => adminCode()])->callMountedAction()->assertHasNoActionErrors();
    expect($role->fresh()->permissions)->toContain('audit.view');
});

it('asks for it before a customer\'s plan, suspension, deletion or two-step sign-in changes', function (string $action) {
    $this->customer->forceFill(['app_authentication_secret' => Fx::STAFF_TOTP_SECRET])->save();
    $before = $this->customer->fresh()->only(['suspended_at', 'deletes_at', 'app_authentication_secret']);
    $data = $action === 'changePlan' ? ['plan_id' => Plan::free()->id] : [];

    Livewire::test(ViewCustomer::class, ['record' => $this->customer->id])->callAction($action, $data)->assertHasActionErrors(['proof' => 'required']);
    expect($this->customer->fresh()->only(['suspended_at', 'deletes_at', 'app_authentication_secret']))->toBe($before);

    Livewire::test(ViewCustomer::class, ['record' => $this->customer->id])->callAction($action, [...$data, 'proof' => adminCode()])->assertHasNoActionErrors();
})->with(['changePlan', 'suspend', 'delete', 'resetTwoFactor']);

it('asks for it before customers are moved, suspended or restored together', function (string $action) {
    $data = $action === 'changePlan' ? ['plan_id' => Plan::free()->id] : [];
    Livewire::test(ListCustomers::class)->callTableBulkAction($action, [$this->customer], $data)->assertHasTableBulkActionErrors(['proof' => 'required']);
    expect($this->customer->fresh()->suspended_at)->toBeNull();

    Livewire::test(ListCustomers::class)->callTableBulkAction($action, [$this->customer], [...$data, 'proof' => adminCode()])->assertHasNoTableBulkActionErrors();
})->with(['changePlan', 'suspend', 'restore']);

it('keeps the proof to the person who gave it', function () {
    Livewire::test(ApiCredentials::class)->fillForm(['assemblyai__api_key' => str_repeat('k', 40), 'proof' => adminCode()])->call('save')->assertHasNoErrors();
    expect(WebProof::fresh())->toBeTrue();

    $other = Fx::superAdmin();
    $this->actingAs($other, 'web');
    expect(WebProof::fresh())->toBeFalse();
    Livewire::test(ApiCredentials::class)->assertSee('Code from your authenticator app');
});
