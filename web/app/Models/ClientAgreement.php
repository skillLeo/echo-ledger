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
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * "Agreed": a deal read back and said yes to by both sides. The points are frozen as shown on the card and the
 * client's page (each with its fact, both names, both languages), so the agreement stands on its own: it stays when
 * the call it was agreed in goes. A change makes a new version; the earlier one stays readable and is never deleted
 * with it.
 *
 * @property string $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $client_id
 * @property string|null $capture_session_id the call it was agreed in, while it is there
 * @property string|null $root_id version 1 of a changed agreement; null on version 1
 * @property string|null $previous_id the version this one changed
 * @property int $version
 * @property string $status one of STATUSES
 * @property list<array<string, mixed>> $points the frozen points
 * @property string|null $languages the two languages of the card, as "en,ar"
 * @property array<string, mixed>|null $lines the read-back line and both yes lines, each with where it stands
 * @property Carbon|null $agreed_at
 * @property Carbon|null $sent_at
 * @property Carbon|null $withdrawn_at
 * @property string|null $client_answer yes | different
 * @property string|null $client_note what the client wrote under "Something is different"
 * @property Carbon|null $client_answered_at
 * @property Carbon $created_at
 */
class ClientAgreement extends Model
{
    use BelongsToClient, BelongsToWorkspace, HasFixedValues, HasUlids, OwnedByMaker;

    public const STATUSES = ['draft', 'read_back', 'agreed', 'sent', 'confirmed', 'different', 'withdrawn'];

    public const CLIENT_ANSWERS = ['yes', 'different'];

    protected $fillable = [
        'workspace_id', 'user_id', 'client_id', 'capture_session_id', 'root_id', 'previous_id', 'version', 'status', 'points',
        'languages', 'lines', 'agreed_at', 'sent_at', 'withdrawn_at', 'client_answer', 'client_note', 'client_answered_at',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['version' => 1, 'status' => 'draft'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'points' => 'encrypted:array',
            'lines' => 'encrypted:array',
            'agreed_at' => 'datetime',
            'sent_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'client_note' => 'encrypted',
            'client_answered_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<CaptureSession, $this> */
    public function captureSession(): BelongsTo
    {
        return $this->belongsTo(CaptureSession::class);
    }

    /** @return BelongsTo<self, $this> */
    public function root(): BelongsTo
    {
        return $this->belongsTo(self::class, 'root_id');
    }

    /** @return BelongsTo<self, $this> */
    public function previous(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_id');
    }

    /** @return HasMany<ClientFact, $this> */
    public function facts(): HasMany
    {
        return $this->hasMany(ClientFact::class, 'agreement_id');
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    protected static function projectLinks(): array
    {
        return [
            'capture_session_id' => ['capture_sessions', ['client_id' => 'client_id', 'user_id' => 'user_id']],
            'root_id' => ['client_agreements', ['client_id' => 'client_id']],
            'previous_id' => ['client_agreements', ['client_id' => 'client_id']],
        ];
    }

    /** @return array<string, list<string>> */
    protected static function fixedValues(): array
    {
        return ['status' => self::STATUSES, 'client_answer' => self::CLIENT_ANSWERS];
    }
}
