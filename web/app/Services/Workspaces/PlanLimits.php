<?php

declare(strict_types=1);

namespace App\Services\Workspaces;

use App\Enums\RecordingRole;
use App\Enums\SttProviderKey;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\Plan;
use App\Models\Recording;
use App\Models\RequestLink;
use App\Models\RequestUpload;
use App\Models\Scopes\OwnerScope;
use App\Models\Scopes\WorkspaceScope;
use App\Models\Screen;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Models\WorkspaceInvitation;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Entitlements\Entitlements;
use App\Services\FinalTranscriptCoordinator;
use App\Services\SettingsRepository;
use App\Services\Sharing\RequestLinks;
use App\Services\Storage\StorageAccount;
use App\Services\Usage\AiOff;
use App\Services\Usage\BudgetGuard;
use App\Services\Usage\UsageLedger;
use App\Services\Usage\UsagePeriod;
use App\Stt\SttManager;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one place plan limits are checked (B20, v1.5): minutes per month (STT token and final transcript), storage
 * (upload slot, console voice note, request links, Save to my library, screen moments), paired devices (pairing code
 * and redeem), seats (invitations), features and AI credits. Counts always filter by the explicit workspace id,
 * whatever workspace the request acts for, and cover every person of it. `null` limits never block.
 *
 * Since v1.6 (P1, docs/API.md "Entitlements") the plan is the one that applies now (App\Services\Entitlements) and a
 * person's own overrides count when the person is known (`$userId`); devices are counted per person; recordings a day
 * and the longest recording are limits too. Every limit error carries `limit` (its key): apps of v1.6 and later get
 * `403 limit_reached` (ApiExceptionRenderer), older ones the code they know.
 */
final class PlanLimits
{
    public const MINUTES_MESSAGE = 'Monthly limit reached — raise it in Settings';

    /** Since STO-B the words of `507 storage_full`. */
    public const STORAGE_MESSAGE = StorageAccount::FULL_MESSAGE;

    public const DEVICES_MESSAGE = 'Device limit reached — raise it in Settings';

    public const SEATS_MESSAGE = 'Every seat of this workspace\'s plan is taken — remove someone or move to a bigger plan';

    public const UPLOADS_MESSAGE = 'You reached today\'s recordings for your plan. The recording stays on your device; send it tomorrow or upgrade.';

    /** Codes v1.5 apps know for a limit, and the limit each stands for; v1.6 apps get `limit_reached` instead. */
    public const LEGACY_CODES = ['budget_exceeded', 'storage_limit_reached', 'device_limit_reached'];

    /** The longest a recording counts on its way (a day, as a session's `duration_ms`). */
    private const LONGEST_RECORDING_MS = 86_400_000;

    public function __construct(private readonly SettingsRepository $settings, private readonly Entitlements $entitlements) {}

    /** The plan that applies now (past its end date, the default plan). */
    public function plan(int $workspaceId): Plan
    {
        return $this->entitlements->plan($workspaceId);
    }

    /** A limit of the registry for this person (their overrides) in this workspace; null = no limit. */
    public function limit(int $workspaceId, string $key, ?int $userId = null): int|float|null
    {
        return $this->entitlements->limit($workspaceId, $userId, $key);
    }

    /** Billed minutes (duration × billed channels) of billable rows this month, as the usage ledger counts them. */
    public function minutesUsed(int $workspaceId): float
    {
        $period = UsagePeriod::current($this->settings);

        return (int) UsageLedgerEntry::query()->withoutGlobalScope(WorkspaceScope::class)
            ->where('workspace_id', $workspaceId)->where('billable', true)
            ->where('occurred_at', '>=', $period['start'])->where('occurred_at', '<', $period['end'])
            ->sum('billed_ms') / 60000;
    }

    /**
     * Stored recordings of the workspace, every person's and the undo bin's (it still takes the space), and since v1.5
     * their screen moments: the encrypted picture and thumbnail, else the picture's size for a screen stored before.
     */
    public function storageUsed(int $workspaceId): int
    {
        $sessions = CaptureSession::acrossPeople()->withTrashed()->where('workspace_id', $workspaceId)->select('id');
        $recordings = (int) Recording::query()->whereNotNull('stored_path')->whereIn('capture_session_id', $sessions)->sum('stored_size_bytes');
        $screens = (int) Screen::query()->withoutGlobalScope(WorkspaceScope::class)->whereIn('capture_session_id', $sessions)
            ->sum(DB::raw('COALESCE(stored_bytes, bytes)'));

        return $recordings + $screens;
    }

    /**
     * The devices that count against the limit: since v1.6 a person's own in the workspace ([$userId]), the whole
     * workspace's when no person is named. Signed-out devices and those 90 days without a call (P3) do not count.
     */
    public function devicesUsed(int $workspaceId, ?int $userId = null, bool $lock = false): int
    {
        return Device::query()->withoutGlobalScope(WorkspaceScope::class)->where('workspace_id', $workspaceId)->counting()
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))->when($lock, fn ($q) => $q->lockForUpdate())->count();
    }

    /**
     * Recordings the person started in the workspace in the last 24 hours (since v1.6). Since 2.0.0-cc a voice note held
     * on one of their request links counts too, sent or not, until it is filed as a recording.
     */
    public function uploadsToday(int $workspaceId, int $userId): int
    {
        $sessions = CaptureSession::acrossPeople()->withTrashed()->where('workspace_id', $workspaceId)->where('user_id', $userId)
            ->where('created_at', '>', now()->subDay())->count();
        $held = RequestUpload::query()
            ->whereIn('request_link_id', RequestLink::acrossPeople()->where('workspace_id', $workspaceId)->where('user_id', $userId)->select('id'))
            ->whereNotNull('request_send_id')->whereNull('recording_id')
            ->where('kind', 'recording')->whereIn('status', [...RequestLinks::COMING, 'ready'])->where('created_at', '>', now()->subDay())->count();

        return $sessions + $held;
    }

    /** US dollars of AI work (client notes, memory, Ask) this month. */
    public function aiSpent(int $workspaceId): float
    {
        return (float) app(ClientWorkspace::class)->budget($workspaceId)['spent_usd'];
    }

    /**
     * Whether the month's minutes are used; since launch (2.3) the minutes of the transcripts on their way count too
     * (minutesInFlight), so many uploads or streams started near the limit cannot all pass.
     */
    public function minutesReached(int $workspaceId, ?int $userId = null): bool
    {
        $limit = $this->limit($workspaceId, 'monthly_minutes', $userId);

        return $limit !== null && $this->minutesUsed($workspaceId) + $this->minutesInFlight($workspaceId) >= $limit;
    }

    /**
     * The month's minutes left (since launch, 2.3): the limit less the minutes used and those on their way, or null with
     * no limit. With [$before], only the transcripts started before it count as on their way (minutesInFlight).
     */
    public function minutesLeft(int $workspaceId, ?int $userId = null, ?Transcript $before = null): ?float
    {
        $limit = $this->limit($workspaceId, 'monthly_minutes', $userId);

        return $limit === null ? null : (float) $limit - $this->minutesUsed($workspaceId) - $this->minutesInFlight($workspaceId, null, $before);
    }

    /**
     * Why the server's engine [$provider] may not transcribe [$session] now, or null when it may: the admin's off switch
     * (since 2.0.0-bv), the server's monthly limit, or the plan's minutes, each with what is used, what is on its way (the
     * transcripts started before [$transcript]) and this recording. TranscribeFinalJob asks before anything is sent, and
     * TranscriptStore before it sends a finished recording on Auto to its language's own engine.
     */
    public function refusesFinal(Transcript $transcript, CaptureSession $session, SttProviderKey $provider): ?TranscriptErrorCode
    {
        if (! UsageLedger::isBillable($provider)) {
            return null;
        }
        if (AiOff::is(AiOff::TRANSCRIPTION)) {
            return TranscriptErrorCode::TurnedOff;
        }
        // A run after the one that took the person's minutes takes none, so the plan's limit does not stop it.
        $left = UsageLedger::minutesTaken($transcript) ? null : $this->minutesLeft($session->workspace_id, $session->user_id, $transcript);

        return app(BudgetGuard::class)->finalPasses($transcript, $session, $provider) || ($left !== null && ($left <= 0 || self::estimatedMinutes($session, $provider) > $left))
            ? TranscriptErrorCode::BudgetExceeded : null;
    }

    /**
     * The estimated plan minutes of the workspace's (or one person's) final transcripts started and not finished yet:
     * the ledger counts a transcript only when it completes. Each counts its length rounded up to the minute, times the
     * channels its engine bills; nothing for the person's own key or an engine on the device. Since launch (2.3) here
     * (it was Transcribe later's), and with [$before] only those started before that transcript, never it: of two
     * started at once the first runs, and the second counts the first.
     */
    public function minutesInFlight(int $workspaceId, ?int $userId = null, ?Transcript $before = null): int
    {
        return $this->inFlight($workspaceId, $userId, $before)['minutes'];
    }

    /**
     * The final transcripts on their way (minutesInFlight) in estimated minutes and US$ (each at its engine's price for
     * its use case), for one workspace or person, or with [$workspaceId] null for the whole server: the server's monthly
     * limit counts them too (since 2.0.0-bh, BudgetGuard). An engine on the device costs nothing and is not read.
     *
     * @return array{minutes: int, cost_usd: float}
     */
    public function inFlight(?int $workspaceId, ?int $userId = null, ?Transcript $before = null): array
    {
        $running = [TranscriptStatus::Pending->value, TranscriptStatus::Submitted->value, TranscriptStatus::Processing->value, TranscriptStatus::AwaitingDevice->value];
        $total = ['minutes' => 0, 'cost_usd' => 0.0];
        Transcript::query()->where('kind', TranscriptKind::Final->value)->whereIn('status', $running)
            ->whereNotIn('provider', [SttProviderKey::WhisperCppLocal->value, SttProviderKey::ParakeetLocal->value])
            ->when($workspaceId !== null, fn ($q) => $q->whereIn('capture_session_id', CaptureSession::acrossPeople()->where('workspace_id', $workspaceId)
                ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))->select('id')))
            ->when($before !== null, fn ($q) => $q->whereKeyNot($before->id)->where(fn ($w) => $w->where('created_at', '<', $before->created_at)
                ->orWhere(fn ($same) => $same->where('created_at', $before->created_at)->where('id', '<', $before->id))))
            ->with(['captureSession' => fn ($q) => $q->withoutGlobalScopes([WorkspaceScope::class, OwnerScope::class]), 'captureSession.recordings'])
            // Every one of them, a page at a time: a total cut short would let more through.
            ->chunkById(500, function ($page) use (&$total): void {
                foreach ($page as $t) {
                    $provider = $t->providerKey();
                    $session = $t->getRelation('captureSession');
                    if ($provider === null || ! $session instanceof CaptureSession || ! UsageLedger::isBillable($provider) || (bool) (($t->meta ?? [])['own_key'] ?? false)) {
                        continue;
                    }
                    $minutes = self::estimatedMinutes($session, $provider);
                    // A run after the one that took the person's minutes costs the server only.
                    $total['minutes'] += UsageLedger::minutesTaken($t) ? 0 : $minutes;
                    $total['cost_usd'] += $this->estimatedCost($session, $provider, $minutes);
                }
            });

        return $total;
    }

    /** What [$minutes] of a final transcript of [$session] on [$provider] will cost (US$ per audio hour per channel). */
    public function estimatedCost(CaptureSession $session, SttProviderKey $provider, int $minutes): float
    {
        return $minutes / 60 * $this->settings->priceFor($provider, FinalTranscriptCoordinator::useCaseFor($session));
    }

    /**
     * What a final transcript of [$session] on [$provider] will count (minutesInFlight's estimate of one): its
     * recordingMs() in whole minutes, once a channel the engine is sent: the playback file's channels, at least two
     * when it is sent the two channel files (ProviderCapabilities::sendsChannelFiles, as TranscribeFinalJob decides).
     */
    public static function estimatedMinutes(CaptureSession $session, SttProviderKey $provider): int
    {
        return (int) ceil(self::recordingMs($session) / 60000) * self::billedChannels($session, $provider);
    }

    /** The channels [$provider] charges for when it is sent [$session]: the same for the check before a run and for one that was stopped. */
    public static function billedChannels(CaptureSession $session, SttProviderKey $provider): int
    {
        $files = self::files($session);
        $file = fn (RecordingRole $role): ?Recording => $files->first(fn (Recording $r): bool => $r->role === $role);
        $channels = max(1, (int) ($file(RecordingRole::Primary)->channels ?? 1));
        if (app(SttManager::class)->driver($provider)->capabilities()->sendsChannelFiles($file(RecordingRole::Channel1), $file(RecordingRole::Channel2))) {
            $channels = max(2, $channels);
        }

        return UsageLedger::estimatedChannels($provider, $channels);
    }

    /**
     * How long [$session]'s audio counts: the longest of the files an engine may be sent (the playback file and the
     * channel files), each the length the device declared kept at least what its size plays (shortestMs); without
     * files the session's declared length; never more than a day. The check before a transcript (estimatedMinutes) and
     * the usage of an engine that reports no length (UsageLedger::recordFinal) both count this, so they agree.
     */
    public static function recordingMs(CaptureSession $session): int
    {
        $declared = (int) ($session->duration_ms ?? 0);
        $files = self::files($session);
        $ms = $files->isEmpty() ? $declared : (int) $files->max(fn (Recording $r): int => max((int) ($r->duration_ms ?? $declared), self::shortestMs($r)));

        return min(self::LONGEST_RECORDING_MS, max(0, $ms));
    }

    /** @return Collection<int, Recording> [$session]'s recordings, the loaded ones when they are. */
    private static function files(CaptureSession $session): Collection
    {
        return $session->relationLoaded('recordings') ? $session->recordings : $session->recordings()->get();
    }

    /**
     * The fewest milliseconds [$recording]'s file can play: its size at the highest bitrate of its type. Uncompressed
     * and lossless files at their sample rate (the highest accepted when unknown), channels and 32 bits a sample; any
     * other type at 1 Mbps, above what its codecs use for voice. Also the least a final transcript of an engine that
     * reports no length is counted at (UsageLedger::recordFinal).
     */
    public static function shortestMs(Recording $recording): int
    {
        $bytes = max((int) $recording->declared_size_bytes, (int) $recording->stored_size_bytes);
        $lossless = in_array($recording->mime, ['audio/wav', 'audio/x-wav', 'audio/wave', 'audio/flac', 'audio/x-flac'], true);
        $bytesPerSecond = $lossless ? max(8000, (int) ($recording->sample_rate ?: 192000)) * max(1, (int) $recording->channels) * 4 : 125_000;

        return intdiv(max(0, $bytes) * 1000, $bytesPerSecond);
    }

    /**
     * How long [$recording] counts when an engine gets its file as it is (a driver without ffmpeg): what the device
     * declared, at least what its size plays (shortestMs), at most a day.
     */
    public static function fileMs(?Recording $recording): int
    {
        return $recording === null ? 0 : min(self::LONGEST_RECORDING_MS, max((int) $recording->duration_ms, self::shortestMs($recording)));
    }

    /** `403 budget_exceeded`: the code devices already handle for the monthly limit, so older builds behave. */
    public function assertMinutes(int $workspaceId, ?int $userId = null): void
    {
        if ($this->minutesReached($workspaceId, $userId)) {
            throw new ApiError(403, 'budget_exceeded', self::MINUTES_MESSAGE, ['limit' => 'monthly_minutes']);
        }
    }

    /**
     * Since STO-B storage is the person's (App\Services\Storage\StorageAccount): `507 storage_full` when their account is
     * full or [$incomingBytes] do not fit. The person is [$userId], else the workspace's owner (a request link's sender
     * fills its owner's account).
     */
    public function assertStorage(int $workspaceId, int $incomingBytes, ?int $userId = null): void
    {
        $userId ??= Entitlements::ownerOf($workspaceId);
        if ($userId !== null) {
            app(StorageAccount::class)->assertRoom($userId, $incomingBytes);
        }
    }

    /** Since v1.6 the person's own devices count: [$userId] is the person signing a device in. */
    public function assertDevices(int $workspaceId, ?int $userId = null, bool $lock = false): void
    {
        $limit = $this->limit($workspaceId, 'devices', $userId);
        if ($limit !== null && $this->devicesUsed($workspaceId, $userId, $lock) >= $limit) {
            throw new ApiError(403, 'device_limit_reached', $userId !== null ? self::devicesSentence((int) $limit) : self::DEVICES_MESSAGE, ['limit' => 'devices'], values: ['count' => (int) $limit]);
        }
    }

    /** "Your plan signs in 2 devices": what the apps say at the device limit (since v1.6), in English. */
    public static function devicesMessage(int $limit): string
    {
        return ApiError::fill(self::devicesSentence($limit), ['count' => $limit]);
    }

    /** The same with the number as `:count`, as its Urdu is found. */
    private static function devicesSentence(int $limit): string
    {
        return $limit === 1
            ? 'Your plan signs in 1 device. Sign out the other one (Account → Devices), or upgrade.'
            : 'Your plan signs in :count devices. Sign one out (Account → Devices), or upgrade.';
    }

    /** Recordings a day (since v1.6): one more new recording of the person. Old apps get storage_limit_reached. */
    /** @param  int  $mine  of those counted, the ones this request has just added (checked again once they are in) */
    public function assertUploadsToday(int $workspaceId, int $userId, int $mine = 0): void
    {
        $limit = $this->limit($workspaceId, 'uploads_per_day', $userId);
        if ($limit !== null && $this->uploadsToday($workspaceId, $userId) - $mine >= $limit) {
            throw new ApiError(403, 'storage_limit_reached', self::UPLOADS_MESSAGE, ['limit' => 'uploads_per_day']);
        }
    }

    /** The longest recording (since v1.6): [$durationMs] of a recording about to be stored. */
    public function assertFileMinutes(int $workspaceId, ?int $durationMs, ?int $userId = null): void
    {
        $limit = $this->limit($workspaceId, 'max_file_minutes', $userId);
        if ($limit !== null && $durationMs !== null && $durationMs > (int) $limit * 60000) {
            throw new ApiError(403, 'storage_limit_reached', 'This recording is longer than your plan allows (:minutes minutes). It stays on your device; upgrade to send it.', ['limit' => 'max_file_minutes'], values: ['minutes' => (int) $limit]);
        }
    }

    /**
     * People in the workspace and invitations still open (since v1.5): each takes a seat until it is used or ends. With
     * [$lock] (the caller holds the workspace's row) they are counted as they are now: a plain read inside a transaction
     * that has read before shows the seats as they were then.
     */
    public function seatsUsed(int $workspaceId, ?int $exceptInvitation = null, bool $lock = false): int
    {
        $members = DB::table('workspace_user')->where('workspace_id', $workspaceId)->when($lock, fn ($q) => $q->lockForUpdate())->count();
        $open = WorkspaceInvitation::query()->where('workspace_id', $workspaceId)->whereNull('accepted_at')
            ->where('expires_at', '>', now())->when($exceptInvitation !== null, fn ($q) => $q->whereKeyNot($exceptInvitation))
            ->when($lock, fn ($q) => $q->lockForUpdate())->count();

        return $members + $open;
    }

    /**
     * `403 seat_limit_reached` when one more person would pass the plan's seats: a new invitation, or accepting one
     * (which then no longer counts itself). Always asked with the workspace's row locked.
     */
    public function assertSeat(int $workspaceId, ?int $acceptingInvitation = null, ?int $userId = null): void
    {
        $seats = $this->limit($workspaceId, 'seats', $userId);
        if ($seats !== null && $this->seatsUsed($workspaceId, $acceptingInvitation, lock: true) + 1 > $seats) {
            throw new ApiError(403, 'seat_limit_reached', self::SEATS_MESSAGE, ['limit' => 'seats']);
        }
    }

    public function allows(int $workspaceId, string $feature, ?int $userId = null): bool
    {
        return $this->entitlements->allows($workspaceId, $userId, $feature);
    }

    /** `403 feature_not_in_plan` with `feature` (and since v1.6 `lowest_plan`) when the plan leaves it out (since v1.5). */
    public function assertFeature(int $workspaceId, string $feature, ?int $userId = null): void
    {
        $this->entitlements->assertFeature($workspaceId, $userId, $feature);
    }

    /** The plan's AI credits per month in US dollars, or null when it sets none. */
    public function aiCredits(int $workspaceId, ?int $userId = null): ?float
    {
        $value = $this->limit($workspaceId, 'ai_usd_month', $userId);

        return $value === null ? null : (float) $value;
    }

    /** The plan's retention in days, or null when it sets none (the console's retention applies alone). */
    public function retentionDays(int $workspaceId): ?int
    {
        return $this->plan($workspaceId)->retention_days;
    }

    /**
     * Whether a final transcript may use the server's engine [$provider] for this person (since v1.6), in [$language]
     * when known (since GT-01 the console may open a premium engine for a language: Entitlements::opensPremiumFor).
     */
    public function allowsEngine(int $workspaceId, ?int $userId, SttProviderKey $provider, ?string $language = null): bool
    {
        return $this->entitlements->allowsEngine($workspaceId, $userId, $provider, $language);
    }

    /** Whether the premium engine [$provider] may take this person's recording in [$language] (Entitlements::allowsPremium). */
    public function allowsPremium(int $workspaceId, ?int $userId, SttProviderKey $provider, ?string $language): bool
    {
        return $this->entitlements->allowsPremium($workspaceId, $userId, $provider, $language);
    }

    /**
     * Meters for the console: used and limit of each plan dimension.
     *
     * @return array{plan: string, minutes: array{used: float, limit: int|null}, storage: array{used: int, limit: int|null}, devices: array{used: int, limit: int|null}, seats: array{used: int, limit: int|null}}
     */
    public function summary(int $workspaceId): array
    {
        $plan = $this->plan($workspaceId);

        return [
            'plan' => $plan->name,
            'minutes' => ['used' => $this->minutesUsed($workspaceId), 'limit' => $plan->monthly_minutes],
            'storage' => ['used' => $this->storageUsed($workspaceId), 'limit' => $plan->storage_bytes],
            'devices' => ['used' => $this->devicesUsed($workspaceId), 'limit' => $plan->max_devices],
            'seats' => ['used' => $this->seatsUsed($workspaceId), 'limit' => $plan->seats],
        ];
    }
}
