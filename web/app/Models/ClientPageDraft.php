<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToClient;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\HasFixedValues;
use App\Models\Concerns\OwnedByMaker;
use App\Services\Madad\Agreed\Draft\OftenForgotten;
use App\Services\Madad\Agreed\Draft\PageLines;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A page after a call while it is prepared (App\Services\Madad\PageDrafts, the only door to it). The words are encrypted, and only
 * their owner sees them: nothing of this row goes to the other side.
 *
 * @phpstan-import-type Draft from PageLines
 * @phpstan-import-type Row from PageLines
 * @phpstan-import-type Question from OftenForgotten
 *
 * @phpstan-type DraftBody array{lines: list<Draft>, left_out: list<Row>, not_said: list<Question>, now: array{0: string, 1: string}, changed: list<string>, voice?: string|null}
 *
 * @property string $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $client_id
 * @property string $capture_session_id
 * @property string $state waiting | written | ready | failed
 * @property string|null $reason
 * @property string $languages
 * @property int $tries
 * @property int $rounds
 * @property string|null $text_hash
 * @property DraftBody|null $body
 * @property Carbon $wanted_at
 * @property Carbon|null $busy_at
 */
class ClientPageDraft extends Model
{
    use BelongsToClient, BelongsToWorkspace, HasFixedValues, HasUlids, OwnedByMaker;

    public const STATES = ['waiting', 'written', 'ready', 'failed'];

    protected $fillable = ['workspace_id', 'user_id', 'client_id', 'capture_session_id', 'state', 'reason', 'languages', 'tries', 'rounds', 'text_hash', 'body', 'wanted_at', 'busy_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['body' => 'encrypted:array', 'tries' => 'integer', 'rounds' => 'integer', 'wanted_at' => 'datetime', 'busy_at' => 'datetime'];
    }

    /** @return array<string, list<string>> */
    protected static function fixedValues(): array
    {
        return ['state' => self::STATES];
    }
}
