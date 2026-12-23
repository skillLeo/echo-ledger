<?php

declare(strict_types=1);

use App\Filament\Pages\Upgrade\ChoosePlan;
use App\Filament\Pages\Upgrade\SendReceipt;
use App\Filament\Support\SettingsContext;
use App\Mail\UpgradeRequestAlertMail;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\StaffRole;
use App\Models\UpgradeRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Entitlements\UpgradeRequests;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| Owner decision of 23 Dec 2026: every upgrade request reaches the owner at once, as a bell notice and an email. The
| staff who answer upgrade requests (the super admin, and any role with upgrades.manage) hear of a new request, of its
| receipt or transaction ID, and of a plan a promo code switched on; staff without that permission hear nothing.
*/

uses(ApiClient::class);

require_once __DIR__.'/Support/receipt_helpers.php';

beforeEach(function () {
    Mail::fake();
    Fx::fakeRecordingsDisk();
    $this->owner = Fx::superAdmin(['email' => 'owner@example.test']);
    $this->billing = Fx::user(['email' => 'billing@example.test']);
    $this->billing->forceFill(['staff_role_id' => StaffRole::query()->where('key', 'billing')->value('id'), 'app_authentication_secret' => Fx::STAFF_TOTP_SECRET])->save();
    $this->support = Fx::user(['email' => 'support@example.test']);
    $this->support->forceFill(['staff_role_id' => StaffRole::query()->where('key', 'support')->value('id'), 'app_authentication_secret' => Fx::STAFF_TOTP_SECRET])->save();
    $this->person = Fx::user(['name' => 'Nida', 'email' => 'nida@example.test']);
    Workspace::query()->whereKey($this->person->current_workspace_id)->update(['plan_id' => Plan::free()->id]);
    $this->token = Fx::token(Fx::device($this->person));
});

afterEach(fn () => Fx::cleanupDisks());

/** The bell notices of [$user] about upgrade requests, by title: [title => body] (two can share a second). */
function upgradeBell(User $user): array
{
    return $user->fresh()->notifications()->latest()->get()
        ->filter(fn ($n): bool => ($n->data['kind'] ?? $n->data['viewData']['kind'] ?? null) === 'upgrade_requested' || str_contains((string) json_encode($n->data), 'upgrade_requested'))
        ->mapWithKeys(fn ($n): array => [(string) ($n->data['title'] ?? '') => (string) ($n->data['body'] ?? '')])
        ->all();
}

/** The alert emails queued to [$email], in order. */
function upgradeAlerts(string $email): array
{
    return Mail::queued(UpgradeRequestAlertMail::class, fn (UpgradeRequestAlertMail $m): bool => $m->hasTo($email))->values()->all();
}

it('tells the staff who answer upgrade requests at once, by bell and email, when a bank transfer request is made', function () {
    $id = $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'pro', 'message' => 'Paying from my office account'])->assertCreated()->json('id');
    $request = UpgradeRequest::query()->findOrFail($id);

    foreach ([$this->owner, $this->billing] as $staff) {
        $bell = upgradeBell($staff);
        expect($bell)->toBe(['New upgrade request: Pro' => "Nida (nida@example.test) · Rs 2,999 · {$request->reference_code}."]);
        $mails = upgradeAlerts($staff->email);
        expect($mails)->toHaveCount(1)
            ->and($mails[0]->kind)->toBe(UpgradeRequests::ALERT_REQUESTED)
            ->and($mails[0]->reference)->toBe($request->reference_code)
            ->and($mails[0]->note)->toBe('Paying from my office account')
            ->and($mails[0]->url)->toEndWith('/admin/upgrade-requests');
    }
    // The bell notice opens Admin panel › Upgrade requests.
    expect((string) json_encode($this->owner->notifications()->sole()->data))->toContain('admin\\/upgrade-requests');
    // Staff without upgrades.manage, and the customer, hear nothing of it.
    expect(upgradeBell($this->support))->toBe([])->and(upgradeAlerts('support@example.test'))->toBe([])
        ->and(upgradeAlerts('nida@example.test'))->toBe([]);

    $html = upgradeAlerts('owner@example.test')[0]->render();
    expect($html)->toContain('New upgrade request: Pro')->toContain('Nida (nida@example.test)')->toContain($request->reference_code)
        ->toContain('Paying from my office account')->toContain('Open upgrade requests');
});

it('tells them again at once, by bell and email, when the receipt and transaction ID arrive', function () {
    $id = $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'pro'])->assertCreated()->json('id');
    $this->api($this->token)->post("/api/upgrade-requests/{$id}/proofs", ['file' => receiptUpload(receiptPicture(), 'receipt.png')])->assertCreated();
    $this->api($this->token)->postJson("/api/upgrade-requests/{$id}/paid", ['payment_reference' => 'FT26313ABC7781', 'payer_name' => 'Nida Shah'])->assertOk();
    $request = UpgradeRequest::query()->findOrFail($id);

    $bell = upgradeBell($this->owner);
    expect($bell)->toHaveCount(2)
        ->and($bell['Receipt for Pro'])->toBe("Nida (nida@example.test) · Rs 2,999 · {$request->reference_code}. Transaction ID FT26313ABC7781.");
    $mails = upgradeAlerts('owner@example.test');
    expect($mails)->toHaveCount(2)
        ->and($mails[1]->kind)->toBe(UpgradeRequests::ALERT_RECEIPT)
        ->and($mails[1]->transaction)->toBe('FT26313ABC7781')
        ->and($mails[1]->payer)->toBe('Nida Shah')
        ->and($mails[1]->render())->toContain('Transaction ID: FT26313ABC7781')->toContain('Check the receipt against your account');
    expect(upgradeAlerts('billing@example.test'))->toHaveCount(2)->and(upgradeAlerts('support@example.test'))->toBe([]);
});

it('does the same for a request and receipt sent from the console', function () {
    Filament::setCurrentPanel('app');
    $this->actingAs($this->person, 'web');
    SettingsContext::forget();
    Livewire::test(ChoosePlan::class)->call('choose', 'pro')->call('submit');
    $request = UpgradeRequest::query()->where('user_id', $this->person->id)->sole();
    expect(upgradeAlerts('owner@example.test'))->toHaveCount(1);

    Livewire::test(SendReceipt::class, ['request' => $request->id])
        ->set('uploads', [UploadedFile::fake()->createWithContent('receipt.png', receiptPicture())])
        ->set('transactionId', 'FT26313ABC7781')->call('send');
    expect(collect(upgradeAlerts('owner@example.test'))->pluck('kind')->all())->toBe([UpgradeRequests::ALERT_REQUESTED, UpgradeRequests::ALERT_RECEIPT])
        ->and(array_keys(upgradeBell($this->owner)))->toContain('New upgrade request: Pro', 'Receipt for Pro');
});

it('keeps the console to the apps\' daily limit on plan requests, so staff inboxes cannot be flooded', function () {
    // Five tries from the apps (each counted, made or not) use up the day; the console's sixth is refused.
    foreach (range(1, 5) as $_) {
        $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'no-such-plan'])->assertUnprocessable();
    }
    Filament::setCurrentPanel('app');
    $this->actingAs($this->person, 'web');
    SettingsContext::forget();
    Livewire::test(ChoosePlan::class)->call('choose', 'pro')->call('submit')
        ->assertSet('error', __('Too many tries today. Please try again later.'))->assertNoRedirect();

    expect(UpgradeRequest::query()->count())->toBe(0)->and(upgradeAlerts('owner@example.test'))->toBe([]);
});

it('says so when a promo code switched the plan on, and says nothing of a free move down', function () {
    PromoCode::query()->create(['code' => 'FREEPRO', 'plan' => 'pro', 'percent' => 100, 'months' => 1, 'one_per_person' => true, 'active' => true]);
    $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'pro', 'promo_code' => 'FREEPRO'])->assertCreated()->assertJsonPath('status', 'approved');

    $bell = upgradeBell($this->owner);
    expect(array_keys($bell))->toBe(['Switched on with a promo code: Pro'])->and($bell['Switched on with a promo code: Pro'])->toContain('promo code FREEPRO (100 %)');
    $mails = upgradeAlerts('owner@example.test');
    expect($mails)->toHaveCount(1)->and($mails[0]->kind)->toBe(UpgradeRequests::ALERT_SWITCHED_ON)->and($mails[0]->promo)->toBe('FREEPRO')
        ->and($mails[0]->render())->toContain('Nothing to approve');

    // Back to Free at once (a lower plan that costs nothing) is not news for staff.
    Mail::fake();
    UpgradeRequest::query()->update(['status' => UpgradeRequest::APPROVED]);
    app(UpgradeRequests::class)->create($this->person, (int) $this->person->current_workspace_id, 'free', null, confirmRetention: true);
    expect(upgradeAlerts('owner@example.test'))->toBe([]);
});
