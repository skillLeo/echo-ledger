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
use App\Models\AuditEvent;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\StaffRole;
use App\Models\UpgradeRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\AccountDeletion;
use App\Services\Accounts\AccountEraser;
use App\Services\Deletions\Silence;
use App\Services\Entitlements\PaymentProofs;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\SettingsRepository;
use App\Services\Staff\Customers;
use App\Services\Storage\StorageAddons;
use App\Services\Workspaces\Workspaces;
use App\Support\WebAddresses;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Testing\Fakes\MailFake;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| Owner decision of 23 Dec 2026: every upgrade request reaches the owner at once, as a bell notice and an email. The
| staff who answer upgrade requests (the super admin, and any role with upgrades.manage) hear of a new request, of its
| receipt or transaction ID, of a plan a promo code switched on, of a request cancelled after its receipt, and of one that
| goes with a deleted account; staff without that permission hear nothing.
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

describe('a deleted account with a payment nobody has looked at', function () {
    /** The bell notices of [$staff] that money may have to go back, as they are kept. */
    function upgradeRefundBell(User $staff): array
    {
        return $staff->notifications()->get()->filter(fn (DatabaseNotification $n): bool => str_starts_with((string) $n->data['title'], 'Refund may be due: '))->values()->all();
    }

    /** What the staff who answer upgrade requests were told about such an account, each by email and in the bell: the same lines, in any order. */
    function upgradeRefundLines(object $test): array
    {
        $lines = null;
        foreach ([$test->owner, $test->billing] as $staff) {
            $bell = collect(upgradeRefundBell($staff))->map(fn (DatabaseNotification $n): string => htmlspecialchars_decode((string) $n->data['body'], ENT_QUOTES))->sort()->values()->all();
            $mails = collect(upgradeRefundNotices($staff->email))->pluck('body')->sort()->values()->all();
            expect($mails)->toBe(array_map(WebAddresses::unlinked(...), $bell))->and($lines ?? $bell)->toBe($bell);
            $lines = $bell;
        }
        // Staff without upgrades.manage hear nothing of it.
        expect(upgradeRefundBell($test->support))->toBe([])->and(upgradeRefundNotices($test->support->email))->toBe([]);

        return $lines;
    }

    /** The hourly run, [$days] days and a minute later. */
    function upgradeErasing(object $test, int $days = 0): void
    {
        $test->travel($days)->days();
        $test->travel(1)->minutes();
        expect(Artisan::call('echoledger:erase-accounts'))->toBe(0);
    }

    /** The next [$times] emails to staff, or to [$address] alone, cannot be queued; until Mail::fake(). */
    function upgradeQueueIsAway(int $times = PHP_INT_MAX, ?string $address = null): void
    {
        Mail::swap(new class(Mail::getFacadeRoot()->manager) extends MailFake
        {
            public int $left = 0;

            public ?string $address = null;

            public function queue($view, $queue = null)
            {
                return $view instanceof StaffNoticeMail && ($this->address === null || $view->hasTo($this->address)) && $this->left-- > 0
                    ? throw new RuntimeException('The queue is away.') : parent::queue($view, $queue);
            }
        });
        Mail::getFacadeRoot()->left = $times;
        Mail::getFacadeRoot()->address = $address;
    }

    /** Somebody who said that they paid for Pro in the person's workspace, and left it. @return array{0: User, 1: UpgradeRequest} */
    function upgradePaidAndLeft(object $test): array
    {
        $workspace = Workspace::query()->findOrFail($test->person->current_workspace_id);
        $left = Fx::user(['name' => 'Bilal', 'email' => 'bilal@example.test']);
        app(Workspaces::class)->addMember($workspace, $left, WorkspaceRole::Admin);
        app(Workspaces::class)->switchTo($left, $workspace);
        $request = ($test->paidRequest)($left->refresh());
        app(Workspaces::class)->removeMember($workspace, $left);

        return [$left, $request];
    }

    beforeEach(function () {
        $this->freezeSecond();
        $this->paid = now()->format('M j, Y');
        $this->proofs = app(PaymentProofs::class);
        $this->paidRequest = fn (?User $person = null): UpgradeRequest => $this->proofs->markPaid(upgradeAsked($person ?? $this->person), 'FT26313ABC7781', 'Nida Shah');
    });

    it('tells the staff at once, while the request still shows who it was, and with no name or address that would outlive the account', function () {
        $request = ($this->paidRequest)();
        $this->travel(2)->days();
        $gone = now()->addDays(AccountDeletion::GRACE_DAYS)->format('M j, Y');
        $this->api($this->token)->deleteJson('/api/account', ['password' => 'password'])->assertStatus(202);

        expect(upgradeRefundLines($this))->toBe(["An account is being deleted, and a customer's request for Pro goes with it. They said on {$this->paid} that they paid: "
            ."Rs 2,999 · {$request->reference_code}. Transaction ID FT26313ABC7781. The payment was not confirmed yet. Look whether the money came; if yes, send it back. "
            ."Until {$gone} the account can still be kept, and the request shows what they sent and how to reach them."]);
        foreach ([$this->owner, $this->billing] as $staff) {
            $mail = upgradeRefundNotices($staff->email)[0];
            $html = html_entity_decode(strip_tags($mail->render()), ENT_QUOTES | ENT_HTML5);
            expect($mail->title)->toBe('Refund may be due: Pro')
                // Admin panel › Upgrade requests, where the receipt and the address stand until then.
                ->and($mail->url)->toEndWith('/admin/upgrade-requests')
                ->and($html)->toContain("Rs 2,999 · {$request->reference_code}.")->toContain('Open upgrade requests');
            foreach ([$html, (string) json_encode([...$mail->envelope()->to, $mail->title, $mail->body, $mail->url]), (string) json_encode(upgradeRefundBell($staff)[0]->data)] as $kept) {
                expect($kept)->not->toContain('Nida')->not->toContain('nida@')->not->toContain((string) $this->person->email);
            }
        }

        // Once: also when the page is sent again, and by every later run.
        app(AccountDeletion::class)->schedule($this->person->fresh());
        upgradeErasing($this, 3);
        upgradeErasing($this, 4);
        expect(User::query()->find($this->person->id))->toBeNull()->and(UpgradeRequest::query()->find($request->id))->toBeNull()
            ->and(upgradeRefundLines($this))->toHaveCount(1);
    });

    it('says the day as staff read it, and a receipt that was added and not sent', function () {
        app(SettingsRepository::class)->set('display.timezone', 'Asia/Karachi');
        $this->travelTo(now()->addDay()->setTime(20, 30)); // the next day in Karachi
        $request = upgradeAsked($this->person);
        $this->api($this->token)->post("/api/upgrade-requests/{$request->id}/proofs", ['file' => receiptUpload(receiptPicture(), 'receipt.png')])->assertCreated();
        $request->fresh()->forceFill(['amount_due' => null, 'amount_due_pkr' => null])->save();
        app(AccountDeletion::class)->schedule($this->person->fresh());

        $day = now()->addDay();
        expect(upgradeRefundLines($this))->toBe(["An account is being deleted, and a customer's request for Pro goes with it. They added a receipt on {$day->format('M j, Y')} but did not send it: "
            ."{$request->reference_code}. The payment was not confirmed yet. Look whether the money came; if yes, send it back. "
            ."Until {$day->addDays(7)->format('M j, Y')} the account can still be kept, and the request shows what they sent and how to reach them."]);
    });

    it('does the same when staff start the deletion, and for each request on its own', function () {
        $plan = ($this->paidRequest)();
        $storage = UpgradeRequest::query()->create(['user_id' => $this->person->id, 'workspace_id' => $this->person->current_workspace_id, 'kind' => UpgradeRequest::KIND_STORAGE, 'plan' => 'free',
            'addon_bytes' => 5 * StorageAddons::GB, 'addon_period' => 'year', 'amount_due' => 'US$ 50 a year', 'currency' => 'USD', 'status' => UpgradeRequest::PENDING]);
        $this->proofs->markPaid($storage, 'FT26313ABC9999', null);
        app(Customers::class)->delete($this->person->fresh(), $this->owner);

        $lines = upgradeRefundLines($this);
        expect($lines)->toHaveCount(2)
            ->and(implode("\n", $lines))->toContain("a customer's request for Pro goes with it")->toContain("Rs 2,999 · {$plan->reference_code}. Transaction ID FT26313ABC7781.")
            ->toContain("a customer's request for +5 GB storage goes with it")->toContain("US\$ 50 a year · {$storage->reference_code}. Transaction ID FT26313ABC9999.");
    });

    it('says nothing without a receipt or a word that they paid, nor of a request that is decided', function (Closure $before) {
        $before->call($this);
        Mail::fake();
        $was = count(upgradeRefundBell($this->owner));
        app(AccountDeletion::class)->schedule($this->person->fresh());
        upgradeErasing($this);
        upgradeErasing($this, 7);

        expect(User::query()->find($this->person->id))->toBeNull()
            ->and(upgradeRefundNotices('owner@example.test'))->toBe([])->and(upgradeRefundBell($this->owner))->toHaveCount($was);
    })->with([
        'no request at all' => [function () {}],
        'a request and nothing more' => [function () {
            upgradeAsked($this->person);
        }],
        'a receipt taken off again' => [function () {
            $request = upgradeAsked($this->person);
            $receipt = $this->api($this->token)->post("/api/upgrade-requests/{$request->id}/proofs", ['file' => receiptUpload(receiptPicture(), 'receipt.png')])->assertCreated()->json('data.id');
            $this->api($this->token)->deleteJson("/api/upgrade-requests/{$request->id}/proofs/{$receipt}")->assertSuccessful();
        }],
        'declined' => [function () {
            app(UpgradeRequests::class)->decline(($this->paidRequest)(), $this->owner, 'We sent your money back.');
        }],
        'approved' => [function () {
            app(UpgradeRequests::class)->approve(($this->paidRequest)(), $this->owner, 'pro', null);
        }],
        'cancelled by the person, which staff heard of then' => [function () {
            $this->proofs->cancel(($this->paidRequest)(), $this->person);
        }],
        'somebody else\'s' => [function () {
            ($this->paidRequest)(Fx::user());
        }],
    ]);

    it('has nothing more to say when staff decide within the 7 days', function (string $decision) {
        // Asked for before this was told: the hourly run would say it now.
        $request = ($this->paidRequest)();
        $this->person->forceFill(['deletion_requested_at' => now(), 'deletes_at' => now()->addDays(7)])->save();
        $decision === 'declined' ? app(UpgradeRequests::class)->decline($request, $this->owner, 'We sent your money back.') : app(UpgradeRequests::class)->approve($request, $this->owner, 'pro', null);
        upgradeErasing($this);
        upgradeErasing($this, 7);

        expect(User::query()->find($this->person->id))->toBeNull()->and(upgradeRefundLines($this))->toBe([]);
    })->with(['declined', 'approved']);

    it('tells them again when the account was kept and is deleted later, and not because it was kept', function () {
        ($this->paidRequest)();
        app(AccountDeletion::class)->schedule($this->person->fresh());
        $this->travel(2)->days();
        $others = $this->owner->notifications()->count() - 1;
        expect(upgradeRefundLines($this))->toHaveCount(1)->and($others)->toBe(2); // the request and its receipt
        app(AccountDeletion::class)->cancel($this->person->fresh());
        // The request is open as before, so the bell does not say any more that it goes.
        expect(upgradeRefundBell($this->owner))->toBe([])->and(upgradeRefundBell($this->billing))->toBe([])->and($this->owner->notifications()->count())->toBe($others);
        upgradeErasing($this, 10);
        expect(upgradeRefundNotices('owner@example.test'))->toHaveCount(1)->and(upgradeRefundBell($this->owner))->toBe([])->and($this->person->fresh()->deletes_at)->toBeNull()
            ->and(UpgradeRequest::query()->sole()->isDecided())->toBeFalse();

        app(AccountDeletion::class)->schedule($this->person->fresh());
        $gone = now()->addDays(7)->format('M j, Y');
        upgradeErasing($this);
        upgradeErasing($this, 7);
        expect(upgradeRefundNotices('owner@example.test'))->toHaveCount(2)->and(upgradeRefundNotices('billing@example.test'))->toHaveCount(2)
            // The bell has the one that stays.
            ->and(upgradeRefundBell($this->owner))->toHaveCount(1)->and(upgradeRefundBell($this->owner)[0]->data['body'])->toContain("Until {$gone} the account")
            ->and(User::query()->find($this->person->id))->toBeNull();
    });

    it('says it once a day at most, however often the account is kept and deleted again', function () {
        ($this->paidRequest)();
        foreach (range(1, 5) as $_) {
            app(AccountDeletion::class)->schedule($this->person->fresh());
            app(AccountDeletion::class)->cancel($this->person->fresh());
        }
        app(AccountDeletion::class)->schedule($this->person->fresh());
        upgradeErasing($this);
        expect(upgradeRefundNotices('owner@example.test'))->toHaveCount(1)->and(upgradeRefundNotices('billing@example.test'))->toHaveCount(1);

        // The deletion that stays is said the next day.
        upgradeErasing($this, 1);
        upgradeErasing($this, 6);
        expect(upgradeRefundNotices('owner@example.test'))->toHaveCount(2)->and(User::query()->find($this->person->id))->toBeNull();
    });

    it('tells them of a payment in a team that stays, where others are owners too', function () {
        $team = app(Workspaces::class)->createFor($this->person, 'Studio');
        $partner = Fx::user(['name' => 'Bilal', 'email' => 'bilal@example.test']);
        app(Workspaces::class)->addMember($team, $partner, WorkspaceRole::Owner);
        app(Workspaces::class)->switchTo($this->person, $team);
        $request = ($this->paidRequest)($this->person->refresh());
        app(Workspaces::class)->switchTo($partner, $team);
        $theirs = ($this->paidRequest)($partner->refresh());
        app(AccountDeletion::class)->schedule($this->person->fresh());
        expect($request->workspace_id)->toBe($team->id)->and(upgradeRefundLines($this))->toHaveCount(1)->and(upgradeRefundLines($this)[0])->toContain($request->reference_code);

        upgradeErasing($this, 7);
        expect(upgradeRefundLines($this))->toHaveCount(1)->and(Workspace::query()->whereKey($team->id)->exists())->toBeTrue()
            ->and(UpgradeRequest::query()->find($request->id))->toBeNull()
            // The other owner's stays with the team, so there is nothing to say of it.
            ->and(UpgradeRequest::query()->findOrFail($theirs->id)->isDecided())->toBeFalse();
    });

    it('tells them of the payment of somebody who left the workspace that goes with the account', function () {
        [$left, $request] = upgradePaidAndLeft($this);

        // Nothing was said when the deletion was asked for, and no run came since.
        app(AccountEraser::class)->erase($this->person->fresh());
        expect(UpgradeRequest::query()->find($request->id))->toBeNull()->and(User::query()->find($left->id))->not->toBeNull()
            ->and(upgradeRefundLines($this))->toBe(["An account was deleted, and a customer's request for Pro went with it. They said on {$this->paid} that they paid: "
                ."Rs 2,999 · {$request->reference_code}. Transaction ID FT26313ABC7781. The payment was not confirmed yet. Look whether the money came; if yes, send it back. "
                .'Only this notice is left of the request.'])
            // Their own account is there, and their page says how to reach them.
            ->and(upgradeRefundNotices('owner@example.test')[0]->url)->toBe(ViewCustomer::getUrl(['record' => $left], panel: 'admin'));
    });

    it('tells them of every deletion the request goes with, whoever kept an account before', function (bool $theirsFirst) {
        // Bilal's request goes with his own account, and with the workspace of Nida, whom he left.
        [$left, $request] = upgradePaidAndLeft($this);
        [$first, $second] = $theirsFirst ? [$left, $this->person] : [$this->person, $left];
        app(AccountDeletion::class)->schedule($first->fresh());
        $this->travel(2)->days();
        app(AccountDeletion::class)->cancel($first->fresh());
        upgradeErasing($this, 20);
        expect(upgradeRefundNotices('owner@example.test'))->toHaveCount(1);

        app(AccountDeletion::class)->schedule($second->fresh());
        $gone = now()->addDays(7)->format('M j, Y');
        foreach ([$this->owner, $this->billing] as $staff) {
            expect(upgradeRefundNotices($staff->email))->toHaveCount(2)->and(upgradeRefundNotices($staff->email)[1]->body)->toContain("Until {$gone} the account")
                ->and(upgradeRefundBell($staff))->toHaveCount(1)->and(upgradeRefundBell($staff)[0]->data['body'])->toContain("Until {$gone} the account");
        }
        upgradeErasing($this, 7);
        expect(upgradeRefundNotices('owner@example.test'))->toHaveCount(2)->and(User::query()->find($second->id))->toBeNull()->and(User::query()->find($first->id))->not->toBeNull()
            ->and(UpgradeRequest::query()->find($request->id))->toBeNull();
    })->with(['the one whose workspace it is, then the one who asked' => false, 'the one who asked, then the one whose workspace it is' => true]);

    it('says both when two accounts it goes with are deleted at the same time, and keeps the one that stays true', function () {
        [$left] = upgradePaidAndLeft($this);
        app(AccountDeletion::class)->schedule($this->person->fresh());
        $this->travel(2)->days();
        app(AccountDeletion::class)->schedule($left->fresh());
        $gone = now()->addDays(7)->format('M j, Y');
        expect(upgradeRefundLines($this))->toHaveCount(2);

        app(AccountDeletion::class)->cancel($this->person->fresh());
        expect(upgradeRefundBell($this->owner))->toHaveCount(1)->and(upgradeRefundBell($this->owner)[0]->data['body'])->toContain("Until {$gone} the account");
    });

    it('says it also a second time in one day when the account goes now and no run comes after', function () {
        [$left] = upgradePaidAndLeft($this);
        app(AccountDeletion::class)->schedule($this->person->fresh());
        $left->forceFill(['deletion_requested_at' => now()->subDays(7), 'deletes_at' => now()])->save();
        upgradeErasing($this);

        expect(User::query()->find($left->id))->toBeNull()->and(upgradeRefundLines($this))->toHaveCount(2);
    });

    it('says nothing of an account that was kept while the hourly run was at the ones before it', function () {
        $second = Fx::user();
        foreach ([$this->person, $second] as $person) {
            ($this->paidRequest)($person);
            $person->forceFill(['deletion_requested_at' => now(), 'deletes_at' => now()->addDays(7)])->save();
        }
        $keeps = true;
        DatabaseNotification::creating(function () use (&$keeps, $second): void {
            if ($keeps) {
                $keeps = false;
                app(AccountDeletion::class)->cancel($second->fresh());
            }
        });
        upgradeErasing($this);

        expect($keeps)->toBeFalse()->and(upgradeRefundLines($this))->toHaveCount(1)->and(upgradeRefundLines($this)[0])->toContain(UpgradeRequest::query()->where('user_id', $this->person->id)->sole()->reference_code);
    });

    it('tells each member of staff once, also when one of them cannot get the email', function (string $address) {
        ($this->paidRequest)();
        Exceptions::fake();
        upgradeQueueIsAway(address: $address);
        app(AccountDeletion::class)->schedule($this->person->fresh());
        foreach (range(1, 5) as $_) {
            upgradeErasing($this);
        }
        foreach ([$this->owner, $this->billing] as $staff) {
            expect(upgradeRefundNotices($staff->email))->toHaveCount($staff->email === $address ? 0 : 1)->and(upgradeRefundBell($staff))->toHaveCount(1);
        }
        Exceptions::assertReportedCount(1);
    })->with(['owner@example.test', 'billing@example.test']);

    it('tells nobody twice when the log cannot keep that they were told, and tells them when the account goes', function () {
        ($this->paidRequest)();
        Exceptions::fake();
        $away = true;
        AuditEvent::creating(function (AuditEvent $entry) use (&$away): void {
            if ($away && $entry->event === 'payment_check_asked') {
                throw new RuntimeException('The log is away.');
            }
        });
        app(AccountDeletion::class)->schedule($this->person->fresh());
        foreach (range(1, 5) as $_) {
            upgradeErasing($this);
        }
        expect(upgradeRefundLines($this))->toBe([]);
        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'The log is away.');

        $away = false;
        upgradeErasing($this);
        upgradeErasing($this);
        expect(upgradeRefundLines($this))->toHaveCount(1);

        // Now or never: with the account gone no run comes after this one.
        $away = true;
        $last = Fx::user();
        ($this->paidRequest)($last);
        $last->forceFill(['deletion_requested_at' => now()->subDays(7), 'deletes_at' => now()])->save();
        upgradeErasing($this);
        expect(User::query()->find($last->id))->toBeNull()->and(upgradeRefundLines($this))->toHaveCount(2);
    });

    it('leaves out a transaction ID that is an address, which would outlive the account', function () {
        $request = $this->proofs->markPaid(upgradeAsked($this->person), 'nida@example.test', null);
        app(AccountDeletion::class)->schedule($this->person->fresh());

        expect(upgradeRefundLines($this))->toHaveCount(1)->and(upgradeRefundLines($this)[0])->toContain("Rs 2,999 · {$request->reference_code}. The payment was not confirmed yet.")
            ->not->toContain('Transaction ID')->not->toContain('@');
    });

    it('tells them when the account goes, if nobody could say it before', function () {
        $request = ($this->paidRequest)();
        $this->person->forceFill(['deletion_requested_at' => now()->subDays(7), 'deletes_at' => now()])->save();
        upgradeErasing($this);

        expect(User::query()->find($this->person->id))->toBeNull()
            ->and(upgradeRefundLines($this))->toBe(["An account was deleted, and a customer's request for Pro went with it. They said on {$this->paid} that they paid: "
                ."Rs 2,999 · {$request->reference_code}. Transaction ID FT26313ABC7781. The payment was not confirmed yet. Look whether the money came; if yes, send it back. "
                .'Only this notice is left of the request.'])
            ->and(upgradeRefundNotices('owner@example.test')[0]->url)->toEndWith('/admin/upgrade-requests');
    });

    it('never holds up the deletion when it cannot be sent, and the next hourly run says it, once', function () {
        ($this->paidRequest)();
        Exceptions::fake();
        upgradeQueueIsAway();
        $this->api($this->token)->deleteJson('/api/account', ['password' => 'password'])->assertStatus(202);
        expect($this->person->fresh()->deletes_at)->not->toBeNull();
        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'The queue is away.');
        upgradeErasing($this);

        Mail::fake();
        upgradeErasing($this);
        upgradeErasing($this);
        expect(upgradeRefundLines($this))->toHaveCount(1)->and(upgradeRefundLines($this)[0])->toContain('An account is being deleted');

        upgradeErasing($this, 7);
        expect(User::query()->find($this->person->id))->toBeNull()->and(upgradeRefundLines($this))->toHaveCount(1);
    });

    it('never holds up the deletion when the requests cannot be read', function () {
        ($this->paidRequest)();
        Exceptions::fake();
        $away = true;
        UpgradeRequest::retrieved(function () use (&$away): void {
            if ($away) {
                throw new RuntimeException('The requests are away.');
            }
        });
        $this->api($this->token)->deleteJson('/api/account', ['password' => 'password'])->assertStatus(202);
        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'The requests are away.');
        expect($this->person->fresh()->deletes_at)->not->toBeNull()->and(upgradeRefundLines($this))->toBe([]);

        $away = false;
        upgradeErasing($this);
        expect(upgradeRefundLines($this))->toHaveCount(1);
    });

    it('says the one when the other cannot be sent, and that one later', function () {
        ($this->paidRequest)();
        $storage = UpgradeRequest::query()->create(['user_id' => $this->person->id, 'workspace_id' => $this->person->current_workspace_id, 'kind' => UpgradeRequest::KIND_STORAGE, 'plan' => 'free',
            'addon_bytes' => 5 * StorageAddons::GB, 'addon_period' => 'month', 'amount_due' => 'Rs 500 a month', 'amount_due_pkr' => 500, 'currency' => 'PKR', 'status' => UpgradeRequest::PENDING]);
        $this->proofs->markPaid($storage, 'FT26313ABC9999', null);
        Exceptions::fake();
        upgradeQueueIsAway(times: 2); // to the owner and to the billing person
        app(AccountDeletion::class)->schedule($this->person->fresh());
        expect(upgradeRefundNotices('owner@example.test'))->toHaveCount(1)->and(upgradeRefundNotices('billing@example.test'))->toHaveCount(1);

        upgradeErasing($this);
        expect(upgradeRefundLines($this))->toHaveCount(2);
    });

    it('says it once when two runs come at the same moment', function () {
        ($this->paidRequest)();
        $this->person->forceFill(['deletion_requested_at' => now(), 'deletes_at' => now()->addDays(7)])->save();
        $runs = 0;
        DatabaseNotification::creating(function () use (&$runs): void {
            if ($runs++ === 0) {
                $this->proofs->tellOfDeletion($this->person->fresh());
            }
        });
        $this->proofs->tellOfDeletion($this->person->fresh());

        expect($runs)->toBe(2)->and(upgradeRefundLines($this))->toHaveCount(1); // the owner's and the billing person's
    });

    it('says it once when the erasure fails at its last step and runs again', function () {
        // In a team that stays, so that the request goes only with the account's row.
        $team = app(Workspaces::class)->createFor($this->person, 'Studio');
        app(Workspaces::class)->addMember($team, Fx::user(), WorkspaceRole::Owner);
        app(Workspaces::class)->switchTo($this->person, $team);
        $request = ($this->paidRequest)($this->person->refresh());
        app(AccountDeletion::class)->schedule($this->person->fresh());
        $fails = true;
        User::deleting(function () use (&$fails): void {
            if ($fails) {
                throw new RuntimeException('The database is away.');
            }
        });
        Exceptions::fake();
        $this->travel(8)->days();
        expect(Artisan::call('echoledger:erase-accounts'))->toBe(1)->and(UpgradeRequest::query()->find($request->id))->not->toBeNull();

        $fails = false;
        upgradeErasing($this);
        expect(User::query()->find($this->person->id))->toBeNull()->and(upgradeRefundLines($this))->toHaveCount(1);
    });

    it('says nothing while a restored backup is brought up to date, as they heard of it the first time', function () {
        ($this->paidRequest)();
        $before = AuditEvent::query()->where('event', 'payment_check_asked')->count();
        Silence::during(fn () => app(AccountEraser::class)->erase($this->person->fresh()));

        expect(User::query()->find($this->person->id))->toBeNull()->and(upgradeRefundLines($this))->toBe([])
            ->and(AuditEvent::query()->where('event', 'payment_check_asked')->count())->toBe($before);
    });

    it('erases the account also when neither the bell nor an email can be written', function () {
        $request = ($this->paidRequest)();
        $this->person->forceFill(['deletion_requested_at' => now()->subDays(7), 'deletes_at' => now()])->save();
        Exceptions::fake();
        upgradeQueueIsAway();
        DatabaseNotification::creating(fn () => throw new RuntimeException('The bell is away.'));
        upgradeErasing($this);

        expect(User::query()->find($this->person->id))->toBeNull()->and(upgradeRefundBell($this->owner))->toBe([]);
        // The error report is what is left of the request: with its reference, and nothing of the person.
        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === "Nobody could be told that a payment may have to go back: {$request->reference_code}.");
    });
});
