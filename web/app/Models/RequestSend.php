<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One send on a request link's message page (docs/API.md "Request messages", since 2.0.0-cc): made after the anti-bot
 * check, it holds the uploads of one message until its submission. Only the SHA-256 of its token is stored.
 *
 * @property string $id
 * @property string $request_link_id
 * @property string $token_hash
 * @property Carbon $expires_at
 * @property Carbon $created_at
 * @property-read RequestLink $link
 */
class RequestSend extends Model
{
    use HasUlids;

    protected $fillable = ['request_link_id', 'token_hash', 'expires_at'];

    protected $hidden = ['token_hash'];

    /** @return BelongsTo<RequestLink, $this> */
    public function link(): BelongsTo
    {
        return $this->belongsTo(RequestLink::class, 'request_link_id')->withoutGlobalScopes();
    }

    /** @return HasMany<RequestUpload, $this> */
    public function uploads(): HasMany
    {
        return $this->hasMany(RequestUpload::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }
}
