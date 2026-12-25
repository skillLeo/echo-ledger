<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One answer to a live session's key (App\Services\Usage\LiveTokenAnswers): given or why not, and the app that asked.
 * No person, device or words: `account` is a keyed hash that only tells accounts apart.
 *
 * @property int $id
 * @property Carbon $answered_at
 * @property string $kind captions, dictation, practice or translate
 * @property string $outcome granted, or a refusal: reports_all, hourly, open, monthly, busy, other
 * @property string|null $platform
 * @property string|null $app_version
 * @property string $account
 * @property bool $paid
 */
final class LiveTokenAnswer extends Model
{
    use MassPrunable;

    /** Days an answer is kept: enough to compare a release day with the days before it. */
    public const KEEP_DAYS = 7;

    public $timestamps = false;

    protected $fillable = ['answered_at', 'kind', 'outcome', 'platform', 'app_version', 'account', 'paid'];

    /**
     * Answers older than KEEP_DAYS (the daily `model:prune`).
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return self::query()->where('answered_at', '<', now()->subDays(self::KEEP_DAYS));
    }

    protected function casts(): array
    {
        return ['answered_at' => 'datetime', 'paid' => 'boolean'];
    }
}
