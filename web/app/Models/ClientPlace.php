<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToClient;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\OwnedByMaker;
use App\Services\Madad\Places;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Where the person of a file is, as our user said it with one tap, for the days off and the clock on their side. One row
 * for a file; without a country our user was asked and said nothing (or took it away), and is not asked again. Read and
 * written through App\Services\Madad\Where only.
 *
 * @property string $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $client_id
 * @property string|null $country two letters
 * @property string|null $city its id in the list of cities
 * @property Carbon $updated_at
 */
class ClientPlace extends Model
{
    use BelongsToClient, BelongsToWorkspace, HasUlids, OwnedByMaker;

    protected $fillable = ['client_id', 'country', 'city'];

    protected static function booted(): void
    {
        static::saving(function (self $place): void {
            if (($place->country !== null || $place->city !== null) && ($place->country === null || Places::find($place->country, $place->city) === null)) {
                throw new LogicException('ClientPlace needs a country that exists, and a city of that country.');
            }
        });
    }
}
