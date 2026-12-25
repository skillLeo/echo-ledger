<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One week of one check in one language: how often it spoke and what people did with its cards
 * (App\Services\Madad\CheckSwitches). Counts only, and nobody's, as MadadNumber.
 *
 * @property int $id
 * @property Carbon $week the week's Monday
 * @property string $language
 * @property int $check 1 to 9
 * @property int $calls calls in which it came
 * @property int $calls_wrong calls in which somebody said that it was wrong, at most one of each person
 * @property int $shown
 * @property int $not_important
 * @property int $wrong
 * @property int $closed
 * @property int $answered
 * @property int $expired
 * @property int $taken_back
 */
class MadadCheckNumber extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['week' => 'immutable_date'];
    }
}
