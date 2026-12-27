<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToClient;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\OwnedByMaker;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * How one person signed one version of an agreement (App\Services\Madad\Signing\Signatures). Only ever added: it is never changed,
 * and it goes only with its agreement.
 *
 * @property string $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $client_id
 * @property string $agreement_id
 * @property int $version
 * @property string $person
 * @property string $press the SHA-256 of the seal, and the name of the press in the chain of the page
 * @property string $seal its exact text
 * @property Carbon $created_at
 */
class ClientAgreementSignature extends Model
{
    use BelongsToClient, BelongsToWorkspace, HasUlids, OwnedByMaker;

    public const UPDATED_AT = null;

    protected $fillable = ['workspace_id', 'user_id', 'client_id', 'agreement_id', 'version', 'person', 'press', 'seal'];

    protected $hidden = ['seal'];

    protected static function booted(): void
    {
        $never = static fn (): never => throw new LogicException('A signature is never changed and never taken out.');
        static::updating($never);
        static::deleting($never);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['version' => 'integer', 'seal' => 'encrypted'];
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    protected static function projectLinks(): array
    {
        return ['agreement_id' => ['client_agreements', ['client_id' => 'client_id']]];
    }
}
