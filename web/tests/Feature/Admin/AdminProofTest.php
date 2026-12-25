<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\ApiCredentials;
use App\Filament\Admin\Pages\AppVersions;
use App\Filament\Admin\Pages\InterfaceFlagsPage;
use App\Filament\Admin\Pages\Notices;
use App\Filament\Admin\Pages\Plans;
use App\Filament\Admin\Pages\PromoCodesPage;
use App\Filament\Admin\Pages\Settings;
use App\Filament\Admin\Pages\SignUpSettings;
use App\Filament\Admin\Pages\Staff;
use App\Filament\Admin\Pages\StorageAddonsPage;
use App\Filament\Admin\Resources\Customers\Pages\ListCustomers;
use App\Filament\Admin\Resources\Customers\Pages\ViewCustomer;
use App\Models\AuditEvent;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\StaffRole;
use App\Models\StorageAddon;
use App\Services\Accounts\SignUp;
use App\Services\Accounts\WebProof;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\SettingsTransfer;
use App\Services\Usage\SttGrants;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The admin panel asks "Confirm it's you" (a code from the authenticator app: every member of staff has two-step
| sign-in on) before it saves API keys or makes a new secret, gives, changes or takes away a staff role or a
| permission, or changes a customer's plan, suspends, restores or deletes their account or turns off their two-step
| sign-in, or changes what is sold: a plan, a promo code or a storage add-on. Once given, this browser is not asked again
| for 10 minutes (WebProof). The rest of what it asks for is in AdminChangesProofTest.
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

it('asks for it before the sign-up, notices, app versions and interface flags settings are saved', function () {
    $page = Livewire::test(SignUpSettings::class)->fillForm(['mode' => SignUp::ANYONE])->call('save')->assertHasErrors(['data.proof']);
    expect(app(SignUp::class)->mode())->toBe(SignUp::NOBODY);
    foreach ([Notices::class, AppVersions::class, InterfaceFlagsPage::class] as $settingsPage) {
        Livewire::test($settingsPage)->call('save')->assertHasErrors(['data.proof']);
    }

    $page->fillForm(['mode' => SignUp::ANYONE, 'proof' => adminCode()])->call('save')->assertHasNoErrors();
    expect(app(SignUp::class)->mode())->toBe(SignUp::ANYONE);
});

it('asks for it before a settings file is imported', function () {
    $file = UploadedFile::fake()->createWithContent('settings.json', (string) json_encode(['format' => SettingsTransfer::FORMAT, 'version' => 1, 'settings' => ['retention.days' => 7]]));

    Livewire::test(Settings::class)->callAction('importSettings', ['file' => $file])->assertHasActionErrors(['proof' => 'required']);
});

it('asks for it before a customer\'s features, storage or devices change', function () {
    $page = fn () => Livewire::test(ViewCustomer::class, ['record' => $this->customer->id]);
    $page()->callAction('overrides', ['override_feature_ai_notes' => 'on'])->assertHasActionErrors(['proof' => 'required']);
    expect($this->customer->fresh()->entitlement_overrides)->toBeNull();
    $page()->callAction('signOutEverywhere')->assertHasActionErrors(['proof' => 'required']);

    $page()->callAction('overrides', ['override_feature_ai_notes' => 'on', 'proof' => adminCode()])->assertHasNoActionErrors();
    expect($this->customer->fresh()->entitlement_overrides['features']['ai_notes'] ?? null)->toBeTrue();
});

it('asks for it before a staff role is made or deleted', function () {
    Livewire::test(Staff::class)->callTableAction('newRole', null, ['name' => 'Moderator'])->assertHasTableActionErrors(['proof' => 'required']);
    expect(StaffRole::query()->where('key', 'moderator')->exists())->toBeFalse();
    $role = StaffRole::query()->create(['key' => 'helper', 'name' => 'Helper', 'permissions' => [], 'is_system' => false]);

    $page = Livewire::test(Staff::class)->call('deleteRole', $role->id)->assertActionMounted('confirmItsYou');
    expect($role->fresh())->not->toBeNull();
    $page->fillForm(['proof' => adminCode()])->call('callMountedAction');
    expect($role->fresh())->toBeNull();
});

it('asks for it before plans and promo codes change', function () {
    $pro = Plan::query()->where('key', 'pro')->firstOrFail();
    Livewire::test(Plans::class)->callTableAction('archive', $pro)->assertHasTableActionErrors(['proof' => 'required']);
    expect($pro->fresh()->isArchived())->toBeFalse();

    Livewire::test(PromoCodesPage::class)->callAction('create', ['code' => 'SPRING', 'plan' => 'pro', 'percent' => 20, 'months' => 1])
        ->assertHasActionErrors(['proof' => 'required']);
    expect(PromoCode::query()->count())->toBe(0);
});

// Every change the storage add-ons page makes: its action, whether the pack is on before it, what staff type in the form,
// and what is sold once it is saved.
dataset('storage add-on changes', [
    'a new one' => ['create', true, ['name' => '+20 GB', 'gb' => 20, 'price' => 1500, 'yearly_price' => null, 'currency' => 'PKR', 'plan_keys' => [], 'active' => true, 'sort_order' => 2],
        ['name' => '+20 GB', 'price' => 1500, 'active' => true]],
    'another price' => ['edit', true, ['name' => '+5 GB', 'gb' => 5, 'price' => 1, 'yearly_price' => null, 'currency' => 'PKR', 'plan_keys' => [], 'active' => true, 'sort_order' => 1],
        ['name' => '+5 GB', 'price' => 1, 'active' => true]],
    'switched off' => ['toggle', true, [], ['name' => '+5 GB', 'price' => 500, 'active' => false]],
    'switched on' => ['toggle', false, [], ['name' => '+5 GB', 'price' => 500, 'active' => true]],
]);

/** The pack the storage add-on tests start with. */
function proofPack(bool $active): StorageAddon
{
    return StorageAddon::query()->create(['name' => '+5 GB', 'bytes' => 5 * 1024 ** 3, 'price' => 500, 'yearly_price' => 5000, 'currency' => 'PKR', 'active' => $active, 'sort_order' => 1]);
}

/**
 * Every storage add-on as it is stored, and what the activity log says about them: the same after a refused change.
 *
 * @return array{0: list<array<string, mixed>>, 1: list<string>}
 */
function proofPacks(): array
{
    return [StorageAddon::query()->orderBy('id')->get()->toArray(), AuditEvent::query()->where('event', 'like', 'storage_addon_%')->pluck('summary')->all()];
}

it('asks for it before a storage add-on is made, changed or switched on or off', function (string $name, bool $active, array $typed, array $after) {
    $pack = proofPack($active);
    $action = $name === 'create' ? $name : TestAction::make($name)->table($pack);
    $before = proofPacks();

    // No code, then a wrong one: nothing is saved or noted, and the wrong one counts for no later change.
    foreach ([[], ['proof' => adminCode(right: false)]] as $proof) {
        $page = Livewire::test(StorageAddonsPage::class)->callAction($action, [...$typed, ...$proof]);
        expect(proofPacks())->toBe($before)->and(WebProof::fresh())->toBeFalse();
        $page->assertHasActionErrors(['proof']);
    }

    Livewire::test(StorageAddonsPage::class)->callAction($action, [...$typed, 'proof' => adminCode()])->assertHasNoActionErrors();
    expect(StorageAddon::query()->latest('id')->first()->only(array_keys($after)))->toBe($after);

    // For the next 10 minutes a change needs no code; after that it asks again.
    Livewire::test(StorageAddonsPage::class)->callAction(TestAction::make('toggle')->table($pack))->assertHasNoActionErrors();
    $this->travel(11)->minutes();
    $before = proofPacks();
    Livewire::test(StorageAddonsPage::class)->callAction($action, $typed)->assertHasActionErrors(['proof' => 'required']);
    expect(proofPacks())->toBe($before);
})->with('storage add-on changes');

it('takes no wrong password for a storage add-on, and with two-step sign-in on no password at all', function (string $name, bool $active, array $typed, array $after) {
    $action = $name === 'create' ? $name : TestAction::make($name)->table(proofPack($active));
    $before = proofPacks();
    $refused = function (string $password) use ($action, $typed, $before): void {
        $page = Livewire::test(StorageAddonsPage::class)->callAction($action, [...$typed, 'proof' => $password]);
        expect(proofPacks())->toBe($before)->and(WebProof::fresh())->toBeFalse();
        $page->assertHasActionErrors(['proof']);
    };

    $this->actingAs(Fx::superAdmin(['password' => 'a-long-correct-password']), 'web');
    $refused('a-long-correct-password');

    $this->actingAs(Fx::superAdmin(['password' => 'a-long-correct-password'], twoFactor: false), 'web');
    $refused('a-long-wrong-password');
    Livewire::test(StorageAddonsPage::class)->callAction($action, [...$typed, 'proof' => 'a-long-correct-password'])->assertHasNoActionErrors();
    expect(StorageAddon::query()->latest('id')->first()->only(array_keys($after)))->toBe($after);
})->with('storage add-on changes');

it('refuses a storage add-on change sent straight to the page, without its window', function (string $name, bool $active, array $typed) {
    $context = $name === 'create' ? [] : ['table' => true, 'recordKey' => (string) proofPack($active)->id];
    $before = proofPacks();
    $window = fn (array $data): array => [['name' => $name, 'arguments' => [], 'context' => $context, 'data' => $data]];

    // What a browser can send by itself: the window's state written by hand, with the form's values and then with
    // something that is no code in the code's place, or the action by its name.
    foreach ([$window($typed), $window([...$typed, 'proof' => true]), null] as $state) {
        $page = Livewire::test(StorageAddonsPage::class);
        $page = ($state === null ? $page->call('mountAction', $name, [], $context) : $page->set('mountedActions', $state))->call('callMountedAction');
        expect(proofPacks())->toBe($before)->and(WebProof::fresh())->toBeFalse();
        $page->assertHasErrors(['mountedActions.0.data.proof']);
    }
})->with('storage add-on changes');

it('asks for it before a spend limit changes, and saves after the code; the wording needs none', function () {
    app(SettingsRepository::class)->set('budget.monthly_usd', 50.0);
    $page = Livewire::test(Settings::class)->set('data.monthly_usd', null)->call('save')->assertActionMounted('confirmItsYou');
    expect(app(SettingsRepository::class)->get('budget.monthly_usd'))->toEqual(50.0);
    $page->fillForm(['proof' => adminCode()])->call('callMountedAction')->assertHasNoErrors();
    expect(app(SettingsRepository::class)->get('budget.monthly_usd'))->toBeNull();

    session()->forget(WebProof::SESSION);
    Livewire::test(Settings::class)->set('data.unsure_style', 'suffix')->call('save')->assertActionNotMounted('confirmItsYou')->assertHasNoErrors();
    expect(app(SettingsRepository::class)->get('unsure.style'))->toBe('suffix');
});

it('changes no price the US$ limit counts with, no live sessions open or started an hour and no charging switch without it', function () {
    $prices = app(SettingsRepository::class)->get('budget.prices');
    $open = app(SettingsRepository::class)->get(SttGrants::SETTING);
    foreach ([['price__assemblyai__live_captions', 0], ['open_live_sessions', SttGrants::MAX_OPEN], ['charge_unreported', false],
        ['grants_per_hour_free', SttGrants::MAX_HOUR], ['grants_per_hour_paid', SttGrants::MAX_HOUR]] as [$field, $value]) {
        Livewire::test(Settings::class)->set("data.{$field}", $value)->call('save')->assertActionMounted('confirmItsYou');
    }

    expect(app(SettingsRepository::class)->get('budget.prices'))->toBe($prices)
        ->and(app(SettingsRepository::class)->get(SttGrants::SETTING))->toBe($open)
        ->and((bool) app(SettingsRepository::class)->get(SttGrants::CHARGE_SETTING))->toBeTrue()
        ->and(app(SttGrants::class)->perHour(Fx::device(Fx::user())))->toBe(SttGrants::DEFAULT_HOUR_FREE);
});

it('asks for it before a plan\'s feature box changes, and changes it after the code', function () {
    $plan = Plan::query()->whereNull('archived_at')->firstOrFail();
    $feature = Plan::FEATURES[0];
    $before = $plan->featureMap()[$feature];
    $plans = Livewire::test(Plans::class)->call('toggleFeature', $plan->id, $feature)->assertActionMounted('confirmItsYou');
    expect($plan->fresh()->featureMap()[$feature])->toBe($before);
    $plans->fillForm(['proof' => adminCode()])->call('callMountedAction');
    expect($plan->fresh()->featureMap()[$feature])->toBe(! $before);
});
