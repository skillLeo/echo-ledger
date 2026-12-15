<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Exceptions\ApiError;
use App\Filament\Admin\Pages\UpgradeRequestsPage;
use App\Filament\Auth\EditProfile;
use App\Filament\Pages\Upgrade\ChoosePlan;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\UpgradeFlow;
use App\Mail\UpgradeDecidedMail;
use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\Recording;
use App\Models\UpgradeRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\SettingsRepository;
use App\Services\Storage\StorageAccount;
use App\Services\Workspaces\Workspaces;
use App\Support\Formats;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| Changing plan, higher or lower (since 2.0.0-ap, docs/API.md "Changing plan"): the preview says what would change, a
| lower plan is the owner's or an admin's to ask for, one that costs nothing needs no payment, and one approved while
| the paid plan runs starts when that ends. Below the person's use nothing is deleted: new recordings wait on the device.
*/

uses(ApiClient::class);

const PLAN_CHANGE_GB = 1024 ** 3;

beforeEach(function () {
    Mail::fake();
    $this->person = Fx::user(['name' => 'Nida', 'email' => 'nida@example.test']);
    $this->workspace = Workspace::query()->findOrFail($this->person->current_workspace_id);
    $this->end = now()->addDays(10)->startOfMinute();
    $this->workspace->forceFill(['plan_id' => Plan::query()->where('key', 'business')->value('id'), 'plan_expires_at' => $this->end])->save();
    $this->token = Fx::token(Fx::device($this->person));
});

function planChangeUse(User $user, int $bytes): void
{
    DB::table('users')->where('id', $user->id)->update(['used_bytes' => $bytes]);
}

function planChangeApprove(UpgradeRequest $request, string $plan, ?string $until = null): void
{
    test()->actingAs(Fx::superAdmin(), 'web');
    Filament::setCurrentPanel('admin');
    Livewire::test(UpgradeRequestsPage::class)
        ->callTableAction('approve', $request, data: ['plan' => $plan, 'until' => $until])
        ->assertHasNoTableActionErrors();
}

describe('the preview', function () {
    it('marks each plan on offer as current, higher or lower', function () {
        $plans = collect($this->api($this->token)->getJson('/api/me/entitlements')->assertOk()->json('plans'))->pluck('change', 'key');

        expect($plans->all())->toBe(['free' => 'lower', 'pro' => 'lower', 'business' => 'current']);
    });

    it('says what a lower plan below the person\'s use would do, and changes nothing', function () {
        planChangeUse($this->person, 30 * PLAN_CHANGE_GB);
        $before = CaptureSession::query()->count();

        $data = $this->api($this->token)->getJson('/api/v1/plan-change?plan=pro')->assertOk()->json('data');

        expect($data['change'])->toBe('lower')
            ->and($data['plan']['key'])->toBe('pro')
            ->and($data['current'])->toBe(['key' => 'business', 'name' => 'Business', 'expires_at' => $this->end->toAtomString()])
            ->and($data['allowed'])->toBeTrue()
            ->and($data['payment'])->toBeTrue()
            ->and($data['starts_at'])->toBe($this->end->toAtomString())
            ->and($data['waiting'])->toBeNull()
            ->and($data['storage'])->toBe(['used_bytes' => 30 * PLAN_CHANGE_GB, 'total_bytes' => 20 * PLAN_CHANGE_GB, 'over' => true, 'over_bytes' => 10 * PLAN_CHANGE_GB])
            ->and($data['seats']['limit'])->toBe(1)
            ->and($data['features_lost'])->toContain('team')->toContain('live_translate')
            ->and($data['features_lost'])->not->toContain('views');
        expect(CaptureSession::query()->count())->toBe($before)
            ->and(UpgradeRequest::query()->count())->toBe(0)
            ->and($this->workspace->fresh()->plan->key)->toBe('business');
    });

    it('says when a lower plan keeps recordings for fewer days', function () {
        // Business and Pro keep up to a year and the person chose 90 days; Free keeps 30.
        Plan::query()->whereIn('key', ['business', 'pro'])->update(['max_retention_days' => 365]);
        $this->person->forceFill(['retention_days' => 90])->save();

        $data = $this->api($this->token)->getJson('/api/v1/plan-change?plan=free')->assertOk()->json('data');

        expect($data['retention_days'])->toMatchArray(['now' => 90, 'new' => 30, 'shorter' => true])
            ->and($data['payment'])->toBeFalse();
        expect($this->api($this->token)->getJson('/api/v1/plan-change?plan=pro')->json('data.retention_days.shorter'))->toBeFalse();
    });

    it('starts a higher plan once approved, with nothing over', function () {
        $this->workspace->forceFill(['plan_id' => Plan::free()->id, 'plan_expires_at' => null])->save();
        planChangeUse($this->person, PLAN_CHANGE_GB / 2);

        $data = $this->api($this->token)->getJson('/api/v1/plan-change?plan=pro')->assertOk()->json('data');

        expect($data['change'])->toBe('higher')->and($data['starts_at'])->toBeNull()->and($data['payment'])->toBeTrue()
            ->and($data['storage']['over'])->toBeFalse()->and($data['features_lost'])->toBe([]);
    });

    it('takes only a plan on offer, other than the one in use', function () {
        $this->api($this->token)->getJson('/api/v1/plan-change')->assertStatus(422)->assertJsonValidationErrors('plan');
        $this->api($this->token)->getJson('/api/v1/plan-change?plan=personal')->assertStatus(422)->assertJsonValidationErrors('plan');
        $this->api($this->token)->getJson('/api/v1/plan-change?plan=business')->assertStatus(422)->assertJsonValidationErrors('plan');
    });

    it('counts only the device\'s own person, whatever anyone else stores', function () {
        $other = Fx::user();
        planChangeUse($other, 500 * PLAN_CHANGE_GB);
        planChangeUse($this->person, PLAN_CHANGE_GB);

        $this->api($this->token)->getJson('/api/v1/plan-change?plan=pro')->assertOk()
            ->assertJsonPath('data.storage.used_bytes', PLAN_CHANGE_GB)->assertJsonPath('data.storage.over', false);
    });
});

describe('asking for a lower plan', function () {
    it('waits for payment as any request, and starts when the paid plan ends', function () {
        planChangeUse($this->person, 30 * PLAN_CHANGE_GB);
        $created = $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'pro'])->assertCreated()
            ->assertJsonPath('status', 'pending')->assertJsonPath('change', 'lower')->assertJsonPath('starts_at', null);
        $request = UpgradeRequest::query()->findOrFail($created->json('id'));

        planChangeApprove($request, 'pro', $this->end->copy()->addMonth()->format('Y-m-d H:i'));

        $request->refresh();
        expect($request->status)->toBe(UpgradeRequest::APPROVED)
            ->and($request->starts_at?->equalTo($this->end))->toBeTrue()
            ->and($request->started_at)->toBeNull()
            // The paid plan stays on until its end.
            ->and($this->workspace->fresh()->plan->key)->toBe('business')
            ->and($this->workspace->fresh()->plan_expires_at?->equalTo($this->end))->toBeTrue();
        Mail::assertQueued(UpgradeDecidedMail::class, fn (UpgradeDecidedMail $m): bool => $m->approved && $m->plan === 'Pro' && $m->startsOn !== null);
        $activity = collect($this->api($this->token)->getJson('/api/activity')->json('data'))->firstWhere('kind', 'upgrade_approved');
        expect($activity['title'] ?? null)->toStartWith('You move to Pro on');
        $this->api($this->token)->getJson('/api/me/entitlements')->assertJsonPath('plan.key', 'business')
            ->assertJsonPath('plan.next.key', 'pro')->assertJsonPath('plan.next.starts_at', $this->end->toAtomString());
        $this->api($this->token)->getJson('/api/upgrade-requests/latest')->assertJsonPath('starts_at', $this->end->toAtomString());
    });

    it('is on the lower plan from the end, before and after the hourly run, and deletes nothing', function () {
        $session = Fx::session($this->person);
        planChangeUse($this->person, 30 * PLAN_CHANGE_GB);
        $request = UpgradeRequest::query()->findOrFail($this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'pro'])->json('id'));
        $until = $this->end->copy()->addMonth();
        planChangeApprove($request, 'pro', $until->format('Y-m-d H:i'));

        $this->travelTo($this->end->copy()->addMinute());
        // Past the end the entitlements already give the new plan, before the run switches the workspace.
        $this->api($this->token)->getJson('/api/me/entitlements')->assertJsonPath('plan.key', 'pro');

        $this->artisan('echoledger:end-plans')->assertSuccessful();

        $workspace = $this->workspace->fresh();
        expect($workspace->plan->key)->toBe('pro')
            ->and($workspace->plan_expires_at?->equalTo($until))->toBeTrue()
            ->and($request->fresh()->started_at)->not->toBeNull();
        $this->api($this->token)->getJson('/api/me/entitlements')->assertJsonPath('plan.key', 'pro')->assertJsonPath('plan.next', null);
        // Over the new storage: full, new recordings wait on the device; nothing is deleted.
        $this->api($this->token)->getJson('/api/v1/storage')->assertJsonPath('data.level', 'full');
        expect(app(StorageAccount::class)->isFull($this->person->id))->toBeTrue()
            ->and(CaptureSession::query()->whereKey($session->id)->whereNull('deleted_at')->exists())->toBeTrue();
        $titles = collect($this->api($this->token)->getJson('/api/activity')->json('data'))->where('kind', 'upgrade_approved')->pluck('title');
        expect($titles)->toContain('You are on Pro now');

        // The next run leaves it alone.
        $this->artisan('echoledger:end-plans')->assertSuccessful();
        expect($this->workspace->fresh()->plan->key)->toBe('pro');
    });

    it('needs no payment for a plan that costs nothing, and starts it when the paid plan ends', function () {
        $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'free'])->assertCreated()
            ->assertJsonPath('status', 'approved')->assertJsonPath('change', 'lower')->assertJsonPath('amount_due', 'Free')
            ->assertJsonPath('payment_instructions', null)->assertJsonPath('approved_plan', 'free')
            ->assertJsonPath('starts_at', $this->end->toAtomString());

        expect($this->workspace->fresh()->plan->key)->toBe('business');
        $this->api($this->token)->getJson('/api/me/entitlements')->assertJsonPath('plan.next.key', 'free');
    });

    it('switches a plan with no end to one that costs nothing at once', function () {
        $this->workspace->forceFill(['plan_expires_at' => null])->save();

        $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'free'])->assertCreated()
            ->assertJsonPath('status', 'approved')->assertJsonPath('approved_until', null);

        expect($this->workspace->fresh()->plan->key)->toBe('free');
        $this->api($this->token)->getJson('/api/me/entitlements')->assertJsonPath('plan.key', 'free')->assertJsonPath('plan.next', null);
    });

    it('is the workspace owner\'s or an admin\'s to ask for', function () {
        $member = withoutWorkspace(Fx::user());
        app(Workspaces::class)->addMember($this->workspace, $member, WorkspaceRole::Member);
        $member->forceFill(['current_workspace_id' => $this->workspace->id])->save();
        $token = Fx::token(Fx::device($member->fresh()));

        $this->api($token)->getJson('/api/v1/plan-change?plan=pro')->assertOk()->assertJsonPath('data.allowed', false);
        $this->api($token)->postJson('/api/upgrade-requests', ['plan' => 'pro'])->assertForbidden()->assertJsonPath('code', 'not_allowed');
        expect(UpgradeRequest::query()->count())->toBe(0);

        $admin = withoutWorkspace(Fx::user());
        app(Workspaces::class)->addMember($this->workspace, $admin, WorkspaceRole::Admin);
        $admin->forceFill(['current_workspace_id' => $this->workspace->id])->save();
        $this->api(Fx::token(Fx::device($admin->fresh())))->postJson('/api/upgrade-requests', ['plan' => 'pro'])->assertCreated();
    });

    it('is the owner\'s or an admin\'s for a higher plan too', function () {
        $this->workspace->forceFill(['plan_id' => Plan::free()->id, 'plan_expires_at' => null])->save();
        $member = withoutWorkspace(Fx::user());
        app(Workspaces::class)->addMember($this->workspace, $member, WorkspaceRole::Member);
        $member->forceFill(['current_workspace_id' => $this->workspace->id])->save();
        $token = Fx::token(Fx::device($member->fresh()));

        $this->api($token)->getJson('/api/v1/plan-change?plan=pro')->assertOk()->assertJsonPath('data.change', 'higher')->assertJsonPath('data.allowed', false);
        $this->api($token)->postJson('/api/upgrade-requests', ['plan' => 'pro'])->assertForbidden()->assertJsonPath('code', 'not_allowed');
        expect(UpgradeRequest::query()->count())->toBe(0);
        // The owner still may.
        $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'pro'])->assertCreated();
    });

    it('is refused to a device whose person is no longer in the workspace', function () {
        $this->workspace->forceFill(['plan_expires_at' => null])->save();
        $former = withoutWorkspace(Fx::user());
        app(Workspaces::class)->addMember($this->workspace, $former, WorkspaceRole::Admin);
        $former->forceFill(['current_workspace_id' => $this->workspace->id])->save();
        $token = Fx::token(Fx::device($former->fresh()));
        $this->workspace->members()->detach($former->id);
        app()->forgetScopedInstances();

        $this->api($token)->postJson('/api/upgrade-requests', ['plan' => 'free'])->assertForbidden()->assertJsonPath('code', 'not_allowed');
        expect($this->workspace->fresh()->plan->key)->toBe('business');
    });

    it('lets one change wait to start at a time', function () {
        $request = UpgradeRequest::query()->findOrFail($this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'pro'])->json('id'));
        $admin = withoutWorkspace(Fx::user());
        app(Workspaces::class)->addMember($this->workspace, $admin, WorkspaceRole::Admin);
        $admin->forceFill(['current_workspace_id' => $this->workspace->id])->save();
        $adminToken = Fx::token(Fx::device($admin->fresh()));
        $second = UpgradeRequest::query()->findOrFail($this->api($adminToken)->postJson('/api/upgrade-requests', ['plan' => 'free'])->json('id'));
        // The admin's free plan was approved at once and waits; the first can't be approved beside it.
        expect(UpgradeRequests::waitsToStart($second))->toBeTrue();

        $this->actingAs(Fx::superAdmin(), 'web');
        Filament::setCurrentPanel('admin');
        Livewire::test(UpgradeRequestsPage::class)->callTableAction('approve', $request, data: ['plan' => 'pro', 'until' => null]);
        expect($request->fresh()->status)->toBe(UpgradeRequest::PENDING);

        $this->api($this->token)->postJson('/api/upgrade-requests/'.$request->id.'/cancel')->assertOk();
        $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'pro'])->assertStatus(409)
            ->assertJsonPath('code', 'plan_change_waiting')->assertJsonPath('plan', 'free')
            ->assertJsonPath('starts_at', $this->end->toAtomString());
        $this->api($this->token)->getJson('/api/v1/plan-change?plan=pro')->assertJsonPath('data.waiting.key', 'free');
    });

    it('needs an end after the start', function () {
        $request = UpgradeRequest::query()->findOrFail($this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'pro'])->json('id'));

        expect(fn () => app(UpgradeRequests::class)->approve($request, Fx::superAdmin(), 'pro', $this->end->copy()->subDay()))
            ->toThrow(ApiError::class, 'The end date must be after');
        expect($request->fresh()->status)->toBe(UpgradeRequest::PENDING);
    });

    it('starts at once when the paid plan has already ended', function () {
        $request = UpgradeRequest::query()->findOrFail($this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'pro'])->json('id'));
        $this->travelTo($this->end->copy()->addHour());
        $this->artisan('echoledger:end-plans')->assertSuccessful();

        app(UpgradeRequests::class)->approve($request, Fx::superAdmin(), 'pro', null);

        expect($this->workspace->fresh()->plan->key)->toBe('pro')
            ->and($request->fresh()->started_at)->not->toBeNull();
    });
});

describe('a lower plan that keeps recordings for fewer days', function () {
    beforeEach(function () {
        Fx::fakeRecordingsDisk();
        // The console keeps a year: Business keeps 365 days, Free 30.
        app(SettingsRepository::class)->set('retention_days', 365);
        $this->person->forceFill(['retention_scope' => 'all'])->save();
        $device = Fx::device($this->person);
        $this->old = [];
        foreach ([40, 45, 10] as $days) {
            $session = Fx::session($this->person, $device, ['status' => 'completed']);
            Fx::readyRecording($session);
            CaptureSession::query()->withoutGlobalScopes()->whereKey($session->id)->update(['created_at' => now()->subDays($days)]);
            if ($days > 30) {
                $this->old[] = $session->id;
            }
        }
        $this->oldBytes = (int) Recording::query()->whereIn('capture_session_id', $this->old)->sum('stored_size_bytes');
    });

    it('says plainly what moves to Trash, with the count and the size, in English and Urdu', function () {
        $keeping = $this->api($this->token)->getJson('/api/v1/plan-change?plan=free')->assertOk()->assertJsonPath('data.needs_confirm', true)->json('data.retention_days');

        expect($keeping)->toMatchArray(['now' => 365, 'new' => 30, 'shorter' => true, 'scope' => 'all', 'recordings' => 2, 'bytes' => $this->oldBytes, 'warn_days' => 3, 'trash_days' => 7])
            ->and($keeping['message'])->toBe('Recordings older than 30 days will move to Trash (we tell you 3 days before). Today that is 2 recordings, '.Formats::bytes($this->oldBytes).'.');

        $this->person->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']], 'retention_scope' => 'audio'])->save();
        // Numbers and sizes come wrapped in direction isolates in Urdu.
        $urdu = str_replace(["\u{2068}", "\u{2069}"], '', (string) $this->api($this->token)->getJson('/api/v1/plan-change?plan=free')->json('data.retention_days.message'));
        expect($urdu)->toStartWith('30 دن سے پرانی ریکارڈنگز کی آڈیو ردی میں چلی جائے گی (ہم 3 دن پہلے بتا دیں گے)۔')
            ->and($urdu)->toContain('ریکارڈنگز ہیں');
        // Nothing moved: a preview only.
        expect(CaptureSession::query()->withoutGlobalScopes()->whereIn('id', $this->old)->whereNull('deleted_at')->count())->toBe(2);
    });

    it('needs the person to confirm it before asking', function () {
        $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'free'])->assertStatus(422)
            ->assertJsonPath('code', 'needs_confirm')->assertJsonPath('retention_days.recordings', 2)
            ->assertJsonPath('message', fn (string $m): bool => str_starts_with($m, 'Recordings older than 30 days will move to Trash'));
        expect(UpgradeRequest::query()->count())->toBe(0);

        $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'free', 'confirm_retention' => true])->assertCreated()
            ->assertJsonPath('status', 'approved')->assertJsonPath('starts_at', $this->end->toAtomString());
        // Nothing moved now: the keeping run warns 3 days before, as for any shorter period.
        expect(CaptureSession::query()->withoutGlobalScopes()->whereIn('id', $this->old)->whereNull('deleted_at')->count())->toBe(2);
    });

    it('shows the same words on the web, and asks for the box before it asks', function () {
        planChangeWeb($this->person);
        $size = Formats::bytes($this->oldBytes);

        $page = Livewire::withQueryParams(['plan' => 'free'])->test(ChoosePlan::class)->assertSet('plan', 'free')
            ->assertSee('Keep recordings for')->assertSee("Recordings older than 30 days will move to Trash (we tell you 3 days before). Today that is 2 recordings, {$size}.")
            ->assertSee('I understand that older recordings will move to Trash.')
            ->call('submit')->assertSet('error', 'Tick the box to say you have read what happens to older recordings.');
        expect(UpgradeRequest::query()->count())->toBe(0);

        $page->set('confirmRetention', true)->call('submit')->assertHasNoErrors();
        expect(UpgradeRequest::query()->sole())->status->toBe(UpgradeRequest::APPROVED)->approved_plan->toBe('free');
    });

    it('asks nothing more when the days stay the same', function () {
        Plan::query()->whereIn('key', ['business', 'pro'])->update(['max_retention_days' => 365, 'retention_days' => 365]);

        $this->api($this->token)->getJson('/api/v1/plan-change?plan=pro')->assertJsonPath('data.needs_confirm', false)
            ->assertJsonPath('data.retention_days.message', null)->assertJsonPath('data.retention_days.recordings', 0);
        $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'pro'])->assertCreated();
    });
});

describe('the web Change plan page', function () {
    beforeEach(fn () => planChangeWeb($this->person));

    it('lists the plans below yours, the nearest chosen, with what changes', function () {
        planChangeUse($this->person, 30 * PLAN_CHANGE_GB);

        Livewire::test(ChoosePlan::class)->assertSet('plan', 'pro')
            ->assertSee('Change plan')->assertDontSee('Lower plans')->assertSeeInOrder(['data-plan-card="pro"', 'data-plan-card="free"'], false)
            ->assertSee('What changes')->assertSee(UpgradeFlow::day($this->end, year: true))->assertSee('Until then you keep Business.')
            ->assertSee('Nothing is deleted. New recordings wait on your devices until you free up space or get more storage.')
            ->assertSee('Request Pro')->assertDontSee('I understand that older recordings will move to Trash.');
    });

    it('groups the plans above and below a plan in the middle', function () {
        $this->workspace->forceFill(['plan_id' => Plan::query()->where('key', 'pro')->value('id')])->save();
        SettingsContext::forget();

        Livewire::test(ChoosePlan::class)->assertSet('plan', 'business')->assertDontSee('What changes')
            ->assertSeeInOrder(['Higher plans', 'data-plan-card="business"', 'Lower plans', 'data-plan-card="free"'], false)
            ->call('choose', 'free')->assertSee('What changes')->assertSee('Move to Free');
    });

    it('moves to Free with nothing to pay, from the end of the paid time', function () {
        $page = Livewire::test(ChoosePlan::class)->call('choose', 'free')
            ->assertSee('Move to Free')->assertSee('Nothing')->assertDontSee('Promo code')->assertDontSee('bank details on the next screen');
        $page->call('submit')->assertHasNoErrors();

        $request = UpgradeRequest::query()->sole();
        expect($request->status)->toBe(UpgradeRequest::APPROVED)->and($request->starts_at?->equalTo($this->end))->toBeTrue();
        $page->assertRedirect(UpgradeFlow::statusUrl($request));
        // The request card and Plan & billing say when it starts, not that it has.
        expect(UpgradeFlow::card($request)['title'])->toBe('You move to Free on '.UpgradeFlow::longDay($this->end));
        SettingsContext::forget();
        Livewire::test(EditProfile::class, ['subpage' => 'plan'])->assertSee('Your plan moves to Free on '.UpgradeFlow::longDay($this->end).'.');
        // Another change waits for that one.
        Livewire::test(ChoosePlan::class)->call('choose', 'pro')->call('submit')
            ->assertSet('error', 'Your plan moves to Free on '.UpgradeFlow::longDay($this->end).'. To change that, write to us.');
    });

    it('opens Change plan from Plan & billing at the top plan', function () {
        Livewire::test(EditProfile::class, ['subpage' => 'plan'])->assertSee("You're on our top plan.", false)
            ->assertSee('Change plan')->assertSee(UpgradeFlow::chooseUrl('pro'), false);
    });

    it('reads in Urdu', function () {
        $this->person->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
        app()->setLocale('ur');

        Livewire::test(ChoosePlan::class)->call('choose', 'free')->assertSee('پلان تبدیل کریں')
            ->assertSee('کیا بدلے گا')->assertSee('کچھ نہیں');
    });
});

function planChangeWeb(User $user): void
{
    Filament::setCurrentPanel('app');
    SettingsContext::forget();
    test()->actingAs($user->fresh(), 'web');
}
