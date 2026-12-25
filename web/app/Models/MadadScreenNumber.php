<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One week of one language: what people saw of the key facts in their calls (App\Services\Madad\CallNumbers). Counts only,
 * and nobody's, as MadadNumber.
 *
 * @property int $id
 * @property Carbon $week the week's Monday
 * @property string $language
 * @property int $clear
 * @property int $marked
 * @property int $question
 * @property int $unchecked
 * @property int $clear_checked
 * @property int $clear_wrong
 * @property int $red_lines
 * @property int $red_gone_6000
 * @property int $speech_ms
 */
class MadadScreenNumber extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['week' => 'immutable_date'];
    }
}
