<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Exceptions\ApiError;
use App\Filament\Admin\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Pages\Upgrade\ChoosePlan;
use App\Filament\Pages\Upgrade\RequestStatus;
use App\Filament\Pages\Upgrade\SendReceipt;
use App\Filament\Support\SettingsContext;
use App\Mail\StaffNoticeMail;
use App\Mail\UpgradeRequestAlertMail;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\StaffRole;
use App\Models\UpgradeRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Entitlements\PaymentProofs;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\Workspaces\Workspaces;
use App\Support\WebAddresses;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| Owner decision of 23 Dec 2026: every upgrade request reaches the owner at once, as a bell notice and an email. The
| staff who answer upgrade requests (the super admin, and any role with upgrades.manage) hear of a new request, of its
| receipt or transaction ID, of a plan a promo code switched on, and of a request cancelled after its receipt; staff
| without that permission hear nothing.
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

/** The emails about a cancelled request that may have been paid, queued to [$email], in order. */
function upgradeRefundNotices(string $email): array
{
    return Mail::queued(StaffNoticeMail::class, fn (StaffNoticeMail $m): bool => $m->hasTo($email))->values()->all();
}

/** A new request of [$person] for Pro in the workspace they are in. */
function upgradeAsked(User $person): UpgradeRequest
{
    return app(UpgradeRequests::class)->create($person, (int) $person->current_workspace_id, 'pro', null);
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

it('tells the staff to look for the money, by bell and email, when a person cancels after sending a receipt', function () {
    $id = $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'pro'])->assertCreated()->json('id');
    $this->api($this->token)->post("/api/upgrade-requests/{$id}/proofs", ['file' => receiptUpload(receiptPicture(), 'receipt.png')])->assertCreated();
    $this->api($this->token)->postJson("/api/upgrade-requests/{$id}/paid", ['payment_reference' => 'FT26313ABC7781'])->assertOk();
    $this->api($this->token)->postJson("/api/upgrade-requests/{$id}/cancel")->assertOk()->assertJsonPath('payment.stage', 'cancelled');
    $reference = UpgradeRequest::query()->findOrFail($id)->reference_code;

    $line = "Nida (nida@example.test) cancelled their request for Pro after saying they paid. Rs 2,999 · {$reference}. Transaction ID FT26313ABC7781. "
        .'The payment was not confirmed yet. Look whether the money came; if yes, send it back.';
    foreach ([$this->owner, $this->billing] as $staff) {
        expect(upgradeBell($staff)['Refund may be due: Pro'] ?? null)->toBe($line);
        $mails = upgradeRefundNotices($staff->email);
        expect($mails)->toHaveCount(1)
            ->and($mails[0]->title)->toBe('Refund may be due: Pro')
            ->and($mails[0]->body)->toBe(WebAddresses::unlinked($line))
            // Their page in Admin panel › Customers.
            ->and($mails[0]->url)->toBe(ViewCustomer::getUrl(['record' => $this->person], panel: 'admin'))
            ->and(html_entity_decode(strip_tags($mails[0]->render()), ENT_QUOTES | ENT_HTML5))->toContain("Rs 2,999 · {$reference}.")->toContain('Open their page');
    }
    // Staff without upgrades.manage, and the person, hear nothing of it.
    expect(upgradeBell($this->support))->toBe([])->and(upgradeRefundNotices('support@example.test'))->toBe([])
        ->and(upgradeRefundNotices('nida@example.test'))->toBe([]);
});

it('tells them once when one request is cancelled in two places, also after a receipt was sent again', function () {
    $proofs = app(PaymentProofs::class);
    $request = upgradeAsked($this->person);
    $proofs->markPaid($request, 'FT26313ABC7781', null);
    $proofs->requestNewReceipt($request->fresh(), $this->owner, 'The receipt is cut off.');
    $proofs->markPaid($request->fresh(), 'FT26313ABC7782', null);
    // Another tab has it open still.
    $open = UpgradeRequest::query()->findOrFail($request->id);

    Filament::setCurrentPanel('app');
    $this->actingAs($this->person, 'web');
    SettingsContext::forget();
    Livewire::test(RequestStatus::class, ['request' => $request->id])->callAction('cancelRequest');
    expect(fn () => $proofs->cancel($open, $this->person))->toThrow(fn (ApiError $e) => expect($e->apiCode())->toBe('request_decided'));

    foreach ([$this->owner, $this->billing] as $staff) {
        expect(upgradeRefundNotices($staff->email))->toHaveCount(1)
            ->and($staff->fresh()->notifications()->get()->where('data.title', 'Refund may be due: Pro'))->toHaveCount(1);
    }
    expect(upgradeRefundNotices('owner@example.test')[0]->body)->toContain('Transaction ID FT26313ABC7782.');
});

it('stays quiet without a receipt and when staff decline, and counts a receipt added but not sent', function () {
    $proofs = app(PaymentProofs::class);
    $add = fn (UpgradeRequest $request): string => (string) $this->api($this->token)
        ->post("/api/upgrade-requests/{$request->id}/proofs", ['file' => receiptUpload(receiptPicture(), 'receipt.png')])->assertCreated()->json('data.id');

    $proofs->cancel(upgradeAsked($this->person), $this->person);
    // Taken off again before it was sent.
    $request = upgradeAsked($this->person);
    $receipt = $add($request);
    $this->api($this->token)->deleteJson("/api/upgrade-requests/{$request->id}/proofs/{$receipt}")->assertSuccessful();
    $proofs->cancel($request, $this->person);
    // Staff looked for the money themselves before they declined.
    $request = upgradeAsked($this->person);
    $proofs->markPaid($request, 'FT26313ABC7781', null);
    app(UpgradeRequests::class)->decline($request->fresh(), $this->owner, 'No payment found.');
    expect(upgradeRefundNotices('owner@example.test'))->toBe([]);

    $request = upgradeAsked($this->person);
    $add($request);
    $proofs->cancel($request, $this->person);
    $mails = upgradeRefundNotices('owner@example.test');
    expect($mails)->toHaveCount(1)
        ->and($mails[0]->body)->toContain("cancelled their request for Pro with a receipt added but not sent. Rs 2,999 · {$request->reference_code}. The payment was not confirmed yet.");
});

it('tells them also while a new receipt is asked for, and leaves out an amount that is not known', function () {
    $proofs = app(PaymentProofs::class);
    $request = upgradeAsked($this->person);
    $proofs->markPaid($request, 'FT26313ABC7781', null);
    $proofs->requestNewReceipt($request->fresh(), $this->owner, 'Please send the receipt too.');
    $request->fresh()->forceFill(['amount_due' => null, 'amount_due_pkr' => null])->save();
    $proofs->cancel($request->fresh(), $this->person);

    $mails = upgradeRefundNotices('owner@example.test');
    expect($mails)->toHaveCount(1)
        ->and($mails[0]->body)->toContain("after saying they paid. {$request->reference_code}. Transaction ID FT26313ABC7781. The payment was not confirmed yet.");
});

it('names the person who asked and opens their page, also in a team they do not own', function () {
    $team = Workspace::query()->findOrFail($this->person->current_workspace_id);
    $admin = Fx::user(['name' => 'Bilal', 'email' => 'bilal@example.test']);
    app(Workspaces::class)->addMember($team, $admin, WorkspaceRole::Admin);
    app(Workspaces::class)->switchTo($admin, $team);
    $request = upgradeAsked($admin->refresh());
    app(PaymentProofs::class)->markPaid($request, 'FT26313ABC7781', null);
    app(PaymentProofs::class)->cancel($request->fresh(), $admin);

    $mails = upgradeRefundNotices('owner@example.test');
    expect($request->workspace_id)->toBe($team->id)->and($mails)->toHaveCount(1)
        ->and($mails[0]->body)->toStartWith(WebAddresses::unlinked('Bilal (bilal@example.test) cancelled their request for Pro'))
        ->and($mails[0]->url)->toBe(ViewCustomer::getUrl(['record' => $admin], panel: 'admin'));
});
