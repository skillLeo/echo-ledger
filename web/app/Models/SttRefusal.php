<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Carbon;

/**
 * How many live sessions AssemblyAI refused on one day, of one kind, from one source (ADM-01; App\Stt\SttRefusals).
 * Counts only: no provider text, no audio, nothing about a person.
 *
 * @property int $id
 * @property Carbon $day
 * @property string $kind no_credit | bad_key | too_many | other
 * @property string $source captions | live_translate | assist | dictation | phone
 * @property string $reporter app | server
 * @property int $total
 * @property Carbon $last_at
 */
class SttRefusal extends Model
{
    use Prunable;

    /** Days the counts are kept. */
    public const KEEP_DAYS = 90;

    protected $fillable = ['day', 'kind', 'source', 'reporter', 'total', 'last_at'];

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('day', '<', now()->subDays(self::KEEP_DAYS)->toDateString());
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['day' => 'date', 'total' => 'integer', 'last_at' => 'datetime'];
    }
}
