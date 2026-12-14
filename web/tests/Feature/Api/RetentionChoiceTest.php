<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\Plan;
use App\Models\Recording;
use App\Models\Transcript;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Entitlements\Entitlements;
use App\Services\Retention\RetentionChoice;
use App\Services\RetentionPolicy;
use App\Services\SettingsRepository;
use App\Services\SettingsTransfer;
use App\Services\Sharing\Teammates;
use App\Services\Workspaces\Workspaces;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * STO-A (docs/PLAN_STORAGE.md §1): Settings › Storage › Keep recordings for and What to delete, the person's own on the
 * server; the daily run moves what is past it (audio only by default) and is a dry run until an admin turns it off.
 */

beforeEach(function () {
    Storage::fake('local');
    app(SettingsRepository::class)->set('retention_days', 365);
    [$this->device, $this->token] = $this->enroll();
    $this->user = User::query()->findOrFail($this->device->user_id);
    $this->plan = retentionPlan($this->user, ['retention_days' => 90, 'retention_from' => now()->subYears(5)]);
    $this->asToken($this->token);
});

/** Puts [$user]'s workspace on a new plan on offer. */
function retentionPlan(User $user, array $attributes): Plan
{
    $plan = Plan::query()->create(['key' => 'ret-'.Str::lower(Str::random(6)), 'name' => 'Ret', 'on_offer' => true, ...$attributes]);
    Workspace::query()->findOrFail($user->current_workspace_id)->forceFill(['plan_id' => $plan->id])->save();

    return $plan;
}

/** A finished recording of the device's person with its stored audio, made [$days] days ago. */
function oldRecording(object $test, int $days, array $attributes = [], ?object $device = null): CaptureSession
{
    $session = $test->makeReadySession($device ?? $test->device, Fixtures::audio(3000), ['status' => 'completed', ...$attributes]);
    CaptureSession::query()->withoutGlobalScopes()->whereKey($session->id)->update(['created_at' => now()->subDays($days)]);

    return $session->refresh();
}

function runRetention(object $test): void
{
    app('auth')->forgetGuards();
    app(SettingsRepository::class)->set('retention.dry_run', false);
    Artisan::call('recordings:retention');
}

describe('the setting', function () {
    it('accepts 7, 14, 30, 60, 90, a custom number of days and Never delete only when the plan allows them', function () {
        foreach ([7, 14, 30, 60, 90, 45, 1] as $days) {
            $this->putJson('/api/settings/retention', ['days' => $days])->assertOk()->assertJsonPath('days', $days);
        }
        $this->putJson('/api/settings/retention', ['days' => 91])->assertStatus(403)->assertJsonPath('code', 'feature_not_in_plan')->assertJsonPath('feature', 'retention');
        $this->putJson('/api/settings/retention', ['days' => 0])->assertStatus(403);
        foreach ([-1, 3651, 'ten', 7.5, true] as $bad) {
            $this->putJson('/api/settings/retention', ['days' => $bad])->assertStatus(422)->assertJsonPath('code', 'validation_failed');
        }
        $this->putJson('/api/settings/retention', ['scope' => 'transcripts'])->assertStatus(422);
        $this->putJson('/api/settings/retention', [])->assertStatus(422);
        expect($this->user->refresh()->retention_days)->toBe(1);

        $this->plan->forceFill(['never_delete_allowed' => true])->save();
        $this->putJson('/api/settings/retention', ['days' => 0])->assertOk()->assertJsonPath('days', 0)->assertJsonPath('effective_days', null);
        $this->putJson('/api/settings/retention', ['days' => null, 'scope' => 'all'])->assertOk()->assertJsonPath('days', null)->assertJsonPath('scope', 'all');
    });

    it('applies the shortest of the choice, the plan and the console', function () {
        $workspace = (int) $this->user->current_workspace_id;
        $choice = new class
        {
            public function effectiveDays(User $user, int $workspace): ?int
            {
                app()->forgetInstance(Entitlements::class);
                app()->forgetInstance(SettingsRepository::class);

                return app(RetentionChoice::class)->effectiveDays($user, $workspace);
            }
        };
        $this->user->forceFill(['retention_days' => 60])->save();
        expect($choice->effectiveDays($this->user, $workspace))->toBe(60);

        $this->plan->forceFill(['retention_days' => 30])->save();
        expect($choice->effectiveDays($this->user, $workspace))->toBe(30);

        $this->plan->forceFill(['retention_days' => 90])->save();
        app(SettingsRepository::class)->set('retention_days', 14);
        expect($choice->effectiveDays($this->user, $workspace))->toBe(14);

        // The plan's own fields, once an admin sets them, replace the console's.
        $this->plan->forceFill(['max_retention_days' => 45])->save();
        expect($choice->effectiveDays($this->user, $workspace))->toBe(45);
        $this->user->forceFill(['retention_days' => null])->save();
        expect($choice->effectiveDays($this->user, $workspace))->toBe(14);
        $this->plan->forceFill(['default_retention_days' => 21])->save();
        expect($choice->effectiveDays($this->user, $workspace))->toBe(21);
    });

    it('is read with the account and the storage answer, and locks what the plan does not allow', function () {
        Plan::query()->create(['key' => 'longer', 'name' => 'Longer', 'on_offer' => true, 'sort_order' => 1, 'retention_days' => 365, 'max_retention_days' => 365, 'never_delete_allowed' => true]);
        $this->user->forceFill(['retention_days' => 14])->save();
        $this->plan->forceFill(['max_retention_days' => 30])->save();

        $retention = $this->getJson('/api/account')->assertOk()->json('retention');
        expect($retention['days'])->toBe(14)->and($retention['scope'])->toBe('audio')->and($retention['effective_days'])->toBe(14)
            ->and($retention['max_days'])->toBe(30)->and($retention['never_allowed'])->toBeFalse()
            ->and($retention['custom'])->toBe(['min' => 1, 'max' => 30])->and($retention['trash_days'])->toBe(7)
            ->and(collect($retention['options'])->mapWithKeys(fn (array $o): array => [$o['days'] => [$o['available'], $o['lowest_plan']]])->all())->toBe([
                7 => [true, null], 14 => [true, null], 30 => [true, null], 60 => [false, 'longer'], 90 => [false, 'longer'], 0 => [false, 'longer'],
            ]);
        expect($this->getJson('/api/settings/retention')->assertOk()->json())->toBe($retention)
            ->and($this->getJson('/api/storage')->assertOk()->json('retention_days'))->toBe(14)
            ->and($this->getJson('/api/config')->assertOk()->json('retention_days'))->toBe(14);
    });

    it('is the same on every device of the person: a change on one is what the others read', function () {
        [$computer, $computerToken] = $this->enroll($this->user);
        $this->putJson('/api/settings/retention', ['days' => 14, 'scope' => 'all'])->assertOk();

        $this->app['auth']->forgetGuards();
        $other = $this->asToken($computerToken)->getJson('/api/settings/retention')->assertOk()->json();
        expect($other['days'])->toBe(14)->and($other['scope'])->toBe('all')->and($other['effective_days'])->toBe(14)
            ->and($this->getJson('/api/account')->json('retention.days'))->toBe(14)
            ->and($this->getJson('/api/config')->json('retention_days'))->toBe(14)
            ->and($computer->user_id)->toBe($this->device->user_id);
    });

    it('needs a device token, and changes only the person\'s own setting', function () {
        [$otherDevice] = $this->enroll();
        $this->putJson('/api/settings/retention', ['days' => 7])->assertOk();
        expect(User::query()->findOrFail($otherDevice->user_id)->retention_days)->toBeNull();

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->getJson('/api/settings/retention')->assertUnauthorized();
        $this->putJson('/api/settings/retention', ['days' => 14])->assertUnauthorized();
        $this->getJson('/api/settings/retention/preview?days=7')->assertUnauthorized();
        [, $readOnly] = $this->enroll($this->user, ['config:read']);
        $this->asToken($readOnly)->putJson('/api/settings/retention', ['days' => 14])->assertForbidden();
        expect($this->user->refresh()->retention_days)->toBe(7);
    });

    it('previews what a shorter period moves now, without the exceptions', function () {
        $old = oldRecording($this, 40);
        oldRecording($this, 40, ['keep_forever' => true]);
        $kept = Client::factory()->create(['user_id' => $this->user->id, 'keep_forever' => true]);
        oldRecording($this, 40, ['client_id' => $kept->id]);
        oldRecording($this, 40, ['status' => 'processing']);
        oldRecording($this, 10);

        $preview = $this->getJson('/api/settings/retention/preview?days=30&scope=audio')->assertOk()->json();
        $bytes = (int) Recording::query()->where('capture_session_id', $old->id)->sum('stored_size_bytes');
        expect($preview)->toBe(['days' => 30, 'scope' => 'audio', 'recordings' => 1, 'bytes' => $bytes, 'trash_days' => 7])
            ->and($this->getJson('/api/settings/retention/preview?days=7')->json('recordings'))->toBe(2)
            ->and($this->user->refresh()->retention_days)->toBeNull();
        $this->getJson('/api/settings/retention/preview?days=x')->assertStatus(422);
    });
});

describe('the daily run', function () {
    it('moves the audio of recordings past a person\'s 7 days to Trash and leaves other people as they were', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $mine = oldRecording($this, 8);
        $young = oldRecording($this, 6);
        [$otherDevice] = $this->enroll();
        $other = oldRecording($this, 8, [], $otherDevice);

        runRetention($this);

        unscoped(function () use ($mine, $young, $other): void {
            expect($mine->refresh()->audio_deleted_at)->not->toBeNull()->and($mine->trashed())->toBeFalse()
                ->and($young->refresh()->audio_deleted_at)->toBeNull()
                ->and($other->refresh()->audio_deleted_at)->toBeNull();
        });
        // In Trash: listed, restorable, and its audio erased once Trash's 7 days are over.
        $bin = $this->asToken($this->token)->getJson('/api/bin')->assertOk()->json('data');
        expect($bin)->toHaveCount(1)->and($bin[0]['id'])->toBe($mine->id)->and($bin[0]['audio_only'])->toBeTrue();
        $this->postJson("/api/sessions/{$mine->id}/restore")->assertOk();
        expect(unscoped(fn () => $mine->refresh()->audio_deleted_at))->toBeNull();

        // Back from Trash: left alone for 7 days, then moved again, then erased once Trash's 7 days are over.
        runRetention($this);
        expect(unscoped(fn () => $mine->refresh()->audio_deleted_at))->toBeNull();
        $this->travel(8)->days();
        runRetention($this);
        expect(unscoped(fn () => $mine->refresh()->audio_deleted_at))->not->toBeNull();
        $this->travel(8)->days();
        runRetention($this);
        unscoped(function () use ($mine): void {
            expect($mine->refresh()->audio_deleted_at)->not->toBeNull()->and($mine->trashed())->toBeFalse()
                ->and(Recording::query()->where('capture_session_id', $mine->id)->whereNotNull('stored_path')->count())->toBe(0);
        });
    });

    it('moves whole recordings for a person who chose everything', function () {
        $this->user->forceFill(['retention_days' => 14, 'retention_scope' => 'all'])->save();
        $old = oldRecording($this, 15);

        runRetention($this);

        expect(unscoped(fn () => CaptureSession::onlyTrashed()->find($old->id)))->not->toBeNull();
    });

    it('never moves sooner for a person who never chose', function () {
        // Today: the console's 365 days and the plan's 90; the first of them.
        $at89 = oldRecording($this, 89);
        $at91 = oldRecording($this, 91);

        runRetention($this);

        unscoped(function () use ($at89, $at91): void {
            expect($at89->refresh()->audio_deleted_at)->toBeNull()->and($at91->refresh()->audio_deleted_at)->not->toBeNull();
        });
    });

    it('never moves anything for a person who chose Never delete on a plan that allows it', function () {
        $this->plan->forceFill(['never_delete_allowed' => true, 'retention_days' => null])->save();
        $this->user->forceFill(['retention_days' => 0])->save();
        $ancient = oldRecording($this, 800);

        runRetention($this);

        expect(unscoped(fn () => $ancient->refresh()->audio_deleted_at))->toBeNull()
            ->and(unscoped(fn () => CaptureSession::onlyTrashed()->count()))->toBe(0);
    });

    it('never moves kept recordings, kept projects, or recordings still uploading or transcribing', function () {
        $this->user->forceFill(['retention_days' => 7, 'retention_scope' => 'all'])->save();
        $project = Client::factory()->create(['user_id' => $this->user->id, 'keep_forever' => true]);
        $kept = [
            oldRecording($this, 30, ['keep_forever' => true]),
            oldRecording($this, 30, ['client_id' => $project->id]),
            oldRecording($this, 30, ['status' => 'uploading']),
            oldRecording($this, 30, ['status' => 'processing']),
        ];

        runRetention($this);

        unscoped(fn () => expect(CaptureSession::onlyTrashed()->count())->toBe(0)
            ->and(CaptureSession::query()->whereNotNull('audio_deleted_at')->count())->toBe(0));
        expect(unscoped(fn () => CaptureSession::query()->whereKey(collect($kept)->pluck('id'))->count()))->toBe(4);
    });

    it('only logs what it would move while the dry run is on (the default)', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $old = oldRecording($this, 8);
        Log::spy();
        $this->app['auth']->forgetGuards();

        Artisan::call('recordings:retention');

        expect(unscoped(fn () => $old->refresh()->audio_deleted_at))->toBeNull()
            ->and(app(SettingsRepository::class)->retentionDryRun())->toBeTrue();
        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'dry run')
            && $context['recordings'] === 1 && $context['ids'] === [$old->id])->once();
    });

    it('tells the person 3 days before, once, and the rows say when', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $soon = oldRecording($this, 4);
        // Two days left: it was told the day before yesterday.
        oldRecording($this, 5);

        runRetention($this);
        runRetention($this);

        $items = $this->user->notifications()->get()->filter(fn ($n) => ($n->data['viewData']['kind'] ?? null) === 'retention_warning');
        expect($items)->toHaveCount(1);
        $row = collect($this->asToken($this->token)->getJson('/api/library')->json('data'))->firstWhere('id', $soon->id);
        expect($row['expires_scope'])->toBe('audio')->and($row['expires_at'])->toBe($soon->created_at->copy()->addDays(7)->toAtomString());
    });
});

it('keeps a project forever through the API', function () {
    $client = $this->postJson('/api/clients', ['name' => 'Acme'])->assertCreated();
    expect($client->json('data.keep_forever'))->toBeFalse();
    $this->patchJson('/api/clients/'.$client->json('data.id'), ['keep_forever' => true])->assertOk()->assertJsonPath('data.keep_forever', true);
    $this->patchJson('/api/clients/'.$client->json('data.id'), ['keep_forever' => 'yes please'])->assertStatus(422);
});

it('runs daily at 03:00 Pakistan time', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'recordings:retention'));
    expect($event->expression)->toBe('0 3 * * *')->and((string) $event->timezone)->toBe('Asia/Karachi');
});

it('still empties Trash every hour, audio sent there on its own included', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'recordings:empty-trash'));
    expect($event)->not->toBeNull()->and($event->expression)->toBe('0 * * * *');

    // Audio in Trash past its hours goes; a recording deleted just now stays.
    $this->user->forceFill(['retention_days' => 7])->save();
    $binned = oldRecording($this, 9);
    unscoped(fn () => $binned->forceFill(['audio_deleted_at' => now()->subHours(CaptureSession::binHours() + 1)])->saveQuietly());
    $fresh = oldRecording($this, 1);
    unscoped(fn () => $fresh->delete());
    $this->app['auth']->forgetGuards();

    Artisan::call('recordings:empty-trash');

    expect(Recording::query()->where('capture_session_id', $binned->id)->count())->toBe(0)
        ->and(unscoped(fn () => CaptureSession::onlyTrashed()->whereKey($fresh->id)->whereNull('media_erased_at')->exists()))->toBeTrue();
});

it('is reversible and leaves the storage work\'s audio Trash column alone', function () {
    $migration = require database_path('migrations/2027_01_10_000002_add_retention_choice.php');
    $migration->down();
    expect(Schema::hasColumn('users', 'retention_days'))->toBeFalse()
        ->and(Schema::hasColumn('plans', 'max_retention_days'))->toBeFalse()
        ->and(Schema::hasColumn('clients', 'keep_forever'))->toBeFalse()
        ->and(Schema::hasColumn('capture_sessions', 'audio_deleted_at'))->toBeTrue()
        ->and(Schema::hasTable('audio_deleted_at_made_by_storage'))->toBeTrue();
    $migration->up();
    $migration->up(); // again is nothing
    expect(Schema::hasColumn('capture_sessions', 'audio_deleted_at'))->toBeTrue()
        ->and(Schema::hasColumns('users', ['retention_days', 'retention_scope']))->toBeTrue()
        ->and(Schema::hasColumn('clients', 'keep_forever'))->toBeTrue();
});

/** A teammate in the person's workspace who can be sent recordings. */
function retentionMate(object $test): User
{
    $mate = User::factory()->create(['email_verified_at' => now()]);
    $workspace = Workspace::query()->findOrFail($test->user->current_workspace_id);
    app(Workspaces::class)->addMember($workspace, $mate, WorkspaceRole::Member);

    return $mate;
}

function inTrash(CaptureSession $session): string
{
    return unscoped(function () use ($session): string {
        $fresh = CaptureSession::withTrashed()->findOrFail($session->id);

        return $fresh->trashed() ? 'all' : ($fresh->audio_deleted_at !== null ? 'audio' : 'kept');
    });
}

describe('data safety', function () {
    it('leaves recordings sent to a teammate to the workspace\'s rules, alone or in a sent project, and never moves them whole', function () {
        $this->user->forceFill(['retention_days' => 7, 'retention_scope' => 'all'])->save();
        $mate = retentionMate($this);
        $alone = oldRecording($this, 30);
        $project = Client::factory()->create(['user_id' => $this->user->id]);
        $inProject = oldRecording($this, 30, ['client_id' => $project->id]);
        $mine = oldRecording($this, 30);
        app(Teammates::class)->send($this->user, $alone, [$mate->email], null);
        app(Teammates::class)->send($this->user, $project, [$mate->email], null);

        runRetention($this);
        expect(inTrash($alone))->toBe('kept')->and(inTrash($inProject))->toBe('kept')->and(inTrash($mine))->toBe('all');

        // Past the plan's 90 days the workspace's rules move them: their audio only.
        $this->travel(61)->days();
        runRetention($this);
        expect(inTrash($alone))->toBe('audio')->and(inTrash($inProject))->toBe('audio');
    });

    it('never moves a backlog at once when the plan gets shorter: it warns first and moves 3 days later', function () {
        $this->user->forceFill(['retention_days' => 90])->save();
        $this->plan->forceFill(['retention_days' => null, 'max_retention_days' => 90])->save();
        $old = oldRecording($this, 60);
        runRetention($this);
        expect(inTrash($old))->toBe('kept');

        // A downgrade: the workspace's plan keeps 30 days at most.
        $smaller = retentionPlan($this->user, ['max_retention_days' => 30]);
        app()->forgetInstance(Entitlements::class);
        runRetention($this);
        expect(inTrash($old))->toBe('kept')
            ->and($this->user->notifications()->get()->filter(fn ($n) => ($n->data['viewData']['kind'] ?? null) === 'retention_warning'))->toHaveCount(1);
        $row = collect($this->asToken($this->token)->getJson('/api/library')->json('data'))->firstWhere('id', $old->id);
        expect(Carbon\Carbon::parse($row['expires_at'])->greaterThan(now()->addDays(2)))->toBeTrue();

        $this->travelTo(now()->addDays(3)->addHour());
        app()->forgetInstance(Entitlements::class);
        runRetention($this);
        expect(inTrash($old))->toBe('audio')->and($smaller->max_retention_days)->toBe(30);
    });

    it('never moves a backlog at once when an admin lowers the plan\'s default for people who never chose', function () {
        $this->plan->forceFill(['retention_days' => null, 'default_retention_days' => 90])->save();
        $old = oldRecording($this, 60);
        runRetention($this);
        $this->plan->forceFill(['default_retention_days' => 30])->save();
        app()->forgetInstance(Entitlements::class);

        runRetention($this);
        expect(inTrash($old))->toBe('kept');
        $this->travelTo(now()->addDays(3)->addHour());
        app()->forgetInstance(Entitlements::class);
        runRetention($this);
        expect(inTrash($old))->toBe('audio');
    });

    it('counts a plan\'s new default from its retention_from: older recordings keep the console\'s days', function () {
        $this->plan->forceFill(['retention_days' => null, 'default_retention_days' => 30, 'retention_from' => now()->subDays(45)])->save();
        $before = oldRecording($this, 50);
        $after = oldRecording($this, 40);

        runRetention($this);

        expect(inTrash($before))->toBe('kept')->and(inTrash($after))->toBe('audio');
    });

    it('keeps recordings whose transcript is still being made, in the run, the dates and the preview', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $busy = oldRecording($this, 30);
        unscoped(fn () => Transcript::query()->forceCreate(['capture_session_id' => $busy->id, 'kind' => 'final', 'provider' => 'groq', 'status' => 'pending']));

        expect($this->getJson('/api/settings/retention/preview?days=7')->json('recordings'))->toBe(0);
        $row = collect($this->getJson('/api/library')->json('data'))->firstWhere('id', $busy->id);
        expect($row['expires_at'])->toBeNull();
        runRetention($this);
        expect(inTrash($busy))->toBe('kept');
    });

    it('checks again in the same update: a transcription started after the run picked a recording keeps it', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $picked = oldRecording($this, 30);
        // Between the run's read and its move, someone asks for the transcript again.
        CaptureSession::retrieved(function (CaptureSession $s) use ($picked): void {
            if ($s->id === $picked->id && ! Transcript::query()->withoutGlobalScopes()->where('capture_session_id', $s->id)->where('status', 'processing')->exists()) {
                Transcript::query()->withoutGlobalScopes()->forceCreate(['capture_session_id' => $s->id, 'kind' => 'final', 'provider' => 'groq', 'status' => 'processing']);
            }
        });

        runRetention($this);

        expect(inTrash($picked))->toBe('kept');
    });

    it('keeps the audio of recordings with no transcript under Audio only, and moves them under Everything', function (string $status) {
        $this->user->forceFill(['retention_days' => 7])->save();
        $none = oldRecording($this, 30, ['status' => $status]);
        expect($this->getJson('/api/settings/retention/preview?days=7&scope=audio')->json('recordings'))->toBe(0)
            ->and($this->getJson('/api/settings/retention/preview?days=7&scope=all')->json('recordings'))->toBe(1);
        runRetention($this);
        expect(inTrash($none))->toBe('kept');

        $this->user->forceFill(['retention_scope' => 'all'])->save();
        runRetention($this);
        expect(inTrash($none))->toBe('all');
    })->with(['audio_only', 'failed']);

    it('logs what it really moved: counts and ids, no content', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $old = oldRecording($this, 8, ['title' => 'Secret title']);
        Log::spy();

        runRetention($this);

        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'Retention moved recordings to Trash'
            && $context['recordings'] === 1 && $context['ids'] === [$old->id] && ! str_contains(json_encode($context), 'Secret'))->once();
    });

    it('reads the dry run setting when it is not told, and --dry-run moves nothing even with the setting off', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $old = oldRecording($this, 8);
        app(SettingsRepository::class)->set('retention.dry_run', true);
        expect(app(RetentionPolicy::class)->applyRetention())->toBe(1)->and(inTrash($old))->toBe('kept');

        app(SettingsRepository::class)->set('retention.dry_run', false);
        $this->app['auth']->forgetGuards();
        Artisan::call('recordings:retention', ['--dry-run' => true]);
        expect(inTrash($old))->toBe('kept');

        app(RetentionPolicy::class)->applyRetention();
        expect(inTrash($old))->toBe('audio');
    });

    it('keeps every folder below a project kept forever', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $parent = Client::factory()->create(['user_id' => $this->user->id, 'keep_forever' => true]);
        $child = Client::factory()->create(['user_id' => $this->user->id, 'parent_id' => $parent->id]);
        $grandchild = Client::factory()->create(['user_id' => $this->user->id, 'parent_id' => $child->id]);
        $deep = oldRecording($this, 30, ['client_id' => $grandchild->id]);

        expect($this->getJson('/api/settings/retention/preview?days=7')->json('recordings'))->toBe(0);
        runRetention($this);

        expect(inTrash($deep))->toBe('kept');
    });

    it('warns once, on the day a recording has 3 days left', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $at3 = oldRecording($this, 4);
        $warnings = fn () => $this->user->notifications()->get()->filter(fn ($n) => ($n->data['viewData']['kind'] ?? null) === 'retention_warning');

        runRetention($this);
        expect($warnings())->toHaveCount(1)->and($warnings()->first()->data['viewData']['count'] ?? 1)->toBe(1);
        $this->travel(1)->days();
        runRetention($this);
        expect($warnings())->toHaveCount(1)->and(inTrash($at3))->toBe('kept');
    });

    it('counts each person\'s storage once at the end of a run', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        oldRecording($this, 8);
        oldRecording($this, 9);
        oldRecording($this, 10);
        $counts = 0;
        DB::listen(function ($query) use (&$counts): void {
            if (str_starts_with($query->sql, 'update "users" set "used_bytes"')) {
                $counts++;
            }
        });

        runRetention($this);

        expect($counts)->toBe(1);
    });

    it('shows a teammate no date or what goes on a recording sent to them', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $mate = retentionMate($this);
        $sent = oldRecording($this, 3);
        app(Teammates::class)->send($this->user, $sent, [$mate->email], null);
        [, $mateToken] = $this->enroll($mate);
        $mateDevice = Device::query()->where('user_id', $mate->id)->firstOrFail();
        $mateDevice->forceFill(['workspace_id' => $this->user->current_workspace_id])->save();

        $this->app['auth']->forgetGuards();
        $row = collect($this->asToken($mateToken)->getJson('/api/library?folder=shared')->json('data'))->firstWhere('id', $sent->id);
        expect($row)->not->toBeNull()->and($row['expires_at'])->toBeNull()->and($row['expires_scope'])->toBeNull();
    });

    it('runs twice over the same recordings without moving any twice', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $old = oldRecording($this, 8);
        app(SettingsRepository::class)->set('retention.dry_run', false);
        $first = app(RetentionPolicy::class)->applyRetention();
        $second = app(RetentionPolicy::class)->applyRetention();

        expect([$first, $second])->toBe([1, 0])->and(inTrash($old))->toBe('audio');
    });
});

describe('the older rules under Audio only', function () {
    it('moves the audio by a project\'s own days', function () {
        $project = Client::factory()->create(['user_id' => $this->user->id, 'retention_days' => 10]);
        $old = oldRecording($this, 11, ['client_id' => $project->id]);
        $young = oldRecording($this, 9, ['client_id' => $project->id]);

        runRetention($this);

        expect(inTrash($old))->toBe('audio')->and(inTrash($young))->toBe('kept');
    });

    it('moves the audio by the plan\'s days only for recordings made since its retention_from', function () {
        $this->plan->forceFill(['retention_from' => now()->subDays(60)])->save();
        $before = oldRecording($this, 100);
        $this->plan->forceFill(['retention_days' => 20])->save();
        $since = oldRecording($this, 30);

        runRetention($this);

        // The console's 365 days for the older one; the plan's 20 for the newer.
        expect(inTrash($before))->toBe('kept')->and(inTrash($since))->toBe('audio');
    });

    it('moves the audio by the owner\'s override', function () {
        $this->user->forceFill(['entitlement_overrides' => ['limits' => ['retention_days' => 15]]])->save();
        app()->forgetInstance(Entitlements::class);
        $old = oldRecording($this, 16);
        $young = oldRecording($this, 14);

        runRetention($this);

        expect(inTrash($old))->toBe('audio')->and(inTrash($young))->toBe('kept');
    });
});

describe('Trash and the console', function () {
    it('raises a stored Trash of exactly 48 hours to 7 days, leaves any other value, and puts 48 back on rollback', function (mixed $stored, mixed $after) {
        $migration = require database_path('migrations/2027_01_10_000003_raise_trash_keep_hours.php');
        $migration->down();
        DB::table('settings')->where('key', 'trash.keep_hours')->delete();
        if ($stored !== null) {
            app(SettingsRepository::class)->set('trash.keep_hours', $stored);
        }

        $storedNow = fn (): mixed => json_decode((string) DB::table('settings')->where('key', 'trash.keep_hours')->value('value'), true);

        $migration->up();
        expect($storedNow())->toBe($after);

        $migration->down();
        expect($storedNow())->toBe($stored);
    })->with([
        'the old 48' => [48, 168],
        'a chosen 72' => [72, 72],
        'a chosen 168' => [168, 168],
        'nothing stored' => [null, null],
    ]);

    it('never carries the dry run in a settings file: an imported file cannot turn it off', function () {
        $document = app(SettingsTransfer::class)->export();
        $read = app(SettingsTransfer::class)->read((string) json_encode([...$document, 'settings' => [...$document['settings'], 'retention.dry_run' => false]]));

        expect(SettingsTransfer::PORTABLE)->not->toContain('retention.dry_run')
            ->and($document['settings'])->not->toHaveKey('retention.dry_run')
            ->and($read)->not->toHaveKey('retention.dry_run');
    });

    it('leaves a recording restored in the last 7 days alone, and moves it again after', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $old = oldRecording($this, 30);
        runRetention($this);
        expect(inTrash($old))->toBe('audio');
        app(RetentionPolicy::class)->restore(CaptureSession::query()->withoutGlobalScopes()->findOrFail($old->id));

        $this->travel(6)->days();
        runRetention($this);
        expect(inTrash($old))->toBe('kept');
        $row = collect($this->asToken($this->token)->getJson('/api/library')->json('data'))->firstWhere('id', $old->id);
        expect(Carbon\Carbon::parse($row['expires_at'])->isFuture())->toBeTrue();

        $this->travel(2)->days();
        runRetention($this);
        expect(inTrash($old))->toBe('audio');
    });
});
