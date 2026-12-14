<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SessionStatus;
use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\Plan;
use App\Models\Recording;
use App\Models\Scopes\WorkspaceScope;
use App\Models\Screen;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Entitlements\Entitlements;
use App\Services\Retention\RetentionChoice;
use App\Services\Storage\RecordingFiles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Retention controls (plan B17). Recordings older than their retention (the client's own, else the general setting,
 * and since v1.5 never longer than their workspace plan's days) go to the undo bin unless they are kept; the bin erases
 * audio and text when Trash's time is over.
 *
 * Since STO-A (docs/PLAN_STORAGE.md §1) the general setting is the plan's default (default_retention_days, the console's
 * retention until a plan has one), each person may choose their own days (users.retention_days, RetentionChoice), and
 * "What to delete" (users.retention_scope) moves only the audio to Trash unless the person chose everything. Never moved:
 * recordings kept forever, recordings in a project kept forever, and recordings still recording, uploading or being
 * transcribed. Runs daily at 03:00 PKT (routes/console.php); the run is a dry run (it only logs) until an admin turns
 * real deletion on.
 */
final class RetentionPolicy
{
    /** Retention choices offered in the console and on clients; any 1-365 is accepted as a custom value. */
    public const PRESETS = [7, 14, 30];

    /** Recordings still being made or processed: never moved by retention. */
    public const WAITING = [SessionStatus::Recording, SessionStatus::Uploading, SessionStatus::Processing];

    /** Days before the move that the person is told (one Activity item a day). */
    public const WARN_DAYS = 3;

    /** move: move to Trash; dry: only note what would move; warn: note what moves within WARN_DAYS. */
    private string $mode = 'move';

    /** @var array<string, array{user: int, scope: string}> session id => its owner and what would go (dry and warn runs) */
    private array $noted = [];

    /** @var array<int, true>|null owners who chose "Everything" */
    private ?array $everything = null;

    public function __construct(private readonly SettingsRepository $settings) {}

    public function daysFor(?Client $client): int
    {
        return $client?->retention_days !== null ? max(1, min(365, $client->retention_days)) : $this->settings->retentionDays();
    }

    /**
     * The general retention of a workspace: the setting, or its plan's days when those are fewer (since v1.5); since
     * v1.6 the plan that applies now, and its owner's override.
     */
    public function daysForWorkspace(int $workspaceId): int
    {
        $plan = app(Entitlements::class)->limit($workspaceId, null, 'retention_days');
        $plan = $plan === null ? null : (int) $plan;
        // Since STO-A the plan's default instead of the console's retention, when the plan has one (0 = never: then only
        // the plan's own days, or none).
        $general = $this->generalDays(app(Entitlements::class)->plan($workspaceId));
        if ($general === null) {
            return $plan ?? 0;
        }

        return $plan !== null ? min($plan, $general) : $general;
    }

    /**
     * The days that apply to a recording of a person who never chose (STO-A): the plan's default, else the console's
     * retention (as before STO-A); null when the plan's default is Never delete.
     */
    public function generalDays(?Plan $plan): ?int
    {
        $default = $plan?->default_retention_days;
        if ($default === null) {
            return $this->settings->retentionDays();
        }

        return $default === 0 ? null : max(1, min(RetentionChoice::MAX_DAYS, $default));
    }

    /** Whether the daily run only logs what it would move (an admin setting, on until the owner approves real deletion). */
    public function dryRun(): bool
    {
        return $this->settings->retentionDryRun();
    }

    /**
     * Moves recordings past their retention to the bin (only their audio for owners who did not choose "Everything");
     * kept recordings and those still recording, uploading or being transcribed stay. Returns how many were moved, or
     * with [$dryRun] how many would be (logged with their ids, never their content). Safe to stop and run again: what
     * was moved is left out of the next run, which carries on with the rest.
     */
    public function applyRetention(bool $dryRun = false): int
    {
        $this->mode = $dryRun ? 'dry' : 'move';
        $this->noted = [];
        $this->everything = null;
        $moved = $this->eachExpired();
        if ($dryRun) {
            $noted = $this->takeNoted();
            $moved = count($noted);
            $scopes = array_count_values(array_column($noted, 'scope'));
            Log::info('Retention dry run: nothing was moved', [
                'recordings' => $moved, 'audio_only' => $scopes['audio'] ?? 0, 'everything' => $scopes['all'] ?? 0,
                'people' => count(array_unique(array_column($noted, 'user'))), 'ids' => array_slice(array_keys($noted), 0, 1000),
            ]);
        }
        $this->mode = 'move';

        return $moved;
    }

    /**
     * What moves within the next WARN_DAYS days, per owner: session ids that are not past their date yet.
     *
     * @return array<int, list<string>> user id => session ids
     */
    public function expiringSoon(): array
    {
        $this->mode = 'warn';
        $this->noted = [];
        $this->everything = null;
        $this->eachExpired();
        $soon = [];
        foreach ($this->takeNoted() as $id => $row) {
            $soon[$row['user']][] = (string) $id;
        }
        $this->mode = 'move';

        return $soon;
    }

    /** @return array<string, array{user: int, scope: string}> what the last dry or warning pass noted (then forgotten) */
    private function takeNoted(): array
    {
        $noted = $this->noted;
        $this->noted = [];

        return $noted;
    }

    /**
     * Every pass of the rules: a project's own days; the plan's default (else the console's retention) for people who
     * never chose; each plan's days (or its owner's override) for those people's recordings made since it was set; and
     * each person's own choice, never longer than their plan allows (RetentionChoice). Whichever comes first moves it.
     */
    private function eachExpired(): int
    {
        $moved = 0;
        $chose = User::query()->whereNotNull('retention_days')->select('id');
        $custom = Client::query()->withoutGlobalScopes()->whereNotNull('retention_days')->get(['id', 'retention_days']);
        foreach ($custom as $client) {
            $moved += $this->binExpired(CaptureSession::query()->where('client_id', $client->id), $this->daysFor($client));
        }
        $general = fn () => CaptureSession::query()->whereNotIn('user_id', $chose)
            ->where(fn (Builder $q) => $q->whereNull('client_id')->orWhereNotIn('client_id', $custom->modelKeys()));
        // The general days: per plan since STO-A (its default), the console's retention for workspaces on no plan.
        $plans = Plan::query()->get(['id', 'default_retention_days']);
        foreach ($plans as $plan) {
            $days = $this->generalDays($plan);
            if ($days !== null) {
                $moved += $this->binExpired($general()->whereIn('workspace_id', Workspace::query()->where('plan_id', $plan->id)->select('id')), $days);
            }
        }
        $moved += $this->binExpired(
            $general()->whereIn('workspace_id', Workspace::query()->where(fn (Builder $q) => $q->whereNull('plan_id')->orWhereNotIn('plan_id', $plans->modelKeys()))->select('id')),
            $this->settings->retentionDays(),
        );
        // Since v1.5 each plan's days too: whichever comes first moves a recording, a client's longer days included. Since
        // v1.6 only recordings made since the plan's retention was set (`retention_from`; none = every one, as before),
        // and a workspace whose owner has their own retention (the super admin's override) keeps that instead. Since
        // STO-A only for people who never chose: a choice is held to the plan's longest below.
        $own = $this->ownRetention();
        foreach (Plan::query()->whereNotNull('retention_days')->get(['id', 'retention_days', 'retention_from']) as $plan) {
            $query = CaptureSession::query()->whereNotIn('user_id', $chose)->whereIn('workspace_id', Workspace::query()->where('plan_id', $plan->id)->whereNotIn('id', array_keys($own))->select('id'));
            $moved += $this->binExpired($plan->retention_from !== null ? $query->where('created_at', '>=', $plan->retention_from) : $query, max(1, (int) $plan->retention_days));
        }
        foreach ($own as $workspaceId => $days) {
            if ($days !== null) {
                $from = Workspace::query()->with('plan')->find($workspaceId)?->plan?->retention_from;
                $query = CaptureSession::query()->whereNotIn('user_id', $chose)->where('workspace_id', $workspaceId);
                $moved += $this->binExpired($from !== null ? $query->where('created_at', '>=', $from) : $query, max(1, $days));
            }
        }
        // STO-A: each person's own choice, in each workspace they have recordings in.
        $choice = app(RetentionChoice::class);
        foreach (User::query()->whereNotNull('retention_days')->get(['id', 'retention_days']) as $user) {
            $workspaces = CaptureSession::query()->where('user_id', $user->id)->distinct()->pluck('workspace_id');
            foreach ($workspaces as $workspaceId) {
                $days = $choice->effectiveDays($user, (int) $workspaceId);
                if ($days !== null) {
                    $moved += $this->binExpired(CaptureSession::query()->where('user_id', $user->id)->where('workspace_id', $workspaceId), $days);
                }
            }
        }

        return $moved;
    }

    /**
     * When the hourly clean-up (applyRetention) moves [$session] to Trash, worked out the same way: the project's own
     * days, else the general setting; and the workspace's plan days (or its owner's own) when they come first, for
     * recordings made since the plan's retention was set. Null when it is kept forever or still recording (contract
     * 2.0.0-i `expires_at`).
     */
    public function expiresAt(CaptureSession $session): ?Carbon
    {
        if ($session->keep_forever || in_array($session->status, self::WAITING, true) || $this->projectKeptForever($session)) {
            return null;
        }
        if ($session->audio_deleted_at !== null && $this->scopeOf((int) $session->user_id) === 'audio') {
            return null;
        }
        $project = $this->projectDays($session);
        $own = $this->ownChoice($session);
        if ($own !== false) {
            // STO-A: the owner's own choice (null = never), held to their plan's longest; a project's own days still count.
            $at = $own === null ? null : $session->created_at->copy()->addDays($own);
            if ($project !== null) {
                $byProject = $session->created_at->copy()->addDays($project);
                $at = $at === null ? $byProject : $at->min($byProject);
            }

            return $at;
        }
        $general = $project ?? $this->workspaceRetention((int) $session->workspace_id)[2];
        $at = $general === null ? null : $session->created_at->copy()->addDays($general);
        [$days, $from] = $this->workspaceRetention((int) $session->workspace_id);
        if ($days !== null && ($from === null || $session->created_at->gte($from))) {
            $byPlan = $session->created_at->copy()->addDays(max(1, $days));
            $at = $at === null ? $byPlan : $at->min($byPlan);
        }

        return $at;
    }

    /** What retention takes from [$session] when its date comes: "audio" or "all" (its owner's What to delete). */
    public function expiresScope(CaptureSession $session): string
    {
        return $this->scopeOf((int) $session->user_id);
    }

    /**
     * The owner's own days for [$session] (null = never), or false when they never chose. Read once a request per owner
     * and workspace.
     */
    private function ownChoice(CaptureSession $session): int|false|null
    {
        $key = 'el.retention-choice.'.$session->user_id.'.'.$session->workspace_id;
        if (request()->attributes->has($key)) {
            /** @var int|false|null $cached */
            $cached = request()->attributes->get($key);

            return $cached;
        }
        $owner = $this->owner((int) $session->user_id);
        $days = $owner->retention_days !== null ? app(RetentionChoice::class)->effectiveDays($owner, (int) $session->workspace_id) : false;
        request()->attributes->set($key, $days);

        return $days;
    }

    /** "audio" unless the person chose "Everything" (users.retention_scope). */
    private function scopeOf(int $userId): string
    {
        return $this->owner($userId)->retention_scope === 'all' ? 'all' : 'audio';
    }

    /** The owner's retention choice and scope, read once a request per person. */
    private function owner(int $userId): User
    {
        $key = 'el.retention-owner.'.$userId;
        $owner = request()->attributes->get($key);
        if (! $owner instanceof User) {
            // The person asking is already loaded (a device's person on the API): their own recordings cost no query.
            $me = request()->user();
            if ($me instanceof Device) {
                $me = $me->relationLoaded('user') ? $me->user : null;
            }
            $owner = $me instanceof User && (int) $me->id === $userId
                ? $me
                : (User::query()->find($userId, ['id', 'retention_days', 'retention_scope']) ?? new User);
            request()->attributes->set($key, $owner);
        }

        return $owner;
    }

    /** Whether [$session]'s project has "Keep this project's recordings forever" on; read once a request per workspace. */
    private function projectKeptForever(CaptureSession $session): bool
    {
        if ($session->client_id === null) {
            return false;
        }
        $client = $session->relationLoaded('client') ? $session->client : null;
        if ($client instanceof Client) {
            return $client->keep_forever === true;
        }
        $key = 'el.project-forever.'.$session->workspace_id;
        $ids = request()->attributes->get($key);
        if (! is_array($ids)) {
            $ids = array_flip(Client::acrossPeople()->where('workspace_id', $session->workspace_id)->where('keep_forever', true)->pluck('id')->all());
            request()->attributes->set($key, $ids);
        }

        return isset($ids[$session->client_id]);
    }

    /**
     * The days of [$session]'s project when it has its own (1 to 365), as applyRetention reads them. The loaded project
     * when there is one; otherwise, as on a recording a teammate sent (Teammates::readOnly hides the sender's project),
     * the workspace's projects with their own days, read once a request whoever is asking.
     */
    private function projectDays(CaptureSession $session): ?int
    {
        if ($session->client_id === null) {
            return null;
        }
        $client = $session->relationLoaded('client') ? $session->client : null;
        if ($client instanceof Client) {
            return $client->retention_days !== null ? $this->daysFor($client) : null;
        }
        $key = 'el.project-days.'.$session->workspace_id;
        $days = request()->attributes->get($key);
        if (! is_array($days)) {
            $days = Client::acrossPeople()->where('workspace_id', $session->workspace_id)->whereNotNull('retention_days')
                ->pluck('retention_days', 'id')->map(fn ($d): int => max(1, min(365, (int) $d)))->all();
            request()->attributes->set($key, $days);
        }

        return $days[$session->client_id] ?? null;
    }

    /**
     * The plan's retention of a workspace as applyRetention reads it (its owner's own days instead, when they have
     * them: ownRetention(), the last owner by id winning), and since when it counts. One query, read once a request,
     * so a library page costs the same whatever its size and however many people have their own limits.
     *
     * Since STO-A also the general days of its plan (generalDays(): its default, else the console's; null = never).
     *
     * @return array{0: int|null, 1: Carbon|null, 2: int|null}
     */
    private function workspaceRetention(int $workspaceId): array
    {
        $key = 'el.retention.'.$workspaceId;
        $cached = request()->attributes->get($key);
        if (is_array($cached)) {
            /** @var array{0: int|null, 1: Carbon|null, 2: int|null} $cached */
            return $cached;
        }
        $rows = DB::table('workspaces')
            ->leftJoin('plans', 'plans.id', '=', 'workspaces.plan_id')
            ->leftJoin('workspace_user', fn ($join) => $join->on('workspace_user.workspace_id', '=', 'workspaces.id')->where('workspace_user.role', 'owner'))
            ->leftJoin('users', fn ($join) => $join->on('users.id', '=', 'workspace_user.user_id')->whereNotNull('users.entitlement_overrides'))
            ->where('workspaces.id', $workspaceId)->orderBy('users.id')
            ->get(['plans.retention_days', 'plans.retention_from', 'plans.default_retention_days', 'users.entitlement_overrides as overrides']);
        $first = $rows->first();
        $days = $first?->retention_days !== null ? (int) $first->retention_days : null;
        $from = $first?->retention_from !== null ? Carbon::parse((string) $first->retention_from) : null;
        foreach ($rows as $row) {
            $limits = is_string($row->overrides) ? (json_decode($row->overrides, true)['limits'] ?? null) : null;
            if (is_array($limits) && array_key_exists('retention_days', $limits)) {
                $days = is_numeric($limits['retention_days']) ? (int) $limits['retention_days'] : null;
            }
        }
        $plan = new Plan;
        $plan->default_retention_days = $first?->default_retention_days !== null ? (int) $first->default_retention_days : null;
        $result = [$days, $from, $this->generalDays($plan)];
        request()->attributes->set($key, $result);

        return $result;
    }

    /** @return array<int, int|null> workspace id => its owner's own retention days (null = none) */
    private function ownRetention(): array
    {
        $own = [];
        User::query()->whereNotNull('entitlement_overrides')->get(['id', 'entitlement_overrides'])->each(function (User $user) use (&$own): void {
            $limits = $user->entitlement_overrides['limits'] ?? null;
            if (! is_array($limits) || ! array_key_exists('retention_days', $limits)) {
                return;
            }
            $days = is_numeric($limits['retention_days']) ? (int) $limits['retention_days'] : null;
            foreach (DB::table('workspace_user')->where('user_id', $user->id)->where('role', 'owner')->pluck('workspace_id') as $workspaceId) {
                $own[(int) $workspaceId] = $days;
            }
        });

        return $own;
    }

    /**
     * Moves what [$query] holds past [$days] to Trash, 100 at a time: the whole recording for owners who chose
     * "Everything", otherwise its audio only (STO-A). A dry or warning run only notes them.
     *
     * @param  Builder<CaptureSession>  $query
     */
    private function binExpired(Builder $query, int $days): int
    {
        $everything = $this->everything();
        $cutoff = now()->subDays($days);
        $query->where('keep_forever', false)
            ->whereNotIn('status', array_map(fn (SessionStatus $s): string => $s->value, self::WAITING))
            ->where(fn (Builder $q) => $q->whereNull('client_id')->orWhereNotIn('client_id', Client::query()->withoutGlobalScopes()->where('keep_forever', true)->select('id')))
            // Audio only: a recording whose audio already went (or that has none) has nothing more to move.
            ->where(fn (Builder $q) => $q->whereIn('user_id', array_keys($everything))
                ->orWhere(fn (Builder $q) => $q->whereNull('audio_deleted_at')->whereHas('recordings', fn (Builder $r) => $r->whereNotNull('stored_path'))));
        if ($this->mode === 'warn') {
            $query->where('created_at', '>=', $cutoff)->where('created_at', '<', $cutoff->copy()->addDays(self::WARN_DAYS));
        } else {
            $query->where('created_at', '<', $cutoff);
        }
        $moved = 0;
        $query->chunkById(100, function (Collection $sessions) use (&$moved, $everything): void {
            foreach ($sessions as $session) {
                /** @var CaptureSession $session */
                $scope = isset($everything[(int) $session->user_id]) ? 'all' : 'audio';
                if ($this->mode !== 'move') {
                    $this->noted[(string) $session->id] ??= ['user' => (int) $session->user_id, 'scope' => $scope];

                    continue;
                }
                if ($scope === 'all') {
                    $session->delete();
                } else {
                    $session->forceFill(['audio_deleted_at' => now()])->save();
                }
                $moved++;
            }
        });

        return $moved;
    }

    /** @return array<int, true> owners who chose "Everything" */
    private function everything(): array
    {
        return $this->everything ??= array_fill_keys(User::query()->where('retention_scope', 'all')->pluck('id')->map(fn ($id): int => (int) $id)->all(), true);
    }

    /** Erases the audio and text of recordings deleted more than 48 hours ago. Returns how many. */
    public function emptyBin(): int
    {
        $erased = 0;
        CaptureSession::onlyTrashed()->whereNull('media_erased_at')->where('deleted_at', '<=', now()->subHours(CaptureSession::binHours()))
            ->chunkById(100, function (Collection $sessions) use (&$erased): void {
                foreach ($sessions as $session) {
                    $session->purgeMedia();
                    $erased++;
                }
            });
        // STO-A: audio that retention moved to Trash goes for good; the recording, its transcript and screens stay.
        CaptureSession::query()->whereNotNull('audio_deleted_at')->whereNull('audio_erased_at')->where('audio_deleted_at', '<=', now()->subHours(CaptureSession::binHours()))
            ->chunkById(100, function (Collection $sessions) use (&$erased): void {
                foreach ($sessions as $session) {
                    /** @var CaptureSession $session */
                    $this->eraseAudio($session);
                    $erased++;
                }
            });

        return $erased;
    }

    /**
     * The workspace's undo bin, most recently deleted first.
     *
     * @return Collection<int, CaptureSession>
     */
    public function bin(int $workspaceId): Collection
    {
        return CaptureSession::onlyTrashed()->where('workspace_id', $workspaceId)->ofPerson()->whereNull('media_erased_at')
            ->where('deleted_at', '>', now()->subHours(CaptureSession::binHours()))->with('client')->orderByDesc('deleted_at')->get();
    }

    /**
     * Recordings whose audio only retention moved to Trash (STO-A), still restorable, most recent first.
     *
     * @return Collection<int, CaptureSession>
     */
    public function audioBin(int $workspaceId): Collection
    {
        return CaptureSession::query()->where('workspace_id', $workspaceId)->ofPerson()->whereNull('audio_erased_at')
            ->where('audio_deleted_at', '>', now()->subHours(CaptureSession::binHours()))->with('client')->orderByDesc('audio_deleted_at')->get();
    }

    /**
     * Takes a recording out of the bin, or (STO-A) brings back the audio retention moved there; `410 restore_expired`
     * once Trash's time is over.
     */
    public function restore(CaptureSession $session): CaptureSession
    {
        if (! $session->trashed() && $session->audio_deleted_at !== null) {
            if ($session->audio_erased_at !== null || $session->audio_deleted_at->lte(now()->subHours(CaptureSession::binHours()))) {
                throw new ApiError(410, 'restore_expired', 'This recording can no longer be restored.');
            }
            $session->forceFill(['audio_deleted_at' => null])->save();

            return $session->refresh();
        }
        if (! $session->restorable()) {
            throw new ApiError(410, 'restore_expired', 'This recording can no longer be restored.');
        }
        $session->restore();

        return $session->refresh();
    }

    /** Erases a binned recording (or, since STO-A, audio retention binned) now instead of when Trash's time is over. */
    public function deleteNow(CaptureSession $session): void
    {
        if ($session->trashed() && $session->media_erased_at === null) {
            $session->purgeMedia();
        } elseif (! $session->trashed() && $session->audio_deleted_at !== null && $session->audio_erased_at === null) {
            $this->eraseAudio($session);
        }
    }

    /** STO-A: the audio files of [$session] go for good; the recording, its transcript and screen moments stay. */
    private function eraseAudio(CaptureSession $session): void
    {
        $session->recordings()->whereNotNull('stored_path')->get()->each(function (Recording $recording): void {
            $recording->deleteFiles();
            $recording->forceFill(['stored_path' => null])->saveQuietly();
        });
        $session->forceFill(['audio_erased_at' => now()])->saveQuietly();
    }

    /**
     * The storage meter: what the person's recordings in the workspace take, with their screen moments' pictures and
     * thumbnails since v1.5 (every person's on a server-wide read), and how full the server disk is.
     *
     * @return array{recordings_bytes: int, recordings_count: int, disk_free_bytes: int|null, disk_total_bytes: int|null}
     */
    public function storage(?int $workspaceId = null): array
    {
        $query = Recording::query()->whereNotNull('stored_path');
        $screens = Screen::query()->withoutGlobalScope(WorkspaceScope::class);
        if ($workspaceId !== null) {
            $query->whereHas('captureSession', fn (Builder $q) => $q->withTrashed()->where('workspace_id', $workspaceId)->ofPerson());
            $screens->whereIn('capture_session_id', CaptureSession::withTrashed()->where('workspace_id', $workspaceId)->ofPerson()->select('id'));
        }
        $space = app(RecordingFiles::class)->diskSpace();

        return [
            'recordings_bytes' => (int) $query->sum('stored_size_bytes') + (int) $screens->sum(DB::raw('COALESCE(stored_bytes, bytes)')),
            'recordings_count' => $query->count(),
            'disk_free_bytes' => $space['free'],
            'disk_total_bytes' => $space['total'],
        ];
    }
}
