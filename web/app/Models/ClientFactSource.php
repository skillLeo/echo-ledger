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
 * One call, voice note or file of a project, and whether it was read for facts. A call that is newer than the deal and
 * not read yet may hold a change, so there is no deal while it waits. Fixed words and counts only: nothing of what was
 * said.
 *
 * @property string $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $client_id
 * @property string $source_type one of SOURCES
 * @property string|null $capture_session_id
 * @property string|null $client_file_id
 * @property string|null $transcript_id the transcript that was read; null when it is gone
 * @property string $state one of STATES
 * @property string|null $reason why it failed or was skipped, a fixed word
 * @property string|null $text_hash keyed hash of the text that was read
 * @property string|null $my_speaker the speaker label that is the person, in a recording with one channel
 * @property string|null $reader the number reader's version
 * @property string|null $prompt the instruction's version
 * @property int $kept
 * @property array<string, int>|null $dropped how many the gates threw away, by reason
 * @property int $tries
 * @property int $parts how many parts of a long call or paper are read, while others follow
 * @property int|null $pages of a paper: so many were counted, and so many may be read; 0: none before they are counted and the person saw the price
 * @property Carbon|null $happened_at when it was said or written
 * @property Carbon|null $read_at
 */
class ClientFactSource extends Model
{
    use BelongsToClient, BelongsToWorkspace, HasFixedValues, HasUlids, OwnedByMaker;

    public const SOURCES = ['call', 'voice_note', 'document'];

    public const STATES = ['waiting', 'reading', 'read', 'failed', 'skipped'];

    protected $fillable = [
        'workspace_id', 'user_id', 'client_id', 'source_type', 'capture_session_id', 'client_file_id', 'transcript_id', 'state', 'reason',
        'text_hash', 'my_speaker', 'reader', 'prompt', 'kept', 'dropped', 'tries', 'parts', 'pages', 'happened_at', 'read_at',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['state' => 'waiting', 'kept' => 0, 'tries' => 0, 'parts' => 0];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['kept' => 'integer', 'dropped' => 'array', 'tries' => 'integer', 'parts' => 'integer', 'pages' => 'integer', 'happened_at' => 'datetime', 'read_at' => 'datetime'];
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    protected static function projectLinks(): array
    {
        return [
            'capture_session_id' => ['capture_sessions', ['client_id' => 'client_id', 'user_id' => 'user_id']],
            'client_file_id' => ['client_files', ['client_id' => 'client_id', 'user_id' => 'user_id']],
            'transcript_id' => ['transcripts', ['capture_session_id' => 'capture_session_id']],
        ];
    }

    /** @return array<string, list<string>> */
    protected static function fixedValues(): array
    {
        return ['source_type' => self::SOURCES, 'state' => self::STATES];
    }
}
