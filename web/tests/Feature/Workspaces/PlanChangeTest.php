<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Exceptions\ApiError;
use App\Filament\Admin\Pages\Plans;
use App\Filament\Admin\Pages\UpgradeRequestsPage;
use App\Filament\Auth\EditProfile;
use App\Filament\Pages\Upgrade\ChoosePlan;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\UpgradeFlow;
use App\Mail\PlanChangeCancelledMail;
use App\Mail\PlanChangeMovedMail;
use App\Mail\PlanChangeRefundMail;
use App\Mail\RetentionWarningMail;
use App\Mail\UpgradeDecidedMail;
use App\Models\AuditEvent;
use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\Recording;
use App\Models\StorageBonus;
use App\Models\UpgradeRequest;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Models\UserAddon;
use App\Models\Workspace;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\RetentionPolicy;
use App\Services\SettingsRepository;
use App\Services\Staff\Customers;
use App\Services\Storage\StorageAccount;
use App\Services\Workspaces\Workspaces;
use App\Support\Brand;
use App\Support\Formats;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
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
    $this->provesOnSignIn = true; // admin changes ask Confirm it's you (Admin/AdminProofTest)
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
    it('names the features and describes the plans in the person\'s app language', function () {
        $free = fn (array $plans): array => collect($plans)->firstWhere('key', 'free');
        $english = $this->api($this->token)->getJson('/api/me/entitlements')->assertOk()->json();
        expect($english['features']['team']['name'])->toBe('Team workspace')
            // Since the launch's values Free's says its minutes, the product named where it holds Brand::TOKEN.
            ->and($free($english['plans'])['description'])->toBe('Record, organise, search and share. Transcription on EchoLedger: 120 minutes a month.');

        $this->person->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
        $urdu = $this->api($this->token)->getJson('/api/me/entitlements')->assertOk()->json();
        expect($urdu['features']['team'])->toMatchArray(['name' => 'ٹیم ورک اسپیس', 'description' => 'لوگوں کو مشترکہ ورک اسپیس میں مدعو کریں، رولز اور سیٹس کے ساتھ۔'])
            ->and($urdu['features']['platform_transcription']['name'])->toBe(Brand::fill('{brand} پر ٹرانسکرپشن'))
            ->and($free($urdu['plans'])['description'])->toStartWith('ریکارڈ کریں، منظم کریں، تلاش کریں اور شیئر کریں۔')->toContain('EchoLedger پر ٹرانسکرپشن')->not->toContain('{brand}')
            ->and($free($urdu['plans'])['name'])->toBe('Free');
        // The preview's card too; features_lost stays keys, named by `features` above.
        $preview = $this->api($this->token)->getJson('/api/v1/plan-change?plan=free')->assertOk()->json('data');
        expect($preview['plan']['description'])->toBe($free($urdu['plans'])['description'])->and($preview['features_lost'])->toContain('team');
    });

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
            ->and($data['storage'])->toBe(['used_bytes' => 30 * PLAN_CHANGE_GB, 'total_bytes' => 20 * PLAN_CHANGE_GB, 'over' => true, 'over_bytes' => 10 * PLAN_CHANGE_GB, 'addons_lost' => false])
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
        // The console keeps a year: Business keeps 365 days, Free 30, its rules in force for a year.
        app(SettingsRepository::class)->set('retention_days', 365);
        Plan::query()->where('key', 'free')->update(['retention_from' => now()->subYear()]);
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
            ->and($keeping['message'])->toBe('Recordings older than 30 days will move to Trash (we tell you 3 days before). Today that is 2 recordings, '.Formats::size($this->oldBytes).'.');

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
        $size = Formats::size($this->oldBytes);

        $page = Livewire::withQueryParams(['plan' => 'free'])->test(ChoosePlan::class)->assertSet('plan', 'free')
            ->assertSee('Keep recordings for')->assertSee("Recordings older than 30 days will move to Trash (we tell you 3 days before). Today that is 2 recordings, {$size}.")
            ->assertSee('I understand that older recordings will move to Trash.')
            ->call('submit')->assertSet('error', 'Tick the box to say you have read what happens to older recordings.');
        expect(UpgradeRequest::query()->count())->toBe(0);

        $page->set('confirmRetention', true)->call('submit')->assertHasNoErrors();
        expect(UpgradeRequest::query()->sole())->status->toBe(UpgradeRequest::APPROVED)->approved_plan->toBe('free');
    });

    it('after the switch warns first, moves 3 days later, and only counts in a dry run', function () {
        $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'free', 'confirm_retention' => true])->assertCreated();
        $this->travelTo($this->end->copy()->addMinute());
        $this->artisan('echoledger:end-plans')->assertSuccessful();
        expect($this->workspace->fresh()->plan->key)->toBe('free');
        $policy = app(RetentionPolicy::class);
        $warned = fn (): int => CaptureSession::query()->withoutGlobalScopes()->whereIn('id', $this->old)->whereNotNull('retention_warned_at')->count();
        $trashed = fn (): int => CaptureSession::query()->withoutGlobalScopes()->whereIn('id', $this->old)->whereNotNull('deleted_at')->count();

        Mail::fake();
        // The dry run counts what is past its date and tells nobody.
        expect($policy->applyRetention(true))->toBe(2)->and($warned())->toBe(0)->and($trashed())->toBe(0);
        Mail::assertNothingQueued();
        // The real run warns first and moves nothing.
        expect($policy->applyRetention(false))->toBe(0)->and($warned())->toBe(2)->and($trashed())->toBe(0);
        Mail::assertQueued(RetentionWarningMail::class, fn ($m): bool => $m->hasTo('nida@example.test'));
        $this->travel(2)->days();
        expect($policy->applyRetention(false))->toBe(0)->and($trashed())->toBe(0);
        $this->travel(1)->days();
        expect($policy->applyRetention(false))->toBe(2)->and($trashed())->toBe(2);
    });

    it('counts every member\'s recordings, and asks for any change that keeps fewer days, a higher plan too', function () {
        [$admin] = planChangeAdmin($this->workspace);
        $session = Fx::session($admin, Fx::device($admin), ['status' => 'completed']);
        Fx::readyRecording($session);
        CaptureSession::query()->withoutGlobalScopes()->whereKey($session->id)->update(['created_at' => now()->subDays(60), 'workspace_id' => $this->workspace->id]);

        $this->api($this->token)->getJson('/api/v1/plan-change?plan=free')->assertJsonPath('data.retention_days.recordings', 3);
        // A member, who may not change the plan, sees only their own (none), never the others' counts.
        [, $memberToken] = planChangeAdmin($this->workspace, WorkspaceRole::Member);
        $this->api($memberToken)->getJson('/api/v1/plan-change?plan=free')->assertOk()->assertJsonPath('data.allowed', false)
            ->assertJsonPath('data.retention_days.recordings', 0)->assertJsonPath('data.retention_days.bytes', 0);
        // A plan above that keeps only 14 days: asking for it needs the box too.
        $this->workspace->forceFill(['plan_id' => Plan::query()->where('key', 'pro')->value('id')])->save();
        Plan::query()->where('key', 'business')->update(['max_retention_days' => 14, 'retention_days' => 14]);
        $this->api($this->token)->getJson('/api/v1/plan-change?plan=business')->assertJsonPath('data.change', 'higher')->assertJsonPath('data.needs_confirm', true);
        $this->api($this->token)->withHeader('X-App-Version', '2.2.0')->postJson('/api/upgrade-requests', ['plan' => 'business'])
            ->assertStatus(422)->assertJsonPath('code', 'needs_confirm');
        // The web always asks for the box.
        expect(fn () => app(UpgradeRequests::class)->create($this->person, $this->workspace->id, 'business', null))
            ->toThrow(fn (ApiError $e) => expect($e->apiCode())->toBe('needs_confirm'));
        // An app from before the box (2.1.0) can't answer it: it asks for a higher plan as before.
        $this->api($this->token)->withHeader('X-App-Version', '2.1.0')->postJson('/api/upgrade-requests', ['plan' => 'business'])->assertCreated();
    });

    it('still asks an app from before the box to confirm a lower plan', function () {
        $this->api($this->token)->withHeader('X-App-Version', '2.1.0')->postJson('/api/upgrade-requests', ['plan' => 'free'])
            ->assertStatus(422)->assertJsonPath('code', 'needs_confirm');
    });

    it('counts only what the run moves: recordings made before the plan\'s rules keep the console\'s days', function () {
        // Free's 30 days count from 42 days ago: the 40-day-old recording goes, the 45-day-old one keeps a year.
        Plan::query()->where('key', 'free')->update(['retention_from' => now()->subDays(42)]);
        [$since, $before] = $this->old;
        $bytes = (int) Recording::query()->where('capture_session_id', $since)->sum('stored_size_bytes');

        $this->api($this->token)->getJson('/api/v1/plan-change?plan=free')->assertJsonPath('data.retention_days.recordings', 1)
            ->assertJsonPath('data.retention_days.bytes', $bytes);

        $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'free', 'confirm_retention' => true])->assertCreated();
        $this->travelTo($this->end->copy()->addMinute());
        $this->artisan('echoledger:end-plans')->assertSuccessful();
        $policy = app(RetentionPolicy::class);
        expect($policy->applyRetention(true))->toBe(1);
        $policy->applyRetention(false);
        expect(CaptureSession::query()->withoutGlobalScopes()->whereIn('id', $this->old)->whereNotNull('retention_warned_at')->pluck('id')->all())->toBe([$since])
            ->and(CaptureSession::query()->withoutGlobalScopes()->whereKey($before)->value('retention_warned_at'))->toBeNull();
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
            ->assertSee('Move to Free')->assertSee('Nothing')->assertDontSee('Promo code')->assertDontSee('payment details on the next screen');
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
            ->assertSet('error', 'Your plan moves to Free on '.UpgradeFlow::longDay($this->end).'. To choose another plan, cancel that change on Plan & billing first.');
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

function planChangeAdmin(Workspace $workspace, WorkspaceRole $role = WorkspaceRole::Admin): array
{
    $admin = withoutWorkspace(Fx::user());
    app(Workspaces::class)->addMember($workspace, $admin, $role);
    $admin->forceFill(['current_workspace_id' => $workspace->id])->save();

    return [$admin->fresh(), Fx::token(Fx::device($admin->fresh()))];
}

/** A move to Free approved to start when Business ends ($this->end). */
function planChangeWaitingFree(object $test): UpgradeRequest
{
    $request = app(UpgradeRequests::class)->create($test->person, $test->workspace->id, 'free', null);
    expect(UpgradeRequests::waitsToStart($request))->toBeTrue();

    return $request;
}

describe('one rule for higher and lower', function () {
    it('ranks by place, then the rupee price, and never puts a plan that costs nothing above one with a price', function () {
        $business = Plan::query()->where('key', 'business')->firstOrFail();
        $pro = Plan::query()->where('key', 'pro')->firstOrFail();
        $free = Plan::free();
        // Prices in rupees only (no US$): the dearer one at the same place is higher.
        $pro->forceFill(['sort_order' => 20, 'price_usd' => 0, 'price_pkr' => 2999])->save();
        $business->forceFill(['sort_order' => 20, 'price_usd' => 0, 'price_pkr' => 9999])->save();
        expect(Plan::changeBetween($business, $pro))->toBe('lower')->and(Plan::changeBetween($pro, $business))->toBe('higher');
        // Free placed after both on the comparison is still below them.
        $free->forceFill(['sort_order' => 99])->save();
        expect(Plan::changeBetween($business, $free))->toBe('lower')->and(Plan::changeBetween($free, $pro))->toBe('higher');
    });

    it('treats a plan at the same place and price as the current one: not listed, not asked for', function () {
        $twin = Plan::query()->where('key', 'business')->firstOrFail()->replicate(['workspaces_count']);
        $twin->forceFill(['key' => 'business-twin', 'name' => 'Business Two', 'is_default' => false])->save();

        $cards = collect($this->api($this->token)->getJson('/api/me/entitlements')->json('plans'))->pluck('change', 'key');
        expect($cards['business-twin'])->toBe('current');
        $this->api($this->token)->getJson('/api/v1/plan-change?plan=business-twin')->assertStatus(422)->assertJsonValidationErrors('plan');
        $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'business-twin'])->assertStatus(422)->assertJsonValidationErrors('plan');
        planChangeWeb($this->person);
        expect(array_map(fn (Plan $p): string => $p->key, SettingsContext::current()->lowerPlans()))->toBe(['free', 'pro'])
            ->and(SettingsContext::current()->higherPlans())->toBe([]);
    });

    it('never offers Free as higher, from Personal either', function () {
        $personal = Plan::query()->firstOrCreate(['key' => Plan::PERSONAL], ['name' => 'Personal', 'on_offer' => false]);
        $personal->forceFill(['sort_order' => 0, 'price_usd' => 0, 'price_pkr' => null, 'price_label' => null])->save();
        $this->workspace->forceFill(['plan_id' => $personal->id, 'plan_expires_at' => null])->save();

        $cards = collect($this->api($this->token)->getJson('/api/me/entitlements')->json('plans'))->pluck('change', 'key');
        expect($cards['free'])->not->toBe('higher')->and($cards['pro'])->toBe('higher');
        planChangeWeb($this->person);
        expect(array_map(fn (Plan $p): string => $p->key, SettingsContext::current()->higherPlans()))->not->toContain('free');
    });
});

describe('nothing for nothing', function () {
    it('takes payment for a lower plan with a price, and staff decide a free plan placed above', function () {
        Plan::query()->where('key', 'pro')->update(['price_pkr' => 2999]);
        $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'pro'])->assertCreated()
            ->assertJsonPath('status', 'pending')->assertJsonPath('change', 'lower');
        UpgradeRequest::query()->delete();

        // A plan that costs nothing but sits above Business (more in it): lower by price, yet staff decide it.
        Plan::query()->where('key', 'free')->update(['sort_order' => 99]);
        $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'free'])->assertCreated()
            ->assertJsonPath('status', 'pending');
        expect($this->workspace->fresh()->plan->key)->toBe('business');
        $this->api($this->token)->getJson('/api/me/entitlements')->assertJsonPath('plan.next', null);
    });

    it('never treats a plan with no price set as free', function () {
        $ask = Plan::query()->where('key', 'pro')->firstOrFail();
        $ask->forceFill(['price_pkr' => null, 'price_usd' => 0, 'price_amount' => null, 'price_label' => 'Ask for the price'])->save();

        expect($ask->costsNothing())->toBeFalse();
        $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'pro'])->assertCreated()->assertJsonPath('status', 'pending');
    });

    it('lets one of two admins asking at once have the change; the other is told it waits', function () {
        [, $adminToken] = planChangeAdmin($this->workspace);

        $this->api($adminToken)->postJson('/api/upgrade-requests', ['plan' => 'free'])->assertCreated()->assertJsonPath('status', 'approved');
        $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'free'])->assertStatus(409)
            ->assertJsonPath('code', 'plan_change_waiting')->assertJsonPath('plan', 'free');
        expect(UpgradeRequest::query()->waitingToStart()->count())->toBe(1);
    });
});

describe('the hourly plan run', function () {
    it('leaves a plan staff extended after the run read it, and the change still waits', function () {
        $waiting = planChangeWaitingFree($this);
        $this->travelTo($this->end->copy()->addMinute());
        $stale = Workspace::query()->findOrFail($this->workspace->id);
        Workspace::query()->whereKey($this->workspace->id)->update(['plan_expires_at' => now()->addMonth()]);

        expect(app(UpgradeRequests::class)->endPlan($stale, Plan::defaultPlan()))->toBeNull()
            ->and($this->workspace->fresh()->plan->key)->toBe('business')
            ->and($this->workspace->fresh()->plan_expires_at->isFuture())->toBeTrue()
            ->and(UpgradeRequests::waitsToStart($waiting->fresh()))->toBeTrue();
    });

    it('starts no change cancelled after the run read it, and saves the workspace as it is now', function () {
        $waiting = planChangeWaitingFree($this);
        $this->travelTo($this->end->copy()->addMinute());
        $stale = Workspace::query()->findOrFail($this->workspace->id);
        $waiting->forceFill(['status' => UpgradeRequest::DECLINED, 'cancelled_at' => now()])->save();
        Workspace::query()->whereKey($this->workspace->id)->update(['name' => 'Renamed meanwhile']);

        expect(app(UpgradeRequests::class)->startWaiting($stale))->toBeFalse()
            ->and(app(UpgradeRequests::class)->endPlan($stale, Plan::defaultPlan()))->toBe('default')
            ->and($waiting->fresh()->started_at)->toBeNull()
            ->and($this->workspace->fresh())->name->toBe('Renamed meanwhile')->plan_expires_at->toBeNull();
    });

    it('starts the change waiting there, once', function () {
        planChangeWaitingFree($this);
        $this->travelTo($this->end->copy()->addMinute());

        $this->artisan('echoledger:end-plans')->expectsOutputToContain('1 on the plan they asked for')->assertSuccessful();
        $this->artisan('echoledger:end-plans')->expectsOutputToContain('0 workspace(s)')->assertSuccessful();
        expect($this->workspace->fresh()->plan->key)->toBe('free');
    });
});

describe('cancelling a change waiting to start', function () {
    it('lets the owner or an admin call it off before it starts; the workspace keeps its plan', function () {
        $waiting = planChangeWaitingFree($this);
        [, $adminToken] = planChangeAdmin($this->workspace);

        $this->api($adminToken)->postJson('/api/v1/plan-change/cancel')->assertOk()
            ->assertJsonPath('data.id', $waiting->id)->assertJsonPath('data.status', 'declined');

        expect($waiting->fresh()->stage())->toBe(UpgradeRequest::STAGE_CANCELLED)
            ->and(UpgradeRequests::waitingFor($this->workspace->id))->toBeNull()
            ->and($this->workspace->fresh()->plan->key)->toBe('business')
            ->and(AuditEvent::query()->where('event', 'plan_change_cancelled')->count())->toBe(1);
        Mail::assertQueued(PlanChangeCancelledMail::class, fn ($m): bool => $m->hasTo('nida@example.test') && $m->plan === 'Free' && ! $m->byTeam);
        $this->api($this->token)->getJson('/api/me/entitlements')->assertJsonPath('plan.next', null);
        // Asking again is open.
        $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'free'])->assertCreated();
    });

    it('is refused to a member, answers nothing waiting as not found, and a started change as started', function () {
        $this->api($this->token)->postJson('/api/v1/plan-change/cancel')->assertNotFound()->assertJsonPath('code', 'not_found');
        $waiting = planChangeWaitingFree($this);
        $member = withoutWorkspace(Fx::user());
        app(Workspaces::class)->addMember($this->workspace, $member, WorkspaceRole::Member);
        $member->forceFill(['current_workspace_id' => $this->workspace->id])->save();
        $this->api(Fx::token(Fx::device($member->fresh())))->postJson('/api/v1/plan-change/cancel')->assertForbidden()
            ->assertJsonPath('code', 'not_allowed')->assertJsonPath('message', "Only the owner or an admin can change this workspace's plan.");

        $this->travelTo($this->end->copy()->addMinute());
        $this->api($this->token)->postJson('/api/v1/plan-change/cancel')->assertStatus(409)->assertJsonPath('code', 'plan_change_started');
        expect(UpgradeRequests::waitsToStart($waiting->fresh()))->toBeTrue();
    });

    it('tells staff to refund a change the customer paid for, and only then', function () {
        // Pro, below Business, with a price: paid for and approved to start when Business ends.
        $request = UpgradeRequest::query()->findOrFail($this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'pro'])->assertCreated()->json('id'));
        planChangeApprove($request, 'pro', $this->end->copy()->addMonth()->format('Y-m-d H:i'));
        expect((int) $request->fresh()->amount_due_pkr)->toBeGreaterThan(0)->and(UpgradeRequests::waitsToStart($request->fresh()))->toBeTrue();

        $this->api($this->token)->postJson('/api/v1/plan-change/cancel')->assertOk();

        Mail::assertQueued(PlanChangeRefundMail::class, fn ($m): bool => $m->email === 'nida@example.test' && $m->plan === 'Pro'
            && $m->reference === $request->reference_code && str_starts_with($m->amount, 'Rs '));
        expect(DB::table('notifications')->where('notifiable_id', User::query()->where('is_super_admin', true)->value('id'))->where('data', 'like', '%Refund due: Pro%')->exists())->toBeTrue();

        // A name the customer wrote never becomes a link or a heading in the staff email.
        $html = (new PlanChangeRefundMail('[Refund here](https://evil.example) # Urgent', 'nida@example.test', 'Pro', 'EL-1', 'Rs 2,999', 'https://app.example/admin'))->render();
        expect($html)->not->toContain('href="https://evil.example"')->not->toContain('<h1>Urgent')->toContain('Refund here');

        // A move that cost nothing needs no refund.
        Mail::fake();
        planChangeWaitingFree($this);
        $this->api($this->token)->postJson('/api/v1/plan-change/cancel')->assertOk();
        Mail::assertNotQueued(PlanChangeRefundMail::class);
    });

    it('lets staff cancel it from the inbox with a reason the customer reads', function () {
        $waiting = planChangeWaitingFree($this);
        test()->actingAs(Fx::superAdmin(), 'web');
        Filament::setCurrentPanel('admin');

        Livewire::test(UpgradeRequestsPage::class)->filterTable('status', UpgradeRequest::APPROVED)->assertSee('Starts '.$this->end->format('M j, Y'))
            ->callTableAction('cancelChange', $waiting, data: ['reason' => 'We extended your Business plan instead.'])
            ->assertHasNoTableActionErrors();

        expect($waiting->fresh())->stage()->toBe(UpgradeRequest::STAGE_CANCELLED)->reply->toBe('We extended your Business plan instead.');
        Mail::assertQueued(PlanChangeCancelledMail::class, fn ($m): bool => $m->byTeam && $m->reply === 'We extended your Business plan instead.');
        expect(UpgradeFlow::card($waiting->fresh())['body'])->toBe(['We extended your Business plan instead.']);
    });

    it('has a Cancel this change button on Plan & billing', function () {
        planChangeWaitingFree($this);
        planChangeWeb($this->person);

        // A move to Free costs nothing, so Payments does not list it.
        Livewire::test(EditProfile::class, ['subpage' => 'plan'])->assertSee('Cancel this change')->assertDontSee('Change plan')
            ->assertDontSee('Free, 1 month')->callAction('cancelPlanChange');

        expect(UpgradeRequests::waitingFor($this->workspace->id))->toBeNull();
        SettingsContext::forget();
        expect(SettingsContext::current()->flag('can_upgrade'))->toBeFalse()->and(SettingsContext::current()->flag('can_change_plan'))->toBeTrue();
    });

    it('says when the plan moves while a change waits, never that it stops with nothing to cancel, as the apps do', function () {
        planChangeWaitingFree($this);
        planChangeWeb($this->person);

        // Beside Cancel this change, "There is nothing to cancel" would contradict it, and the plan moves, not stops.
        Livewire::test(EditProfile::class, ['subpage' => 'plan'])->assertSee('Cancel this change')
            ->assertSee('Your plan moves to Free on '.$this->end->format('j F Y').'.')
            ->assertDontSee('There is nothing to cancel.')->assertDontSee('Your plan stops on')
            ->callAction('cancelPlanChange');

        // Called off: the plan stops when it is paid until, with nothing to cancel.
        SettingsContext::forget();
        Livewire::test(EditProfile::class, ['subpage' => 'plan'])->assertDontSee('Cancel this change')
            ->assertSee('Your plan stops on '.$this->end->format('j F Y').'. There is nothing to cancel.');
    });

    it('turns Upgrade and Change plan off while a change waits', function () {
        $this->workspace->forceFill(['plan_id' => Plan::query()->where('key', 'pro')->value('id')])->save();
        planChangeWaitingFree($this);
        planChangeWeb($this->person);

        expect(SettingsContext::current()->flag('can_upgrade'))->toBeFalse()->and(SettingsContext::current()->flag('can_change_plan'))->toBeFalse()
            ->and(SettingsContext::current()->flag('can_cancel_change'))->toBeTrue();
    });
});

describe('staff changing the plan while a change waits', function () {
    it('moves the change to a new end on the same plan, its own end with it', function () {
        $this->workspace->forceFill(['plan_expires_at' => $this->end])->save();
        $request = UpgradeRequest::query()->findOrFail($this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'pro'])->json('id'));
        $until = $this->end->copy()->addMonth();
        planChangeApprove($request, 'pro', $until->format('Y-m-d H:i'));
        expect(UpgradeRequests::staffWarning($this->workspace->id))->toContain('A move to Pro waits to start on');

        $later = $this->end->copy()->addDays(14);
        app(Customers::class)->changePlan($this->person, Plan::query()->where('key', 'business')->firstOrFail(), $later, Fx::superAdmin());

        $request->refresh();
        expect($request->starts_at->equalTo($later))->toBeTrue()
            ->and($request->approved_until->equalTo($until->copy()->addDays(14)))->toBeTrue()
            ->and(UpgradeRequests::waitsToStart($request))->toBeTrue();
        Mail::assertQueued(PlanChangeMovedMail::class, fn ($m): bool => $m->hasTo('nida@example.test') && $m->plan === 'Pro' && $m->current === 'Business'
            && $m->startsOn === $later->copy()->setTimezone(app(SettingsRepository::class)->displayTimezone())->format('M j, Y'));
    });

    it('leaves the change, and says nothing, when staff keep the same end', function () {
        $waiting = planChangeWaitingFree($this);
        $starts = $waiting->starts_at;

        app(Customers::class)->changePlan($this->person, Plan::query()->where('key', 'business')->firstOrFail(), $this->end->copy(), Fx::superAdmin());

        expect($waiting->fresh()->starts_at->equalTo($starts))->toBeTrue()
            ->and(UpgradeRequests::waitsToStart($waiting->fresh()))->toBeTrue()
            ->and(AuditEvent::query()->where('event', 'plan_change_moved')->exists())->toBeFalse();
        Mail::assertNotQueued(PlanChangeMovedMail::class);
    });

    it('cancels it when staff assign another plan or take the end away, and tells the customer', function () {
        $waiting = planChangeWaitingFree($this);
        test()->actingAs(Fx::superAdmin(), 'web');
        Filament::setCurrentPanel('admin');

        Livewire::test(Plans::class)
            ->callTableAction('assign', Plan::query()->where('key', 'pro')->firstOrFail(), data: ['workspace_id' => $this->workspace->id, 'until' => null])
            ->assertHasNoTableActionErrors();

        expect($waiting->fresh()->stage())->toBe(UpgradeRequest::STAGE_CANCELLED)
            ->and($this->workspace->fresh()->plan->key)->toBe('pro');
        Mail::assertQueued(PlanChangeCancelledMail::class, fn ($m): bool => $m->byTeam);
    });
});

describe('storage on the day the lower plan starts', function () {
    it('counts the add-ons and bonus running then, not those ending before', function () {
        Schema::hasTable('user_addons') || test()->markTestSkipped('no add-ons table');
        $ends = fn (int $days) => $this->end->copy()->addDays($days);
        UserAddon::query()->create(['user_id' => $this->person->id, 'bytes' => 5 * PLAN_CHANGE_GB, 'period' => 'month', 'starts_at' => now()->subDay(), 'ends_at' => $ends(-2)]);
        // The renewal of that one, approved to start when it ends: running on the day.
        UserAddon::query()->create(['user_id' => $this->person->id, 'bytes' => 3 * PLAN_CHANGE_GB, 'period' => 'month', 'starts_at' => $ends(-2), 'ends_at' => $ends(28)]);
        StorageBonus::query()->create(['user_id' => $this->person->id, 'bytes' => 2 * PLAN_CHANGE_GB, 'expires_at' => $ends(-1), 'reason' => 'Sorry']);

        $total = $this->api($this->token)->getJson('/api/v1/plan-change?plan=pro')->json('data.storage.total_bytes');

        expect($total)->toBe(20 * PLAN_CHANGE_GB + 3 * PLAN_CHANGE_GB);
    });

    it('says when the new plan takes no add-ons', function () {
        Schema::hasTable('user_addons') || test()->markTestSkipped('no add-ons table');
        Plan::query()->where('key', 'pro')->update(['addons_allowed' => false]);
        UserAddon::query()->create(['user_id' => $this->person->id, 'bytes' => 5 * PLAN_CHANGE_GB, 'period' => 'month', 'starts_at' => now()->subDay(), 'ends_at' => $this->end->copy()->addMonth()]);

        $this->api($this->token)->getJson('/api/v1/plan-change?plan=pro')->assertJsonPath('data.storage.addons_lost', true);
        planChangeWeb($this->person);
        Livewire::withQueryParams(['plan' => 'pro'])->test(ChoosePlan::class)->assertSee('Storage add-ons (yours run until they end)');
    });
});

describe('minutes on a lower plan', function () {
    it('is over only when the plan starts this month', function () {
        UsageLedgerEntry::query()->withoutGlobalScopes()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->person->id,
            'source' => 'server', 'report_id' => 'plan-change-minutes', 'use_case' => 'final_transcript', 'provider' => 'assemblyai',
            'duration_ms' => 9_000 * 60_000, 'channels' => 1, 'billed_ms' => 9_000 * 60_000, 'unit_price_usd' => 0, 'cost_usd' => 0, 'billable' => true, 'occurred_at' => now()]);
        $this->workspace->forceFill(['plan_expires_at' => now()->addMonthsNoOverflow(2)->startOfMonth()->addDays(3)])->save();

        $this->api($this->token)->getJson('/api/v1/plan-change?plan=pro')->assertJsonPath('data.monthly_minutes.over', false);
        $this->workspace->forceFill(['plan_expires_at' => now()->addMinutes(30)])->save();
        $this->api($this->token)->getJson('/api/v1/plan-change?plan=pro')->assertJsonPath('data.monthly_minutes.over', true);
    })->skip(fn (): bool => now()->addMinutes(30)->month !== now()->month, 'the end of a month');
});
