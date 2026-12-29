<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToClient;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\HasFixedValues;
use App\Models\Concerns\OwnedByMaker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One fact, one row, one proof. The quote is cut by code from our own transcript line or page (never written by a
 * model), the value is what the number reader found in that quote, and where it stands (recording, transcript line
 * and minute, file and page, opened web page) is kept so the proof opens. Quote, value and answer are encrypted.
 *
 * A yes in a call makes a fact `accepted`, not more: people say yes to many things. It is `agreed` once somebody closed
 * it (`closed_by`): both sides in a read back, or the person who taps "Right" after the call. A deal wrongly closed costs
 * money, a missing one costs one tap.
 *
 * The deal of a topic is its newest closed fact that stands (scopeStanding, scopeNewestFirst), when that is agreed and not
 * cancelled, its proof opens (scopeWithOpenProof) and nothing newer waits for the person (scopeWaiting) or to be read.
 * Which one replaces which is decided by when each was said (`happened_at`), not by the order calls are read in, and by
 * the one class that opens these tables alone; replaced stays replaced (`replaced_at`) even when the replacing fact goes
 * later, also with its call when that is deleted, so an old price never comes back as the deal by itself. Only a call that
 * the person moves to another file gives back the place it had taken: it was never about this one. "Fix" is a new row made
 * by the person that replaces the old one; a value that passed the gates is never edited.
 *
 * @property string $id
 * @property int $workspace_id
 * @property int $user_id the file's maker
 * @property string $client_id
 * @property string|null $topic_id
 * @property string $kind one of KINDS
 * @property array<string, mixed>|null $value what the number reader found, e.g. {"kind": "amount", "value": 5000, "unit": "SAR"}
 * @property string $status one of STATUSES
 * @property string|null $closed_by one of CLOSED_BY, for a deal only
 * @property string|null $outcome kept | broken (promises)
 * @property Carbon|null $outcome_at
 * @property string|null $said_by me | them; null = not known
 * @property string|null $speaker the transcript's speaker label, never a name
 * @property string $source_type one of SOURCES
 * @property string|null $capture_session_id the recording it quotes
 * @property string|null $transcript_id the transcript the words were read from
 * @property int|null $segment_index the line of that transcript
 * @property string|null $client_file_id the file it quotes
 * @property string|null $source_url the web page that was opened
 * @property string|null $line_ref a live line id, a document line or a cell
 * @property int|null $page
 * @property int|null $start_ms on the recording's own clock
 * @property int|null $end_ms
 * @property int|null $quote_start where the quote stands in its line, in UTF-16 units
 * @property int|null $quote_end
 * @property string $quote the exact words
 * @property array<string, mixed>|null $answer the other side's yes of an accepted or agreed fact, with where it stands
 * @property string|null $language
 * @property Carbon|null $happened_at when it was said or written
 * @property string $made_by one of MADE_BY
 * @property string $proof_state one of PROOF_STATES
 * @property Carbon|null $checked_at when the gates last ran on it
 * @property Carbon|null $confirmed_at when the person said "Right" or fixed it
 * @property string|null $verdict one of VERDICTS
 * @property Carbon|null $replaced_at
 * @property string|null $replaced_by the fact that took its place, while it is there
 * @property string|null $agreement_id
 * @property string|null $fingerprint
 * @property string|null $reader the number reader's version that passed gate 2
 * @property array<int|string, mixed>|null $second a paper's fact that waits: the numbers only the page's second reader saw. One of a
 *                                                 call that two engines heard differently: the other reading (quote, value, status and more)
 * @property Carbon $created_at
 */
class ClientFact extends Model
{
    use BelongsToClient, BelongsToWorkspace, HasFixedValues, HasUlids, OwnedByMaker;

    public const KINDS = ['price', 'payment', 'date', 'scope', 'quantity', 'person', 'place', 'promise', 'condition', 'other'];

    /** A changed deal is a new `agreed` fact that replaces the old one. */
    public const STATUSES = ['said', 'offered', 'accepted', 'agreed', 'cancelled'];

    public const OUTCOMES = ['kept', 'broken'];

    public const SIDES = ['me', 'them'];

    public const SOURCES = ['call', 'voice_note', 'document', 'web', 'user'];

    public const MADE_BY = ['live', 'after_call', 'import', 'user'];

    /**
     * Only `ok` is used. `waiting`: its words were edited or read again and the gates have not run on them yet. `changed`: another
     * price than the one its thing has, and no word that says so; it waits for the person ("Which one is right?"). `gone`: such a
     * one whose words were edited. `doubt`: two engines heard it differently. It is no fact, and only the page of its project asks which
     * reading is right.
     */
    public const PROOF_STATES = ['ok', 'waiting', 'changed', 'gone', 'doubt'];

    public const VERDICTS = ['right', 'fixed', 'not_important'];

    /** A deal made or cancelled: a call with the other side's yes or the person's own entry, and somebody who closed it. */
    public const DEAL_STATUSES = ['agreed', 'cancelled'];

    /** Both sides said yes to a read back in the call; or the person: "Right" after the call, or their own entry. */
    public const CLOSED_BY = ['read_back', 'user'];

    /** What each source needs to open its proof, and what was said also when. */
    private const SOURCE_NEEDS = [
        'call' => ['capture_session_id', 'transcript_id', 'happened_at'],
        'voice_note' => ['capture_session_id', 'transcript_id', 'happened_at'],
        'document' => ['client_file_id'],
        'web' => ['source_url'],
        'user' => [],
    ];

    protected $fillable = [
        'workspace_id', 'user_id', 'client_id', 'topic_id', 'kind', 'value', 'status', 'closed_by', 'outcome', 'outcome_at', 'said_by',
        'speaker', 'source_type', 'capture_session_id', 'transcript_id', 'segment_index', 'client_file_id', 'source_url',
        'line_ref', 'page', 'start_ms', 'end_ms', 'quote_start', 'quote_end', 'quote', 'answer', 'language', 'happened_at',
        'made_by', 'proof_state', 'checked_at', 'confirmed_at', 'verdict', 'replaced_at', 'replaced_by', 'agreement_id',
        'fingerprint', 'reader', 'second',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['proof_state' => 'ok'];

    protected static function booted(): void
    {
        static::creating(function (self $fact): void {
            if ($fact->source_type === 'user') {
                $fact->happened_at ??= now(); // What the person types counts from now.
            }
            foreach (self::SOURCE_NEEDS[$fact->source_type] ?? [] as $key) {
                if ($fact->getAttribute($key) === null) {
                    throw new LogicException("ClientFact from {$fact->source_type} needs {$key}.");
                }
            }
        });
        // The database holds the same rule (the table's check); here it says why.
        static::saving(function (self $fact): void {
            $deal = in_array($fact->status, self::DEAL_STATUSES, true);
            if (($deal && ! $fact->hasYes() && $fact->source_type !== 'user') || ($fact->status === 'accepted' && ! $fact->hasYes())) {
                throw new LogicException("ClientFact from {$fact->source_type} cannot be {$fact->status}: that needs a call where it is known who spoke, with the words of the other side's yes, or the person's own entry.");
            }
            if ($deal !== ($fact->closed_by !== null)) {
                throw new LogicException('A deal, and only a deal, says who closed it: a read back in the call or the person.');
            }
        });
    }

    /** One side said it in a call and the other one said yes, in words that are there. */
    private function hasYes(): bool
    {
        $yes = $this->answer ?? [];

        return $this->source_type === 'call' && $this->said_by !== null && ($yes['said_by'] ?? null) !== $this->said_by
            && preg_match('/[\p{L}\p{N}]/u', (string) ($yes['quote'] ?? '')) === 1;
    }

    /**
     * The person said "Right" or fixed it, or it is their own entry, or both sides said yes to a read back while they talked.
     * Whatever code read, in a finished call, a voice note or a paper, is not checked before that, however sure its words look:
     * it is shown with these words, and no deal, no comparison, no answer and no sentence is made of it.
     */
    public function isChecked(): bool
    {
        return in_array($this->verdict, ['right', 'fixed'], true) || $this->closed_by !== null || $this->made_by === 'user';
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'value' => 'encrypted:array',
            'quote' => 'encrypted',
            'answer' => 'encrypted:array',
            'second' => 'encrypted:array',
            'outcome_at' => 'datetime',
            'segment_index' => 'integer',
            'page' => 'integer',
            'start_ms' => 'integer',
            'end_ms' => 'integer',
            'quote_start' => 'integer',
            'quote_end' => 'integer',
            'happened_at' => 'datetime',
            'checked_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'replaced_at' => 'datetime',
        ];
    }

    /**
     * An HMAC with the server's key of what makes a fact the same fact (source, line, topic, folded quote), so reading
     * a source again adds nothing twice. Never a plain hash: "4500 SAR once" would be guessed at once.
     */
    public static function fingerprint(string ...$parts): string
    {
        return hash_hmac('sha256', implode("\u{1F}", $parts), 'client-facts|'.config('app.key'));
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

    /** @return BelongsTo<CaptureSession, $this> */
    public function captureSession(): BelongsTo
    {
        return $this->belongsTo(CaptureSession::class);
    }

    /** @return BelongsTo<Transcript, $this> */
    public function transcript(): BelongsTo
    {
        return $this->belongsTo(Transcript::class);
    }

    /** @return BelongsTo<ClientFile, $this> */
    public function clientFile(): BelongsTo
    {
        return $this->belongsTo(ClientFile::class);
    }

    /** @return BelongsTo<ClientAgreement, $this> */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(ClientAgreement::class);
    }

    /** @return BelongsTo<self, $this> */
    public function replacement(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaced_by');
    }

    /**
     * The facts of [$project] made by its maker only: never a subproject's or a parent's, never a teammate's from a
     * shared project. The one way in for code without a signed-in person.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeOfProjectMaker(Builder $query, Client $project): Builder
    {
        return $query->where($query->qualifyColumn('client_id'), $project->id)->where($query->qualifyColumn('user_id'), $project->user_id);
    }

    /**
     * What the person did not mark "Not important".
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeImportant(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull($q->qualifyColumn('verdict'))->orWhere($q->qualifyColumn('verdict'), '!=', 'not_important'));
    }

    /**
     * What was closed, agreed or cancelled, and is not marked "Not important".
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeClosed(Builder $query): Builder
    {
        return $query->important()->whereIn($query->qualifyColumn('status'), self::DEAL_STATUSES);
    }

    /**
     * What was closed and stands, never replaced. The newest one of a topic says what the deal is: this price, or none any
     * more.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeStanding(Builder $query): Builder
    {
        return $query->closed()->whereNull($query->qualifyColumn('replaced_at'));
    }

    /**
     * What waits for the person: a yes in a call that nobody read back, not answered yet and not replaced.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWaiting(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('status'), 'accepted')->whereNull($query->qualifyColumn('replaced_at'))->whereNull($query->qualifyColumn('verdict'));
    }

    /**
     * Newest said first: by when it was said, then by its minute, then by its id.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeNewestFirst(Builder $query): Builder
    {
        return $query->orderByDesc($query->qualifyColumn('happened_at'))->orderByDesc($query->qualifyColumn('start_ms'))->orderByDesc($query->qualifyColumn('id'));
    }

    /**
     * Facts whose proof opens now, with the same words: a recording of this file and maker that is not in Trash, read
     * from the transcript it shows now (not one an Improve or "Use this version" put aside); a file of this file and
     * maker; the web page that was opened; the person's own entry. Words edited since wait for the gates first.
     *
     * @param  Builder<static>  $query
     * @param  list<string>  $states  `changed` too only where the person is asked about it, or answers
     * @return Builder<static>
     */
    public function scopeWithOpenProof(Builder $query, array $states = ['ok']): Builder
    {
        $facts = $query->getModel()->getTable();
        $file = fn (QueryBuilder $f): QueryBuilder => $f->from('client_files')
            ->whereColumn('client_files.id', "{$facts}.client_file_id")
            ->whereColumn('client_files.client_id', "{$facts}.client_id")
            ->whereColumn('client_files.user_id', "{$facts}.user_id");

        return $query->whereIn($query->qualifyColumn('proof_state'), $states)->where(fn (Builder $q) => $q
            ->where(fn (Builder $call) => $call->whereIn($call->qualifyColumn('source_type'), ['call', 'voice_note'])
                ->whereExists(fn (QueryBuilder $t) => $t->from('transcripts')
                    ->join('capture_sessions', 'capture_sessions.id', '=', 'transcripts.capture_session_id')
                    ->whereColumn('transcripts.id', "{$facts}.transcript_id")
                    ->whereColumn('capture_sessions.id', "{$facts}.capture_session_id")
                    ->where('transcripts.kind', 'final')
                    ->whereNull('capture_sessions.deleted_at')
                    ->whereColumn('capture_sessions.client_id', "{$facts}.client_id")
                    ->whereColumn('capture_sessions.user_id', "{$facts}.user_id")))
            ->orWhere(fn (Builder $doc) => $doc->where($doc->qualifyColumn('source_type'), 'document')->whereExists($file))
            ->orWhere(fn (Builder $web) => $web->where($web->qualifyColumn('source_type'), 'web')->whereNotNull($web->qualifyColumn('source_url')))
            // Their own entry; one they picked out of a call or a file opens as long as that is there.
            ->orWhere(fn (Builder $own) => $own->where($own->qualifyColumn('source_type'), 'user')
                ->where(fn (Builder $call) => $call->whereNull($call->qualifyColumn('capture_session_id'))
                    ->orWhereExists(fn (QueryBuilder $s) => $s->from('capture_sessions')
                        ->whereColumn('capture_sessions.id', "{$facts}.capture_session_id")
                        ->whereNull('capture_sessions.deleted_at')
                        ->whereColumn('capture_sessions.client_id', "{$facts}.client_id")
                        ->whereColumn('capture_sessions.user_id', "{$facts}.user_id")))
                ->where(fn (Builder $doc) => $doc->whereNull($doc->qualifyColumn('client_file_id'))->orWhereExists($file))));
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    protected static function projectLinks(): array
    {
        return [
            'topic_id' => ['client_topics', ['client_id' => 'client_id']],
            'capture_session_id' => ['capture_sessions', ['client_id' => 'client_id', 'user_id' => 'user_id']],
            'transcript_id' => ['transcripts', ['capture_session_id' => 'capture_session_id']],
            'client_file_id' => ['client_files', ['client_id' => 'client_id', 'user_id' => 'user_id']],
            'replaced_by' => ['client_facts', ['client_id' => 'client_id']],
            'agreement_id' => ['client_agreements', ['client_id' => 'client_id']],
        ];
    }

    /** @return array<string, list<string>> */
    protected static function fixedValues(): array
    {
        return [
            'kind' => self::KINDS,
            'status' => self::STATUSES,
            'closed_by' => self::CLOSED_BY,
            'outcome' => self::OUTCOMES,
            'said_by' => self::SIDES,
            'source_type' => self::SOURCES,
            'made_by' => self::MADE_BY,
            'proof_state' => self::PROOF_STATES,
            'verdict' => self::VERDICTS,
        ];
    }
}
