<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One week of one engine in one language and one job (App\Services\Madad\CallNumbers). Counts only: it belongs to nobody,
 * so it has no workspace and no person, and nothing in it says whose calls were counted.
 *
 * @property int $id
 * @property Carbon $week the week's Monday
 * @property string $language
 * @property string $engine
 * @property string $job
 * @property int $asked
 * @property int $right
 * @property int $wrong
 * @property int $tries
 * @property int $no_timeout
 * @property int $no_rate_limited
 * @property int $no_auth
 * @property int $no_refused
 * @property int $no_network
 * @property int $no_bad_answer
 * @property int $no_cannot_tell
 * @property int $no_other
 * @property int $within_1200
 * @property int $within_2500
 * @property int $within_6000
 * @property int $sound_ms
 * @property int $cost_micro_usd
 * @property int $final_checked
 * @property int $final_same
 */
class MadadNumber extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['week' => 'immutable_date'];
    }
}
