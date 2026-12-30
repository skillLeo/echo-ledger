<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Enums\RecordingRole;
use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Models\AssistSession;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\SttGrant;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Services\Assist\PracticeSpeech;
use App\Services\FinalTranscriptCoordinator;
use App\Services\ProviderCopyEraser;
use App\Services\SettingsRepository;
use App\Services\Workspaces\PlanLimits;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Drivers\AssemblyAiDriver;
use App\Stt\SonioxFallback;
use App\Stt\Support\PaidAudio;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Writes the usage ledger (docs/API.md "Usage and monthly limit"): streaming periods reported by devices and final
 * transcripts completed by a provider. `billed_ms = duration × billed channels`; `cost = billed_ms / 3 600 000 ×
 * price` with the console price at the time the row is written.
 */
final class UsageLedger
{
    /** Reports may arrive late (queued on a device) or with a slightly fast clock; anything outside is clamped. */
    public const MAX_REPORT_AGE_DAYS = 35;

    public const MAX_REPORT_LEAD_MINUTES = 5;

    private const MS_PER_HOUR = 3_600_000;

    public function __construct(private readonly SettingsRepository $settings, private readonly StreamingGrants $grants) {}

    /** Self-hosted and on-device engines cost nothing per minute, so they never count against the monthly limit. */
    /**
     * The channels [$provider] would bill for a recording of [$recordingChannels] before it runs, as recordFinal()
     * counts them after (it may learn the exact number from the engine's answer): every channel at full length, two at
     * most where the engine sends one job per side, and Groq and Gemini each side. Since v1.8 (contract 1.8.0-e,
     * App\Services\TranscribeLater's estimate).
     */
    public static function estimatedChannels(SttProviderKey $provider, int $recordingChannels): int
    {
        $channels = max(1, $recordingChannels);

        return match ($provider) {
            SttProviderKey::AzureMai, SttProviderKey::Soniox => min(2, $channels),
            default => $channels,
        };
    }

    public static function isBillable(SttProviderKey $provider): bool
    {
        return ! in_array($provider, [SttProviderKey::WhisperCppLocal, SttProviderKey::ParakeetLocal], true);
    }

    /**
     * How much of a report not stored yet counts (StreamingGrants::take), for a caller that stores it inside a transaction
     * of its own; null when it is stored already, so a repeat takes nothing.
     *
     * @param  array{report_id: string, streamed_ms: int|string}  $data
     */
    public function countStreaming(Device $device, array $data): ?int
    {
        return UsageLedgerEntry::query()->withoutGlobalScopes()->where('user_id', $device->user_id)->where('report_id', $data['report_id'])->exists()
            ? null : $this->grants->take($device, (int) $data['streamed_ms']);
    }

    /**
     * Stores one streaming report, idempotent on (owner, report_id): a repeat returns the stored row unchanged. Since v1.5
     * it counts only for streaming the device was granted (StreamingGrants): past that, with what was left, down to 0.
     *
     * A [$practice]'s speech (PracticeSpeech::report, since 2.0.0-ax) is priced as dictation on one channel and kept as
     * use case `practice` in the practice's workspace, with its time but no billed minutes: its cost comes off the
     * Practice budget (and counts in the server's monthly spend), never the person's transcription minutes. [$counted] is
     * what countStreaming() took for it already.
     *
     * @param  array{report_id: string, use_case: string, provider: string, session_id?: string|null, streamed_ms: int|string, channels: int|string, ended_at?: string|null, grant_id?: string|null}  $data  validated body
     * @return array{entry: UsageLedgerEntry, duplicate: bool}
     */
    public function recordStreaming(Device $device, array $data, ?AssistSession $practice = null, ?int $counted = null): array
    {
        $provider = SttProviderKey::from($data['provider']);
        $useCase = $practice !== null || $data['use_case'] === PracticeSpeech::USE_CASE ? SttUseCase::Dictation : SttUseCase::from($data['use_case']);
        $streamed = (int) $data['streamed_ms'];
        $channels = $practice !== null ? 1 : (int) $data['channels'];
        $sessionId = empty($data['session_id']) || $practice !== null ? null
            : CaptureSession::withTrashed()->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->find($data['session_id'])?->id;

        $entry = UsageLedgerEntry::query()->firstOrCreate(
            ['user_id' => $device->user_id, 'report_id' => $data['report_id']],
            // A function: a repeat of a report is stored already and takes nothing from what the device has left.
            function () use ($device, $practice, $sessionId, $provider, $useCase, $streamed, $channels, $data, $counted): array {
                $counted ??= $this->grants->take($device, $streamed);
                // Since launch (2.3): the grant it came under is marked; under one charged already, what goes beyond.
                $counted = app(SttGrants::class)->report($device, self::grantKinds($data['use_case'], $practice), $provider->value, $streamed, $counted,
                    $this->clampedEnd($data['ended_at'] ?? null), is_string($data['grant_id'] ?? null) ? $data['grant_id'] : null);
                $priced = $this->pricing($provider, $useCase, $counted, $channels);
                if ($practice !== null) {
                    $priced = [...$priced, 'use_case' => PracticeSpeech::USE_CASE, 'billed_ms' => 0];
                }

                return [
                    'workspace_id' => $practice !== null ? $practice->workspace_id : $device->workspace_id,
                    'device_id' => $device->id,
                    'capture_session_id' => $sessionId,
                    'source' => UsageLedgerEntry::SOURCE_DEVICE,
                    ...$priced,
                    'model' => self::grantedStreamingModel($provider, $sessionId, $useCase) ?? $this->streamingModel($provider),
                    'occurred_at' => $this->clampedEnd($data['ended_at'] ?? null),
                ];
            },
        );

        return ['entry' => $entry, 'duplicate' => ! $entry->wasRecentlyCreated];
    }

    /**
     * The kinds of grant (SttGrants) a report of [$useCase] may have come under, in the order they are matched: a
     * practice's speech and dictation run on the same engine, so each may close the other's.
     *
     * @return list<string>
     */
    private static function grantKinds(string $useCase, ?AssistSession $practice): array
    {
        return match (true) {
            $practice !== null, $useCase === PracticeSpeech::USE_CASE => [SttGrants::KIND_PRACTICE, SttGrants::KIND_DICTATION],
            $useCase === SttUseCase::LiveCaptions->value => [SttGrants::KIND_CAPTIONS],
            in_array($useCase, [SttUseCase::GameTranslate->value, SttUseCase::WatchTranslate->value], true) => [SttGrants::KIND_TRANSLATE],
            default => [SttGrants::KIND_DICTATION, SttGrants::KIND_PRACTICE],
        };
    }

    /**
     * Since launch (2.3): a grant no report came under, charged (SttGrants::chargeExpired): `grant/{id}`, [$seconds]
     * (since 2.0.0-bx at most SttGrants::CHARGE_CAP_SECONDS; its full length when not given) on each channel priced as
     * its use case (a practice's as dictation on one channel, kept as `practice` with no billed minutes, as its reports
     * are), in the month it was given. Once per grant.
     */
    public function recordGrantCharge(SttGrant $grant, ?int $seconds = null): ?UsageLedgerEntry
    {
        $provider = SttProviderKey::tryFrom($grant->provider);
        if ($provider === null) {
            return null;
        }
        $practice = $grant->kind === SttGrants::KIND_PRACTICE;
        $useCase = $practice ? SttUseCase::Dictation : (SttUseCase::tryFrom($grant->use_case) ?? SttUseCase::Dictation);
        $priced = $this->pricing($provider, $useCase, ($seconds ?? $grant->length_seconds) * 1000, $practice ? 1 : $grant->channels);
        if ($practice) {
            $priced = [...$priced, 'use_case' => PracticeSpeech::USE_CASE, 'billed_ms' => 0];
        }

        return UsageLedgerEntry::query()->withoutGlobalScopes()->firstOrCreate(
            ['user_id' => $grant->user_id, 'report_id' => 'grant/'.$grant->id],
            [
                'workspace_id' => $grant->workspace_id,
                'device_id' => $grant->device_id,
                'source' => UsageLedgerEntry::SOURCE_SERVER,
                ...$priced,
                'model' => SttGrants::CHARGE_MODEL,
                'occurred_at' => $grant->minted_at,
            ],
        );
    }

    /** The usage row of a recording's caption time the server counted itself (CaptionTime); no device can send this id. */
    public static function captionReportId(string $sessionId): string
    {
        return 'captions/'.$sessionId;
    }

    /**
     * Live captions the app did not report (CaptionTime): [$missingMs], both channels' time added up, in the recording's
     * one row, [$row] when it is there already. Nothing missing removes it. It counts in the month of [$at], when the server
     * gave a grant for it; changed in place, its price and its month stay what they were.
     */
    public function recordCaptionTime(CaptureSession $session, SttProviderKey $provider, int $missingMs, int $channels, Carbon $at, ?UsageLedgerEntry $row): void
    {
        if ($missingMs <= 0) {
            $row?->delete();

            return;
        }
        $channels = max(1, $channels);
        $priced = $this->pricing($provider, SttUseCase::LiveCaptions, intdiv($missingMs, $channels), $channels);
        if ($row !== null) {
            $row->forceFill([...$priced, 'unit_price_usd' => $row->unit_price_usd,
                'cost_usd' => round($priced['billed_ms'] / self::MS_PER_HOUR * (float) $row->unit_price_usd, 6)])->save();

            return;
        }
        UsageLedgerEntry::query()->create([
            'user_id' => $session->user_id,
            'report_id' => self::captionReportId($session->id),
            'workspace_id' => $session->workspace_id,
            'device_id' => $session->device_id,
            'capture_session_id' => $session->id,
            'source' => UsageLedgerEntry::SOURCE_SERVER,
            ...$priced,
            'model' => CaptionTime::MODEL,
            'occurred_at' => $at,
        ]);
    }

    /**
     * Stores the provider minutes of a completed final transcript. Returns the existing row when the same provider
     * job was recorded before (a webhook and the reconciler may both complete it). A transcript takes the person's
     * minutes once (minutesTaken): a run after that has its cost and no billed minutes, and so has one whose words came too
     * late to be kept ([$kept] false).
     */
    public function recordFinal(Transcript $transcript, NormalizedTranscript $result, bool $kept = true): ?UsageLedgerEntry
    {
        $provider = $transcript->providerKey();
        // The session may already be soft-deleted when a late webhook completes the job.
        $session = CaptureSession::withTrashed()->find($transcript->capture_session_id);
        if ($provider === null || $session === null) {
            return null;
        }

        $useCase = FinalTranscriptCoordinator::useCaseFor($session);
        $primary = $session->recordings()->where('role', RecordingRole::Primary->value)->first();
        $meta = $result->meta;
        $recordingChannels = max(1, (int) ($primary->channels ?? 1));

        $reported = $meta['audio_duration_s'] ?? null;
        $duration = match (true) {
            $provider === SttProviderKey::AssemblyAi && is_numeric($reported) && $reported > 0 => (int) round((float) $reported * 1000),
            // Groq bills the audio of each request (at least 10 s), Gemini the audio of each chunk it heard (since
            // v1.5): the driver adds up exactly what it sent.
            in_array($provider, [SttProviderKey::Groq, SttProviderKey::Gemini], true) && is_numeric($meta['billed_audio_ms'] ?? null) => (int) $meta['billed_audio_ms'],
            // Otherwise the length the check counted: what the device declared, within what its files play (at least)
            // and a day (at most).
            default => PlanLimits::recordingMs($session),
        };

        $channels = match ($provider) {
            SttProviderKey::AssemblyAi => is_numeric($meta['audio_channels'] ?? null) && $meta['audio_channels'] >= 1
                ? (int) $meta['audio_channels'] : $recordingChannels,
            // Each channel of a multichannel request is billed at the full duration.
            SttProviderKey::ElevenLabs => $recordingChannels,
            // The standard model bills one multiplexed file; MAI-Transcribe-2 is sent one file per channel.
            SttProviderKey::AzureMai => ($meta['model'] ?? null) === 'standard' ? 1 : max(1, min(2, (int) ($meta['audio_channels'] ?? 1))),
            // Soniox: one job per channel file (2), or one job for the whole file (1).
            SttProviderKey::Soniox => max(1, min(2, (int) ($meta['audio_channels'] ?? 1))),
            // Groq and Gemini: billed_audio_ms already covers every side and chunk.
            SttProviderKey::Groq, SttProviderKey::Gemini => 1,
            default => $recordingChannels,
        };

        // A transcript computed on the device (Parakeet) cost the server nothing, whatever provider it names; since v1.6
        // nor one made with the person's own key (the Free plan), kept as such.
        $ownKey = (bool) (($transcript->meta ?? [])['own_key'] ?? false);
        $billable = self::isBillable($provider) && ($meta['source'] ?? null) !== 'device' && ! $ownKey;
        $model = $ownKey ? 'own key' : ($meta['speech_model_used'] ?? $meta['model'] ?? null);

        return UsageLedgerEntry::query()->firstOrCreate(
            ['user_id' => $session->user_id, 'report_id' => self::finalReportId($transcript)],
            [
                'workspace_id' => $session->workspace_id,
                'device_id' => $session->device_id,
                'capture_session_id' => $session->id,
                'transcript_id' => $transcript->id,
                'source' => $ownKey ? UsageLedgerEntry::SOURCE_OWN_KEY : UsageLedgerEntry::SOURCE_SERVER,
                ...$this->pricing($provider, $useCase, max(0, $duration), $channels, $billable, $this->tokensCost($provider, $useCase, $meta)),
                ...(! $kept || self::minutesTaken($transcript, $billable) ? ['billed_ms' => 0] : []),
                'model' => is_string($model) ? mb_substr($model, 0, 64) : null,
                'occurred_at' => now(),
            ],
        );
    }

    /**
     * Whether a run of [$transcript] took the person's minutes already. The server runs a transcript again by itself (the
     * language forced, the heard language's own engine) and somebody presses Retry when such a run failed: each costs the
     * server, and the person pays minutes for one transcript. "Improve" makes a transcript of its own, and says what it uses.
     * A run on the person's own key or on an engine that charges nothing has its length in the ledger and took no minutes
     * (`billable` false, as PlanLimits counts), so the paid run after it takes them. [$paid] false: this run is such a one
     * itself, and its length is there once, whatever ran before.
     */
    public static function minutesTaken(Transcript $transcript, bool $paid = true): bool
    {
        // By the person and the start of the report's id: the table's own index.
        return $transcript->earlierRunCount() > 0 && UsageLedgerEntry::query()->withoutGlobalScopes()
            ->whereIn('user_id', CaptureSession::query()->withoutGlobalScopes()->whereKey($transcript->capture_session_id)->select('user_id'))
            ->where('report_id', 'like', 'final/'.$transcript->id.'/%')
            ->when($paid, fn (Builder $rows): Builder => $rows->where('billable', true))
            ->where('billed_ms', '>', 0)->exists();
    }

    /**
     * A run that failed after the engine had answered a part of it (BW-122): one side of a stereo recording, or some of
     * the pieces of a long one. The engine charges for those, so their cost is in the server's month and its US$ limit;
     * they are no minutes of the person's plan, who got no transcript for them. The run has its own row, as a finished
     * one has (finalReportId), and the run after it another.
     */
    public function recordUnfinished(Transcript $transcript, PaidAudio $paid): ?UsageLedgerEntry
    {
        $provider = $transcript->providerKey();
        $session = CaptureSession::withTrashed()->find($transcript->capture_session_id);
        if ($paid->isEmpty() || $provider === null || $session === null || (bool) (($transcript->meta ?? [])['own_key'] ?? false)) {
            return null;
        }
        [$duration, $channels] = $paid->sides() > 0 ? [PlanLimits::recordingMs($session), $paid->sides()] : [$paid->ms(), 1];

        return $this->recordUnread($transcript, $session, $provider, $duration, $channels, $paid->model());
    }

    /**
     * A run that was stopped after the engine had taken the whole recording. The engine works on and charges for it, and
     * nobody asks for its answer: counted as BudgetGuard expected it before the run, with no minutes of the person's plan.
     */
    public function recordStopped(Transcript $transcript): ?UsageLedgerEntry
    {
        $provider = $transcript->providerKey();
        $session = CaptureSession::withTrashed()->find($transcript->capture_session_id);
        if ($provider === null || $session === null || ! self::isBillable($provider) || (bool) (($transcript->meta ?? [])['own_key'] ?? false)) {
            return null;
        }

        return $this->recordUnread($transcript, $session, $provider, PlanLimits::recordingMs($session), PlanLimits::billedChannels($session, $provider));
    }

    /** One run whose words nobody got: its cost, and no minutes. Once for a run, as a finished one (finalReportId). */
    private function recordUnread(Transcript $transcript, CaptureSession $session, SttProviderKey $provider, int $duration, int $channels, ?string $model = null): UsageLedgerEntry
    {
        return UsageLedgerEntry::query()->firstOrCreate(
            ['user_id' => $session->user_id, 'report_id' => self::finalReportId($transcript)],
            [
                'workspace_id' => $session->workspace_id,
                'device_id' => $session->device_id,
                'capture_session_id' => $session->id,
                'transcript_id' => $transcript->id,
                'source' => UsageLedgerEntry::SOURCE_SERVER,
                ...$this->pricing($provider, FinalTranscriptCoordinator::useCaseFor($session), $duration, $channels),
                'billed_ms' => 0,
                'model' => $model !== null ? mb_substr($model, 0, 64) : null,
                'occurred_at' => now(),
            ],
        );
    }

    /**
     * The clips Double-check sent to a second engine for one transcript (since v1.2): `check/{transcript id}/{engine}/{time}`. A check
     * that still sends clips names its row itself ([$row]) and gives it again with the length so far: the same row, with the new sum.
     */
    public function recordCheck(Transcript $transcript, SttProviderKey $provider, int $billedMs, ?string $row = null): ?UsageLedgerEntry
    {
        $session = CaptureSession::withTrashed()->find($transcript->capture_session_id);
        if ($session === null || $billedMs <= 0) {
            return null;
        }

        // The engine is in the id: the second engine and the tie-breaker of one note may be billed in the same second.
        $id = ['user_id' => $session->user_id, 'report_id' => 'check/'.$transcript->id.'/'.$provider->value.'/'.($row ?? now()->format('YmdHis'))];
        $values = [
            'workspace_id' => $session->workspace_id,
            'device_id' => $session->device_id,
            'capture_session_id' => $session->id,
            'transcript_id' => $transcript->id,
            'source' => UsageLedgerEntry::SOURCE_SERVER,
            ...$this->pricing($provider, FinalTranscriptCoordinator::useCaseFor($session), $billedMs, 1, self::isBillable($provider)),
            'model' => 'double-check',
            'occurred_at' => now(),
        ];

        return $row === null ? UsageLedgerEntry::query()->firstOrCreate($id, $values) : UsageLedgerEntry::query()->updateOrCreate($id, $values);
    }

    /**
     * recordCheck() for a check that is still at work: what was heard is paid for, so it is worth more than its row. A row that cannot be
     * written stops nothing; the log says how much is missing, until the same row is written again with its new sum.
     */
    public function noteCheck(Transcript $transcript, SttProviderKey $provider, int $billedMs, string $row): void
    {
        try {
            $this->recordCheck($transcript, $provider, $billedMs, $row);
        } catch (Throwable $e) {
            Log::warning('The cost of a check was not written down', ['transcript' => $transcript->id, 'provider' => $provider->value, 'billed_ms' => $billedMs, 'error' => ProviderCopyEraser::reason($e)]);
        }
    }

    /**
     * A Get ready voice note (V23-14): `prep-voice/{item id}`, use case `voice_note`; its billed audio counts toward the
     * plan's transcription minutes, as a recording's does.
     */
    public function recordVoiceNote(int $userId, int $workspaceId, ?string $deviceId, string $itemId, SttProviderKey $provider, int $durationMs, int $billedMs): ?UsageLedgerEntry
    {
        return $this->recordPrepVoice($userId, $workspaceId, $deviceId, 'prep-voice/'.$itemId, 'prep-voice', $provider, $billedMs);
    }

    /**
     * Words spoken into a field of Get ready (POST /api/assist/preps/{id}/voice-words): heard as a voice note
     * and counted as one, `prep-voice-words/{ulid}` (nothing else is kept to name it by), use case `voice_note`.
     */
    public function recordVoiceWords(int $userId, int $workspaceId, ?string $deviceId, SttProviderKey $provider, int $billedMs): ?UsageLedgerEntry
    {
        return $this->recordPrepVoice($userId, $workspaceId, $deviceId, 'prep-voice-words/'.Str::ulid(), 'prep-voice-words', $provider, $billedMs);
    }

    /** What somebody said about a page after a call, heard by one engine: `page-voice/{message}/{engine}`, paid by the page's owner, use case `voice_note`. */
    public function recordPageVoice(int $userId, int $workspaceId, string $voiceId, SttProviderKey $provider, int $billedMs): ?UsageLedgerEntry
    {
        return $this->recordPrepVoice($userId, $workspaceId, null, 'page-voice/'.$voiceId.'/'.$provider->value, 'page-voice', $provider, $billedMs);
    }

    private function recordPrepVoice(int $userId, int $workspaceId, ?string $deviceId, string $reportId, string $model, SttProviderKey $provider, int $billedMs): ?UsageLedgerEntry
    {
        if ($billedMs <= 0) {
            return null;
        }

        return UsageLedgerEntry::query()->firstOrCreate(
            ['user_id' => $userId, 'report_id' => $reportId],
            [
                'workspace_id' => $workspaceId,
                'device_id' => $deviceId,
                'source' => UsageLedgerEntry::SOURCE_SERVER,
                ...$this->pricing($provider, SttUseCase::VoiceNote, $billedMs, 1),
                'model' => $model,
                'occurred_at' => now(),
            ],
        );
    }

    /**
     * `final/{transcript id}/{provider job}` (or `a{run}` for providers without job ids, counted over every start of the
     * transcript: Transcript::runNumber). The `/` keeps server rows
     * out of the device report-id alphabet, so a device can never claim one; long job ids are hashed to fit 64 chars.
     */
    public static function finalReportId(Transcript $transcript): string
    {
        $job = $transcript->provider_job_id;
        $suffix = match (true) {
            $job === null || $job === '' => 'a'.$transcript->runNumber(),
            strlen($job) <= 30 && preg_match('/^[A-Za-z0-9._:-]+$/', $job) === 1 => $job,
            default => 'h'.substr(hash('sha256', $job), 0, 29),
        };

        return 'final/'.$transcript->id.'/'.$suffix;
    }

    /**
     * What a finished Gemini run cost by the tokens Google reported, on the model that wrote it and at today's price; null
     * when the price table holds a price of the super admin's own, or no tokens were reported (then the hour counts).
     *
     * @param  array<string, mixed>  $meta  the transcript's
     */
    private function tokensCost(SttProviderKey $provider, SttUseCase $useCase, array $meta): ?float
    {
        if ($provider !== SttProviderKey::Gemini || ! is_array($meta['tokens'] ?? null) || ! is_string($meta['model'] ?? null)
            || ! GeminiPrices::follows($this->settings->enteredPrice($provider, $useCase))) {
            return null;
        }

        return GeminiPrices::ofTokens($meta['model'], $meta['tokens']);
    }

    /**
     * [$cost]: what the run cost when that is known, whatever length it was given; the hour's price is then the one it
     * comes to.
     *
     * @return array{use_case: string, provider: string, duration_ms: int, channels: int, billed_ms: int,
     *     unit_price_usd: float, cost_usd: float, billable: bool}
     */
    private function pricing(SttProviderKey $provider, SttUseCase $useCase, int $durationMs, int $channels, ?bool $billable = null, ?float $cost = null): array
    {
        $billable ??= self::isBillable($provider);
        $billed = $durationMs * $channels;
        $price = match (true) {
            ! $billable => 0.0,
            // Under a second it would be no price an hour, and too long for its column.
            $cost !== null && $billed >= 1000 => $cost / ($billed / self::MS_PER_HOUR),
            default => $this->settings->priceFor($provider, $useCase),
        };

        return [
            'use_case' => $useCase->value,
            'provider' => $provider->value,
            'duration_ms' => $durationMs,
            'channels' => $channels,
            'billed_ms' => $billed,
            'unit_price_usd' => round($price, 4),
            'cost_usd' => round($billable && $cost !== null ? $cost : $billed / self::MS_PER_HOUR * $price, 6),
            'billable' => $billable,
        ];
    }

    /**
     * Remembers the model a recording's grant named, for the reports that follow: [$named] is the address of the stream
     * with its `speech_model` (AssemblyAI) or the model itself (Soniox names it in the first message). One for each engine
     * and use case, as captions can move to another engine in the middle of a call. Six hours, longer than a recording's
     * longest stream.
     */
    public static function rememberStreamingModel(string $provider, string $sessionId, mixed $named, SttUseCase $useCase = SttUseCase::LiveCaptions): void
    {
        if (is_string($named) && str_contains($named, '://')) {
            parse_str((string) parse_url($named, PHP_URL_QUERY), $query);
            $named = $query['speech_model'] ?? null;
        }
        if (is_string($named) && $named !== '') {
            $known = Cache::get('stt-granted-model:'.$sessionId);
            Cache::put('stt-granted-model:'.$sessionId, [...(is_array($known) ? $known : []), $provider.':'.$useCase->value => mb_substr($named, 0, 64)], now()->addHours(6));
        }
    }

    /** Forgets it: the call is gone and nothing of it stays, its id included (App\Services\UnsavedCalls). */
    public static function forgetStreamingModel(string $sessionId): void
    {
        Cache::forget('stt-granted-model:'.$sessionId);
    }

    /** The model this engine was granted with for the recording, when this server remembers it. */
    private static function grantedStreamingModel(SttProviderKey $provider, ?string $sessionId, SttUseCase $useCase): ?string
    {
        $known = $sessionId === null ? null : Cache::get('stt-granted-model:'.$sessionId);
        // Until this release only AssemblyAI's was kept, as the name alone: a call that runs while the server is updated.
        if (is_string($known)) {
            return $provider === SttProviderKey::AssemblyAi ? $known : null;
        }

        return is_array($known) ? $known[$provider->value.':'.$useCase->value] ?? null : null;
    }

    /** The streaming model configured when the report arrived (informational), when no grant of the recording says. */
    private function streamingModel(SttProviderKey $provider): ?string
    {
        $model = match ($provider) {
            SttProviderKey::AssemblyAi => AssemblyAiDriver::storedStreamingModel($this->settings->get('assemblyai.streaming_model')),
            SttProviderKey::ElevenLabs => $this->settings->get('elevenlabs.realtime_model_id'),
            SttProviderKey::Soniox => SonioxFallback::model(),
            default => null,
        };

        return is_string($model) && $model !== '' ? mb_substr($model, 0, 64) : null;
    }

    /** `ended_at` decides the month: defaults to now, clamped to [now - 35 days, now + 5 minutes]. */
    private function clampedEnd(?string $endedAt): Carbon
    {
        $now = now()->utc();
        if ($endedAt === null || $endedAt === '') {
            return $now;
        }
        $at = Carbon::parse($endedAt)->utc();
        $earliest = $now->copy()->subDays(self::MAX_REPORT_AGE_DAYS);
        $latest = $now->copy()->addMinutes(self::MAX_REPORT_LEAD_MINUTES);

        return $at->lt($earliest) ? $earliest : ($at->gt($latest) ? $latest : $at);
    }
}
