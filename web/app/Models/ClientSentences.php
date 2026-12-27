<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToClient;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\HasFixedValues;
use App\Models\Concerns\OwnedByMaker;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One question for the sentences before a call, and what was kept of its answer. The row is made before the question is sent.
 * The words are encrypted. Read and written behind the door of the project's facts only.
 *
 * @property string $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $client_id
 * @property string $mark what they were made from (App\Services\Madad\Pack\Sentences)
 * @property string $state writing | written
 * @property list<array{n: int, en: string, ar: string, ur: string}>|null $items null: no answer yet
 * @property Carbon $created_at when it was asked
 */
class ClientSentences extends Model
{
    use BelongsToClient, BelongsToWorkspace, HasFixedValues, HasUlids, OwnedByMaker;

    public const STATES = ['writing', 'written'];

    protected $table = 'client_sentences';

    protected $fillable = ['workspace_id', 'user_id', 'client_id', 'mark', 'state', 'items'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['items' => 'encrypted:array'];
    }

    /** @return array<string, list<string>> */
    protected static function fixedValues(): array
    {
        return ['state' => self::STATES];
    }
}
