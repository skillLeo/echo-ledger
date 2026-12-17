<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What a person wrote with "Send feedback" (PR-H09, docs/API.md `POST /api/v1/feedback`): an idea, a problem or
 * anything else, from an app (its device's platform and version) or the console (`web`). The words are encrypted and
 * read only by staff on Admin › Feedback, who mark them read or delete them. It goes at once with its person.
 *
 * @property string $id
 * @property int $user_id
 * @property int|null $workspace_id
 * @property string|null $device_id
 * @property string $platform
 * @property string|null $app_version
 * @property string $kind
 * @property string $message
 * @property Carbon|null $read_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 */
class AppFeedback extends Model
{
    use HasUlids;

    protected $table = 'app_feedback';

    /** The kinds a person picks, and how staff read them. */
    public const KINDS = ['idea' => 'Idea', 'problem' => 'Problem', 'other' => 'Other'];

    /** Where it came from, and how staff read it. */
    public const PLATFORMS = ['android' => 'Android', 'ios' => 'iPhone', 'windows' => 'Windows', 'macos' => 'Mac', 'linux' => 'Linux', 'web' => 'Web'];

    public const MESSAGE_MAX = 2000;

    public const VERSION_MAX = 40;

    protected $fillable = ['user_id', 'workspace_id', 'device_id', 'platform', 'app_version', 'kind', 'message'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['message' => 'encrypted', 'read_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime'];
    }
}
