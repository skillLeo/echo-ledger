<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $client_id
 * @property string $term
 * @property Carbon|null $added_in_call_at when our user added it as a name in a call
 */
class ClientKeyterm extends Model
{
    protected $fillable = ['client_id', 'term', 'added_in_call_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['added_in_call_at' => 'datetime'];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    protected static function booted(): void
    {
        // Touch the client so device keyterm caches (clients.updated_at) refresh.
        static::saved(fn (ClientKeyterm $k) => $k->client?->touch());
        static::deleted(fn (ClientKeyterm $k) => $k->client?->touch());
    }
}
