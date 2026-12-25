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
use Illuminate\Support\Carbon;

/**
 * One of the person's own rules for a file ("not below 4,500 SAR", "never on Fridays"), private by default: shown to
 * them only, never on a shared page, in an export for others or in a sentence. Rules have their own table, so no
 * query of facts can ever return one. The words and the value are encrypted.
 *
 * @property string $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $client_id
 * @property string|null $topic_id null = about the whole file
 * @property string $kind one of ClientFact::KINDS
 * @property string $op at_least | at_most | never
 * @property array<string, mixed>|null $value what the number reader found in the person's words
 * @property string $text the words the person typed
 * @property bool $private
 * @property string|null $language
 * @property string|null $reader
 * @property Carbon $created_at
 */
class ClientRule extends Model
{
    use BelongsToClient, BelongsToWorkspace, HasFixedValues, HasUlids, OwnedByMaker;

    public const OPS = ['at_least', 'at_most', 'never'];

    protected $fillable = ['workspace_id', 'user_id', 'client_id', 'topic_id', 'kind', 'op', 'value', 'text', 'private', 'language', 'reader'];

    /** @var array<string, mixed> */
    protected $attributes = ['private' => true];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['value' => 'encrypted:array', 'text' => 'encrypted', 'private' => 'boolean'];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<ClientTopic, $this> */
    public function topic(): BelongsTo
    {
        return $this->belongsTo(ClientTopic::class, 'topic_id');
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    protected static function projectLinks(): array
    {
        return ['topic_id' => ['client_topics', ['client_id' => 'client_id']]];
    }

    /** @return array<string, list<string>> */
    protected static function fixedValues(): array
    {
        return ['kind' => ClientFact::KINDS, 'op' => self::OPS];
    }
}
