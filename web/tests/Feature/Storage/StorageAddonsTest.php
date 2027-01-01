<?php

declare(strict_types=1);

use App\Exceptions\ApiError;
use App\Filament\Admin\Pages\StorageAddonsPage;
use App\Filament\Admin\Pages\UpgradeRequestsPage;
use App\Filament\Admin\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Auth\EditProfile;
use App\Filament\Pages\Storage\GetMoreStorage;
use App\Filament\Pages\Upgrade\SendReceipt;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\UpgradeFlow;
use App\Mail\StaffNoticeMail;
use App\Mail\StorageAddonMail;
use App\Mail\UpgradeRequestAlertMail;
use App\Models\AuditEvent;
use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\StaffRole;
use App\Models\StorageAddon;
use App\Models\UpgradeRequest;
use App\Models\User;
use App\Models\UserAddon;
use App\Services\Entitlements\Entitlements;
use App\Services\Entitlements\PaymentProofs;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Storage\StorageAccount;
use App\Services\Storage\StorageAddons;
use App\Services\Storage\StorageMeter;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\Feature\Storage\Support\StorageFixtures as St;

/*
| STO-D (docs/PLAN_STORAGE.md §5, §6): storage add-ons bought without changing plan, on the payment receipts flow.
| Staff make packs (size, price, currency, which plans, on or off); a person asks for one from the API or the console,
| pays and sends a receipt as for a plan; staff who answer upgrade requests approve or decline. Approved storage counts
| until its end; when it ends or is refunded it stops counting and nothing is deleted, only new uploads wait for room.
*/

uses(ApiClient::class);

require_once dirname(__DIR__).'/Workspaces/Support/receipt_helpers.php';

const ADDON_GB = 1024 ** 3;

beforeEach(function () {
    $this->provesOnSignIn = true; // admin changes ask Confirm it's you (Admin/AdminProofTest)
    Mail::fake();
    Fx::fakeRecordingsDisk();
    $this->person = Fx::user(['name' => 'Nida', 'email' => 'nida@example.test']);
    $this->plan = St::plan($this->person, 2 * ADDON_GB, ['addons_allowed' => true]);
    $this->token = Fx::token(Fx::device($this->person));
    $this->pack = StorageAddon::query()->create(['name' => '+5 GB', 'bytes' => 5 * ADDON_GB, 'price' => 500, 'yearly_price' => 5000, 'currency' => 'PKR', 'active' => true, 'sort_order' => 1]);
});

afterEach(fn () => Fx::cleanupDisks());

function addonRequest(object $test, ?string $token = null, array $body = [])
{
    return (fn () => $this->api($token ?? $this->token)->postJson('/api/v1/storage/addon-requests', ['addon_id' => $this->pack->id, 'period' => 'month', ...$body]))->call($test);
}

function addonStaff(string $role): User
{
    $user = Fx::user();
    $user->forceFill(['staff_role_id' => StaffRole::query()->where('key', $role)->value('id'), 'app_authentication_secret' => Fx::STAFF_TOTP_SECRET])->save();

    return $user->fresh();
}

function addonOf(object $test): UpgradeRequest
{
    return UpgradeRequest::query()->where('user_id', $test->person->id)->where('kind', UpgradeRequest::KIND_STORAGE)->latest('created_at')->firstOrFail();
}

describe('the packs a person may buy', function () {
    it('lists the active packs for their plan, with prices, and says where to buy', function () {
        StorageAddon::query()->create(['name' => 'Old', 'bytes' => ADDON_GB, 'price' => 100, 'currency' => 'PKR', 'active' => false]);
        StorageAddon::query()->create(['name' => 'Team only', 'bytes' => 50 * ADDON_GB, 'price' => 3000, 'currency' => 'PKR', 'active' => true, 'plan_keys' => ['business']]);

        $body = $this->api($this->token)->getJson('/api/v1/storage/addons')->assertOk()->json('data');

        expect($body['allowed'])->toBeTrue()
            ->and($body['packs'])->toHaveCount(1)
            ->and($body['packs'][0])->toMatchArray(['id' => $this->pack->id, 'name' => '+5 GB', 'bytes' => 5 * ADDON_GB, 'currency' => 'PKR', 'price' => 500,
                'yearly_price' => 5000, 'price_text' => 'Rs 500 a month', 'yearly_price_text' => 'Rs 5,000 a year'])
            ->and($body['active'])->toBe([])
            ->and($body['request'])->toBeNull()
            ->and($body['buy_url'])->toEndWith('/app/settings/storage/more');
        // GET /api/v1/storage says it too (additive): the running add-ons and where "Get more storage" goes.
        $this->api($this->token)->getJson('/api/v1/storage')->assertOk()
            ->assertJsonPath('data.addons', [])->assertJsonPath('data.addons_allowed', true)
            ->assertJsonPath('data.get_more_url', $body['buy_url']);
    });

    it('offers none on a plan that takes no add-ons, and refuses a request there', function () {
        $this->plan->forceFill(['addons_allowed' => false])->save();
        app(Entitlements::class)->forget();

        $this->api($this->token)->getJson('/api/v1/storage/addons')->assertOk()
            ->assertJsonPath('data.allowed', false)->assertJsonPath('data.packs', []);
        addonRequest($this)->assertForbidden()->assertJsonPath('code', 'addons_not_allowed');
        expect(UpgradeRequest::query()->count())->toBe(0);
    });

    it('refuses a pack that is off or for other plans as unknown', function () {
        $this->pack->forceFill(['active' => false])->save();
        addonRequest($this)->assertNotFound()->assertJsonPath('code', 'addon_not_found');
        $this->pack->forceFill(['active' => true, 'plan_keys' => ['business']])->save();
        addonRequest($this)->assertNotFound()->assertJsonPath('code', 'addon_not_found');
        addonRequest($this, null, ['addon_id' => 999999])->assertNotFound();
        // No yearly price: only monthly.
        $this->pack->forceFill(['plan_keys' => null, 'yearly_price' => null])->save();
        addonRequest($this, null, ['period' => 'year'])->assertUnprocessable();
    });
});

describe('asking for a pack', function () {
    it('makes a request with its reference and amount, one at a time, beside a plan request', function () {
        $made = addonRequest($this)->assertCreated()->json();

        expect($made['kind'])->toBe('storage')
            ->and($made['status'])->toBe('pending')
            ->and($made['reference_code'])->toMatch(UpgradeRequest::REFERENCE_PATTERN)
            ->and($made['amount_due_pkr'])->toBe(500)
            ->and($made['amount_due'])->toBe('Rs 500 a month')
            ->and($made['addon'])->toMatchArray(['id' => $this->pack->id, 'name' => '+5 GB', 'bytes' => 5 * ADDON_GB, 'period' => 'month'])
            ->and($made['payment']['stage'])->toBe('awaiting_payment');
        addonRequest($this)->assertStatus(409)->assertJsonPath('code', 'request_pending')->assertJsonPath('request.id', $made['id']);

        // The newest storage request is in the list of packs; the plan request of the apps is not this one.
        $this->api($this->token)->getJson('/api/v1/storage/addons')->assertJsonPath('data.request.id', $made['id']);
        $this->api($this->token)->getJson('/api/upgrade-requests/latest')->assertNotFound();
        $this->api($this->token)->getJson('/api/me/entitlements')->assertJsonPath('upgrade_request', null);
        $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'pro'])->assertCreated()->assertJsonPath('kind', 'plan');

        // A year when the pack has a yearly price.
        app(PaymentProofs::class)->cancel(addonOf($this), $this->person);
        addonRequest($this, null, ['period' => 'year'])->assertCreated()->assertJsonPath('amount_due_pkr', 5000)->assertJsonPath('addon.period', 'year');
    });

    it('tells the person by email and Activity, in their language, and logs it', function () {
        addonRequest($this)->assertCreated();

        Mail::assertQueued(StorageAddonMail::class, fn (StorageAddonMail $m): bool => $m->state === 'requested' && $m->hasTo('nida@example.test')
            && $m->language === 'en' && str_contains($m->envelope()->subject, '5 GB'));
        $item = collect($this->api($this->token)->getJson('/api/activity')->assertOk()->json('data'))->firstWhere('kind', 'storage_addon_requested');
        expect($item)->not->toBeNull()->and($item['title'])->toContain('5 GB');
        $event = AuditEvent::query()->where('event', 'storage_addon_requested')->sole();
        expect($event->user_id)->toBe($this->person->id)->and($event->summary)->toContain(addonOf($this)->reference_code);

        // Urdu for a person who chose Urdu.
        $urdu = Fx::user(['email' => 'urdu@example.test']);
        $urdu->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
        St::plan($urdu, 2 * ADDON_GB, ['addons_allowed' => true]);
        app(StorageAddons::class)->request($urdu, (int) $urdu->current_workspace_id, $this->pack->id);
        Mail::assertQueued(StorageAddonMail::class, fn (StorageAddonMail $m): bool => $m->hasTo('urdu@example.test') && $m->language === 'ur'
            && preg_match('/\p{Arabic}/u', $m->envelope()->subject) === 1);
    });

    it('takes receipts through the payment receipts endpoints, and tells staff once it is paid', function () {
        $id = addonRequest($this)->json('id');

        $this->api($this->token)->post("/api/upgrade-requests/{$id}/proofs", ['file' => receiptUpload(receiptPicture(), 'receipt.png')])->assertCreated();
        $this->api($this->token)->postJson("/api/upgrade-requests/{$id}/paid", ['payment_reference' => 'FT 1234'])->assertOk()
            ->assertJsonPath('payment.stage', 'in_review')->assertJsonPath('kind', 'storage');
        expect(AuditEvent::query()->where('event', 'upgrade_paid')->sole()->summary)->toContain('5 GB');
    });

    it('reaches the staff who answer upgrade requests at once, bell and email, when asked for and when paid', function () {
        $staff = addonStaff('billing');
        $id = addonRequest($this)->assertCreated()->json('id');
        $alerts = fn (): array => Mail::queued(UpgradeRequestAlertMail::class, fn (UpgradeRequestAlertMail $m): bool => $m->hasTo($staff->email))->pluck('kind')->all();
        expect($alerts())->toBe([UpgradeRequests::ALERT_REQUESTED])
            ->and($staff->notifications()->count())->toBe(1)
            ->and((string) $staff->notifications()->sole()->data['title'])->toBe('New upgrade request: +5 GB storage');

        $this->api($this->token)->postJson("/api/upgrade-requests/{$id}/paid", ['payment_reference' => 'FT 1234'])->assertOk();
        expect($alerts())->toBe([UpgradeRequests::ALERT_REQUESTED, UpgradeRequests::ALERT_RECEIPT])->and($staff->notifications()->count())->toBe(2);
    });

    it('tells them to look for the money, bell and email, when a request is cancelled after its receipt', function () {
        $staff = addonStaff('billing');
        $id = addonRequest($this)->assertCreated()->json('id');
        $this->api($this->token)->postJson("/api/upgrade-requests/{$id}/paid", ['payment_reference' => 'FT 1234'])->assertOk();
        $this->api($this->token)->postJson("/api/upgrade-requests/{$id}/cancel")->assertOk();

        $mail = Mail::queued(StaffNoticeMail::class, fn (StaffNoticeMail $m): bool => $m->hasTo($staff->email))->sole();
        expect($mail->title)->toBe('Refund may be due: +5 GB storage')
            ->and($mail->body)->toContain('cancelled their request for +5 GB storage after saying they paid. Rs 500 · '.addonOf($this)->reference_code)
            ->and($mail->url)->toBe(ViewCustomer::getUrl(['record' => $this->person], panel: 'admin'))
            ->and($staff->notifications()->get()->where('data.title', 'Refund may be due: +5 GB storage'))->toHaveCount(1);
    });

    it('tells them too when the account is deleted after its receipt, without who it is', function () {
        $staff = addonStaff('billing');
        $id = addonRequest($this)->assertCreated()->json('id');
        $this->api($this->token)->postJson("/api/upgrade-requests/{$id}/paid", ['payment_reference' => 'FT 1234'])->assertOk();
        $this->api($this->token)->deleteJson('/api/account', ['password' => 'password'])->assertStatus(202);

        $mail = Mail::queued(StaffNoticeMail::class, fn (StaffNoticeMail $m): bool => $m->hasTo($staff->email))->sole();
        expect($mail->title)->toBe('Refund may be due: +5 GB storage')
            ->and($mail->body)->toContain("a customer's request for +5 GB storage goes with it")->toContain('Rs 500 · '.addonOf($this)->reference_code.'. Transaction ID FT1234.')
            ->not->toContain('Nida')->not->toContain('example')
            ->and($staff->notifications()->get()->where('data.title', 'Refund may be due: +5 GB storage'))->toHaveCount(1);
    });
});

describe('deciding', function () {
    it('adds the storage on approval until the end of the period, and tells the person', function () {
        $id = addonRequest($this)->json('id');
        $request = UpgradeRequest::query()->findOrFail($id);

        $addon = app(StorageAddons::class)->approve($request, Fx::superAdmin(), null, 'Thanks!');

        expect($addon->bytes)->toBe(5 * ADDON_GB)->and($addon->user_id)->toBe($this->person->id)
            ->and($addon->ends_at?->toDateString())->toBe(now()->addMonthNoOverflow()->toDateString())
            ->and($request->fresh()->status)->toBe(UpgradeRequest::APPROVED);
        $this->api($this->token)->getJson('/api/v1/storage')->assertOk()
            ->assertJsonPath('data.total_bytes', 7 * ADDON_GB)->assertJsonPath('data.addon_bytes', 5 * ADDON_GB)
            ->assertJsonPath('data.addons.0.bytes', 5 * ADDON_GB);
        $this->api($this->token)->getJson('/api/v1/storage/addons')->assertJsonPath('data.active.0.id', $addon->id)
            ->assertJsonPath('data.request.status', 'approved');
        Mail::assertQueued(StorageAddonMail::class, fn (StorageAddonMail $m): bool => $m->state === 'approved');
        expect($this->person->notifications()->where('data->viewData->kind', 'storage_addon_approved')->exists())->toBeTrue()
            ->and(AuditEvent::query()->where('event', 'storage_addon_approved')->count())->toBe(1);
        // Deciding again changes nothing: one add-on, and the request is decided.
        try {
            app(StorageAddons::class)->approve($request->fresh(), Fx::superAdmin());
            $this->fail('approved twice');
        } catch (ApiError $e) {
            expect($e->apiCode())->toBe('request_decided');
        }
        expect(UserAddon::query()->count())->toBe(1);
    });

    it('opens the approval email and Activity item on Settings › Storage', function () {
        $request = UpgradeRequest::query()->findOrFail(addonRequest($this)->json('id'));
        app(StorageAddons::class)->approve($request, Fx::superAdmin());
        $storage = EditProfile::settingsUrl('storage');

        Mail::assertQueued(StorageAddonMail::class, fn (StorageAddonMail $m): bool => $m->state === 'approved' && $m->url === $storage);
        $item = $this->person->notifications()->where('data->viewData->kind', 'storage_addon_approved')->sole();
        expect($item->data['viewData']['url'] ?? null)->toBe($storage);
    });

    it('keeps plan and storage requests apart when deciding', function () {
        $storage = UpgradeRequest::query()->findOrFail(addonRequest($this)->json('id'));
        $plan = UpgradeRequest::query()->findOrFail($this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'pro'])->assertCreated()->json('id'));

        foreach ([fn () => app(StorageAddons::class)->approve($plan, Fx::superAdmin()), fn () => app(StorageAddons::class)->decline($plan, Fx::superAdmin(), 'no'),
            fn () => app(UpgradeRequests::class)->approve($storage, Fx::superAdmin(), 'pro', null), fn () => app(UpgradeRequests::class)->decline($storage, Fx::superAdmin(), 'no')] as $decide) {
            try {
                $decide();
                $this->fail('decided the wrong kind');
            } catch (ApiError $e) {
                expect($e->apiCode())->toBe('wrong_kind')->and($e->getStatusCode())->toBe(409);
            }
        }
        expect($storage->fresh()->status)->toBe(UpgradeRequest::PENDING)->and($plan->fresh()->status)->toBe(UpgradeRequest::PENDING)
            ->and(UserAddon::query()->count())->toBe(0);
    });

    it('keeps the currency the request was made in', function () {
        $this->pack->forceFill(['currency' => 'USD', 'price' => 5, 'yearly_price' => 50])->save();
        $made = addonRequest($this, null, ['period' => 'year'])->assertCreated()->assertJsonPath('currency', 'USD')->assertJsonPath('amount_due_pkr', null);
        $request = UpgradeRequest::query()->findOrFail($made->json('id'));
        expect($request->currency)->toBe('USD');

        // Staff change the pack later: the request still says what was asked.
        $this->pack->forceFill(['currency' => 'PKR'])->save();
        $this->api($this->token)->getJson('/api/v1/storage/addons')->assertJsonPath('data.request.currency', 'USD');
        // The amount without its period, a year too.
        expect(UpgradeFlow::amount($request->fresh()))->not->toContain('a year')->toContain('50');
    });

    it('makes one add-on per request', function () {
        $request = UpgradeRequest::query()->findOrFail(addonRequest($this)->json('id'));
        app(StorageAddons::class)->approve($request, Fx::superAdmin());

        expect(fn () => UserAddon::query()->create(['user_id' => $this->person->id, 'storage_addon_id' => $this->pack->id, 'upgrade_request_id' => $request->id,
            'bytes' => ADDON_GB, 'period' => 'month', 'starts_at' => now(), 'ends_at' => now()->addMonth()]))->toThrow(QueryException::class);
    });

    it('adds nothing on decline, and tells the person why', function () {
        $request = UpgradeRequest::query()->findOrFail(addonRequest($this)->json('id'));

        app(StorageAddons::class)->decline($request, Fx::superAdmin(), 'No payment found.');

        expect($request->fresh()->status)->toBe(UpgradeRequest::DECLINED)->and(UserAddon::query()->count())->toBe(0)
            ->and(app(StorageAccount::class)->totalBytes($this->person->id))->toBe(2 * ADDON_GB);
        Mail::assertQueued(StorageAddonMail::class, fn (StorageAddonMail $m): bool => $m->state === 'declined' && $m->reply === 'No payment found.');
        expect($this->person->notifications()->where('data->viewData->kind', 'storage_addon_declined')->exists())->toBeTrue()
            ->and(AuditEvent::query()->where('event', 'storage_addon_declined')->count())->toBe(1);
    });

    it('stops counting an add-on that ends or is refunded, deleting nothing', function () {
        $request = UpgradeRequest::query()->findOrFail(addonRequest($this)->json('id'));
        $addon = app(StorageAddons::class)->approve($request, Fx::superAdmin(), now()->addDays(3));
        $kept = St::recording($this->person, 6 * ADDON_GB);
        app(StorageMeter::class)->refresh($this->person->id);
        expect(app(StorageAccount::class)->isFull($this->person->id))->toBeFalse();

        $this->travel(4)->days();
        expect(app(StorageAccount::class)->totalBytes($this->person->id))->toBe(2 * ADDON_GB)
            ->and(app(StorageAccount::class)->isFull($this->person->id))->toBeTrue();
        Artisan::call('storage:expire-addons');
        expect($addon->fresh()->ended_reason)->toBe('expired')
            ->and(AuditEvent::query()->where('event', 'storage_addon_expired')->count())->toBe(1)
            ->and(CaptureSession::query()->whereKey($kept->id)->exists())->toBeTrue();
        // Running it again logs nothing new.
        Artisan::call('storage:expire-addons');
        expect(AuditEvent::query()->where('event', 'storage_addon_expired')->count())->toBe(1);

        // A refund ends one now.
        $second = UserAddon::query()->create(['user_id' => $this->person->id, 'storage_addon_id' => $this->pack->id, 'bytes' => ADDON_GB, 'period' => 'month', 'starts_at' => now(), 'ends_at' => now()->addMonth()]);
        app(StorageAddons::class)->end($second, Fx::superAdmin(), 'refunded');
        expect($second->fresh()->ended_reason)->toBe('refunded')->and($second->fresh()->ends_at->isFuture())->toBeFalse()
            ->and(app(StorageAccount::class)->addonBytes($this->person->id))->toBe(0)
            ->and(AuditEvent::query()->where('event', 'storage_addon_refunded')->count())->toBe(1)
            ->and(CaptureSession::query()->whereKey($kept->id)->exists())->toBeTrue();
    });
});

describe('the end of an add-on', function () {
    it('reminds 3 days before the end and on the end day, with a Renew link to the same pack and period', function () {
        $request = UpgradeRequest::query()->findOrFail(addonRequest($this, null, ['period' => 'year'])->json('id'));
        $addon = app(StorageAddons::class)->approve($request, Fx::superAdmin(), now()->addDays(10));
        $renew = GetMoreStorage::getUrl(['pack' => $this->pack->id, 'period' => 'year'], panel: 'app');

        // Not yet.
        Artisan::call('storage:expire-addons');
        Mail::assertNotQueued(StorageAddonMail::class, fn (StorageAddonMail $m): bool => $m->state === 'ending');

        // 3 days before: an email and an Activity item, once.
        $this->travelTo($addon->ends_at->copy()->subDays(3)->addMinute());
        Artisan::call('storage:expire-addons');
        Artisan::call('storage:expire-addons');
        Mail::assertQueued(StorageAddonMail::class, fn (StorageAddonMail $m): bool => $m->state === 'ending' && $m->url === $renew && $m->language === 'en'
            && str_contains($m->envelope()->subject, '5 GB') && $m->until !== null);
        expect(collect(Mail::queued(StorageAddonMail::class))->where('state', 'ending')->count())->toBe(1);
        $ending = $this->person->notifications()->where('data->viewData->kind', 'storage_addon_ending')->get();
        expect($ending)->toHaveCount(1)->and($ending->first()->data['viewData']['url'] ?? null)->toBe($renew);
        // Still counting.
        expect(app(StorageAccount::class)->addonBytes($this->person->id))->toBe(5 * ADDON_GB);

        // The end day, in Urdu for a person who chose it: it ended, nothing is deleted, Renew again.
        $this->person->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
        $this->travelTo($addon->ends_at->copy()->addMinutes(5));
        Artisan::call('storage:expire-addons');
        Artisan::call('storage:expire-addons');
        Mail::assertQueued(StorageAddonMail::class, fn (StorageAddonMail $m): bool => $m->state === 'ended' && $m->url === $renew && $m->language === 'ur'
            && preg_match('/\p{Arabic}/u', $m->envelope()->subject) === 1);
        expect(collect(Mail::queued(StorageAddonMail::class))->where('state', 'ended')->count())->toBe(1)
            ->and($this->person->notifications()->where('data->viewData->kind', 'storage_addon_ended')->count())->toBe(1)
            ->and(app(StorageAccount::class)->addonBytes($this->person->id))->toBe(0);
    });

    it('starts a renewal approved before the end when the old one ends, with no gap and no overlap', function () {
        $ask = fn (): UpgradeRequest => app(StorageAddons::class)->request($this->person, (int) $this->person->current_workspace_id, $this->pack->id);
        $first = app(StorageAddons::class)->approve($ask(), Fx::superAdmin());
        $end = $first->ends_at->copy();

        // Renewing is a new request for the same pack, approved before the end.
        $this->travelTo($end->copy()->subDays(5));
        $second = app(StorageAddons::class)->approve($ask(), Fx::superAdmin());
        expect($second->starts_at->equalTo($end))->toBeTrue()
            ->and($second->ends_at->equalTo($end->copy()->addMonthNoOverflow()))->toBeTrue()
            ->and(app(StorageAccount::class)->addonBytes($this->person->id))->toBe(5 * ADDON_GB);
        Mail::assertQueued(StorageAddonMail::class, fn (StorageAddonMail $m): bool => $m->state === 'approved' && $m->startsOn !== null);

        // Renewed: no reminder and no "ended" for the first.
        $this->travelTo($end->copy()->subDays(2));
        Artisan::call('storage:expire-addons');
        $this->travelTo($end->copy()->subSecond());
        expect(app(StorageAccount::class)->addonBytes($this->person->id))->toBe(5 * ADDON_GB);
        $this->travelTo($end);
        expect(app(StorageAccount::class)->addonBytes($this->person->id))->toBe(5 * ADDON_GB);
        $this->travelTo($end->copy()->addHour());
        Artisan::call('storage:expire-addons');
        expect(collect(Mail::queued(StorageAddonMail::class))->whereIn('state', ['ending', 'ended'])->count())->toBe(0)
            ->and($first->fresh()->ended_reason)->toBe('expired')
            ->and(app(StorageAccount::class)->addonBytes($this->person->id))->toBe(5 * ADDON_GB);

        // The admin form starts the renewal at the old end too.
        $third = $ask();
        expect(app(StorageAddons::class)->startsAt($third)->equalTo($second->ends_at))->toBeTrue()
            ->and(app(StorageAddons::class)->defaultUntil($third)->equalTo($second->ends_at->copy()->addMonthNoOverflow()))->toBeTrue();
    });
});

describe('who may see and decide', function () {
    it('never shows or acts on another person\'s add-on request', function () {
        $id = addonRequest($this)->json('id');
        $bob = Fx::user();
        St::plan($bob, 2 * ADDON_GB, ['addons_allowed' => true]);
        $bobToken = Fx::token(Fx::device($bob));

        $this->api($bobToken)->getJson('/api/v1/storage/addons')->assertOk()->assertJsonPath('data.request', null);
        $this->api($bobToken)->post("/api/upgrade-requests/{$id}/proofs", ['file' => receiptUpload(receiptPicture())])->assertNotFound();
        $this->api($bobToken)->postJson("/api/upgrade-requests/{$id}/paid", ['payment_reference' => 'HIJACK'])->assertNotFound();
        $this->api($bobToken)->postJson("/api/upgrade-requests/{$id}/cancel")->assertNotFound();
        expect(UpgradeRequest::query()->findOrFail($id)->status)->toBe(UpgradeRequest::PENDING);

        // The console: Bob's request pages do not open Nida's request.
        Filament::setCurrentPanel('app');
        $this->actingAs($bob, 'web');
        $this->get(UpgradeFlow::statusUrl($id))->assertNotFound();
        $this->get(UpgradeFlow::payUrl($id))->assertNotFound();
    });

    it('lets only staff who answer upgrade requests approve or decline', function () {
        $request = UpgradeRequest::query()->findOrFail(addonRequest($this)->json('id'));

        // Not staff, or staff without the permission: no inbox, and the service refuses too.
        $this->actingAs($this->person, 'web');
        $this->get('/admin/upgrade-requests')->assertForbidden();
        $this->actingAs(addonStaff('support'), 'web');
        $this->get('/admin/upgrade-requests')->assertForbidden();
        expect(fn () => app(StorageAddons::class)->approve($request, addonStaff('read_only')))->toThrow(AuthorizationException::class)
            ->and(fn () => app(StorageAddons::class)->decline($request, $this->person, 'no'))->toThrow(AuthorizationException::class)
            ->and(UserAddon::query()->count())->toBe(0);

        // Billing answers it in the inbox.
        $this->actingAs(addonStaff('billing'), 'web');
        Filament::setCurrentPanel('admin');
        $this->get('/admin/upgrade-requests')->assertOk()->assertSee('+5 GB storage')->assertSee($request->reference_code);
        Livewire::test(UpgradeRequestsPage::class)
            ->callTableAction('approve', $request, ['until' => now()->addMonth()->format('Y-m-d H:i'), 'message' => null])->assertHasNoTableActionErrors();
        expect($request->fresh()->status)->toBe(UpgradeRequest::APPROVED)
            ->and((int) UserAddon::query()->where('user_id', $this->person->id)->sum('bytes'))->toBe(5 * ADDON_GB)
            // The plan did not change.
            ->and(app(Entitlements::class)->plan((int) $this->person->current_workspace_id)->key)->toBe($this->plan->key);
    });
});

describe('the admin pages', function () {
    it('makes, edits and switches off packs for staff who change plans', function () {
        $this->actingAs(Fx::superAdmin(), 'web');
        Filament::setCurrentPanel('admin');

        Livewire::test(StorageAddonsPage::class)->callAction('create', ['name' => '+20 GB', 'gb' => 20, 'price' => 1500, 'yearly_price' => null, 'currency' => 'PKR',
            'plan_keys' => ['pro'], 'active' => true, 'sort_order' => 2])->assertHasNoActionErrors();
        $pack = StorageAddon::query()->where('name', '+20 GB')->sole();
        expect($pack->bytes)->toBe(20 * ADDON_GB)->and($pack->plan_keys)->toBe(['pro'])->and($pack->price)->toBe(1500);

        Livewire::test(StorageAddonsPage::class)->callTableAction('edit', $pack, ['name' => '+20 GB', 'gb' => 25, 'price' => 1800, 'currency' => 'USD', 'plan_keys' => [], 'active' => true, 'sort_order' => 2])
            ->assertHasNoTableActionErrors();
        expect($pack->fresh()->bytes)->toBe(25 * ADDON_GB)->and($pack->fresh()->currency)->toBe('USD')->and($pack->fresh()->plan_keys)->toBeNull();
        Livewire::test(StorageAddonsPage::class)->callTableAction('toggle', $pack);
        expect($pack->fresh()->active)->toBeFalse();
        Livewire::test(StorageAddonsPage::class)->callAction('create', ['name' => 'Bad', 'gb' => 0, 'price' => -1, 'currency' => 'PKR'])->assertHasActionErrors(['gb', 'price']);
        Livewire::test(StorageAddonsPage::class)->callAction('create', ['name' => 'Free', 'gb' => 5, 'price' => 0, 'yearly_price' => 0, 'currency' => 'PKR'])->assertHasActionErrors(['price', 'yearly_price']);
        expect(AuditEvent::query()->where('event', 'storage_addon_created')->count())->toBe(1)
            ->and(AuditEvent::query()->where('event', 'storage_addon_changed')->count())->toBe(2);

        // Read-only staff see the packs but change nothing; support staff do not see the page.
        $this->actingAs(addonStaff('read_only'), 'web');
        Livewire::test(StorageAddonsPage::class)->assertActionHidden('create')->assertTableActionHidden('edit', $pack);
        $this->actingAs(addonStaff('support'), 'web');
        $this->get('/admin/storage-addons')->assertForbidden();
    });

    it('shows a customer\'s add-ons and ends one as a refund', function () {
        $addon = UserAddon::query()->create(['user_id' => $this->person->id, 'storage_addon_id' => $this->pack->id, 'bytes' => 5 * ADDON_GB, 'period' => 'month', 'starts_at' => now(), 'ends_at' => now()->addMonth()]);
        $this->actingAs(Fx::superAdmin(), 'web');
        Filament::setCurrentPanel('admin');

        $this->get(ViewCustomer::getUrl(['record' => $this->person->id], panel: 'admin'))->assertOk()->assertSee('data-storage-addons', false);
        Livewire::test(ViewCustomer::class, ['record' => $this->person->id])->callAction('storageAddonEnd', ['addon' => $addon->id, 'reason' => 'refunded'])->assertHasNoActionErrors();
        expect($addon->fresh()->ended_reason)->toBe('refunded');
    });
});

describe('the console', function () {
    beforeEach(function () {
        Filament::setCurrentPanel('app');
        $this->actingAs($this->person, 'web');
        SettingsContext::forget();
    });

    it('promises payment details on the next screen only when some are saved', function () {
        $this->get('/app/settings/storage/more')->assertOk()->assertSee('+5 GB')->assertDontSee('payment details on the next screen');

        app(SettingsRepository::class)->setMany(['payment.bank' => 'Example Bank', 'payment.account_number' => '0123456789']);
        SettingsContext::forget();
        $this->get('/app/settings/storage/more')->assertOk()->assertSee("You'll see our payment details on the next screen.", false);
    });

    it('lists the packs beside the plans, asks for one and goes on to pay', function () {
        $this->get('/app/settings/storage')->assertOk()->assertSee('Get more storage');
        $this->get('/app/settings/storage/more')->assertOk()->assertSee('+5 GB')->assertSee('Rs 500 a month');

        $page = Livewire::test(GetMoreStorage::class)->call('choose', $this->pack->id)->call('submit');
        $request = addonOf($this);
        $page->assertRedirect(UpgradeFlow::payUrl($request));
        $this->get(UpgradeFlow::payUrl($request))->assertOk()->assertSee('Pay for +5 GB storage')->assertSee('Rs 500');
        $this->get(UpgradeFlow::statusUrl($request))->assertOk()->assertSee('+5 GB storage request');
        // With a request open the page goes to it.
        $this->get('/app/settings/storage/more')->assertRedirect(UpgradeFlow::statusUrl($request));
        // The plan page still offers plans: a storage request is not a plan request.
        SettingsContext::forget();
        expect((string) $this->get('/app/settings/plan')->getContent())->not->toContain('+5 GB storage requested');
    });

    it('speaks Urdu', function () {
        foreach (InterfaceFlags::UI_V2 as $flag) {
            app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
        }
        $this->person->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
        SettingsContext::forget();
        $html = (string) $this->get('/app/settings/storage/more')->assertOk()->getContent();
        expect($html)->toContain('مزید اسٹوریج لیں')->not->toContain('>Get more storage<');
    });

    it('opens no other person\'s storage request page', function () {
        $other = Fx::user();
        St::plan($other, 2 * ADDON_GB, ['addons_allowed' => true]);
        $theirs = app(StorageAddons::class)->request($other, (int) $other->current_workspace_id, $this->pack->id);

        $this->get(UpgradeFlow::statusUrl($theirs))->assertNotFound();
        $this->get(UpgradeFlow::payUrl($theirs))->assertNotFound();
        $this->get(SendReceipt::getUrl(['request' => $theirs->id], panel: 'app'))->assertNotFound();
        // Their own opens.
        $this->actingAs($other, 'web');
        SettingsContext::forget();
        $this->get(UpgradeFlow::statusUrl($theirs))->assertOk()->assertSee($theirs->reference_code);
    });

    it('shows a plan without add-ons the way up, and always offers Get more storage in Settings', function () {
        // With add-ons: the packs, as the API's get_more_url.
        $url = $this->api($this->token)->getJson('/api/v1/storage')->json('data.get_more_url');
        $this->actingAs($this->person, 'web');
        $this->get('/app/settings/storage')->assertOk()->assertSee('Get more storage')->assertSee('href="'.e($url).'"', false);

        $this->plan->forceFill(['addons_allowed' => false])->save();
        app(Entitlements::class)->forget();
        SettingsContext::forget();
        $this->get('/app/settings/storage/more')->assertOk()->assertSee("Your plan doesn't include storage add-ons.");
        // Without add-ons the row stays, and opens the plans: the same place as get_more_url.
        $url = $this->api($this->token)->getJson('/api/v1/storage')->json('data.get_more_url');
        expect($url)->toBe(UpgradeFlow::chooseUrl());
        $this->actingAs($this->person, 'web');
        SettingsContext::forget();
        $this->get('/app/settings/storage')->assertOk()->assertSee('Get more storage')->assertSee('href="'.e($url).'"', false);
    });

    it('uses the same daily limit as the API for requests from the website', function () {
        // Five tries from the apps (each counted, found or not) use up the day; the website's sixth is refused.
        foreach (range(1, 5) as $_) {
            addonRequest($this, null, ['addon_id' => 999999])->assertNotFound();
        }
        addonRequest($this, null, ['addon_id' => 999999])->assertStatus(429);
        $this->actingAs($this->person, 'web');
        Livewire::test(GetMoreStorage::class)->call('choose', $this->pack->id)->call('submit')
            ->assertSet('error', __('Too many tries today. Please try again later.'))->assertNoRedirect();
        expect(UpgradeRequest::query()->count())->toBe(0);

        // And the other way: five from the website use up the apps' day.
        $other = Fx::user();
        St::plan($other, 2 * ADDON_GB, ['addons_allowed' => true]);
        $this->actingAs($other, 'web');
        foreach (range(1, 5) as $_) {
            SettingsContext::forget();
            Livewire::test(GetMoreStorage::class)->call('choose', $this->pack->id)->call('submit');
            app(StorageAddons::class)->openFor($other)?->forceFill(['status' => UpgradeRequest::DECLINED, 'cancelled_at' => now()])->save();
        }
        addonRequest($this, Fx::token(Fx::device($other)))->assertStatus(429);
    });

    it('moves between packs with the arrow keys', function () {
        StorageAddon::query()->create(['name' => '+20 GB', 'bytes' => 20 * ADDON_GB, 'price' => 1500, 'currency' => 'PKR', 'active' => true, 'sort_order' => 2]);
        $html = (string) $this->get('/app/settings/storage/more')->assertOk()->getContent();

        // One tab stop for the group (the chosen pack), and the arrows move the choice.
        expect(substr_count($html, 'role="radio"'))->toBeGreaterThanOrEqual(2)
            ->and($html)->toContain('x-on:keydown.arrow-down.prevent')->toContain('x-on:keydown.arrow-up.prevent')
            ->toContain('x-on:keydown.arrow-right.prevent')->toContain('x-on:keydown.arrow-left.prevent')
            ->and(preg_match_all('/data-addon-card="\d+"\s+tabindex="0"/', $html))->toBe(1)
            ->and(preg_match_all('/data-addon-card="\d+"\s+tabindex="-1"/', $html))->toBe(1);
    });

    it('opens on the pack and period of a Renew link', function () {
        Livewire::withQueryParams(['pack' => $this->pack->id, 'period' => 'year'])->test(GetMoreStorage::class)
            ->assertSet('pack', $this->pack->id)->assertSet('period', 'year');
        // A period the pack does not sell falls back to a month.
        $this->pack->forceFill(['yearly_price' => null])->save();
        Livewire::withQueryParams(['pack' => $this->pack->id, 'period' => 'year'])->test(GetMoreStorage::class)->assertSet('period', 'month');
    });

    it('says add-ons do not renew on their own, and how renewing and cancelling work', function () {
        $this->get('/app/settings/storage/more')->assertOk()
            ->assertSee("Add-ons don't renew on their own: you pay by bank transfer or JazzCash, with no automatic payments and no part-period charges.", false)
            ->assertSee('We remind you 3 days before one ends. Renewing is a new request; once approved before the end date, the new period starts when the old one ends, with no gap and no overlap.', false)
            ->assertSee("To cancel, don't renew: the add-on simply ends. Nothing you stored is deleted.", false);
    });
});
