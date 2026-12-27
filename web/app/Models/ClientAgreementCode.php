<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToClient;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\OwnedByMaker;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A code of six digits that was sent to somebody who signs (App\Services\Madad\Signing\SignCodes). The digits are not in it: only a
 * keyed mark, which nobody can turn back into them without the key of the server.
 *
 * @property string $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $client_id
 * @property string $agreement_id
 * @property string $person
 * @property string $mark
 * @property string $meant_for the text it is for and the address it went to, as a keyed mark too
 * @property int $tries wrong ones
 * @property Carbon $ends_at
 * @property Carbon|null $used_at
 * @property Carbon $created_at
 */
class ClientAgreementCode extends Model
{
    use BelongsToClient, BelongsToWorkspace, HasUlids, OwnedByMaker;

    public const UPDATED_AT = null;

    protected $fillable = ['workspace_id', 'user_id', 'client_id', 'agreement_id', 'person', 'mark', 'meant_for', 'tries', 'ends_at', 'used_at'];

    protected $hidden = ['mark', 'meant_for'];

    /** @var array<string, mixed> */
    protected $attributes = ['tries' => 0];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['tries' => 'integer', 'ends_at' => 'datetime', 'used_at' => 'datetime'];
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    protected static function projectLinks(): array
    {
        return ['agreement_id' => ['client_agreements', ['client_id' => 'client_id']]];
    }
}
