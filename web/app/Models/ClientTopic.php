<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToClient;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\HasFixedValues;
use App\Models\Concerns\OwnedByMaker;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * What a file's facts are about (the website price, the first payment, the delivery date), named in the three
 * languages of the screens. Facts point to it; "the deal" is worked out per topic. A name the AI gave waits until the
 * person confirms or renames it.
 *
 * @property string $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $client_id
 * @property string $slug made by code from the name; one per file
 * @property string $kind one of ClientFact::KINDS
 * @property array<string, string> $names by language: en, ar, ur
 * @property array<string, list<string>>|null $words the words people use for it, by language
 * @property Carbon|null $asked_at when "Two prices. Which one is right?" was last asked about it
 * @property Carbon|null $answered_at when the person last said what is right: Right, Fix, one of two, Not important
 * @property string $made_by code | ai | user
 * @property Carbon|null $confirmed_at when the person confirmed or renamed it
 * @property Carbon $created_at
 */
class ClientTopic extends Model
{
    use BelongsToClient, BelongsToWorkspace, HasFixedValues, HasUlids, OwnedByMaker;

    public const MADE_BY = ['code', 'ai', 'user'];

    protected $fillable = ['workspace_id', 'user_id', 'client_id', 'slug', 'kind', 'names', 'words', 'asked_at', 'answered_at', 'made_by', 'confirmed_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['names' => 'array', 'words' => 'array', 'asked_at' => 'datetime', 'answered_at' => 'datetime', 'confirmed_at' => 'datetime'];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return HasMany<ClientFact, $this> */
    public function facts(): HasMany
    {
        return $this->hasMany(ClientFact::class, 'topic_id');
    }

    /** @return BelongsToMany<self, $this> the topics this one holds ("everything" = the website and the app) */
    public function covers(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'client_topic_covers', 'topic_id', 'covered_topic_id');
    }

    /** Makes this topic hold [$inner], a topic of the same file. */
    public function cover(self $inner): void
    {
        if ($inner->client_id !== $this->client_id || $inner->user_id !== $this->user_id || $inner->is($this)) {
            throw new LogicException('A topic holds only other topics of its own file.');
        }
        $this->covers()->syncWithoutDetaching([$inner->id]);
    }

    /** @return array<string, list<string>> */
    protected static function fixedValues(): array
    {
        return ['kind' => ClientFact::KINDS, 'made_by' => self::MADE_BY];
    }
}
