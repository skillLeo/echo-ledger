<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\OwnedByMaker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A captioned call that got a ticket (App\Services\Madad\CallTicket). Ids and numbers only: no name, title or word. It
 * outlives its recording, so that what the call spent is booked; then the daily `model:prune` takes it.
 *
 * @property string $capture_session_id
 * @property int $user_id
 * @property int $tickets how many tickets it got: the number of the newest one
 * @property list<string>|null $rights what its newest ticket allows
 * @property array{me: string|null, them: string|null}|null $langs the language of each side, as its newest ticket was asked for; null: from before this was kept
 * @property string|null $client_id the file chosen for the call
 * @property int $file_version which choice of a file it is, from 1
 * @property int|null $file_chosen_ms when a file was chosen last, in ms of the server's clock, also by a move on the website that left this row as it was; null: before this was kept
 * @property int $held_cents US cents held back for it, while it may still spend them
 * @property int|null $live_cents the most its checks can have cost, by all its tickets; null before 28 December 2026
 * @property int|null $translator_cents US cents held back beside `held_cents` for its translator; null: it is paid with the money of the call
 * @property Carbon|null $ticket_ends_at when its newest ticket runs out
 * @property int $checks_came one bit for each check that came in it, 0 again a day after its last ticket (App\Services\Madad\CallNumbers)
 * @property int $checks_wrong one bit for each check that somebody called wrong in it, 0 again at the same time
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class MadadCall extends Model
{
    use BelongsToWorkspace, MassPrunable, OwnedByMaker;

    /** Days after its last ticket a call without a recording is kept. Its numbers are taken for one (madad.MA-13a.hours_late). */
    public const KEEP_DAYS = 3;

    protected $primaryKey = 'capture_session_id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['capture_session_id', 'workspace_id', 'user_id', 'tickets', 'rights', 'langs', 'client_id', 'file_version', 'held_cents', 'live_cents', 'translator_cents', 'ticket_ends_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['tickets' => 'integer', 'rights' => 'array', 'langs' => 'array', 'file_version' => 'integer', 'held_cents' => 'integer', 'live_cents' => 'integer', 'translator_cents' => 'integer', 'ticket_ends_at' => 'datetime',
            'checks_came' => 'integer', 'checks_wrong' => 'integer', 'file_chosen_ms' => 'integer'];
    }

    protected static function booted(): void
    {
        // Whoever makes another choice, in the app or on the website: its time goes along with its number.
        static::saving(function (MadadCall $call): void {
            if ($call->isDirty('file_version')) {
                $call->file_chosen_ms = (int) now()->getTimestampMs();
            }
        });
    }

    /** @return Builder<static> calls whose recording was erased for good, once nothing more of them can be booked */
    public function prunable(): Builder
    {
        return static::query()->withoutGlobalScopes()->where('ticket_ends_at', '<', now()->subDays(self::KEEP_DAYS))
            ->whereNotIn('capture_session_id', CaptureSession::query()->withoutGlobalScopes()->select('id'));
    }
}
