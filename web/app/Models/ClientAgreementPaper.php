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
 * The PDF of one version of a page after a call that everybody said yes to (App\Services\Madad\Papers\AgreedPapers). It is made
 * once, never changed, and goes only with its agreement.
 *
 * @property string $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $client_id
 * @property string $agreement_id version 1 of the page
 * @property int $version
 * @property string $sha256 of the file
 * @property string $mark_hash the SHA-256 of the mark that stands in the file
 * @property string $file the PDF
 * @property Carbon $created_at
 */
class ClientAgreementPaper extends Model
{
    use BelongsToClient, BelongsToWorkspace, HasUlids, OwnedByMaker;

    public const UPDATED_AT = null;

    protected $fillable = ['workspace_id', 'user_id', 'client_id', 'agreement_id', 'version', 'sha256', 'mark_hash', 'file'];

    protected $hidden = ['mark_hash', 'file'];

    protected static function booted(): void
    {
        $never = static fn (): never => throw new LogicException('The PDF of an agreed page is made once and never changed.');
        static::updating($never);
        static::deleting($never);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['version' => 'integer', 'file' => 'encrypted'];
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    protected static function projectLinks(): array
    {
        return ['agreement_id' => ['client_agreements', ['client_id' => 'client_id']]];
    }
}
