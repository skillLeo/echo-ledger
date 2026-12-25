<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\OwnedByMaker;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A captioned call that got a ticket (App\Services\Madad\CallTicket). Ids and numbers only: no name, title or word.
 *
 * @property string $capture_session_id
 * @property int $user_id
 * @property int $tickets how many tickets it got: the number of the newest one
 * @property list<string>|null $rights what its newest ticket allows
 * @property string|null $client_id the file chosen for the call
 * @property int $file_version which choice of a file it is, from 1
 * @property int $held_cents US cents held back for it, while it may still spend them
 * @property Carbon|null $ticket_ends_at when its newest ticket runs out
 * @property int $checks_came one bit for each check that came in it, 0 again a day after its last ticket (App\Services\Madad\CallNumbers)
 * @property int $checks_wrong one bit for each check that somebody called wrong in it, 0 again at the same time
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class MadadCall extends Model
{
    use BelongsToWorkspace, OwnedByMaker;

    protected $primaryKey = 'capture_session_id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['capture_session_id', 'workspace_id', 'user_id', 'tickets', 'rights', 'client_id', 'file_version', 'held_cents', 'ticket_ends_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['tickets' => 'integer', 'rights' => 'array', 'file_version' => 'integer', 'held_cents' => 'integer', 'ticket_ends_at' => 'datetime',
            'checks_came' => 'integer', 'checks_wrong' => 'integer'];
    }
}
