<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SttUseCase;
use App\Models\Concerns\BelongsToWorkspace;
use App\Services\Assist\PracticeSpeech;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One billable (or explicitly non-billable) use of a speech provider (docs/API.md "Usage and monthly limit").
 * Rows are written by POST /api/usage (source `device`) and when a final transcript completes (source `server`).
 *
 * @property string $id
 * @property int $user_id
 * @property string|null $device_id
 * @property string|null $capture_session_id
 * @property string|null $transcript_id
 * @property string $source
 * @property string $report_id
 * @property string $use_case
 * @property string $provider
 * @property string|null $model
 * @property int $duration_ms
 * @property int $channels
 * @property int $billed_ms
 * @property int|null $input_tokens Claude requests (since v1.5): tokens read
 * @property int|null $output_tokens Claude requests (since v1.5): tokens written
 * @property string $unit_price_usd
 * @property string $cost_usd
 * @property bool $billable
 * @property Carbon $occurred_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class UsageLedgerEntry extends Model
{
    use BelongsToWorkspace, HasUlids, Prunable;

    public const SOURCE_DEVICE = 'device';

    public const SOURCE_SERVER = 'server';

    /** Since v1.6: a final transcript made with the person's own key (the Free plan): never billed to the server. */
    public const SOURCE_OWN_KEY = 'own_key';

    /** What only a live stream is used for: a final transcript has a use case of its own. */
    private const LIVE_USE_CASES = [
        SttUseCase::LiveCaptions->value, SttUseCase::Dictation->value, SttUseCase::GameTranslate->value, SttUseCase::WatchTranslate->value,
        PracticeSpeech::USE_CASE,
    ];

    /**
     * Whether a row is of a live stream, and no final transcript. The device reports its streams; since 2.3 the server
     * writes such a row itself too, for one the device did not report (SttGrants::chargeExpired, CaptionTime).
     */
    public static function isLive(string $source, string $useCase): bool
    {
        return $source === self::SOURCE_DEVICE || in_array($useCase, self::LIVE_USE_CASES, true);
    }

    /** Rows are kept a little over a year, long enough to compare a month with the same month last year. */
    public const RETENTION_DAYS = 400;

    protected $table = 'usage_ledger';

    protected $fillable = [
        'workspace_id', 'user_id', 'device_id', 'capture_session_id', 'transcript_id', 'source', 'report_id', 'use_case', 'provider',
        'model', 'duration_ms', 'channels', 'billed_ms', 'input_tokens', 'output_tokens', 'unit_price_usd', 'cost_usd', 'billable', 'occurred_at', 'client_id',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<CaptureSession, $this> */
    public function captureSession(): BelongsTo
    {
        return $this->belongsTo(CaptureSession::class)->withTrashed();
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(self::RETENTION_DAYS));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'duration_ms' => 'integer',
            'channels' => 'integer',
            'billed_ms' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'unit_price_usd' => 'decimal:4',
            'cost_usd' => 'decimal:6',
            'billable' => 'boolean',
            'occurred_at' => 'datetime',
        ];
    }
}
