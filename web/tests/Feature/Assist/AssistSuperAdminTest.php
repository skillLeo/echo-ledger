<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Filament\Pages\LiveAssist\AssistSessions;
use App\Filament\Support\SettingsContext;
use App\Models\AssistSession;
use App\Models\AssistUsage;
use App\Models\AuditEvent;
use App\Models\Device;
use App\Models\StaffRole;
use App\Models\Workspace;
use App\Services\Assist\AssistBudgetAlerts;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistTransport;
use App\Services\Assist\Http\ModeChoice;
use App\Services\SettingsRepository;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';

uses(ApiClient::class);

/*
 * The server's super admin has no Live Assist or Practice limit: whatever their plan's month allows, a live session
 * and Practice start, the relay token carries a budget that never runs out, the apps get no "minutes left" line and
 * no 80% alert goes out about them. What they use is still recorded. Staff who are not super admin, and every
 * customer, keep their plan's limits.
 */

beforeEach(function () {
    // In the middle of a month, so the hours before now (superAdminUsedUp()) count in the same month.
    $this->travelTo(Carbon::parse('2026-12-15 08:00:00', 'UTC'));
    assistRelaySetUp();
});

/** Uses up all of [$device]'s person's month on Business: live and Practice time, and the live model budget. */
function superAdminUsedUp(Device $device): void
{
    foreach ([false, true] as $practice) {
        $session = AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'mode' => 'fast', 'practice' => $practice,
            'platform' => 'desktop', 'status' => 'ended', 'started_at' => now()->subHours(11), 'ended_at' => now()->subHour(), 'seconds_used' => 36000]);
        AssistUsage::query()->create(['assist_session_id' => $session->id, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id,
            'suggestion_id' => 'used-'.$device->user_id.'-'.($practice ? 'p' : 'l'), 'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'mode' => 'fast', 'kind' => 'answer',
            'outcome' => 'done', 'cost_usd' => 60.00, 'occurred_at' => now()->subHour()]);
    }
}

/** [$device]'s person made the server's super admin. */
function makeSuperAdmin(Device $device): Device
{
    $device->user->forceFill(['is_super_admin' => true])->save();

    return $device->fresh();
}

it('lets a super admin with a used-up Business month start a live session and Practice, with a relay token and no limit line', function () {
    $device = makeSuperAdmin(assistPerson('business'));
    superAdminUsedUp($device);
    $api = $this->api(Fx::token($device));

    $live = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'max'])->assertCreated()
        ->assertJsonPath('session.mode', 'max')->assertJsonPath('plan.seconds_left', null)->assertJsonPath('plan.seconds_total', null);
    $claims = relayClaims($live->json('relay.token'));
    expect($claims['budget'])->toBe(['seconds_left' => AssistPlans::NO_LIMIT_SECONDS, 'cents_left' => 100_000_000]);
    // A token refresh carries the same.
    $id = $live->json('session.id');
    $fresh = $api->postJson("/api/assist/sessions/{$id}/token")->assertOk()->assertJsonPath('plan.seconds_left', null);
    expect(relayClaims($fresh->json('relay.token'))['budget']['seconds_left'])->toBe(AssistPlans::NO_LIMIT_SECONDS);
    $api->postJson("/api/assist/sessions/{$id}/end")->assertOk();

    $practice = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'practice' => true])->assertCreated()
        ->assertJsonPath('session.practice', true)->assertJsonPath('plan.seconds_left', null)->assertJsonPath('plan.seconds_total', null);
    expect(relayClaims($practice->json('relay.token'))['budget']['cents_left'])->toBe(100_000_000);

    // What they used is still counted.
    expect(app(AssistPlans::class)->spent($device->user_id, false))->toBe(60.0);
});

it('keeps the plan limits for a customer, for staff who are not super admin and for a member of the super admin\'s workspace', function (string $who) {
    $device = assistPerson('business');
    if ($who === 'staff') {
        $device->user->forceFill(['staff_role_id' => StaffRole::query()->where('key', 'billing')->value('id')])->save();
        $device = $device->fresh();
    }
    if ($who === 'member of the super admin workspace') {
        // The super admin's own Business workspace, with this person added to it as a plain member.
        $boss = makeSuperAdmin(assistPerson('business'));
        $workspace = Workspace::query()->findOrFail($boss->workspace_id);
        app(Workspaces::class)->addMember($workspace, $device->user);
        $device = Fx::device($device->user->fresh(), ['workspace_id' => $workspace->id]);
    }
    superAdminUsedUp($device);
    $api = $this->api(Fx::token($device));

    $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'max'])
        ->assertStatus(402)->assertJsonPath('code', 'budget_exhausted')->assertJsonPath('fallback', 'captions_only');
    $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'practice' => true])
        ->assertStatus(402)->assertJsonPath('code', 'budget_exhausted')->assertJsonPath('fallback', 'none');
    expect(app(AssistPlans::class)->left($device->workspace_id, $device->user_id, false))->toBe(['seconds_left' => 0, 'cents_left' => 0]);
})->with(['customer', 'staff', 'member of the super admin workspace']);

it('gives a super admin\'s HTTP-mode session the mode asked for, never captions only for time or money', function () {
    app(SettingsRepository::class)->set('assist.connection', AssistTransport::SHARED);
    $device = makeSuperAdmin(assistPerson('business'));
    superAdminUsedUp($device);
    $id = $this->api(Fx::token($device))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'deep', 'transports' => ['http']])
        ->assertCreated()->assertJsonPath('transport', 'http')->assertJsonPath('plan.seconds_left', null)->json('session.id');

    expect(app(ModeChoice::class)->choose(assistSessionOf($id), 'deep'))->toMatchArray(['mode' => 'deep', 'cause' => ModeChoice::CAUSE_REQUESTED]);
});

it('sends no 80% alert about a super admin, and still alerts about a customer', function () {
    $boss = Fx::superAdmin(['email' => 'boss@example.test']);
    $alerts = fn (): int => $boss->notifications()->get()->filter(fn (DatabaseNotification $n): bool => str_contains((string) json_encode($n->data), 'Call Assistant at 80%'))->count();
    foreach (['super' => true, 'customer' => false] as $key => $super) {
        $device = assistPerson('business');
        if ($super) {
            makeSuperAdmin($device);
        }
        $session = AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'mode' => 'fast', 'practice' => false,
            'platform' => 'desktop', 'status' => 'active', 'started_at' => now()]);
        AssistUsage::query()->create(['assist_session_id' => $session->id, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id,
            'suggestion_id' => 'sug-'.$key, 'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'mode' => 'fast', 'kind' => 'answer',
            'outcome' => 'done', 'cost_usd' => 55.00, 'occurred_at' => now()]);
        app(AssistBudgetAlerts::class)->checkCall('sug-'.$key);
        expect($alerts())->toBe($super ? 0 : 1);
    }
});

it('says No time limit on the Sessions page for a super admin, in Urdu too, and the time left for anyone else', function () {
    Filament::setCurrentPanel('app');
    $device = makeSuperAdmin(assistPerson('business'));
    superAdminUsedUp($device);
    $this->actingAs($device->user->fresh(), 'web');

    $this->get(AssistSessions::getUrl())->assertOk()->assertSee(oldNameNow('Live Assist: No time limit'))->assertSee('Practice: No time limit')->assertDontSee('0 min left')
        ->assertDontSee(otherNameNow());
    app()->setLocale('ur');
    expect((new AssistSessions)->getSubheading())->toBe(oldNameNow("اس مہینے · \u{2068}لائیو اسسٹ: وقت کی کوئی حد نہیں\u{2069} · مشق: وقت کی کوئی حد نہیں"));
    app()->setLocale('en');

    // A plan without live modes has no live calls, for the super admin too: only Practice has no time limit.
    config(['assist.plans.business.live_modes' => []]);
    $this->get(AssistSessions::getUrl())->assertOk()->assertSee(oldNameNow('Live Assist in calls is not in your plan'))->assertSee('Practice: No time limit')
        ->assertDontSee(oldNameNow('Live Assist: No time limit'));
    config(['assist.plans.business.live_modes' => ['fast', 'balanced', 'deep', 'max']]);

    $customer = assistPerson('business');
    superAdminUsedUp($customer);
    $this->actingAs($customer->user->fresh(), 'web');
    $this->get(AssistSessions::getUrl())->assertOk()->assertSee(oldNameNow('Live Assist: 0 min left'))->assertDontSee('No time limit');
});

describe('View as (V23-15)', function () {
    it('tries Call Assistant as Free, Pro or Business: that plan\'s tiers, counts, minutes and modes, still counted', function () {
        // The clock stopped, so the running session's token reads Free's whole minutes even when a second ticks over.
        $this->freezeTime();
        screenHelpOn();
        $device = makeSuperAdmin(assistPerson('business'));
        $plans = app(AssistPlans::class);
        $plans->setViewAs($device->user, 'free');
        $api = $this->api(Fx::token($device));

        // Free has Fast only: Max is refused with the plan that has it, as for anyone on Free.
        $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'max'])->assertForbidden()
            ->assertJsonPath('code', 'feature_not_in_plan')->assertJsonPath('lowest_plan', 'business');
        $live = $api->postJson('/api/assist/sessions', ['platform' => 'desktop'])->assertCreated()
            ->assertJsonPath('session.mode', 'fast')->assertJsonPath('plan.seconds_total', AssistPlans::config('free')['seconds']);
        $claims = relayClaims($live->json('relay.token'));
        expect($claims['tiers'])->toBe(['light'])->and($claims['features'])->toBe(['screen_help'])
            ->and($claims['deeper_left'])->toEqual(0)->and($claims['screen_looks_left'])->toBe(AssistPlans::config('free')['screen_looks'])
            ->and($claims['budget']['seconds_left'])->toBe(AssistPlans::config('free')['seconds'])
            ->and($claims['grace_left_secs'])->toBe(AssistPlans::config('free')['grace_seconds']);
        $api->postJson('/api/assist/sessions/'.$live->json('session.id').'/end')->assertOk();
        $entitlements = $api->getJson('/api/me/entitlements')->assertOk();
        expect($entitlements->json('call_assistant'))->toBe(['tiers' => ['light'], 'features' => ['screen_help'], 'trial' => false, 'view_as' => 'free', 'server_features' => ['prep_voice_words']])
            ->and($entitlements->json('limits.go_deeper.limit'))->toBe(0)->and($entitlements->json('limits.get_ready.limit'))->toBe(3);

        // Pro: Standard, Pro's counts; the session row keeps the plan it ran as, for the admin's numbers. (A second
        // super admin: the test's controllers keep what they read for the first.)
        $other = makeSuperAdmin(assistPerson('business'));
        $plans->setViewAs($other->user, 'pro');
        $pro = $this->api(Fx::token($other))->postJson('/api/assist/sessions', ['platform' => 'desktop'])->assertCreated();
        expect(relayClaims($pro->json('relay.token'))['tiers'])->toBe(['light', 'standard'])
            ->and(relayClaims($pro->json('relay.token'))['deeper_left'])->toEqual(30)
            ->and(AssistSession::query()->whereKey($pro->json('session.id'))->value('plan'))->toBe('pro');
    });

    it('goes back to everything with no limits, and nobody else can choose it', function () {
        $device = makeSuperAdmin(assistPerson('business'));
        $plans = app(AssistPlans::class);
        $plans->setViewAs($device->user, 'free');
        $plans->setViewAs($device->user->fresh(), null);
        $claims = relayClaims($this->api(Fx::token($device))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'max'])->assertCreated()->json('relay.token'));
        expect($claims['tiers'])->toBe(AssistPlans::TIERS)->and($claims)->not->toHaveKey('deeper_left')
            ->and($claims['budget']['seconds_left'])->toBe(AssistPlans::NO_LIMIT_SECONDS);

        // A customer, or staff who are not the super admin: refused, and a choice left in their preferences is ignored.
        $customer = assistPerson('free');
        expect(fn () => $plans->setViewAs($customer->user, 'business'))->toThrow(HttpException::class);
        $customer->user->forceFill(['console_preferences' => [AssistPlans::VIEW_AS_PREFERENCE => 'business']])->save();
        expect(app(AssistPlans::class)->viewAs($customer->user_id))->toBeNull()
            ->and(app(AssistPlans::class)->tiers($customer->workspace_id, $customer->user_id))->toBe(['light']);
    });

    it('writes each switch to the activity log, and keeps their use out of the 80% alert', function () {
        $device = makeSuperAdmin(assistPerson('business'));
        $plans = app(AssistPlans::class);
        $plans->setViewAs($device->user, 'pro');
        $plans->setViewAs($device->user->fresh(), 'pro');
        $plans->setViewAs($device->user->fresh(), null);

        // Once per change: the same choice again is none.
        $events = AuditEvent::query()->where('event', 'assist_view_as_changed')->orderBy('id')->get();
        expect($events->map(fn (AuditEvent $e): array => [$e->user_id, $e->summary, $e->meta])->all())->toBe([
            [$device->user_id, 'Call Assistant viewed as Pro', ['from' => null, 'to' => 'pro']],
            [$device->user_id, 'Call Assistant viewed as Super admin, no limits', ['from' => 'pro', 'to' => null]],
        ]);

        // Viewing it as Free and spending past 80% of Free's budget: a test, so no alert to the staff.
        $boss = Fx::superAdmin(['email' => 'boss@example.test']);
        $plans->setViewAs($device->user->fresh(), 'free');
        expect($plans->hasNoLimit($device->user_id))->toBeFalse();
        $session = AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'mode' => 'fast', 'practice' => false,
            'platform' => 'desktop', 'status' => 'active', 'started_at' => now()]);
        AssistUsage::query()->create(['assist_session_id' => $session->id, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id,
            'suggestion_id' => 'va-1', 'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'mode' => 'fast', 'kind' => 'answer', 'outcome' => 'done',
            'cost_usd' => 1.00, 'occurred_at' => now()]);
        app(AssistBudgetAlerts::class)->checkCall('va-1');
        foreach ([$boss, $device->user] as $staff) {
            expect($staff->notifications()->get()->filter(fn (DatabaseNotification $n): bool => str_contains((string) json_encode($n->data), 'Call Assistant at 80%')))->toHaveCount(0);
        }
    });

    it('shows the switch on Settings › Plan for the super admin only, and saves it', function () {
        Filament::setCurrentPanel('app');
        $device = makeSuperAdmin(assistPerson('business'));
        $this->actingAs($device->user->fresh(), 'web');
        expect((string) $this->get('/app/settings/plan')->assertOk()->getContent())->toContain('id="setting-plan.view_as"')->toContain('Super admin, no limits');

        Livewire\Livewire::test(EditProfile::class, ['subpage' => 'plan'])->call('viewAssistAs', 'pro')->assertReturned(true);
        expect(app(AssistPlans::class)->viewAs($device->user_id))->toBe('pro');
        Livewire\Livewire::test(EditProfile::class, ['subpage' => 'plan'])->call('viewAssistAs', 'nope')->assertReturned(false);
        Livewire\Livewire::test(EditProfile::class, ['subpage' => 'plan'])->call('viewAssistAs', '')->assertReturned(true);
        expect(app(AssistPlans::class)->viewAs($device->user_id))->toBeNull();

        $customer = assistPerson('business');
        $this->actingAs($customer->user->fresh(), 'web');
        SettingsContext::forget();
        expect((string) $this->get('/app/settings/plan')->assertOk()->getContent())->not->toContain('setting-plan.view_as');
        Livewire\Livewire::test(EditProfile::class, ['subpage' => 'plan'])->call('viewAssistAs', 'pro')->assertReturned(false);
        expect(app(AssistPlans::class)->viewAs($customer->user_id))->toBeNull();
    });
});
