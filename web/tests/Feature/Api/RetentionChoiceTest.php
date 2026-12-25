<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Auth\EditProfile;
use App\Mail\RetentionWarningMail;
use App\Models\AuditEvent;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\Plan;
use App\Models\Recording;
use App\Models\Transcript;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\EmailPreferences;
use App\Services\ActivityFeed;
use App\Services\AuditLog;
use App\Services\ChunkedUploadService;
use App\Services\Entitlements\Entitlements;
use App\Services\Retention\RetentionChoice;
use App\Services\RetentionPolicy;
use App\Services\SettingsRepository;
use App\Services\SettingsTransfer;
use App\Services\Sharing\Teammates;
use App\Services\Workspaces\Workspaces;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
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

/**
 * The daily run for real. With [$warned] every owner counts as told 3 days ago (the tests of the rules); without, as
 * scheduled: what is due is warned first and moves 3 days later (the tests of the warning).
 */
function runRetention(object $test, bool $warned = true): void
{
    app('auth')->forgetGuards();
    app(SettingsRepository::class)->set('retention.dry_run', false);
    if ($warned) {
        retentionAlreadyWarned();
    }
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

    it('previews a shared file as freed only when nothing still in use plays it (STO-E)', function () {
        $old = oldRecording($this, 40);
        $kept = oldRecording($this, 40, ['keep_forever' => true]);
        $alsoOld = oldRecording($this, 40);
        // The kept one and the other old one read the old one's stored file, as later uploads of the same file do.
        $file = unscoped(fn () => Recording::query()->where('capture_session_id', $old->id)->sole());
        foreach ([$kept, $alsoOld] as $session) {
            unscoped(function () use ($session, $file): void {
                $copy = Recording::query()->where('capture_session_id', $session->id)->sole();
                Storage::disk('recordings')->delete((string) $copy->stored_path);
                $copy->update(['stored_path' => $file->stored_path, 'stored_size_bytes' => 0, 'shared_file_of' => $file->id]);
            });
        }

        // The kept recording still plays it: nothing is freed.
        expect($this->getJson('/api/settings/retention/preview?days=30&scope=audio')->json())->toMatchArray(['recordings' => 2, 'bytes' => 0]);

        // Without it, the file goes with the two that move, counted once.
        unscoped(fn () => Recording::query()->where('capture_session_id', $kept->id)->delete());
        expect($this->getJson('/api/settings/retention/preview?days=30&scope=audio')->json())
            ->toMatchArray(['recordings' => 2, 'bytes' => (int) $file->stored_size_bytes]);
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

    it('keeps a file another recording still plays when the one carrying it moves to Trash and is erased (STO-E)', function () {
        foreach (['audio', 'all'] as $scope) {
            $this->user->forceFill(['retention_days' => 7, 'retention_scope' => $scope])->save();
            $old = oldRecording($this, 8);
            // A duplicate kept forever (so it never moves): it reads the old recording's stored file, as a second
            // upload of the same file by the same person does.
            $kept = oldRecording($this, 8, ['keep_forever' => true]);
            [$file, $copy] = unscoped(fn () => [
                Recording::query()->where('capture_session_id', $old->id)->sole(),
                Recording::query()->where('capture_session_id', $kept->id)->sole(),
            ]);
            Storage::disk('recordings')->delete((string) $copy->stored_path);
            unscoped(fn () => $copy->update(['stored_path' => $file->stored_path, 'stored_size_bytes' => 0, 'shared_file_of' => $file->id]));
            $bytes = (int) $file->stored_size_bytes;
            $plays = function (Recording $recording): string {
                $plain = app(ChunkedUploadService::class)->decryptToTemp($recording);
                try {
                    return (string) file_get_contents($plain);
                } finally {
                    @unlink($plain);
                }
            };
            $audio = unscoped(fn () => $plays($file));

            runRetention($this);
            // The file is counted where it is still played, not as Trash.
            expect(unscoped(fn () => [(int) $file->refresh()->stored_size_bytes, (int) $copy->refresh()->stored_size_bytes]))->toBe([0, $bytes], $scope);

            // Trash's days are over: the old recording's audio is erased, the file stays for the one that plays it.
            $this->travel(8)->days();
            runRetention($this);
            unscoped(function () use ($file, $copy, $scope, $plays, $audio): void {
                expect(Recording::query()->find($file->id)?->stored_path)->toBeNull("{$scope}: the moved recording's audio is gone")
                    ->and(Storage::disk('recordings')->exists((string) $copy->stored_path))->toBeTrue("{$scope}: the file is kept")
                    ->and((int) $copy->refresh()->stored_size_bytes)->toBeGreaterThan(0)
                    ->and($plays($copy))->toBe($audio);
            });
            $this->travelBack();
        }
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

    it('tells the person once about what goes within 3 days, moves nothing yet, and the rows say when', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $soon = oldRecording($this, 4);
        $sooner = oldRecording($this, 5);
        $later = oldRecording($this, 2);

        runRetention($this, warned: false);
        runRetention($this, warned: false);

        $items = $this->user->notifications()->get()->filter(fn ($n) => ($n->data['viewData']['kind'] ?? null) === 'retention_warning');
        $warnedAt = fn (CaptureSession $s) => unscoped(fn () => CaptureSession::query()->findOrFail($s->id)->retention_warned_at);
        expect($items)->toHaveCount(1)->and(json_encode($items->first()->data, JSON_UNESCAPED_UNICODE))->toContain('2 recordings will lose their audio in 3 days')
            ->and($warnedAt($soon))->not->toBeNull()->and($warnedAt($sooner))->not->toBeNull()->and($warnedAt($later))->toBeNull()
            ->and(inTrash($sooner))->toBe('kept');
        // Two days left by the rules, but told just now: it goes 3 days after the warning.
        $row = collect($this->asToken($this->token)->getJson('/api/library')->json('data'))->firstWhere('id', $sooner->id);
        expect($row['expires_scope'])->toBe('audio')->and($row['expires_at'])->toBe($warnedAt($sooner)->copy()->addDays(3)->toAtomString());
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
        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('kept');

        // A downgrade: the workspace's plan keeps 30 days at most.
        $smaller = retentionPlan($this->user, ['max_retention_days' => 30]);
        app()->forgetInstance(Entitlements::class);
        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('kept')
            ->and($this->user->notifications()->get()->filter(fn ($n) => ($n->data['viewData']['kind'] ?? null) === 'retention_warning'))->toHaveCount(1);
        $row = collect($this->asToken($this->token)->getJson('/api/library')->json('data'))->firstWhere('id', $old->id);
        expect(Carbon\Carbon::parse($row['expires_at'])->greaterThan(now()->addDays(2)))->toBeTrue();

        $this->travelTo(now()->addDays(3)->addHour());
        app()->forgetInstance(Entitlements::class);
        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('audio')->and($smaller->max_retention_days)->toBe(30);
    });

    it('never moves a backlog at once when an admin lowers the plan\'s default for people who never chose', function () {
        $this->plan->forceFill(['retention_days' => null, 'default_retention_days' => 90])->save();
        $old = oldRecording($this, 60);
        runRetention($this, warned: false);
        $this->plan->forceFill(['default_retention_days' => 30])->save();
        app()->forgetInstance(Entitlements::class);

        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('kept');
        $this->travelTo(now()->addDays(3)->addHour());
        app()->forgetInstance(Entitlements::class);
        runRetention($this, warned: false);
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

    it('leaves a record staff can read in the activity log for every run, dry or real: counts and capped ids, no content', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $first = oldRecording($this, 8, ['title' => 'Secret title']);
        $second = oldRecording($this, 9);
        RetentionPolicy::$auditIds = 1;
        try {
            // The 03:00 dry run (the default): nothing moves, and the record says what would have.
            app('auth')->forgetGuards();
            Artisan::call('recordings:retention');
            $dry = AuditEvent::query()->where('event', 'retention_run')->sole();
            expect($dry->actor)->toBe('system')->and($dry->user_id)->toBeNull()
                ->and($dry->meta)->toMatchArray(['dry_run' => true, 'recordings' => 2, 'audio_only' => 2, 'everything' => 0, 'people' => 1, 'ids_left_out' => 1])
                ->and($dry->meta['ids'])->toHaveCount(1)
                ->and([$first->id, $second->id])->toContain($dry->meta['ids'][0])
                ->and($dry->summary)->toContain('dry run')
                ->and(json_encode($dry->toArray()))->not->toContain('Secret');

            runRetention($this);
            $real = AuditEvent::query()->where('event', 'retention_run')->latest('id')->first();
            expect($real->id)->not->toBe($dry->id)
                ->and($real->meta)->toMatchArray(['dry_run' => false, 'recordings' => 2, 'ids_left_out' => 1])
                ->and($real->summary)->not->toContain('dry run');

            // A run with nothing to move leaves its record too.
            runRetention($this);
            expect(AuditEvent::query()->where('event', 'retention_run')->latest('id')->first()->meta)->toMatchArray(['recordings' => 0, 'ids' => []])
                ->and(AuditLog::label('retention_run'))->toBe('Retention run');
        } finally {
            RetentionPolicy::$auditIds = 200;
        }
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

        retentionAlreadyWarned();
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

        runRetention($this, warned: false);
        expect($warnings())->toHaveCount(1)->and($warnings()->first()->data['viewData']['count'] ?? 1)->toBe(1);
        $this->travel(1)->days();
        runRetention($this, warned: false);
        expect($warnings())->toHaveCount(1)->and(inTrash($at3))->toBe('kept');
    });

    it('counts each person\'s storage once at the end of a run', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        oldRecording($this, 8);
        oldRecording($this, 9);
        oldRecording($this, 10);
        $counts = 0;
        DB::listen(function ($query) use (&$counts): void {
            if (str_starts_with(plainSql($query->sql), 'update users set used_bytes')) {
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
        retentionAlreadyWarned();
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

    it('leaves a recording restored in the last 7 days alone, warns again before its wait ends, and moves it after', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $old = oldRecording($this, 30);
        runRetention($this);
        expect(inTrash($old))->toBe('audio');
        app(RetentionPolicy::class)->restore(CaptureSession::query()->withoutGlobalScopes()->findOrFail($old->id));

        // Day 3: 4 days of the wait left, nobody told.
        $this->travel(3)->days();
        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('kept')->and(unscoped(fn () => CaptureSession::query()->findOrFail($old->id)->retention_warned_at))->toBeNull();
        // Day 4: the wait ends within 3 days, so the person is told again; it goes when the wait is over.
        $this->travel(1)->days();
        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('kept')->and(unscoped(fn () => CaptureSession::query()->findOrFail($old->id)->retention_warned_at))->not->toBeNull();
        $row = collect($this->asToken($this->token)->getJson('/api/library')->json('data'))->firstWhere('id', $old->id);
        expect(Carbon\Carbon::parse($row['expires_at'])->isFuture())->toBeTrue();

        $this->travel(2)->days();
        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('kept');
        $this->travelTo(now()->addDay()->addHour());
        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('audio');
    });
});

/** How many retention warnings [$user] got. */
function retentionWarnings(User $user): int
{
    return $user->notifications()->get()->filter(fn ($n) => ($n->data['viewData']['kind'] ?? null) === 'retention_warning')->count();
}

function warnedAt(CaptureSession $session): ?Carbon\Carbon
{
    return unscoped(fn () => CaptureSession::query()->withTrashed()->findOrFail($session->id)->retention_warned_at);
}

describe('warned first', function () {
    it('uses up no warning during the dry run: turning real deletion on warns first and moves 3 days later', function () {
        $this->user->forceFill(['retention_days' => 30])->save();
        $old = oldRecording($this, 20);
        app(SettingsRepository::class)->set('retention.dry_run', true);
        Artisan::call('recordings:retention');
        // A shorter limit while the dry run is on: the plan now keeps 7 days at most.
        $this->plan->forceFill(['max_retention_days' => 7])->save();
        app()->forgetInstance(Entitlements::class);
        foreach (range(1, 4) as $day) {
            $this->travel(1)->days();
            app('auth')->forgetGuards();
            Artisan::call('recordings:retention');
        }
        expect(inTrash($old))->toBe('kept')->and(warnedAt($old))->toBeNull()->and(retentionWarnings($this->user))->toBe(0);

        // Real deletion on: the first run only warns.
        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('kept')->and(warnedAt($old))->not->toBeNull()->and(retentionWarnings($this->user))->toBe(1);
        $this->travel(2)->days();
        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('kept');
        $this->travelTo(now()->addDay()->addHour());
        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('audio');
    });

    it('moves at the next run what the person confirmed themselves, without the 3 days', function () {
        $old = oldRecording($this, 20);
        $this->putJson('/api/settings/retention', ['days' => 7])->assertOk();

        runRetention($this, warned: false);

        expect(inTrash($old))->toBe('audio');
    });

    it('warns what a missed run made overdue before moving it', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $old = oldRecording($this, 3);
        $this->travel(6)->days();

        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('kept')->and(retentionWarnings($this->user))->toBe(1);
        $this->travelTo(now()->addDays(3)->addHour());
        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('audio');
    });

    it('warns a recording that got its transcript before its audio goes', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $old = oldRecording($this, 30, ['status' => 'audio_only']);
        runRetention($this, warned: false);
        expect(warnedAt($old))->toBeNull();

        unscoped(fn () => CaptureSession::query()->whereKey($old->id)->update(['status' => 'completed']));
        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('kept')->and(warnedAt($old))->not->toBeNull();
        $this->travelTo(now()->addDays(3)->addHour());
        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('audio');
    });

    it('warns again when Keep forever is turned off, even after an earlier warning', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $old = oldRecording($this, 30);
        runRetention($this, warned: false);
        expect(warnedAt($old))->not->toBeNull();
        $this->patchJson("/api/sessions/{$old->id}", ['keep' => true])->assertOk();
        expect(warnedAt($old))->toBeNull();

        $this->travel(3)->days();
        runRetention($this, warned: false);
        $this->patchJson("/api/sessions/{$old->id}", ['keep' => false])->assertOk();
        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('kept')->and(warnedAt($old))->not->toBeNull();
        $this->travelTo(now()->addDays(3)->addHour());
        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('audio');
    });
});

describe('recordings sent to a teammate', function () {
    it('keep the longer of the owner\'s period and the workspace\'s, in the run and on the row', function () {
        $this->plan->forceFill(['retention_days' => null, 'default_retention_days' => 30])->save();
        $this->user->forceFill(['retention_days' => 90])->save();
        $mate = retentionMate($this);
        $sent = oldRecording($this, 60);
        app(Teammates::class)->send($this->user, $sent, [$mate->email], null);

        runRetention($this);
        expect(inTrash($sent))->toBe('kept');
        $row = collect($this->asToken($this->token)->getJson('/api/library')->json('data'))->firstWhere('id', $sent->id);
        expect($row['expires_at'])->toBe($sent->created_at->copy()->addDays(90)->toAtomString())->and($row['expires_scope'])->toBe('audio');

        $this->travel(31)->days();
        runRetention($this);
        expect(inTrash($sent))->toBe('audio');
    });

    it('are never moved at once when the workspace\'s default gets shorter', function () {
        $this->plan->forceFill(['retention_days' => null, 'default_retention_days' => 90])->save();
        $this->user->forceFill(['retention_days' => 7])->save();
        $mate = retentionMate($this);
        $sent = oldRecording($this, 60);
        app(Teammates::class)->send($this->user, $sent, [$mate->email], null);
        runRetention($this, warned: false);
        expect(inTrash($sent))->toBe('kept')->and(warnedAt($sent))->toBeNull();

        $this->plan->forceFill(['default_retention_days' => 30])->save();
        app()->forgetInstance(Entitlements::class);
        runRetention($this, warned: false);
        expect(inTrash($sent))->toBe('kept')->and(warnedAt($sent))->not->toBeNull();
        $this->travelTo(now()->addDays(3)->addHour());
        runRetention($this, warned: false);
        expect(inTrash($sent))->toBe('audio');
    });

    it('reads only the owner\'s own sent items, never everyone\'s', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $mate = retentionMate($this);
        oldRecording($this, 30);
        $sql = [];
        DB::listen(function ($query) use (&$sql): void {
            if (preg_match('/\bsent_items\b/', $query->sql) === 1 && ! str_contains($query->sql, 'insert')) {
                $sql[] = plainSql($query->sql);
            }
        });

        runRetention($this);
        $this->getJson('/api/library')->assertOk();

        expect($sql)->not->toBeEmpty();
        foreach ($sql as $query) {
            expect($query)->toMatch('/from_user_id|sent_items\.capture_session_id = capture_sessions\.id/');
        }
    });
});

describe('the same UPDATE checks again', function () {
    it('keeps a recording whole when its owner switched back to Audio only, or chose longer, after the run read it', function (string $change) {
        $this->user->forceFill(['retention_days' => 7, 'retention_scope' => 'all'])->save();
        $old = oldRecording($this, 30);
        // The run reads the owner, then the owner changes their mind before the move.
        $user = $this->user;
        User::retrieved(function (User $read) use ($user, $change): void {
            if ((int) $read->id === (int) $user->id && $read->retention_scope === 'all' && (int) $read->retention_days === 7) {
                DB::table('users')->where('id', $user->id)->update($change === 'scope' ? ['retention_scope' => 'audio'] : ['retention_days' => 60]);
            }
        });

        runRetention($this);

        expect(inTrash($old))->toBe('kept');
    })->with(['scope', 'days']);

    it('keeps a recording whose project was kept forever after the run read it', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $project = Client::factory()->create(['user_id' => $this->user->id]);
        $old = oldRecording($this, 30, ['client_id' => $project->id]);
        CaptureSession::retrieved(function (CaptureSession $s) use ($old, $project): void {
            if ($s->id === $old->id) {
                Client::query()->withoutGlobalScopes()->whereKey($project->id)->update(['keep_forever' => true]);
            }
        });

        runRetention($this);

        expect(inTrash($old))->toBe('kept');
    });
});

describe('the rows say what the run does', function () {
    it('counts the plan\'s limit from its retention_from for a person whose choice it holds shorter', function () {
        app(SettingsRepository::class)->set('retention_days', 365);
        $this->plan->forceFill(['retention_days' => null, 'max_retention_days' => 30, 'retention_from' => now()->subDays(10)])->save();
        $this->user->forceFill(['retention_days' => 60])->save();
        $older = oldRecording($this, 20);
        retentionAlreadyWarned();

        $row = collect($this->getJson('/api/library')->json('data'))->firstWhere('id', $older->id);
        expect($row['expires_at'])->toBe($older->created_at->copy()->addDays(60)->toAtomString());
        runRetention($this);
        expect(inTrash($older))->toBe('kept');
        $this->travel(41)->days();
        runRetention($this);
        expect(inTrash($older))->toBe('audio');
    });

    it('shows no date below a project kept forever', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $parent = Client::factory()->create(['user_id' => $this->user->id, 'keep_forever' => true]);
        $child = Client::factory()->create(['user_id' => $this->user->id, 'parent_id' => $parent->id]);
        $deep = oldRecording($this, 3, ['client_id' => $child->id]);

        $row = collect($this->getJson('/api/library')->json('data'))->firstWhere('id', $deep->id);

        expect($row['expires_at'])->toBeNull();
    });
});

/** [$user]'s retention warning items. */
function retentionItems(User $user): Collection
{
    return $user->notifications()->get()->filter(fn ($n) => ($n->data['viewData']['kind'] ?? null) === 'retention_warning')->values();
}

describe('a warning is used once', function () {
    it('is forgotten when the period gets longer: a shorter one later warns again and moves 3 days after', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $old = oldRecording($this, 30);
        runRetention($this, warned: false);
        expect(warnedAt($old))->not->toBeNull();

        // Longer for a day (the run sees it is not due), then shorter again while the first warning still counts.
        $this->travel(1)->days();
        $this->user->forceFill(['retention_days' => 60])->save();
        runRetention($this, warned: false);
        expect(warnedAt($old))->toBeNull();
        $this->travelTo(now()->addDays(2)->addHours(2));
        $this->user->forceFill(['retention_days' => 7])->save();

        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('kept')->and(warnedAt($old))->not->toBeNull()->and(retentionItems($this->user))->toHaveCount(2);
        $this->travel(2)->days();
        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('kept');
        $this->travelTo(now()->addDay()->addHour());
        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('audio');
    });

    it('is forgotten when the person chooses longer, so a downgrade the same day warns first', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $old = oldRecording($this, 30);
        runRetention($this, warned: false);
        $this->travelTo(now()->addDays(3)->addHours(2));

        $this->putJson('/api/settings/retention', ['days' => 60])->assertOk();
        expect(warnedAt($old))->toBeNull();
        $this->plan->forceFill(['max_retention_days' => 7])->save();
        app()->forgetInstance(Entitlements::class);
        runRetention($this, warned: false);

        expect(inTrash($old))->toBe('kept')->and(warnedAt($old))->not->toBeNull();
    });

    it('forgets the confirm of a shorter period the person took back', function () {
        $old = oldRecording($this, 20);
        $this->putJson('/api/settings/retention', ['days' => 7])->assertOk();
        expect(warnedAt($old))->not->toBeNull();
        $this->putJson('/api/settings/retention', ['days' => 60])->assertOk();
        expect(warnedAt($old))->toBeNull();

        $this->plan->forceFill(['max_retention_days' => 7])->save();
        app()->forgetInstance(Entitlements::class);
        runRetention($this, warned: false);

        expect(inTrash($old))->toBe('kept')->and(warnedAt($old))->not->toBeNull();
    });

    it('is forgotten while a project above it is kept forever or its transcript is being made', function (string $how) {
        $this->user->forceFill(['retention_days' => 7])->save();
        $parent = Client::factory()->create(['user_id' => $this->user->id]);
        $child = Client::factory()->create(['user_id' => $this->user->id, 'parent_id' => $parent->id]);
        $old = oldRecording($this, 30, ['client_id' => $child->id]);
        runRetention($this, warned: false);
        expect(warnedAt($old))->not->toBeNull();

        $this->travel(1)->days();
        // Straight in the database (no model events): only the run itself can see it.
        $transcript = null;
        if ($how === 'project') {
            DB::table('clients')->where('id', $parent->id)->update(['keep_forever' => true]);
        } else {
            $transcript = Transcript::query()->withoutGlobalScopes()->forceCreate(['capture_session_id' => $old->id, 'kind' => 'final', 'provider' => 'groq', 'status' => 'processing']);
        }
        runRetention($this, warned: false);
        expect(warnedAt($old))->toBeNull();

        $this->travelTo(now()->addDays(2)->addHours(2));
        $how === 'project'
            ? DB::table('clients')->where('id', $parent->id)->update(['keep_forever' => false])
            : DB::table('transcripts')->where('id', $transcript->id)->update(['status' => 'completed']);
        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('kept')->and(warnedAt($old))->not->toBeNull();
    })->with(['project', 'transcript']);

    it('is forgotten at once for every folder below a project whose Keep forever changes', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $parent = Client::factory()->create(['user_id' => $this->user->id]);
        $child = Client::factory()->create(['user_id' => $this->user->id, 'parent_id' => $parent->id]);
        $outside = Client::factory()->create(['user_id' => $this->user->id]);
        $inside = oldRecording($this, 30, ['client_id' => $child->id]);
        $other = oldRecording($this, 30, ['client_id' => $outside->id]);
        runRetention($this, warned: false);

        $this->travel(1)->days();
        unscoped(fn () => Client::query()->findOrFail($parent->id)->update(['keep_forever' => true]));
        expect(warnedAt($inside))->toBeNull()->and(warnedAt($other))->not->toBeNull();
        // Off again the same day, before any run: warned again, never on the old warning.
        unscoped(fn () => Client::query()->findOrFail($parent->id)->update(['keep_forever' => false]));
        $this->travelTo(now()->addDays(2)->addHours(2));
        runRetention($this, warned: false);
        expect(inTrash($inside))->toBe('kept')->and(inTrash($other))->toBe('audio');
    });
});

describe('telling the person', function () {
    it('adds a second warning the same day to that day\'s item', function () {
        $this->travelTo(now()->startOfDay()->addHours(8));
        $this->user->forceFill(['retention_days' => 7])->save();
        $first = oldRecording($this, 5);
        // Due 3 days and 2 hours from now: the next run, 3 hours later, warns it.
        $second = $this->makeReadySession($this->device, Fixtures::audio(3000), ['status' => 'completed']);
        unscoped(fn () => CaptureSession::query()->whereKey($second->id)->update(['created_at' => now()->subDays(3)->subHours(22)]));

        runRetention($this, warned: false);
        retentionItems($this->user)->first()->markAsRead();
        $this->travel(3)->hours();
        runRetention($this, warned: false);

        $items = retentionItems($this->user);
        expect(warnedAt($first))->not->toBeNull()->and(warnedAt($second->refresh()))->not->toBeNull()
            ->and($items)->toHaveCount(1)->and($items->first()->read_at)->toBeNull()
            ->and($items->first()->data['title'])->toContain('2 recordings will lose their audio in 3 days');
    });

    it('rolls the warnings back when telling fails, and gives them at the next run', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $old = oldRecording($this, 30);
        $fail = true;
        DatabaseNotification::creating(function () use (&$fail): void {
            if ($fail) {
                throw new RuntimeException('The notifications table is not there');
            }
        });

        runRetention($this, warned: false);
        expect(warnedAt($old))->toBeNull()->and(retentionItems($this->user))->toHaveCount(0);

        $fail = false;
        $this->travel(1)->days();
        runRetention($this, warned: false);
        expect(warnedAt($old))->not->toBeNull()->and(retentionItems($this->user))->toHaveCount(1);
        $this->travelTo(now()->addDays(3)->addHour());
        runRetention($this, warned: false);
        expect(inTrash($old))->toBe('audio');
    });

    it('tells someone who chose Everything that what they sent loses only its audio', function () {
        $this->user->forceFill(['retention_days' => 7, 'retention_scope' => 'all'])->save();
        $mate = retentionMate($this);
        oldRecording($this, 30);
        $sent = oldRecording($this, 120);
        app(Teammates::class)->send($this->user, $sent, [$mate->email], null);

        runRetention($this, warned: false);

        $item = retentionItems($this->user)->first();
        expect($item->data['title'])->toBe('1 recording will be deleted in 3 days')
            ->and($item->data['body'])->toStartWith('1 recording you sent to a teammate will lose only its audio.');
        $urdu = fn (string $line): string => str_replace(["\u{2068}", "\u{2069}"], '', ActivityFeed::text($item->data['viewData']['lines'][$line], 'ur'));
        expect($urdu('title'))->toBe('1 ریکارڈنگ 3 دن میں حذف ہو جائے گی')
            ->and($urdu('body'))->toStartWith('ساتھی کو بھیجی گئی 1 ریکارڈنگ کی صرف آڈیو حذف ہو گی۔');
    });
});

describe('the same UPDATE checks the projects too', function () {
    it('keeps whole a recording in a folder of a project sent after the run read the sent items', function () {
        $this->user->forceFill(['retention_days' => 7, 'retention_scope' => 'all'])->save();
        $mate = retentionMate($this);
        $sentProject = Client::factory()->create(['user_id' => $this->user->id]);
        $folder = Client::factory()->create(['user_id' => $this->user->id, 'parent_id' => $sentProject->id]);
        $old = oldRecording($this, 30, ['client_id' => $folder->id]);
        $user = $this->user;
        $sending = false;
        DB::listen(function ($query) use (&$sending, $user, $mate, $sentProject, $old): void {
            if (! $sending && str_contains(plainSql($query->sql), 'from sent_items') && str_contains($query->sql, 'from_user_id')) {
                $sending = true;
                DB::table('sent_items')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $user->current_workspace_id, 'from_user_id' => $user->id,
                    'to_user_id' => $mate->id, 'kind' => 'project', 'client_id' => $sentProject->id, 'title' => 'Sent', 'session_ids' => json_encode([$old->id]),
                    'sent_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        runRetention($this);

        expect($sending)->toBeTrue()->and(inTrash($old))->toBe('kept');
    });

    it('keeps a recording when a project two levels above it was kept forever after the run read it', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $top = Client::factory()->create(['user_id' => $this->user->id]);
        $child = Client::factory()->create(['user_id' => $this->user->id, 'parent_id' => $top->id]);
        $grandchild = Client::factory()->create(['user_id' => $this->user->id, 'parent_id' => $child->id]);
        $old = oldRecording($this, 30, ['client_id' => $grandchild->id]);
        CaptureSession::retrieved(function (CaptureSession $s) use ($old, $top): void {
            if ($s->id === $old->id) {
                DB::table('clients')->where('id', $top->id)->update(['keep_forever' => true]);
            }
        });

        runRetention($this);

        expect(inTrash($old))->toBe('kept');
    });
});

describe('the warning email', function () {
    it('goes once a day with the Activity item, even with usage emails off, and the devices get the item', function () {
        Mail::fake();
        EmailPreferences::set($this->user, EmailPreferences::USAGE, false);
        $this->travelTo(now()->startOfDay()->addHours(8));
        $this->user->forceFill(['retention_days' => 7])->save();
        oldRecording($this, 5);
        $second = $this->makeReadySession($this->device, Fixtures::audio(3000), ['status' => 'completed']);
        unscoped(fn () => CaptureSession::query()->whereKey($second->id)->update(['created_at' => now()->subDays(3)->subHours(22)]));

        runRetention($this, warned: false);
        $this->travel(3)->hours();
        runRetention($this, warned: false);

        Mail::assertQueued(RetentionWarningMail::class, 1);
        Mail::assertQueued(RetentionWarningMail::class, fn (RetentionWarningMail $m): bool => $m->hasTo($this->user->email)
            && $m->audio === 1 && $m->deleted === 0 && $m->language === 'en');
        $mail = Mail::queued(RetentionWarningMail::class)->first();
        $html = str_replace(["\u{2068}", "\u{2069}"], '', $mail->render());
        expect($mail->envelope()->subject)->toBe('1 recording will lose its audio in 3 days')
            ->and($html)->toContain('the audio of 1 recording moves to Trash')->and($html)->toContain('Trash keeps them for 7 days')
            ->and($html)->toContain('Open recordings')->and($html)->toContain('Choose how long to keep recordings')
            // The button says what it does, not a setting's name after "Change".
            ->and($html)->not->toContain('Change Keep recordings for')
            ->and($html)->toContain(EditProfile::settingsUrl('storage'));
        // The push: the apps turn this Activity item into a notification.
        $kinds = collect($this->asToken($this->token)->getJson('/api/activity')->json('data'))->pluck('kind');
        expect($kinds)->toContain('retention_warning');
    });

    it('is not sent in the dry run', function () {
        Mail::fake();
        $this->user->forceFill(['retention_days' => 7])->save();
        oldRecording($this, 30);
        app(SettingsRepository::class)->set('retention.dry_run', true);

        Artisan::call('recordings:retention');

        Mail::assertNothingQueued();
        expect(retentionItems($this->user))->toHaveCount(0);
    });

    it('is in Urdu for someone who uses the apps in Urdu, with the day and Trash\'s time', function () {
        Mail::fake();
        // A fixed clock: the day in the email follows the time of the warning (see the next test).
        $this->travelTo(Carbon\Carbon::parse('2026-12-17 10:00', 'Asia/Karachi'));
        $this->user->forceFill(['retention_days' => 7, 'retention_scope' => 'all', 'timezone' => 'Asia/Karachi', 'console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
        $mate = retentionMate($this);
        oldRecording($this, 30);
        oldRecording($this, 30);
        $sent = oldRecording($this, 120);
        app(Teammates::class)->send($this->user, $sent, [$mate->email], null);

        runRetention($this, warned: false);

        $mail = Mail::queued(RetentionWarningMail::class)->first();
        $html = str_replace(["\u{2068}", "\u{2069}"], '', html_entity_decode($mail->render()));
        expect($mail->language)->toBe('ur')->and($mail->deleted)->toBe(2)->and($mail->audio)->toBe(1)
            ->and(str_replace(["\u{2068}", "\u{2069}"], '', $mail->envelope()->subject))->toBe('2 ریکارڈنگز 3 دن میں حذف ہو جائیں گی')
            ->and($html)->toContain('dir="rtl"')
            ->and($html)->toContain('ریکارڈنگز اپنی ٹرانسکرپٹس اور نوٹس سمیت ردی میں چلی جائیں گی۔')
            ->and($html)->toContain('ساتھی کو بھیجی گئی 1 ریکارڈنگ کی صرف آڈیو جائے گی')
            ->and($html)->toContain('ردی انہیں 7 دن رکھتی ہے')
            ->and($html)->toContain('ریکارڈنگز کھولیں')->and($html)->toContain('ریکارڈنگز کتنی دیر رکھنی ہیں، چنیں')
            ->and($html)->toContain('21 دسمبر')->and($html)->toContain('تقریباً رات 3:00 PKT')
            ->and($html)->not->toContain('Trash keeps them');
    });

    // The recordings move at the first daily run (03:00 Pakistan time) at least 3 days, less the run's hour of slack,
    // after the warning; for someone in Pakistan the email names that run's day, whatever the server's own clock says.
    it('names the day of the run that moves them, in Pakistan time, around midnight too', function (string $sentAt, string $day) {
        Mail::fake();
        $this->travelTo(Carbon\Carbon::parse($sentAt, 'Asia/Karachi'));
        $this->user->forceFill(['retention_days' => 7, 'retention_scope' => 'all', 'timezone' => 'Asia/Karachi'])->save();
        oldRecording($this, 30);

        runRetention($this, warned: false);

        $mail = Mail::queued(RetentionWarningMail::class)->first();
        expect($mail)->not->toBeNull()->and($mail->day)->toBe($day)
            ->and(RetentionPolicy::movesOn(now(), now()->subDay())->setTimezone('Asia/Karachi')->format('Y-m-d H:i'))
            ->toBe(Carbon\Carbon::parse($day.' 2026 03:00', 'Asia/Karachi')->format('Y-m-d H:i'));
    })->with([
        'at the daily run, 03:00' => ['2026-12-17 03:00', 'Sunday 20 December'],
        'an hour after the run' => ['2026-12-17 04:30', 'Monday 21 December'],
        'a minute before midnight' => ['2026-12-17 23:59', 'Monday 21 December'],
        'a minute after midnight' => ['2026-12-18 00:01', 'Monday 21 December'],
        'after midnight in Pakistan, still the day before on the server (UTC)' => ['2026-12-18 03:30', 'Monday 21 December'],
        'just after the next run' => ['2026-12-18 04:01', 'Tuesday 22 December'],
    ]);

    it('rolls the warnings back when the email cannot be queued', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $old = oldRecording($this, 30);
        Mail::shouldReceive('to')->andThrow(new RuntimeException('The queue is down'));

        runRetention($this, warned: false);

        expect(warnedAt($old))->toBeNull()->and(retentionItems($this->user))->toHaveCount(0);
    });
});

describe('r4: one warning per person a run, on the right day', function () {
    afterEach(function () {
        RetentionPolicy::$chunk = 500;
    });

    it('tells each person once a run about everything, whatever chunk it was read in', function () {
        Mail::fake();
        RetentionPolicy::$chunk = 2;
        $this->user->forceFill(['retention_days' => 7, 'retention_scope' => 'all'])->save();
        $mate = retentionMate($this);
        $sent = oldRecording($this, 120);
        app(Teammates::class)->send($this->user, $sent, [$mate->email], null);
        foreach (range(1, 4) as $i) {
            oldRecording($this, 30);
        }

        runRetention($this, warned: false);

        Mail::assertQueued(RetentionWarningMail::class, 1);
        $mail = Mail::queued(RetentionWarningMail::class)->first();
        $item = retentionItems($this->user)->first();
        expect($mail->deleted)->toBe(4)->and($mail->audio)->toBe(1)
            ->and($item->data['title'])->toBe('4 recordings will be deleted in 3 days')
            ->and($item->data['viewData']['deleted'])->toBe(4)->and($item->data['viewData']['audio'])->toBe(1);
    });

    it('names the day the recordings really move, when the warning was given by the 03:00 run', function () {
        Mail::fake();
        $this->travelTo(now('Asia/Karachi')->addDay()->setTime(3, 0)->setTimezone(config('app.timezone')));
        $this->user->forceFill(['retention_days' => 7, 'timezone' => 'Asia/Karachi'])->save();
        $old = oldRecording($this, 30);

        runRetention($this, warned: false);
        $named = Mail::queued(RetentionWarningMail::class)->first()->day;
        $movedOn = null;
        foreach (range(1, 6) as $day) {
            $this->travelTo(now('Asia/Karachi')->addDay()->setTime(3, 0)->setTimezone(config('app.timezone')));
            runRetention($this, warned: false);
            if (inTrash($old) === 'audio') {
                $movedOn = now('Asia/Karachi')->locale('en')->translatedFormat('l j F');
                break;
            }
        }

        expect($movedOn)->not->toBeNull()->and($named)->toBe($movedOn);
    });

    // The run is at 03:00 Pakistan time; the email gives its day and time in the person's own zone, on their clock, with
    // the zone named, as the other emails do (MailDates), and the site's zone (here UTC) for someone who has none.
    it('names the day and time in the person\'s zone, on their clock, in English and Urdu', function (?string $zone, string $clock, string $language, string $day, string $words) {
        Mail::fake();
        $this->travelTo(Carbon\Carbon::parse('2026-12-17 10:00', 'Asia/Karachi'));
        $this->user->forceFill(['retention_days' => 7, 'timezone' => $zone, 'console_preferences' => ['shell' => ['app_language' => $language, 'clock' => $clock]]])->save();
        oldRecording($this, 30);

        runRetention($this, warned: false);

        $mail = Mail::queued(RetentionWarningMail::class)->first();
        $html = str_replace(["\u{2068}", "\u{2069}"], '', html_entity_decode($mail->render()));
        expect($mail->day)->toBe($day)->and($html)->toContain($words)
            ->and($html)->not->toContain('Pakistan time')->and($html)->not->toContain('پاکستانی وقت');
    })->with([
        'in Pakistan' => ['Asia/Karachi', '12h', 'en', 'Monday 21 December', 'On Monday 21 December, around 3:00 AM PKT, the audio of 1 recording moves to Trash.'],
        'in New York, still the day before' => ['America/New_York', '12h', 'en', 'Sunday 20 December', 'On Sunday 20 December, around 5:00 PM EST, the audio of 1 recording moves to Trash.'],
        'in London, on a 24-hour clock' => ['Europe/London', '24h', 'en', 'Sunday 20 December', 'On Sunday 20 December, around 22:00 GMT,'],
        'no zone of their own: the site\'s' => [null, '12h', 'en', 'Sunday 20 December', 'On Sunday 20 December, around 10:00 PM UTC,'],
        'in Urdu, in New York' => ['America/New_York', '12h', 'ur', 'اتوار 20 دسمبر', 'اتوار 20 دسمبر کو تقریباً سہ پہر 5:00 EST، 1 ریکارڈنگ کی آڈیو ردی میں چلی جائے گی۔'],
    ]);

    it('brings the day\'s item back to the top when a later run adds to it', function () {
        $this->travelTo(now()->startOfDay()->addHours(8));
        $this->user->forceFill(['retention_days' => 7])->save();
        oldRecording($this, 5);
        $second = $this->makeReadySession($this->device, Fixtures::audio(3000), ['status' => 'completed']);
        unscoped(fn () => CaptureSession::query()->whereKey($second->id)->update(['created_at' => now()->subDays(3)->subHours(22)]));
        runRetention($this, warned: false);
        $this->travel(3)->hours();

        runRetention($this, warned: false);

        expect(retentionItems($this->user)->first()->created_at->equalTo(now()->startOfSecond()))->toBeTrue();
    });
});

describe('r4: a warning goes with the place it was given for', function () {
    it('is forgotten when the recording moves to another project', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $project = Client::factory()->create(['user_id' => $this->user->id]);
        $old = oldRecording($this, 30);
        runRetention($this, warned: false);
        expect(warnedAt($old))->not->toBeNull();

        unscoped(fn () => CaptureSession::query()->findOrFail($old->id)->update(['client_id' => $project->id]));

        expect(warnedAt($old))->toBeNull();
    });

    it('is forgotten for every folder below a project that moves under another', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $moving = Client::factory()->create(['user_id' => $this->user->id]);
        $below = Client::factory()->create(['user_id' => $this->user->id, 'parent_id' => $moving->id]);
        $target = Client::factory()->create(['user_id' => $this->user->id]);
        $other = Client::factory()->create(['user_id' => $this->user->id]);
        $inside = oldRecording($this, 30, ['client_id' => $below->id]);
        $outside = oldRecording($this, 30, ['client_id' => $other->id]);
        runRetention($this, warned: false);

        unscoped(fn () => Client::query()->findOrFail($moving->id)->update(['parent_id' => $target->id]));

        expect(warnedAt($inside))->toBeNull()->and(warnedAt($outside))->not->toBeNull();
    });

    it('is forgotten at once for what a longer period no longer moves within 3 days', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $soon = oldRecording($this, 5);
        runRetention($this, warned: false);
        expect(warnedAt($soon))->not->toBeNull();

        $this->putJson('/api/settings/retention', ['days' => 60])->assertOk();

        expect(warnedAt($soon))->toBeNull();
    });

    it('keeps the warnings of what a shorter period still moves', function () {
        $this->user->forceFill(['retention_days' => 7])->save();
        $soon = oldRecording($this, 5);
        runRetention($this, warned: false);
        $at = warnedAt($soon);

        $this->putJson('/api/settings/retention', ['days' => 6])->assertOk();

        expect(warnedAt($soon)?->equalTo($at))->toBeTrue();
    });
});
