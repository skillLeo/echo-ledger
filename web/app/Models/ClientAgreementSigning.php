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
 * What an agreement to sign was made from (App\Services\Madad\Signing\AgreementMaker), and the one address that its code goes to.
 *
 * @property string $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $client_id
 * @property string $agreement_id version 1 of the agreement
 * @property string $source_id version 1 of the confirmed page
 * @property int $source_version
 * @property array{people: array<string, array{name: string, company: string, city: string}>, sentences: array<string, int>} $details
 * @property string $mail where the other person gets the code; only the owner gives or changes it
 * @property Carbon $created_at
 */
class ClientAgreementSigning extends Model
{
    use BelongsToClient, BelongsToWorkspace, HasUlids, OwnedByMaker;

    protected $fillable = ['workspace_id', 'user_id', 'client_id', 'agreement_id', 'source_id', 'source_version', 'details', 'mail'];

    protected $hidden = ['details', 'mail'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['source_version' => 'integer', 'details' => 'encrypted:array', 'mail' => 'encrypted'];
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    protected static function projectLinks(): array
    {
        return ['agreement_id' => ['client_agreements', ['client_id' => 'client_id']]];
    }
}
