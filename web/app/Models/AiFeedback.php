<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A person's word on one AI answer (PR-H08, docs/API.md `POST /api/v1/ai-feedback`): a thumbs up or down, a report
 * of a bad answer with its reason and an optional note, or both. Where it was (Ask, Call Assistant or a practice
 * interview) and which app sent it. The note and the answer's text are encrypted and read only by staff on Admin →
 * Reported answers; nothing here is used to train a model. Kept 90 days from when it was sent, then pruned by
 * `model:prune` (scheduled for this model on its own in routes/console.php); it goes at once with its person.
 *
 * @property string $id
 * @property int $user_id
 * @property string $surface
 * @property string|null $rating
 * @property string|null $reason
 * @property string|null $note
 * @property string|null $answer_excerpt
 * @property string $client
 * @property Carbon|null $reviewed_at
 * @property int|null $reviewed_by
 * @property Carbon $created_at
 * @property-read User $user
 * @property-read User|null $reviewer
 */
class AiFeedback extends Model
{
    use HasUlids, MassPrunable;

    protected $table = 'ai_feedback';

    public const UPDATED_AT = null;

    /** Where the answer was, and how staff read it. */
    public const SURFACES = ['ask' => 'Ask', 'live_assist' => 'Call Assistant', 'practice' => 'Practice'];

    public const RATINGS = ['up', 'down'];

    /** Why an answer was reported, and how staff read it. */
    public const REASONS = ['wrong' => 'Wrong', 'harmful' => 'Harmful', 'offensive' => 'Offensive', 'other' => 'Other'];

    /** The app that sent it, and how staff read it. */
    public const CLIENTS = ['desktop' => 'Computer', 'android' => 'Phone', 'web' => 'Web'];

    public const NOTE_MAX = 500;

    public const EXCERPT_MAX = 2000;

    /** Days a row is kept after it was sent (the Privacy Policy says so). */
    public const KEEP_DAYS = 90;

    protected $fillable = ['user_id', 'surface', 'rating', 'reason', 'note', 'answer_excerpt', 'client'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * Reports only (a reason was given), not ratings alone.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeReports(Builder $query): Builder
    {
        return $query->whereNotNull('reason');
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(self::KEEP_DAYS));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['note' => 'encrypted', 'answer_excerpt' => 'encrypted', 'reviewed_at' => 'datetime', 'created_at' => 'datetime'];
    }
}
