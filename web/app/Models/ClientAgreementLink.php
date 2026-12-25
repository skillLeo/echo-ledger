<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\OwnedByMaker;
use App\Services\Madad\AgreementLinks;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A link to the page where a client says whether an agreement is right (AgreementLinks). Only the SHA-256 of its secret is
 * stored; the address is given once. It goes with its project.
 *
 * @property string $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $client_id
 * @property string $agreement_id the agreement's first version, as plain text
 * @property string $token_hash
 * @property Carbon $last_sent_at
 * @property Carbon|null $last_answer_at
 * @property Carbon $ends_at
 * @property Carbon|null $withdrawn_at
 * @property Carbon $created_at
 */
class ClientAgreementLink extends Model
{
    use BelongsToWorkspace, HasUlids, OwnedByMaker;

    protected $fillable = ['workspace_id', 'user_id', 'client_id', 'agreement_id', 'token_hash', 'last_sent_at', 'last_answer_at', 'ends_at', 'withdrawn_at'];

    protected $hidden = ['token_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['last_sent_at' => 'datetime', 'last_answer_at' => 'datetime', 'ends_at' => 'datetime', 'withdrawn_at' => 'datetime'];
    }

    public function isOpen(): bool
    {
        return $this->withdrawn_at === null && $this->ends_at->isFuture();
    }

    /** @return HasMany<ClientAgreementAnswer, $this> */
    public function answers(): HasMany
    {
        return $this->hasMany(ClientAgreementAnswer::class, 'link_id');
    }
}
