<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\ApiCredentials;
use App\Jobs\ProcessFreemiusWebhookJob;
use App\Mail\StaffNoticeMail;
use App\Mail\UpgradeDecidedMail;
use App\Models\AuditEvent;
use App\Models\FreemiusLicense;
use App\Models\Plan;
use App\Models\UpgradeRequest;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Models\Workspace;
use App\Services\CardPayments\CardCheckout;
use App\Services\CardPayments\CardPaymentEvents;
use App\Services\CardPayments\Freemius;
use App\Services\CredentialVault;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Support\WebAddresses;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Admin\Support\AdminTestHelpers;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(AdminTestHelpers::class);

require_once __DIR__.'/Support/freemius_helpers.php';

/*
 * POST /api/webhooks/freemius: signed over the raw body, refused unsigned, for another product, replayed or too old;
 * each license's state applied once, in order, to the workspace of the request that went to card checkout, the first
 * time exactly as an approved bank transfer. Staff hear of what cannot be applied by itself, and of refunds.
 */

beforeEach(function () {
    Mail::fake();
    Carbon::setTestNow(Carbon::parse('2027-01-10 09:00:00', 'UTC'));
    $this->staff = Fx::superAdmin(['email' => 'owner@example.test']);
    $this->person = Fx::user(['name' => 'Nida Shah', 'email' => 'nida.shah@example.test']);
    $this->workspace = Workspace::query()->findOrFail($this->person->current_workspace_id);
    $this->workspace->forceFill(['plan_id' => Plan::free()->id, 'plan_expires_at' => null])->save();
    fsxConfigure();
    fsxMapPlans();
    app(InterfaceFlags::class)->set(InterfaceFlags::CARD_PAYMENTS, false, 0, [], [$this->person->id], 'off');
    $this->request = fsxStartedRequest($this->person);
    Mail::fake(); // the request's own alert to staff is not what these tests count
});

afterEach(fn () => Carbon::setTestNow());

/** The workspace's plan key and end, as stored. */
function fsxPlanOf(Workspace $workspace): array
{
    $workspace = $workspace->fresh();

    return [Plan::query()->whereKey($workspace->plan_id)->value('key'), $workspace->plan_expires_at?->toDateTimeString()];
}

/** Where the card plan of a license expiring at [$expiration] ends: the grace after it (CardPaymentEvents::GRACE_HOURS). */
function fsxEnds(string $expiration): string
{
    return Carbon::parse($expiration, 'UTC')->addHours(CardPaymentEvents::GRACE_HOURS)->toDateTimeString();
}

/** The staff notices (bell titles) [$staff] got about card payments. */
function fsxStaffBell(User $staff): array
{
    return $staff->fresh()->notifications()->get()->map(fn ($n): string => (string) ($n->data['title'] ?? ''))
        ->filter(fn (string $title): bool => str_starts_with($title, 'Card payment'))->values()->all();
}

describe('the signature and the product', function () {
    it('refuses an unsigned event, a wrong signature and a body changed after signing, storing nothing', function () {
        $event = fsxEvent('license.created', 'nida.shah@example.test');
        $body = (string) json_encode($event);

        fsxPost($this, $body, '')->assertStatus(401)->assertJsonPath('code', 'invalid_signature');
        fsxPost($this, $body, fsxSign($body, 'another-made-up-secret'))->assertStatus(401);
        fsxPost($this, $body, 'not-a-signature')->assertStatus(401);
        $changed = str_replace(FSX_PRO, FSX_BUSINESS, $body);
        fsxPost($this, $changed, fsxSign($body))->assertStatus(401);

        expect(WebhookEvent::query()->count())->toBe(0)->and(FreemiusLicense::query()->count())->toBe(0)
            ->and(fsxPlanOf($this->workspace))->toBe(['free', null])->and($this->request->fresh()->status)->toBe(UpgradeRequest::PENDING);
    });

    it('answers 503 while Freemius is not set up, and 403 for another product', function () {
        $event = fsxEvent('license.created', 'nida.shah@example.test');
        app(CredentialVault::class)->forget('freemius', 'secret_key');
        fsxPost($this, $event)->assertStatus(503)->assertJsonPath('code', 'not_configured');

        fsxConfigure();
        fsxPost($this, [...$event, 'plugin_id' => '99999'])->assertStatus(403)->assertJsonPath('code', 'wrong_product');
        fsxPost($this, '{not json', fsxSign('{not json'))->assertStatus(400);
        expect(WebhookEvent::query()->count())->toBe(0)->and(fsxPlanOf($this->workspace))->toBe(['free', null]);

        // No product named: taken, as Freemius's own events always come for one product.
        $noProduct = fsxEvent('license.created', 'nida.shah@example.test');
        unset($noProduct['plugin_id']);
        fsxPost($this, $noProduct)->assertOk();
        expect(fsxPlanOf($this->workspace)[0])->toBe('pro');
    });

    it('lists the webhook\'s address on API Credentials', function () {
        $this->signInAsAdmin();
        Filament::setCurrentPanel('admin');
        $this->get('/admin/api-credentials')->assertOk()->assertSee('Freemius webhook (card payments):')->assertSee(rtrim((string) config('app.url'), '/').'/api/webhooks/freemius');
        expect(ApiCredentials::canAccess())->toBeTrue();
    });
});

describe('a paid license', function () {
    it('applies license.created to the request\'s workspace until the expiration, as an approved bank transfer, once', function () {
        $expiration = '2027-02-10 09:00:00';
        $event = fsxEvent('license.created', 'NIDA.Shah@example.test', ['expiration' => $expiration]);

        fsxPost($this, $event)->assertOk()->assertExactJson(['received' => true]);

        $request = $this->request->fresh();
        expect(fsxPlanOf($this->workspace))->toBe(['pro', fsxEnds($expiration)])
            ->and($request->status)->toBe(UpgradeRequest::APPROVED)->and($request->approved_plan)->toBe('pro')
            ->and($request->approved_until?->toDateTimeString())->toBe(fsxEnds($expiration))->and($request->decided_by)->toBeNull();
        $audit = AuditEvent::query()->where('event', 'upgrade_approved')->sole();
        expect($audit->summary)->toBe('Upgrade to Pro approved for nida.shah@example.test by Card payment (Freemius)')
            ->and($audit->actor)->toBe('system')->and($audit->user_id)->toBe($this->person->id);
        $license = FreemiusLicense::query()->sole();
        expect($license->only(['fs_license_id', 'user_id', 'workspace_id', 'upgrade_request_id', 'plan_key', 'fs_plan_id', 'fs_user_id', 'is_cancelled']))->toBe([
            'fs_license_id' => '5001', 'user_id' => $this->person->id, 'workspace_id' => $this->workspace->id, 'upgrade_request_id' => $request->id,
            'plan_key' => 'pro', 'fs_plan_id' => FSX_PRO, 'fs_user_id' => FSX_USER_ID, 'is_cancelled' => false,
        ])->and($license->expiration?->toDateTimeString())->toBe($expiration);
        Mail::assertQueued(UpgradeDecidedMail::class, 1);
        $notices = $this->person->fresh()->notifications()->count();
        $stored = WebhookEvent::query()->sole();
        expect($stored->provider)->toBe('freemius')->and($stored->idempotency_key)->toBe($event['id'])
            ->and($stored->status)->toBe('processed')->and($stored->payload)->toBeNull();

        // The same delivery again: answered, nothing done, one row.
        fsxPost($this, $event)->assertOk()->assertJsonPath('duplicate', true);
        // The same state in another event: nothing changes, nobody is told twice.
        fsxPost($this, fsxEvent('license.updated', 'nida.shah@example.test', ['expiration' => $expiration]))->assertOk();

        expect(WebhookEvent::query()->where('idempotency_key', $event['id'])->count())->toBe(1)
            ->and(FreemiusLicense::query()->count())->toBe(1)
            ->and(AuditEvent::query()->whereIn('event', ['upgrade_approved', 'plan_assigned'])->count())->toBe(1)
            ->and($this->person->fresh()->notifications()->count())->toBe($notices)
            ->and(fsxPlanOf($this->workspace))->toBe(['pro', fsxEnds($expiration)]);
        Mail::assertQueued(UpgradeDecidedMail::class, 1);
    });

    it('keys an event with no id by its raw body\'s SHA-256, and still refuses its replay', function () {
        $event = fsxEvent('license.created', 'nida.shah@example.test');
        unset($event['id']);
        $body = (string) json_encode($event);

        fsxPost($this, $body)->assertOk()->assertExactJson(['received' => true]);
        fsxPost($this, $body)->assertOk()->assertJsonPath('duplicate', true);
        expect(WebhookEvent::query()->sole()->idempotency_key)->toBe(hash('sha256', $body));
    });

    it('extends and shortens the plan\'s end on the same plan, quietly', function () {
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
        $notices = $this->person->fresh()->notifications()->count();

        Carbon::setTestNow(now()->addMinute());
        fsxPost($this, fsxEvent('license.extended', 'nida.shah@example.test', ['expiration' => '2027-03-10 09:00:00']))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe(['pro', fsxEnds('2027-03-10 09:00:00')])
            ->and(AuditEvent::query()->where('event', 'plan_assigned')->latest('id')->value('summary'))->toBe('Card payment (Freemius): nida.shah@example.test is now on the Pro plan until 2027-03-11');

        Carbon::setTestNow(now()->addMinute());
        fsxPost($this, fsxEvent('license.shortened', 'nida.shah@example.test', ['expiration' => '2027-02-20 09:00:00']))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe(['pro', fsxEnds('2027-02-20 09:00:00')])
            ->and($this->person->fresh()->notifications()->count())->toBe($notices);
    });

    it('moves to the new plan on license.plan.changed, and tells the person', function () {
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
        Carbon::setTestNow(now()->addMinute());

        fsxPost($this, fsxEvent('license.plan.changed', 'nida.shah@example.test', ['plan_id' => FSX_BUSINESS, 'expiration' => '2027-02-10 09:00:00']))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe(['business', fsxEnds('2027-02-10 09:00:00')])
            ->and(FreemiusLicense::query()->sole()->plan_key)->toBe('business')
            ->and(json_encode($this->person->fresh()->notifications()->latest('created_at')->first()?->data))->toContain('You are on :plan now')->toContain('Business');
    });

    it('keeps the plan until its end on license.cancelled, noting the cancellation', function () {
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
        $notices = $this->person->fresh()->notifications()->count();
        Carbon::setTestNow(now()->addMinute());

        fsxPost($this, fsxEvent('license.cancelled', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00', 'is_cancelled' => true]))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe(['pro', fsxEnds('2027-02-10 09:00:00')])->and(FreemiusLicense::query()->sole()->is_cancelled)->toBeTrue()
            ->and($this->person->fresh()->notifications()->count())->toBe($notices);

        // One that names the license only (data.license_id) is noted the same way.
        FreemiusLicense::query()->update(['is_cancelled' => false]);
        Carbon::setTestNow(now()->addMinute());
        fsxPost($this, fsxEvent('license.cancelled', 'nida.shah@example.test', null, ['data' => ['license_id' => '5001']]))->assertOk();
        expect(FreemiusLicense::query()->sole()->is_cancelled)->toBeTrue()->and(fsxPlanOf($this->workspace)[0])->toBe('pro');
    });

    it('ends the plan on license.expired the way an expiring bank plan ends, and on license.deleted', function () {
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
        Carbon::setTestNow(Carbon::parse('2027-02-10 09:05:00', 'UTC'));

        fsxPost($this, fsxEvent('license.expired', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe([Plan::defaultPlan()->key, null])
            ->and(AuditEvent::query()->where('event', 'plan_assigned')->latest('id')->value('summary'))->toBe($this->workspace->name."'s plan ended: back on ".Plan::defaultPlan()->name);

        // A second license, refunded and deleted before its end (data.license_id only): its plan ends now.
        $again = fsxStartedRequest($this->person, 'business');
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['id' => '5002', 'plan_id' => FSX_BUSINESS, 'expiration' => '2027-03-10 09:05:00']))->assertOk();
        expect(fsxPlanOf($this->workspace)[0])->toBe('business')->and($again->fresh()->status)->toBe(UpgradeRequest::APPROVED);
        Carbon::setTestNow(now()->addMinute());
        fsxPost($this, fsxEvent('license.deleted', 'nida.shah@example.test', null, ['data' => ['license_id' => '5002']]))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe([Plan::defaultPlan()->key, null])
            ->and(FreemiusLicense::query()->where('fs_license_id', '5002')->value('is_cancelled'))->toBeTruthy();
    });

    it('leaves a plan staff changed meanwhile when the license ends', function () {
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
        $this->workspace->fresh()->forceFill(['plan_id' => Plan::query()->where('key', 'business')->value('id'), 'plan_expires_at' => '2027-06-01 00:00:00'])->save();
        Carbon::setTestNow(now()->addDay());

        fsxPost($this, fsxEvent('license.deleted', 'nida.shah@example.test', null, ['data' => ['license_id' => '5001']]))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe(['business', '2027-06-01 00:00:00']);
    });
});

describe('replays and order', function () {
    it('ignores an event older than the window webhook_events are kept for, storing nothing', function () {
        $days = app(SettingsRepository::class)->retentionDays();
        $old = fsxEvent('license.created', 'nida.shah@example.test', [], ['created' => now()->subDays($days + 1)->format('Y-m-d H:i:s')]);

        fsxPost($this, $old)->assertOk()->assertJsonPath('ignored', 'too old');
        expect(WebhookEvent::query()->count())->toBe(0)->and(fsxPlanOf($this->workspace))->toBe(['free', null]);

        app(SettingsRepository::class)->set('retention_days', 3);
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', [], ['created' => now()->subDays(4)->format('Y-m-d H:i:s')]))->assertJsonPath('ignored', 'too old');
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', [], ['created' => now()->subDays(2)->format('Y-m-d H:i:s')]))->assertExactJson(['received' => true]);
        expect(fsxPlanOf($this->workspace)[0])->toBe('pro');
    });

    it('never lets an older license.updated undo a newer state that arrived first', function () {
        $t = now();
        // Freemius sent all three before they arrive (a time still to come counts as now).
        Carbon::setTestNow($t->copy()->addMinutes(5));
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00'], ['created' => $t->format('Y-m-d H:i:s')]))->assertOk();
        fsxPost($this, fsxEvent('license.extended', 'nida.shah@example.test', ['expiration' => '2027-04-10 09:00:00'], ['created' => $t->copy()->addMinutes(2)->format('Y-m-d H:i:s')]))->assertOk();

        // Sent between the two, delivered last.
        fsxPost($this, fsxEvent('license.updated', 'nida.shah@example.test', ['expiration' => '2027-03-10 09:00:00'], ['created' => $t->copy()->addMinute()->format('Y-m-d H:i:s')]))->assertOk();
        fsxPost($this, fsxEvent('license.expired', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00'], ['created' => $t->copy()->addMinute()->format('Y-m-d H:i:s')]))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe(['pro', fsxEnds('2027-04-10 09:00:00')])
            ->and(FreemiusLicense::query()->sole()->last_event_at?->toDateTimeString())->toBe($t->copy()->addMinutes(2)->toDateTimeString());
    });
});

describe('more than one license, plans others changed, and ended licenses', function () {
    it('moves the workspace to the best license still running when another one ends', function () {
        // Pro by card (5001) until 10 Feb, then Business by card (5002) on top, until 10 Mar.
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
        fsxStartedRequest($this->person, 'business');
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['id' => '5002', 'plan_id' => FSX_BUSINESS, 'expiration' => '2027-03-10 09:00:00']))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe(['business', fsxEnds('2027-03-10 09:00:00')]);
        Carbon::setTestNow(now()->addDay());

        fsxPost($this, fsxEvent('license.deleted', 'nida.shah@example.test', null, ['data' => ['license_id' => '5002']]))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe(['pro', fsxEnds('2027-02-10 09:00:00')])
            ->and(AuditEvent::query()->where('event', 'plan_assigned')->latest('id')->value('summary'))
            ->toBe('Card payment (Freemius): nida.shah@example.test is now on the Pro plan of license 5001 (license 5002 ended) until 2027-02-11')
            ->and(FreemiusLicense::query()->where('fs_license_id', '5001')->value('applied_plan_key'))->toBe('pro');
    });

    it('keeps the plan when another license of the same plan still runs, until that one ends', function () {
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
        // A second Pro license of the same workspace, running until April.
        FreemiusLicense::query()->create(['fs_license_id' => '5003', 'user_id' => $this->person->id, 'workspace_id' => $this->workspace->id,
            'plan_key' => 'pro', 'fs_plan_id' => FSX_PRO, 'expiration' => '2027-04-10 09:00:00', 'last_event_at' => now()]);
        Carbon::setTestNow(now()->addDay());

        fsxPost($this, fsxEvent('license.deleted', 'nida.shah@example.test', null, ['data' => ['license_id' => '5001']]))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe(['pro', fsxEnds('2027-04-10 09:00:00')])
            ->and(AuditEvent::query()->where('event', 'plan_assigned')->latest('id')->value('summary'))
            ->toBe('Card payment (Freemius): license 5001 ended; Pro goes on with license 5003 until 2027-04-11');
    });

    it('never overwrites a plan staff gave after the license last set it, and tells staff', function () {
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
        $this->workspace->fresh()->forceFill(['plan_id' => Plan::query()->where('key', 'business')->value('id'), 'plan_expires_at' => '2027-06-01 00:00:00'])->save();
        Mail::fake();

        fsxPost($this, fsxEvent('license.extended', 'nida.shah@example.test', ['expiration' => '2027-03-10 09:00:00']))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe(['business', '2027-06-01 00:00:00'])
            ->and(fsxStaffBell($this->staff))->toBe(['Card payment needs a look: Nida Shah'])
            ->and(FreemiusLicense::query()->sole()->applied_plan_key)->toBe('pro');
        Mail::assertQueued(StaffNoticeMail::class, fn (StaffNoticeMail $m): bool => str_contains($m->body, 'their plan was changed since this card license last set it') && str_contains($m->body, 'They are on Business now'));

        // Staff put Pro back: the next renewal applies again.
        $this->workspace->fresh()->forceFill(['plan_id' => Plan::query()->where('key', 'pro')->value('id'), 'plan_expires_at' => '2027-02-10 09:00:00'])->save();
        fsxPost($this, fsxEvent('license.extended', 'nida.shah@example.test', ['expiration' => '2027-04-10 09:00:00']))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe(['pro', fsxEnds('2027-04-10 09:00:00')]);
    });

    it('never overwrites a plan a bank transfer gave after the license', function () {
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
        $bank = app(UpgradeRequests::class)->create($this->person, (int) $this->person->current_workspace_id, 'business', null);
        app(UpgradeRequests::class)->approve($bank, $this->staff, 'business', Carbon::parse('2027-02-20 00:00:00', 'UTC'));
        expect(fsxPlanOf($this->workspace)[0])->toBe('business');

        fsxPost($this, fsxEvent('license.extended', 'nida.shah@example.test', ['expiration' => '2027-03-10 09:00:00']))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe(['business', '2027-02-20 00:00:00'])
            ->and(fsxStaffBell($this->staff))->toContain('Card payment needs a look: Nida Shah');
    });

    it('leaves a request staff approved by hand before the card payment arrived, and tells staff', function () {
        app(UpgradeRequests::class)->approve($this->request, $this->staff, 'pro', Carbon::parse('2027-02-01 00:00:00', 'UTC'));
        Mail::fake();

        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe(['pro', '2027-02-01 00:00:00'])
            ->and(fsxStaffBell($this->staff))->toBe(['Card payment needs a look: Nida Shah'])
            ->and(FreemiusLicense::query()->sole()->applied_plan_key)->toBeNull();
        Mail::assertQueued(StaffNoticeMail::class, fn (StaffNoticeMail $m): bool => str_contains($m->body, 'their request was already decided'));
    });

    it('never brings an ended license back with an event older than its end or from the same second', function () {
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
        Carbon::setTestNow(Carbon::parse('2027-01-20 10:00:00', 'UTC'));
        $t = now();
        $at = fn (Carbon $when): array => ['created' => $when->format('Y-m-d H:i:s')];

        fsxPost($this, fsxEvent('license.deleted', 'nida.shah@example.test', null, ['data' => ['license_id' => '5001'], ...$at($t)]))->assertOk();
        $ended = [Plan::defaultPlan()->key, null];
        expect(fsxPlanOf($this->workspace))->toBe($ended);

        // From the same second as the end: the end wins. Older: out of order.
        fsxPost($this, fsxEvent('license.updated', 'nida.shah@example.test', ['expiration' => '2027-03-10 09:00:00'], $at($t)))->assertOk();
        fsxPost($this, fsxEvent('license.extended', 'nida.shah@example.test', ['expiration' => '2027-03-10 09:00:00'], $at($t->copy()->subMinute())))->assertOk();
        fsxPost($this, fsxEvent('license.cancelled', 'nida.shah@example.test', null, ['data' => ['license_id' => '5001'], ...$at($t)]))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe($ended)
            ->and(FreemiusLicense::query()->sole()->ended_at?->toDateTimeString())->toBe($t->toDateTimeString());

        // Newer, but not granting it again (its end has passed): still ended.
        Carbon::setTestNow($t->copy()->addHour());
        fsxPost($this, fsxEvent('license.updated', 'nida.shah@example.test', ['expiration' => '2027-01-15 00:00:00']))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe($ended)->and(FreemiusLicense::query()->sole()->ended_at)->not->toBeNull();

        // Newer and granting, but not for longer than it ran when it ended (a deleted license marked cancelled): still ended.
        fsxPost($this, fsxEvent('license.updated', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe($ended)->and(FreemiusLicense::query()->sole()->ended_at)->not->toBeNull();

        // Newer and granting again for longer (Freemius renewed the license): Pro again, the end forgotten.
        fsxPost($this, fsxEvent('license.updated', 'nida.shah@example.test', ['expiration' => '2027-03-10 09:00:00']))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe(['pro', fsxEnds('2027-03-10 09:00:00')])->and(FreemiusLicense::query()->sole()->ended_at)->toBeNull();
    });

    it('lets an end win over a grant from the same second that arrived first', function () {
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
        Carbon::setTestNow(now()->addDay());

        fsxPost($this, fsxEvent('license.extended', 'nida.shah@example.test', ['expiration' => '2027-03-10 09:00:00']))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe(['pro', fsxEnds('2027-03-10 09:00:00')]);
        fsxPost($this, fsxEvent('license.deleted', 'nida.shah@example.test', null, ['data' => ['license_id' => '5001']]))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe([Plan::defaultPlan()->key, null]);
    });
});

describe('what staff are told', function () {
    it('tells staff of a payment for an unknown email, changing nothing', function () {
        fsxPost($this, fsxEvent('license.created', 'stranger@example.test'))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe(['free', null])->and(FreemiusLicense::query()->count())->toBe(0)
            ->and($this->request->fresh()->status)->toBe(UpgradeRequest::PENDING)
            ->and(fsxStaffBell($this->staff))->toBe(['Card payment for an unknown account']);
        Mail::assertQueued(StaffNoticeMail::class, fn (StaffNoticeMail $m): bool => $m->hasTo('owner@example.test') && str_contains($m->body, WebAddresses::unlinked('stranger@example.test')) && str_contains($m->body, 'Nothing was changed'));
    });

    it('tells staff of a payment for a plan that is not mapped, or with no request that went to card checkout', function () {
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['plan_id' => '39999']))->assertOk();
        expect(fsxStaffBell($this->staff))->toBe(['Card payment with no request: Nida Shah']);

        $this->request->forceFill(['card_plan_id' => '39999'])->save();
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['plan_id' => '39999']))->assertOk();
        expect(fsxStaffBell($this->staff))->toContain('Card payment for a plan that is not mapped: Nida Shah');

        expect(fsxPlanOf($this->workspace))->toBe(['free', null])->and(FreemiusLicense::query()->count())->toBe(0)
            ->and($this->request->fresh()->status)->toBe(UpgradeRequest::PENDING);
        Mail::assertQueued(StaffNoticeMail::class, 2);
    });

    it('ends the card plan on a full refund of its last payment, keeps it on a partial one, and tells staff each time', function () {
        $user = ['email' => 'nida.shah@example.test'];
        $refund = fn (string $id, string $gross): array => fsxEvent('payment.refund', 'nida.shah@example.test', null,
            ['objects' => ['user' => $user, 'payment' => ['id' => $id, 'license_id' => '5001', 'gross' => $gross, 'bound_payment_id' => '6100', 'type' => 'refund']]]);
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
        fsxPost($this, fsxEvent('payment.created', 'nida.shah@example.test', null, ['objects' => ['user' => $user, 'payment' => ['id' => '6100', 'license_id' => '5001', 'gross' => 12, 'type' => 'payment']]]))->assertOk();
        expect(FreemiusLicense::query()->sole()->last_payment_gross)->toBe(12.0);

        // Partly refunded: the plan runs on.
        fsxPost($this, $refund('6200', '-5.00'))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe(['pro', fsxEnds('2027-02-10 09:00:00')]);
        Mail::assertQueued(StaffNoticeMail::class, fn (StaffNoticeMail $m): bool => str_contains($m->body, 'license 5001, payment 6200') && str_contains($m->body, 'It was a partial refund: their plan is unchanged.'));

        // Refunded in full: it ends now, and a later event of the same license that runs no longer does not bring it back.
        Carbon::setTestNow(now()->addMinute());
        fsxPost($this, $refund('6201', '-12.00'))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe([Plan::defaultPlan()->key, null])->and(FreemiusLicense::query()->sole()->ended_at)->not->toBeNull();
        Mail::assertQueued(StaffNoticeMail::class, fn (StaffNoticeMail $m): bool => str_contains($m->body, 'payment 6201') && str_contains($m->body, 'Their card plan ended now.'));
        Carbon::setTestNow(now()->addMinute());
        fsxPost($this, fsxEvent('license.cancelled', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00', 'is_cancelled' => true]))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe([Plan::defaultPlan()->key, null])
            ->and(array_count_values(fsxStaffBell($this->staff))['Card payment refunded: Nida Shah'] ?? 0)->toBe(2);
    });

    it('reads a refund of a positive amount with the type refund as Freemius may send it, and never keeps a refund as the last payment', function () {
        $user = ['email' => 'nida.shah@example.test'];
        $payment = fn (string $id, float $gross, string $type, string $event = 'payment.refund'): array => fsxEvent($event, 'nida.shah@example.test', null,
            ['objects' => ['user' => $user, 'payment' => ['id' => $id, 'license_id' => '5001', 'gross' => $gross, 'bound_payment_id' => '6100', 'type' => $type]]]);
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
        fsxPost($this, $payment('6100', 12.0, 'payment', 'payment.created'))->assertOk();
        // A refund's payment.created (should Freemius send one) is not the license's last payment.
        fsxPost($this, $payment('6150', 12.0, 'refund', 'payment.created'))->assertOk();
        expect(FreemiusLicense::query()->sole()->only(['last_payment_id', 'last_payment_gross']))->toBe(['last_payment_id' => '6100', 'last_payment_gross' => 12.0]);

        // Part of it, as a positive amount: the plan runs on.
        fsxPost($this, $payment('6200', 5.0, 'refund'))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe(['pro', fsxEnds('2027-02-10 09:00:00')]);
        Mail::assertQueued(StaffNoticeMail::class, fn (StaffNoticeMail $m): bool => str_contains($m->body, 'payment 6200') && str_contains($m->body, 'It was a partial refund: their plan is unchanged.'));

        // All of it, as a positive amount: the plan ends now.
        Carbon::setTestNow(now()->addMinute());
        fsxPost($this, $payment('6201', 12.0, 'refund'))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe([Plan::defaultPlan()->key, null]);
        Mail::assertQueued(StaffNoticeMail::class, fn (StaffNoticeMail $m): bool => str_contains($m->body, 'payment 6201') && str_contains($m->body, 'Their card plan ended now.'));
    });

    it('ends the card plan on a dispute, and tells staff when a refund cannot be told full or partial', function () {
        $user = ['email' => 'nida.shah@example.test'];
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();

        // No payment of the license is known here: staff decide.
        fsxPost($this, fsxEvent('payment.refund', 'nida.shah@example.test', null, ['objects' => ['user' => $user, 'payment' => ['id' => '6200', 'license_id' => '5001', 'gross' => '-12.00']]]))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe(['pro', fsxEnds('2027-02-10 09:00:00')]);
        Mail::assertQueued(StaffNoticeMail::class, fn (StaffNoticeMail $m): bool => str_contains($m->body, 'It could not be told whether the refund was full'));

        Carbon::setTestNow(now()->addMinute());
        fsxPost($this, fsxEvent('payment.dispute.created', 'nida.shah@example.test', null, ['objects' => ['user' => $user, 'payment' => ['id' => '6100', 'license_id' => '5001']]]))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe([Plan::defaultPlan()->key, null])
            ->and(fsxStaffBell($this->staff))->toContain('Card payment disputed: Nida Shah');
        Mail::assertQueued(StaffNoticeMail::class, fn (StaffNoticeMail $m): bool => str_contains($m->body, 'opened a dispute with their bank. Their card plan ended now.'));
    });

    it('leaves a plan a bank transfer gave since when the card license is refunded in full or disputed', function () {
        $user = ['email' => 'nida.shah@example.test'];
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
        $this->workspace->forceFill(['plan_id' => Plan::query()->where('key', 'business')->value('id'), 'plan_expires_at' => Carbon::parse('2027-06-01 00:00:00', 'UTC')])->save();

        fsxPost($this, fsxEvent('payment.dispute.created', 'nida.shah@example.test', null, ['objects' => ['user' => $user, 'payment' => ['id' => '6100', 'license_id' => '5001']]]))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe(['business', '2027-06-01 00:00:00']);
        Mail::assertQueued(StaffNoticeMail::class, fn (StaffNoticeMail $m): bool => str_contains($m->body, 'Their plan was not given by this card license'));
    });

    it('answers 200 to any other event and does nothing', function () {
        fsxPost($this, fsxEvent('install.activated', 'nida.shah@example.test'))->assertOk();
        fsxPost($this, fsxEvent('subscription.created', 'nida.shah@example.test'))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe(['free', null])->and(fsxStaffBell($this->staff))->toBe([])
            ->and(WebhookEvent::query()->where('status', 'processed')->count())->toBe(2);
    });
});

describe('renewals, test payments and the plan asked for', function () {
    it('keeps the plan through the grace, and puts it back when the renewal comes after the hourly plan run ended it', function () {
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();

        // The renewal's event is late: within the grace nothing ends.
        Carbon::setTestNow(Carbon::parse('2027-02-10 15:00:00', 'UTC'));
        $this->artisan('echoledger:end-plans')->assertSuccessful();
        expect(fsxPlanOf($this->workspace))->toBe(['pro', fsxEnds('2027-02-10 09:00:00')]);

        // Past the grace: the hourly run puts the workspace back on the default plan; license.expired comes after it.
        Carbon::setTestNow(Carbon::parse('2027-02-11 10:00:00', 'UTC'));
        $this->artisan('echoledger:end-plans')->assertSuccessful();
        fsxPost($this, fsxEvent('license.expired', 'nida.shah@example.test', null, ['data' => ['license_id' => '5001']]))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe([Plan::defaultPlan()->key, null]);

        // The renewal (a charge retried): Pro again until the new expiration and the grace, by itself.
        Carbon::setTestNow(now()->addMinute());
        fsxPost($this, fsxEvent('license.extended', 'nida.shah@example.test', ['expiration' => '2027-03-13 10:00:00']))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe(['pro', fsxEnds('2027-03-13 10:00:00')])
            ->and(collect(fsxStaffBell($this->staff))->filter(fn (string $t): bool => str_starts_with($t, 'Card payment needs a look'))->all())->toBe([]);
    });

    it('puts the plan back when the renewal comes after the hourly plan run, before license.expired', function () {
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
        Carbon::setTestNow(Carbon::parse('2027-02-12 09:00:00', 'UTC'));
        $this->artisan('echoledger:end-plans')->assertSuccessful();
        expect(fsxPlanOf($this->workspace))->toBe([Plan::defaultPlan()->key, null]);

        fsxPost($this, fsxEvent('license.extended', 'nida.shah@example.test', ['expiration' => '2027-03-12 09:00:00']))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe(['pro', fsxEnds('2027-03-12 09:00:00')]);
    });

    it('ends at once on license.expired within the grace', function () {
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
        Carbon::setTestNow(Carbon::parse('2027-02-10 09:30:00', 'UTC'));

        fsxPost($this, fsxEvent('license.expired', 'nida.shah@example.test', null, ['data' => ['license_id' => '5001']]))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe([Plan::defaultPlan()->key, null]);
    });

    it('never gives another plan than the one asked for when the plan IDs changed since the checkout', function () {
        fsxMapPlans(['pro' => FSX_BUSINESS, 'business' => FSX_PRO]);

        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test'))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe(['free', null])->and($this->request->fresh()->status)->toBe(UpgradeRequest::PENDING)
            ->and(fsxStaffBell($this->staff))->toContain('Card payment needs a look: Nida Shah')
            ->and(FreemiusLicense::query()->count())->toBe(0);
        Mail::assertQueued(StaffNoticeMail::class, fn (StaffNoticeMail $m): bool => str_contains($m->body, 'their request was for Pro') && str_contains($m->body, 'check the Freemius plan IDs'));
    });

    it('applies a test payment only while test mode is on, never once it is off', function () {
        fsxMapPlans(sandbox: true);
        app(CardCheckout::class)->start($this->person, $this->request->fresh());
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe(['pro', fsxEnds('2027-02-10 09:00:00')])->and(FreemiusLicense::query()->sole()->sandbox)->toBeTrue();

        fsxMapPlans();
        Carbon::setTestNow(now()->addMinute());
        fsxPost($this, fsxEvent('license.extended', 'nida.shah@example.test', ['expiration' => '2028-01-10 09:00:00']))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe(['pro', fsxEnds('2027-02-10 09:00:00')])->and(fsxStaffBell($this->staff))->toBe(['Card payment needs a look: Nida Shah']);
        Mail::assertQueued(StaffNoticeMail::class, fn (StaffNoticeMail $m): bool => str_contains($m->body, 'it is held as one'));

        // One Freemius marks as a test is dropped without telling anyone.
        Carbon::setTestNow(now()->addMinute());
        fsxPost($this, fsxEvent('license.extended', 'nida.shah@example.test', ['expiration' => '2028-02-10 09:00:00'], ['is_live' => false]))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe(['pro', fsxEnds('2027-02-10 09:00:00')])->and(fsxStaffBell($this->staff))->toHaveCount(1);
    });

    it('tells staff of a payment for a checkout opened in test mode once test mode is off, and keeps the mark', function () {
        fsxMapPlans(sandbox: true);
        app(CardCheckout::class)->start($this->person, $this->request->fresh());
        fsxMapPlans();
        app(CardCheckout::class)->start($this->person, $this->request->fresh());
        expect($this->request->fresh()->card_sandbox)->toBeTrue();

        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test'))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe(['free', null])->and($this->request->fresh()->status)->toBe(UpgradeRequest::PENDING)
            ->and(fsxStaffBell($this->staff))->toBe(['Card payment needs a look: Nida Shah']);
        Mail::assertQueued(StaffNoticeMail::class, fn (StaffNoticeMail $m): bool => str_contains($m->body, 'they opened a card checkout in test mode'));
    });

    it('ignores an event Freemius marks as not live while test mode is off, telling nobody', function () {
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', [], ['is_live' => false]))->assertOk();
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['id' => '5002', 'is_live' => 'false']))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe(['free', null])->and(fsxStaffBell($this->staff))->toBe([])
            ->and($this->request->fresh()->status)->toBe(UpgradeRequest::PENDING);
    });

    it('keeps an end that came before its license was matched, so the grant delivered late changes nothing', function () {
        $sent = now()->subMinute()->format('Y-m-d H:i:s');
        fsxPost($this, fsxEvent('license.deleted', 'nida.shah@example.test', null, ['data' => ['license_id' => '5001']]))->assertOk();
        expect(FreemiusLicense::query()->sole()->ended_at)->not->toBeNull()->and(FreemiusLicense::query()->sole()->user_id)->toBeNull();

        // The license.created Freemius sent first, retried after the end.
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', [], ['created' => $sent]))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe(['free', null])->and($this->request->fresh()->status)->toBe(UpgradeRequest::PENDING);
    });

    it('never falls back on a test license while test mode is off', function () {
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
        // A test license that once gave Business still runs.
        FreemiusLicense::query()->create(['fs_license_id' => '5002', 'user_id' => $this->person->id, 'workspace_id' => $this->workspace->id, 'plan_key' => 'business',
            'fs_plan_id' => FSX_BUSINESS, 'expiration' => Carbon::parse('2027-06-01 00:00:00', 'UTC'), 'last_event_at' => now(), 'applied_plan_key' => 'business', 'sandbox' => true]);

        Carbon::setTestNow(now()->addMinute());
        fsxPost($this, fsxEvent('license.deleted', 'nida.shah@example.test', null, ['data' => ['license_id' => '5001']]))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe([Plan::defaultPlan()->key, null]);
    });

    it('ends the card plan on a full refund that arrives after a newer license event', function () {
        $user = ['email' => 'nida.shah@example.test'];
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
        fsxPost($this, fsxEvent('payment.created', 'nida.shah@example.test', null, ['objects' => ['user' => $user, 'payment' => ['id' => '6100', 'license_id' => '5001', 'gross' => '12.00']]]))->assertOk();
        $refundSent = now()->addMinute()->format('Y-m-d H:i:s');
        Carbon::setTestNow(now()->addMinutes(2));
        fsxPost($this, fsxEvent('license.updated', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00', 'is_cancelled' => true]))->assertOk();

        // The refund, sent before that update, delivered after it.
        fsxPost($this, fsxEvent('payment.refund', 'nida.shah@example.test', null,
            ['created' => $refundSent, 'objects' => ['user' => $user, 'payment' => ['id' => '6200', 'license_id' => '5001', 'gross' => '-12.00', 'bound_payment_id' => '6100']]]))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe([Plan::defaultPlan()->key, null]);
        Mail::assertQueued(StaffNoticeMail::class, fn (StaffNoticeMail $m): bool => str_contains($m->body, 'payment 6200') && str_contains($m->body, 'Their card plan ended now.'));
    });

    it('treats a payment as a test when any checkout of theirs for that plan was opened in test mode', function () {
        fsxMapPlans(sandbox: true);
        app(CardCheckout::class)->start($this->person, $this->request->fresh());
        fsxMapPlans();
        // That request was dropped; a new one went to a real checkout. The test checkout, left open, is paid then.
        $this->request->forceFill(['status' => UpgradeRequest::DECLINED, 'decided_at' => now()])->save();
        Carbon::setTestNow(now()->addMinute());
        $real = fsxStartedRequest($this->person);
        expect($real->card_sandbox)->toBeFalse();

        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test'))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe(['free', null])->and($real->fresh()->status)->toBe(UpgradeRequest::PENDING)
            ->and(fsxStaffBell($this->staff))->toContain('Card payment needs a look: Nida Shah');
    });

    it('sends a license that does not say it is live to staff while test mode was on lately, and applies one that does', function () {
        app(SettingsRepository::class)->set(Freemius::SANDBOX_OFF_SETTING, now()->subDays(5)->toIso8601String());

        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test'))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe(['free', null])->and(FreemiusLicense::query()->sole()->sandbox)->toBeTrue()
            ->and(FreemiusLicense::query()->sole()->applied_plan_key)->toBeNull()
            ->and(fsxStaffBell($this->staff))->toBe(['Card payment needs a look: Nida Shah']);
        Mail::assertQueued(StaffNoticeMail::class, fn (StaffNoticeMail $m): bool => str_contains($m->body, 'test mode was on less than 30 days ago'));

        // Held for good: past the window, its next event without a live mark still goes to staff.
        Carbon::setTestNow(now()->addDays(40));
        fsxPost($this, fsxEvent('license.updated', 'nida.shah@example.test'))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe(['free', null])->and(fsxStaffBell($this->staff))->toHaveCount(2);

        Carbon::setTestNow(now()->addMinute());
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-04-10 09:00:00'], ['is_live' => true]))->assertOk();
        expect(fsxPlanOf($this->workspace))->toBe(['pro', fsxEnds('2027-04-10 09:00:00')])->and(FreemiusLicense::query()->sole()->sandbox)->toBeFalse();
    });

    it('keeps no license for another plan than asked for, even when the request was decided by hand', function () {
        $this->request->forceFill(['status' => UpgradeRequest::APPROVED, 'approved_plan' => 'pro', 'decided_at' => now()])->save();
        fsxMapPlans(['pro' => FSX_BUSINESS, 'business' => FSX_PRO]);

        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test'))->assertOk();

        expect(FreemiusLicense::query()->count())->toBe(0)->and(fsxStaffBell($this->staff))->toContain('Card payment needs a look: Nida Shah');
    });

    it('never falls back on a license held as a possible test, even with test mode on', function () {
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
        // A second checkout's license, held while test mode was on lately.
        app(SettingsRepository::class)->set(Freemius::SANDBOX_OFF_SETTING, now()->subDays(5)->toIso8601String());
        fsxStartedRequest($this->person, 'business');
        fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['id' => '5002', 'plan_id' => FSX_BUSINESS, 'expiration' => '2027-06-01 00:00:00']))->assertOk();
        expect(FreemiusLicense::query()->where('fs_license_id', '5002')->value('sandbox'))->toBeTruthy()
            ->and(FreemiusLicense::query()->where('fs_license_id', '5002')->first()?->expiration?->toDateTimeString())->toBe('2027-06-01 00:00:00');

        fsxMapPlans(sandbox: true);
        Carbon::setTestNow(now()->addMinute());
        fsxPost($this, fsxEvent('license.deleted', 'nida.shah@example.test', null, ['data' => ['license_id' => '5001']]))->assertOk();

        expect(fsxPlanOf($this->workspace))->toBe([Plan::defaultPlan()->key, null]);
    });

    it('ignores an event without its time, storing nothing', function () {
        $event = fsxEvent('license.created', 'nida.shah@example.test');
        unset($event['created']);

        fsxPost($this, $event)->assertOk()->assertExactJson(['received' => true, 'ignored' => 'no time']);

        expect(WebhookEvent::query()->where('provider', 'freemius')->count())->toBe(0)->and(fsxPlanOf($this->workspace))->toBe(['free', null]);
    });

    it('tells staff when an event fails for good, keeping only the kind of failure', function () {
        $row = WebhookEvent::query()->create(['provider' => 'freemius', 'idempotency_key' => 'failing-1', 'payload' => ['type' => 'license.created'], 'status' => 'received']);

        (new ProcessFreemiusWebhookJob($row->id))->failed(new RuntimeException('insert into users values (nida.shah@example.test)'));

        expect($row->fresh()->status)->toBe('failed')->and($row->fresh()->error)->toBe('RuntimeException')
            ->and(fsxStaffBell($this->staff))->toContain('Card payment event failed');
    });
});

it('changes only the paying account\'s workspace, never another person\'s with a request for the same plan', function () {
    $other = Fx::user(['email' => 'other.person@example.test']);
    $otherWorkspace = Workspace::query()->findOrFail($other->current_workspace_id);
    $otherWorkspace->forceFill(['plan_id' => Plan::free()->id])->save();
    $theirs = fsxStartedRequest($other);

    fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test'))->assertOk();

    expect(fsxPlanOf($this->workspace)[0])->toBe('pro')->and(fsxPlanOf($otherWorkspace))->toBe(['free', null])
        ->and($theirs->fresh()->status)->toBe(UpgradeRequest::PENDING)
        ->and(FreemiusLicense::query()->sole()->user_id)->toBe($this->person->id);
});

it('shows a name in the card staff email as typed, with no stray backslash and nothing made from it', function () {
    $typed = 'Farah_K *x* [y](z) <b>hi</b> # 5001';
    $notice = fn (string $name): StaffNoticeMail => new StaffNoticeMail("Card payment refunded: $name", "$name (farah_k@example.test) was refunded. Their card plan ended now.", 'https://app.example.test/admin/customers/1', 'Open their page');
    $markup = fn (string $html): array => array_map(fn (string $tag): int => preg_match_all("~<{$tag}[\\s>]~i", $html), ['a', 'strong', 'em', 'b', 'code', 'img', 'h2']);
    $mail = $notice($typed);
    $html = $mail->render();
    $views = (new ReflectionMethod($mail, 'buildView'))->invoke($mail);
    $seen = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);
    $text = (string) $views['text']($mail->buildViewData());

    foreach ([$seen, $text] as $part) {
        expect($part)->toContain("Card payment refunded: $typed")->toContain("$typed (".WebAddresses::unlinked('farah_k@example.test').') was refunded.')
            ->not->toContain('\_')->not->toContain('\*')->not->toContain('\[')->not->toContain('\#');
    }
    // The same links, emphasis and headings as with a plain name: nothing is made from what was typed.
    expect($markup($html))->toBe($markup($notice('Farah Khan')->render()));
});
