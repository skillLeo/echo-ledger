<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SessionStatus;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Mail\RetentionWarningMail;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\Plan;
use App\Models\Recording;
use App\Models\Scopes\WorkspaceScope;
use App\Models\Screen;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Deletions\DeletionList;
use App\Services\Entitlements\Entitlements;
use App\Services\Projects\ProjectTree;
use App\Services\Retention\RetentionChoice;
use App\Services\Sharing\Teammates;
use App\Services\Storage\AudioBin;
use App\Services\Storage\RecordingFiles;
use App\Services\Storage\SharedFiles;
use App\Services\Storage\StorageMeter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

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

    /** Days before the move that the person is told: once, on the day an item has 3 days left. */
    public const WARN_DAYS = 3;

    /** A transcript still being made (or made again): its recording is not moved until it is done. */
    public const TRANSCRIBING = [TranscriptStatus::Pending, TranscriptStatus::Submitted, TranscriptStatus::Processing, TranscriptStatus::AwaitingDevice];

    /** Under "Audio only" these keep their audio: they have no transcript, so moving the audio would lose everything. */
    public const AUDIO_KEPT = [SessionStatus::AudioOnly, SessionStatus::Failed];

    /** Days after coming back from Trash that retention leaves a recording alone. */
    public const RESTORED_DAYS = 7;

    /**
     * Days a warning counts for. A recording warned but not moved within them (it was kept, restored, still being
     * transcribed meanwhile) is warned again before it moves.
     */
    public const WARNING_LASTS_DAYS = 7;

    /** Recordings the run reads at a time (tests make it small to cross chunks). */
    public static int $chunk = 500;

    /** How many of a run's recording ids its activity log record lists (the rest are counted). */
    public static int $auditIds = 200;

    /** @var array<int, true>|null owners who chose "Everything" */
    private ?array $everything = null;

    /** @var array<string, true>|null projects kept forever and every folder below them */
    private ?array $keptProjects = null;

    /** @var array<string, mixed>|null what a run reads once (null outside a run: then once a request) */
    private ?array $cache = null;

    /** @var array<int, int> who the last real run warned: owner => how many recordings */
    private array $warned = [];

    public function __construct(private readonly SettingsRepository $settings) {}

    public function daysFor(?Client $client): int
    {
        return $client?->retention_days !== null ? max(1, min(365, $client->retention_days)) : $this->settings->retentionDays();
    }

    /**
     * The general retention of a workspace: the setting, or its plan's days when those are fewer (since v1.5); since
     * v1.6 the plan that applies now, and its owner's override.
     */
    public function daysForWorkspace(int $workspaceId, ?Plan $instead = null): int
    {
        $entitlements = app(Entitlements::class);
        // Since 2.0.0-ap [$instead]: the days on that plan (a plan change's preview); the owner's own limit still counts.
        $plan = $instead !== null ? $entitlements->limitOn($instead, Entitlements::ownerOf($workspaceId), 'retention_days') : $entitlements->limit($workspaceId, null, 'retention_days');
        $plan = $plan === null ? null : (int) $plan;
        // Since STO-A the plan's default instead of the console's retention, when the plan has one (0 = never: then only
        // the plan's own days, or none).
        $general = $this->generalDays($instead ?? $entitlements->plan($workspaceId));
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
     * The daily run. Every recording gets its date the way its row shows it (expiresAt). Nothing moves to Trash unless
     * its owner was warned at least WARN_DAYS before (a warning counts for WARNING_LASTS_DAYS), except what the person
     * moved themselves by confirming a shorter period: so a shorter limit they did not choose (a downgrade, a plan
     * that ended, an admin lowering a plan or an override), a missed run, the end of a restore's wait, a recording
     * that got its transcript or lost its Keep forever, and the day real deletion is turned on all warn first and
     * move WARN_DAYS later. A warning is used once: a recording no longer due within WARN_DAYS, or that retention now
     * leaves alone, loses it (forgetWarning, forgetWarningsOfKept). The person is told in the same step as their
     * warnings are stamped (warn). Each move checks the exceptions again in the same UPDATE.
     *
     * Returns how many recordings were moved, or with [$dryRun] how many are past their date (logged with their ids,
     * never their content; nobody is warned and no warning is used up). Safe to stop and run again.
     */
    public function applyRetention(?bool $dryRun = null): int
    {
        $dryRun ??= $this->dryRun();
        $this->cache = [];
        $this->everything = null;
        $this->keptProjects = null;
        $this->warned = [];
        $done = [];
        $this->forgetWarningsOfKept();
        $candidates = $this->leaveOut(CaptureSession::query()->withoutGlobalScopes()->whereNull('capture_sessions.deleted_at'), array_keys($this->everything()), [], false)
            ->withExists(['recordings as has_audio' => fn ($r) => $r->whereNotNull('stored_path')]);
        // Who to warn, collected over the whole run: each person is told once, about all of it (warn()).
        /** @var array<int, array{all: list<string>, audio: list<string>, latest: Carbon}> $toWarn */
        $toWarn = [];
        $candidates->chunkById(self::$chunk, function (Collection $sessions) use (&$done, &$toWarn, $dryRun): void {
            foreach ($sessions as $session) {
                /** @var CaptureSession $session */
                $scope = $this->expiresScope($session);
                $nothingToTake = $scope === 'audio' && ($session->audio_deleted_at !== null || in_array($session->status, self::AUDIO_KEPT, true) || ! $session->getAttribute('has_audio'));
                $due = $nothingToTake ? null : $this->dueWithWaits($session);
                if ($due === null || $due->gt(now()->addDays(self::WARN_DAYS))) {
                    // Not going within WARN_DAYS: a warning it had (a period lengthened since, a confirm the run does not
                    // find due) is used up, so a later shorter limit warns again instead of moving at once.
                    $this->forgetWarning($session);

                    continue;
                }
                $row = ['user' => (int) $session->user_id, 'scope' => $scope];
                if ($dryRun) {
                    if ($due->lte(now())) {
                        $done[(string) $session->id] = $row;
                    }

                    continue;
                }
                if ($due->lte(now()) && self::warnedLongEnough($session->retention_warned_at)) {
                    if ($this->moveGuarded($session, $scope)) {
                        $done[(string) $session->id] = $row;
                    }
                } elseif (! self::warningCounts($session->retention_warned_at)) {
                    $toWarn[(int) $session->user_id] ??= ['all' => [], 'audio' => [], 'latest' => $due];
                    $toWarn[(int) $session->user_id][$scope][] = (string) $session->id;
                    $toWarn[(int) $session->user_id]['latest'] = $toWarn[(int) $session->user_id]['latest']->max($due);
                }
            }
        }, 'capture_sessions.id', 'id');
        foreach ($toWarn as $userId => $warning) {
            $this->warn($userId, ['all' => $warning['all'], 'audio' => $warning['audio']], $warning['latest']);
        }
        $this->cache = null;
        $scopes = array_count_values(array_column($done, 'scope'));
        $people = array_unique(array_column($done, 'user'));
        Log::info($dryRun ? 'Retention dry run: nothing was moved' : 'Retention moved recordings to Trash', [
            'recordings' => count($done), 'audio_only' => $scopes['audio'] ?? 0, 'everything' => $scopes['all'] ?? 0,
            'people' => count($people), 'ids' => array_slice(array_keys($done), 0, 1000),
        ]);
        // Production logs only warnings: the record staff read in the activity log, every run, dry or real.
        $summary = $dryRun
            ? sprintf('Retention dry run: %d recordings of %d people would move to Trash; nothing was moved', count($done), count($people))
            : sprintf('Retention moved %d recordings of %d people to Trash', count($done), count($people));
        app(AuditLog::class)->record('retention_run', null, null, $summary, [
            'dry_run' => $dryRun, 'recordings' => count($done), 'audio_only' => $scopes['audio'] ?? 0, 'everything' => $scopes['all'] ?? 0,
            'people' => count($people), 'ids' => array_slice(array_keys($done), 0, self::$auditIds),
            'ids_left_out' => max(0, count($done) - self::$auditIds),
        ]);
        if (! $dryRun) {
            // Each person's storage counted once, at the end.
            foreach ($people as $userId) {
                app(StorageMeter::class)->refresh((int) $userId);
            }
        }

        return count($done);
    }

    /**
     * Warns [$userId] about [$ids] (by what they lose): stamps each one not warned yet (retention_warned_at), adds them
     * to the day's Activity item (which the apps show as a notification) and, with the day's first, queues the email
     * (RetentionWarningMail; a data-safety notice, sent whatever the email settings), in one transaction. When telling
     * fails the stamps roll back, so nothing counts as warned that its owner was not told about; the next run tries
     * again. The dry run never gets here.
     *
     * [$latest]: the latest rules' date among them, for the day the email names (movesOn()).
     *
     * @param  array{all: list<string>, audio: list<string>}  $ids
     */
    private function warn(int $userId, array $ids, Carbon $latest): void
    {
        $user = User::query()->find($userId);
        if (! $user instanceof User) {
            return;
        }
        try {
            $stamped = DB::transaction(function () use ($user, $ids, $latest): int {
                $counts = [];
                foreach ($ids as $scope => $sessionIds) {
                    $counts[$scope] = 0;
                    foreach (array_chunk($sessionIds, 500) as $chunk) {
                        $counts[$scope] += CaptureSession::query()->withoutGlobalScopes()->whereKey($chunk)
                            ->where(fn (Builder $q) => $q->whereNull('retention_warned_at')->orWhere('retention_warned_at', '<=', now()->subDays(self::WARNING_LASTS_DAYS)))
                            ->update(['retention_warned_at' => now()]);
                    }
                }
                // The Activity item is also the push: each device turns it into a notification. The email goes with the
                // day's first, queued here, so a queue that refuses it rolls the stamps back too.
                if (app(ActivityFeed::class)->retentionWarning($user, $counts['all'], $counts['audio']) && $user->email !== '') {
                    Mail::to($user->email)->queue(RetentionWarningMail::make($user, $counts['all'], $counts['audio'], self::movesOn(now(), $latest)));
                }

                return array_sum($counts);
            });
        } catch (Throwable $e) {
            // Its class only: a query's message carries its bindings.
            report(new RuntimeException('A retention warning was not given and waits for the next run: '.$e::class));

            return;
        }
        if ($stamped > 0) {
            $this->warned[$userId] = ($this->warned[$userId] ?? 0) + $stamped;
        }
    }

    /** Clears [$session]'s warning, unless another one was given since it was read. */
    private function forgetWarning(CaptureSession $session): void
    {
        if ($session->retention_warned_at !== null) {
            CaptureSession::query()->withoutGlobalScopes()->whereKey($session->id)->where('retention_warned_at', $session->retention_warned_at)->update(['retention_warned_at' => null]);
        }
    }

    /**
     * Clears the warnings of recordings retention leaves alone now (kept forever, in a project kept forever or below
     * one, still recording or being transcribed): when they qualify again they are warned again first.
     */
    private function forgetWarningsOfKept(): void
    {
        CaptureSession::query()->withoutGlobalScopes()->whereNotNull('retention_warned_at')
            ->where(fn (Builder $q) => $q->where('keep_forever', true)
                ->orWhereIn('status', array_map(fn (SessionStatus $s): string => $s->value, self::WAITING))
                ->orWhereExists(fn ($q) => self::keptProject($q))
                ->orWhereExists(fn ($q) => self::transcribingNow($q)))
            ->update(['retention_warned_at' => null]);
    }

    /**
     * Clears the warnings of [$userId]'s recordings except [$keep] (a longer period chosen: what it no longer moves
     * within WARN_DAYS waits for a new warning).
     *
     * @param  list<string>  $keep
     */
    public function forgetWarningsOfPerson(int $userId, array $keep): void
    {
        $warned = CaptureSession::query()->withoutGlobalScopes()->where('user_id', $userId)->whereNotNull('retention_warned_at')
            ->pluck('id')->map(fn ($id): string => (string) $id)->all();
        $this->forgetWarnings(array_values(array_diff($warned, $keep)));
    }

    /**
     * Clears the warnings of [$sessionIds] (a longer period chosen): what they need moves only after a new warning.
     *
     * @param  list<string>  $sessionIds
     */
    public function forgetWarnings(array $sessionIds): void
    {
        foreach (array_chunk($sessionIds, 500) as $chunk) {
            CaptureSession::query()->withoutGlobalScopes()->whereKey($chunk)->whereNotNull('retention_warned_at')->update(['retention_warned_at' => null]);
        }
    }

    /**
     * Who the last real run warned and about how many recordings: owner id => count. Each recording is warned once
     * (retention_warned_at), whichever run first finds it due within WARN_DAYS.
     *
     * @return array<int, int>
     */
    public function warnedLastRun(): array
    {
        return $this->warned;
    }

    /**
     * The person confirmed a shorter period after seeing what it moves (RetentionChoice::preview): the dialog was their
     * warning, so those recordings go at the next run instead of WARN_DAYS later.
     *
     * @param  list<string>  $sessionIds
     */
    public function confirmed(array $sessionIds): void
    {
        foreach (array_chunk($sessionIds, 500) as $chunk) {
            CaptureSession::query()->withoutGlobalScopes()->whereKey($chunk)->update(['retention_warned_at' => now()->subDays(self::WARN_DAYS)]);
        }
    }

    /** Whether a warning given at [$at] still counts (it was not over WARNING_LASTS_DAYS ago). */
    private static function warningCounts(?Carbon $at): bool
    {
        return $at !== null && $at->gt(now()->subDays(self::WARNING_LASTS_DAYS));
    }

    /** Whether a warning given at [$at] counts and was WARN_DAYS ago (an hour's slack: the run starts at slightly different times). */
    private static function warnedLongEnough(?Carbon $at): bool
    {
        return self::warningCounts($at) && $at->lte(now()->subDays(self::WARN_DAYS)->addHour());
    }

    /** @return array<string, true> projects kept forever and every folder below them, across people (read once a run) */
    private function keptProjects(): array
    {
        if ($this->keptProjects !== null) {
            return $this->keptProjects;
        }

        return $this->keptProjects = $this->keptBelow(Client::acrossPeople()->where('keep_forever', true)->get(['id', 'parent_id', 'workspace_id', 'user_id'])->all());
    }

    /**
     * @param  list<Client>  $kept
     * @return array<string, true> [$kept] and every folder below them
     */
    private function keptBelow(array $kept): array
    {
        $trees = app(ProjectTree::class)->treesOf($kept);
        $ids = [];
        foreach ($kept as $project) {
            $ids[(string) $project->id] = true;
            foreach (ProjectTree::below((string) $project->id, $trees[$project->workspace_id][$project->user_id] ?? []) as $below) {
                $ids[$below] = true;
            }
        }

        return $ids;
    }

    /**
     * What retention never moves, the same in the run, its preview and the dates the rows show: recordings kept forever
     * or in a project kept forever (or below one), still recording, uploading or processing, with a transcript still
     * being made, or (with [$restored]) back from Trash for less than RESTORED_DAYS; for "Audio only", audio already
     * gone (or none) and recordings that have no transcript (audio only, failed).
     *
     * @param  Builder<CaptureSession>  $query
     * @param  list<int>  $everything  people whose recordings may move whole
     * @param  list<string>  $shared  recordings of theirs sent to a teammate (those stay "Audio only")
     * @return Builder<CaptureSession>
     */
    public function leaveOut(Builder $query, array $everything = [], array $shared = [], bool $restored = true): Builder
    {
        return $query->where('capture_sessions.keep_forever', false)
            ->whereNotIn('capture_sessions.status', array_map(fn (SessionStatus $s): string => $s->value, self::WAITING))
            ->whereNotExists(fn ($q) => self::keptProject($q))
            ->whereNotExists(fn ($q) => self::transcribingNow($q))
            ->when($restored, fn (Builder $q) => $q->where(fn (Builder $q) => $q->whereNull('capture_sessions.restored_at')->orWhere('capture_sessions.restored_at', '<=', now()->subDays(self::RESTORED_DAYS))))
            ->where(fn (Builder $q) => $q
                ->when($everything !== [], fn (Builder $q) => $q->where(fn (Builder $all) => $all->whereIn('capture_sessions.user_id', $everything)
                    ->when($shared !== [], fn (Builder $all) => $all->whereNotIn('capture_sessions.id', $shared))))
                ->orWhere(fn (Builder $audio) => $audio->whereNull('capture_sessions.audio_deleted_at')
                    ->whereNotIn('capture_sessions.status', array_map(fn (SessionStatus $s): string => $s->value, self::AUDIO_KEPT))
                    ->whereExists(fn ($r) => $r->from('recordings')->whereColumn('recordings.capture_session_id', 'capture_sessions.id')->whereNotNull('recordings.stored_path'))));
    }

    /**
     * The recording's project, or a project above it, kept forever: read as it is now (in the run's own UPDATEs too),
     * up to Client::MAX_DEPTH levels.
     */
    private static function keptProject(QueryBuilder $q): QueryBuilder
    {
        return $q->from('clients', 'kept')->where('kept.keep_forever', true)->where(fn (QueryBuilder $q) => self::selfOrAbove($q, 'kept.id', 'capture_sessions.client_id'));
    }

    /** A transcript of the recording still being made. */
    private static function transcribingNow(QueryBuilder $q): QueryBuilder
    {
        return $q->from('transcripts')->whereColumn('transcripts.capture_session_id', 'capture_sessions.id')
            ->whereIn('transcripts.status', array_map(fn (TranscriptStatus $s): string => $s->value, self::TRANSCRIBING));
    }

    /** [$id] is the project in [$column] or one above it (projects nest Client::MAX_DEPTH levels at most). */
    private static function selfOrAbove(QueryBuilder $q, string $id, string $column): void
    {
        $q->whereColumn($id, $column);
        for ($up = 1; $up < Client::MAX_DEPTH; $up++) {
            $q->orWhere($id, '=', function (QueryBuilder $parent) use ($up, $column): void {
                $table = (new Client)->getTable();
                $parent->from($table, 'up0')->whereColumn('up0.id', $column);
                for ($level = 1; $level <= $up; $level++) {
                    $parent->join($table.' as up'.$level, 'up'.$level.'.id', '=', 'up'.($level - 1).'.parent_id');
                }
                $parent->select('up'.$up.'.id');
            });
        }
    }

    /**
     * When retention moves [$session] to Trash (contract 2.0.0-i `expires_at`), worked out as the daily run does: the
     * rules' date (dueBy), not before a restore's wait ends, and not before WARN_DAYS after its warning; one due within
     * WARN_DAYS and not warned yet is warned at the next run and moves WARN_DAYS after it. Null when it never moves:
     * kept forever (or its project, or a project above it), still recording, being transcribed, or with nothing left to
     * take. Only its owner sees it (LibraryItemResource).
     */
    public function expiresAt(CaptureSession $session): ?Carbon
    {
        if ($session->keep_forever || in_array($session->status, self::WAITING, true) || $this->projectKeptForever($session) || $this->transcribing($session)) {
            return null;
        }
        $scope = $this->expiresScope($session);
        if ($scope === 'audio' && ($session->audio_deleted_at !== null || in_array($session->status, self::AUDIO_KEPT, true))) {
            return null;
        }
        $at = $this->dueWithWaits($session);
        if ($at === null) {
            return null;
        }
        if (self::warningCounts($session->retention_warned_at)) {
            return $at->max($session->retention_warned_at->copy()->addDays(self::WARN_DAYS));
        }
        if ($at->lte(now()->addDays(self::WARN_DAYS))) {
            return $at->max(self::nextRun()->addDays(self::WARN_DAYS));
        }

        return $at;
    }

    /**
     * The run that moves what was warned at [$warnedAt] and is due by the rules at [$due]: the first daily run at or
     * after both its date and WARN_DAYS after the warning, less the hour of slack moveGuarded allows.
     */
    public static function movesOn(Carbon $warnedAt, Carbon $due): Carbon
    {
        return self::runAtOrAfter($due->copy()->max($warnedAt->copy()->addDays(self::WARN_DAYS)->subHour()));
    }

    /** The first daily run (03:00 Pakistan time) at or after [$at]. */
    private static function runAtOrAfter(Carbon $at): Carbon
    {
        $run = $at->copy()->setTimezone('Asia/Karachi')->setTime(3, 0);
        if ($run->lt($at)) {
            $run->addDay();
        }

        return $run->setTimezone(config('app.timezone'));
    }

    /** The next daily run: 03:00 Pakistan time (routes/console.php). */
    private static function nextRun(): Carbon
    {
        $run = now('Asia/Karachi')->setTime(3, 0);
        if ($run->lte(now())) {
            $run->addDay();
        }

        return $run->setTimezone(config('app.timezone'));
    }

    /** The rules' date (dueBy), not before a restore's wait is over. */
    private function dueWithWaits(CaptureSession $session): ?Carbon
    {
        $at = $this->dueBy($session);
        if ($at !== null && $session->restored_at !== null) {
            $at = $at->max($session->restored_at->copy()->addDays(self::RESTORED_DAYS));
        }

        return $at;
    }

    /**
     * The date by the rules alone. A project's own days count for everyone. The owner's own choice (STO-A), held to
     * their plan's longest; when the plan holds it shorter, the plan's limit counts from its `retention_from` (older
     * recordings keep the console's days at least, never more than the choice). Otherwise the workspace's rules: the
     * plan's default (else the console's), from the plan's `retention_from` when it has a default, and the plan's days
     * (or its owner's override) for recordings made since `retention_from`, whichever comes first. A recording sent to
     * a teammate keeps the longer of the owner's date and the workspace's.
     */
    private function dueBy(CaptureSession $session): ?Carbon
    {
        $workspace = $this->workspaceDue($session);
        $own = $this->ownChoice($session);
        if ($own === false) {
            return $workspace;
        }
        $at = $this->ownDue($session, $own);
        if ($this->sharedWithTeammate($session)) {
            return $at === null || $workspace === null ? null : $at->max($workspace);
        }

        return $at;
    }

    /** The owner's own date for [$session]: their effective days [$days] (null = never), the plan's split, a project's days. */
    private function ownDue(CaptureSession $session, ?int $days): ?Carbon
    {
        $project = $this->projectDays($session);
        $at = null;
        if ($days !== null) {
            $own = $this->owner((int) $session->user_id)->retention_days;
            $own = $own === null ? null : (int) $own;
            $held = $own === RetentionChoice::NEVER || ($own !== null && $own > $days);
            $from = $this->workspaceRetention((int) $session->workspace_id)[1];
            if ($held && $from !== null && $session->created_at->lt($from)) {
                $older = max($days, $this->settings->retentionDays());
                $days = $own === RetentionChoice::NEVER ? $older : min((int) $own, $older);
            }
            $at = $session->created_at->copy()->addDays($days);
        }
        if ($project !== null) {
            $byProject = $session->created_at->copy()->addDays($project);
            $at = $at === null ? $byProject : $at->min($byProject);
        }

        return $at;
    }

    /** The workspace's date for [$session] (the rules for people who never chose). */
    private function workspaceDue(CaptureSession $session): ?Carbon
    {
        $project = $this->projectDays($session);
        [$days, $from, $planGeneral, $hasDefault] = $this->workspaceRetention((int) $session->workspace_id);
        $general = $project ?? $planGeneral;
        // A plan's own default counts from its retention_from; older recordings never go sooner than the console's days.
        if ($project === null && $hasDefault && $general !== null && $from !== null && $session->created_at->lt($from)) {
            $general = max($general, $this->settings->retentionDays());
        }
        $at = $general === null ? null : $session->created_at->copy()->addDays($general);
        if ($days !== null && ($from === null || $session->created_at->gte($from))) {
            $byPlan = $session->created_at->copy()->addDays(max(1, $days));
            $at = $at === null ? $byPlan : $at->min($byPlan);
        }

        return $at;
    }

    /**
     * Reads, with the rows, whether a transcript of each is still being made (expiresAt), so a list of recordings
     * costs one query more instead of one a row.
     *
     * @param  Builder<CaptureSession>  $query
     * @return Builder<CaptureSession>
     */
    public static function withTranscribing(Builder $query): Builder
    {
        return $query->addSelect([self::BUSY => DB::table('transcripts')->selectRaw('1')
            ->whereColumn('transcripts.capture_session_id', $query->getModel()->qualifyColumn('id'))->whereIn('status', self::busyValues())->limit(1)]);
    }

    /** The column withTranscribing() reads into. */
    private const BUSY = 'transcript_busy';

    /** @return list<string> */
    private static function busyValues(): array
    {
        return array_map(fn (TranscriptStatus $s): string => $s->value, self::TRANSCRIBING);
    }

    /** Whether a transcript of [$session] is still being made: the loaded ones or the list's answer, else one query. */
    private function transcribing(CaptureSession $session): bool
    {
        $busy = self::busyValues();
        if ($session->relationLoaded('transcripts')) {
            return $session->transcripts->contains(fn ($t): bool => in_array($t->status->value, $busy, true));
        }
        if (array_key_exists(self::BUSY, $session->getAttributes())) {
            return $session->getAttributes()[self::BUSY] !== null;
        }

        return DB::table('transcripts')->where('capture_session_id', $session->id)->whereIn('status', $busy)->exists();
    }

    /**
     * Whether [$session] was sent to a teammate (on its own or in a project): then it keeps the longer of its owner's
     * date and the workspace's, and only its audio goes. Only for owners who chose; their sent items read once.
     */
    private function sharedWithTeammate(CaptureSession $session): bool
    {
        $owner = $this->owner((int) $session->user_id);
        if ($owner->retention_days === null && $owner->retention_scope !== 'all') {
            return false;
        }
        $ids = $this->remember('sent.'.$session->user_id, fn (): array => array_fill_keys(app(Teammates::class)->sentSessionIdsOf((int) $session->user_id), true));

        return isset($ids[(string) $session->id]);
    }

    /** What retention takes from [$session] when its date comes: "audio" or "all" (its owner's What to delete). */
    public function expiresScope(CaptureSession $session): string
    {
        return $this->sharedWithTeammate($session) ? 'audio' : $this->scopeOf((int) $session->user_id);
    }

    /** The owner's own days for [$session] (null = never), or false when they never chose. Read once per owner and workspace. */
    private function ownChoice(CaptureSession $session): int|false|null
    {
        /** @var int|false|null */
        return $this->remember('choice.'.$session->user_id.'.'.$session->workspace_id, function () use ($session): int|false|null {
            $owner = $this->owner((int) $session->user_id);

            return $owner->retention_days !== null ? app(RetentionChoice::class)->effectiveDays($owner, (int) $session->workspace_id) : false;
        });
    }

    /** "audio" unless the person chose "Everything" (users.retention_scope). */
    private function scopeOf(int $userId): string
    {
        return $this->owner($userId)->retention_scope === 'all' ? 'all' : 'audio';
    }

    /** The owner's retention choice and scope, read once per person. */
    private function owner(int $userId): User
    {
        /** @var User */
        return $this->remember('owner.'.$userId, function () use ($userId): User {
            // The person asking is already loaded (a device's person on the API): their own recordings cost no query.
            $me = $this->cache === null ? request()->user() : null;
            if ($me instanceof Device) {
                $me = $me->relationLoaded('user') ? $me->user : null;
            }

            return $me instanceof User && (int) $me->id === $userId
                ? $me
                : (User::query()->find($userId, ['id', 'retention_days', 'retention_scope']) ?? new User);
        });
    }

    /**
     * [$make]'s answer under [$key]: once a run during the daily run (its own memory, so a later run reads afresh),
     * otherwise once a request (a library page costs the same whatever its size).
     */
    private function remember(string $key, \Closure $make): mixed
    {
        if ($this->cache !== null) {
            if (! array_key_exists($key, $this->cache)) {
                $this->cache[$key] = $make();
            }

            return $this->cache[$key];
        }
        $key = 'el.retention.'.$key;
        if (! request()->attributes->has($key)) {
            request()->attributes->set($key, $make());
        }

        return request()->attributes->get($key);
    }

    /** Whether [$session]'s project, or a project above it, has "Keep this project's recordings forever" on. */
    private function projectKeptForever(CaptureSession $session): bool
    {
        if ($session->client_id === null) {
            return false;
        }
        $client = $session->relationLoaded('client') ? $session->client : null;
        if ($client instanceof Client && ($client->keep_forever === true || $client->parent_id === null)) {
            // Kept itself, or a top-level project that is not: no project above it to ask.
            return $client->keep_forever === true;
        }
        $kept = $this->cache !== null
            ? $this->keptProjects()
            : $this->remember('kept.'.$session->user_id, fn (): array => $this->keptBelow(
                Client::acrossPeople()->where('user_id', $session->user_id)->where('keep_forever', true)->get(['id', 'parent_id', 'workspace_id', 'user_id'])->all()));

        return isset($kept[(string) $session->client_id]);
    }

    /**
     * The days of [$session]'s project when it has its own (1 to 365). The loaded project when there is one; otherwise,
     * as on a recording a teammate sent (Teammates::readOnly hides the sender's project), the workspace's projects with
     * their own days, read once.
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
        /** @var array<string, int> $days */
        $days = $this->remember('project-days.'.$session->workspace_id, fn (): array => Client::acrossPeople()->where('workspace_id', $session->workspace_id)
            ->whereNotNull('retention_days')->pluck('retention_days', 'id')->map(fn ($d): int => max(1, min(365, (int) $d)))->all());

        return $days[$session->client_id] ?? null;
    }

    /**
     * The plan's retention of a workspace (during the free trial the trial's plan; its owner's own days instead, when
     * they have them, the last owner by id winning), since when it counts, and since STO-A the general days of its plan (generalDays(): its default, else
     * the console's; null = never) and whether it has a default. One query, read once.
     *
     * @return array{0: int|null, 1: Carbon|null, 2: int|null, 3: bool}
     */
    private function workspaceRetention(int $workspaceId): array
    {
        /** @var array{0: int|null, 1: Carbon|null, 2: int|null, 3: bool} */
        return $this->remember('workspace.'.$workspaceId, function () use ($workspaceId): array {
            // Since PR-H06 during the free trial the trial's plan, as Entitlements::plan() and daysForWorkspace() read it
            // (Trials::covers()): the trial's plan comes with the same query, so a page of the Library reads no more.
            $priced = ['sort_order', 'price_pkr', 'price_amount', 'price_usd', 'price_label'];
            $kept = ['retention_days', 'retention_from', 'default_retention_days'];
            $columns = ['plans.id as base_id', 'trial.id as trial_id', 'workspaces.trial_ends_at', 'workspaces.trial_ended_at', 'users.entitlement_overrides as overrides'];
            foreach ([...$priced, ...$kept] as $column) {
                array_push($columns, "plans.{$column} as base_{$column}", "trial.{$column} as trial_{$column}");
            }
            $rows = DB::table('workspaces')
                ->leftJoin('plans', 'plans.id', '=', 'workspaces.plan_id')
                ->leftJoin('plans as trial', fn ($join) => $join->where('trial.key', '=', (string) config('echoledger.site.trial.plan', 'pro'))
                    ->where('trial.on_offer', '=', true)->whereNull('trial.archived_at'))
                ->leftJoin('workspace_user', fn ($join) => $join->on('workspace_user.workspace_id', '=', 'workspaces.id')->where('workspace_user.role', 'owner'))
                ->leftJoin('users', fn ($join) => $join->on('users.id', '=', 'workspace_user.user_id')->whereNotNull('users.entitlement_overrides'))
                ->where('workspaces.id', $workspaceId)->orderBy('users.id')
                ->get($columns);
            $first = $rows->first();
            $as = function (string $prefix) use ($first, $priced): Plan {
                $plan = new Plan;
                foreach ($priced as $column) {
                    $plan->setAttribute($column, $first?->{$prefix.$column});
                }
                $plan->setAttribute('id', $first?->{$prefix.'id'});

                return $plan;
            };
            $endsAt = $first?->trial_ends_at !== null ? Carbon::parse((string) $first->trial_ends_at) : null;
            $onTrial = $first?->trial_id !== null && $first->trial_ended_at === null && $endsAt !== null && $endsAt->isFuture()
                && $as('base_')->costsNothing() && $as('trial_')->ranksAbove($as('base_'));
            $prefix = $onTrial ? 'trial_' : 'base_';
            $days = $first?->{$prefix.'retention_days'} !== null ? (int) $first->{$prefix.'retention_days'} : null;
            $from = $first?->{$prefix.'retention_from'} !== null ? Carbon::parse((string) $first->{$prefix.'retention_from'}) : null;
            foreach ($rows as $row) {
                $limits = is_string($row->overrides) ? (json_decode($row->overrides, true)['limits'] ?? null) : null;
                if (is_array($limits) && array_key_exists('retention_days', $limits)) {
                    $days = is_numeric($limits['retention_days']) ? (int) $limits['retention_days'] : null;
                }
            }
            $plan = new Plan;
            $plan->default_retention_days = $first?->{$prefix.'default_retention_days'} !== null ? (int) $first->{$prefix.'default_retention_days'} : null;

            return [$days, $from, $this->generalDays($plan), $plan->default_retention_days !== null];
        });
    }

    /**
     * Moves [$session] (whole, or its audio) only if it still qualifies, in one UPDATE that checks every exception again:
     * kept (itself, its project or one above, as they are now), still recording, being transcribed, back from Trash
     * lately, its warning (given, WARN_DAYS old, still counting), its owner's choice as the date was worked out with,
     * and for a whole move that its owner still chose "Everything" and it was not sent to a teammate (on its own, or in
     * a sent project or a folder below it). True when it moved. The
     * delete's own listeners run as for any delete (the provider's copy, the audit, the Activity).
     */
    private function moveGuarded(CaptureSession $session, string $scope): bool
    {
        $owner = $this->owner((int) $session->user_id);
        $guard = $this->leaveOut(CaptureSession::query()->withoutGlobalScopes()->whereKey($session->id)->whereNull('capture_sessions.deleted_at'), $scope === 'all' ? [(int) $session->user_id] : [])
            ->where('capture_sessions.created_at', $session->created_at)
            ->whereNotNull('capture_sessions.retention_warned_at')
            ->where('capture_sessions.retention_warned_at', '>', now()->subDays(self::WARNING_LASTS_DAYS))
            ->where('capture_sessions.retention_warned_at', '<=', now()->subDays(self::WARN_DAYS)->addHour())
            ->whereExists(fn ($u) => $u->from('users')->whereColumn('users.id', 'capture_sessions.user_id')
                ->when($owner->retention_days === null, fn ($u) => $u->whereNull('users.retention_days'), fn ($u) => $u->where('users.retention_days', $owner->retention_days))
                ->when($scope === 'all', fn ($u) => $u->where('users.retention_scope', 'all')));
        if ($scope === 'all') {
            // Sent to a teammate on its own, or in a sent project (or a folder below it) it is still in.
            $guard->whereNotExists(fn ($s) => $s->from('sent_items')->whereColumn('sent_items.capture_session_id', 'capture_sessions.id'))
                ->whereNotExists(fn ($s) => $s->from('sent_items')->where('sent_items.kind', 'project')->whereColumn('sent_items.from_user_id', 'capture_sessions.user_id')
                    ->whereJsonContains('sent_items.session_ids', (string) $session->id)
                    ->where(fn (QueryBuilder $q) => self::selfOrAbove($q, 'sent_items.client_id', 'capture_sessions.client_id')));
            if ($guard->update(['deleted_at' => now(), 'updated_at' => now()]) !== 1) {
                return false;
            }
            $session = CaptureSession::query()->withoutGlobalScopes()->withTrashed()->findOrFail($session->id);
            event('eloquent.deleting: '.CaptureSession::class, $session);
            event('eloquent.deleted: '.CaptureSession::class, $session);
            // A file another recording of the person still plays (STO-E) is counted there from now on, not as Trash.
            // Erasing it later goes through Recording::deleteFiles(), which keeps it while anyone reads it.
            app(SharedFiles::class)->handToLive($session);

            return true;
        }
        if ($guard->whereNull('capture_sessions.audio_deleted_at')->update(['audio_deleted_at' => now(), 'updated_at' => now()]) !== 1) {
            return false;
        }
        DeletionList::note('audio_trash', $session); // the update above tells no model event
        // As AudioBin::trash: the provider's copy goes at once, a shared file is counted where it is still played (STO-E);
        // the meter is counted once a person at the end of the run.
        app(ProviderCopyEraser::class)->eraseFor($session);
        app(SharedFiles::class)->handToLive($session);

        return true;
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
        // Audio alone in Trash (retention's Audio only, or Free up space) goes with AudioBin::purgeExpired().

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
     * Recordings whose audio alone is in Trash (retention's Audio only, or Free up space), still restorable, most recent first.
     *
     * @return Collection<int, CaptureSession>
     */
    public function audioBin(int $workspaceId): Collection
    {
        return CaptureSession::query()->where('workspace_id', $workspaceId)->ofPerson()->whereHas('recordings', fn (Builder $r) => $r->whereNotNull('stored_path'))
            ->where('audio_deleted_at', '>', now()->subHours(CaptureSession::binHours()))->with('client')->orderByDesc('audio_deleted_at')->get();
    }

    /**
     * Takes a recording out of the bin, or (STO-A) brings back the audio retention moved there; `410 restore_expired`
     * once Trash's time is over.
     */
    public function restore(CaptureSession $session): CaptureSession
    {
        if (! $session->trashed() && $session->audio_deleted_at !== null) {
            if ($session->audio_deleted_at->lte(now()->subHours(CaptureSession::binHours())) || ! app(AudioBin::class)->restore($session)) {
                throw new ApiError(410, 'restore_expired', 'This recording can no longer be restored.');
            }

            return $session->refresh();
        }
        if (! $session->restorable()) {
            throw new ApiError(410, 'restore_expired', 'This recording can no longer be restored.');
        }
        $session->restore();
        // Since STO-A retention leaves it alone for RESTORED_DAYS (Keep forever keeps it for good), and warns again first.
        $session->forceFill(['restored_at' => now(), 'retention_warned_at' => null])->saveQuietly();

        return $session->refresh();
    }

    /** Erases a binned recording (or, since STO-A, audio retention binned) now instead of when Trash's time is over. */
    public function deleteNow(CaptureSession $session): void
    {
        if ($session->trashed() && $session->media_erased_at === null) {
            $session->purgeMedia();
        } elseif (! $session->trashed() && $session->audio_deleted_at !== null) {
            app(AudioBin::class)->purge($session);
        }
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
