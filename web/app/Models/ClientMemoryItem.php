<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use App\Services\Views\SaidNumbers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One line of a client's memory (v1.4): a decision, an open question, a change or a scope line, dated and citing the
 * call (with its moment), file or person it comes from. People can edit, pin or remove lines.
 *
 * @property string $id
 * @property string $client_id
 * @property string $kind scope | decision | question | change
 * @property string $text
 * @property Carbon|null $happened_on
 * @property bool $pinned
 * @property string $source_type call | file | user
 * @property string|null $source_id
 * @property int|null $at_ms
 * @property string|null $assist_session_id the Live Assist session whose report it comes from: a proposal, handed on nowhere (scopeHandedOn)
 * @property Carbon|null $edited_at when a person last changed its words (reword)
 * @property string|null $first_words_hash the fingerprint of the words it had before that
 * @property Carbon $created_at
 */
class ClientMemoryItem extends Model
{
    use BelongsToWorkspace, HasUlids;

    public const KINDS = ['scope', 'decision', 'question', 'change'];

    /** So far apart two notes of a call may be and still name the same moment. */
    private const SAME_MOMENT_MS = 5_000;

    protected $fillable = ['workspace_id', 'client_id', 'kind', 'text', 'happened_on', 'pinned', 'source_type', 'source_id', 'at_ms', 'assist_session_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['happened_on' => 'date', 'pinned' => 'boolean', 'at_ms' => 'integer', 'edited_at' => 'datetime'];
    }

    /**
     * The memory of [$project] without the lines taken from another person's recording (since v1.5: filed under a
     * shared project before v1.5, they are that person's). Lines citing a call that is gone stay.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeOfProjectMaker(Builder $query, Client $project): Builder
    {
        return $query->where('client_id', $project->id)->whereNot(fn (Builder $line) => $line->where('source_type', 'call')
            ->whereExists(fn ($session) => $session->from('capture_sessions')->whereColumn('capture_sessions.id', 'client_memory_items.source_id')
                ->where('capture_sessions.user_id', '!=', $project->user_id)));
    }

    /**
     * What the memory of [$project] tells anyone: the apps and their live help, the AI, a connected app, its own page.
     * Without the lines that come from a report (`assist_session_id`): those are what the model proposed to do next, and
     * nobody agreed to them. They stay stored, pinned or not, until their session is deleted (AssistRecords::eraseSession),
     * or their project, workspace or person.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeHandedOn(Builder $query, Client $project): Builder
    {
        return $this->scopeOfProjectMaker($query, $project)->whereNull('assist_session_id');
    }

    /**
     * The sections of [$note] as they stand in its row now, and the lines that its notes have put into the memory, never one of
     * a report. Both are locked until the transaction ends, the row of the notes first and in the same question: a second run
     * of these notes waits for the first, also while there is no line yet, and nobody else has to
     * (docs/runbooks/DATABASE_LOCKS.md). Nothing when the notes are gone with their project, or are of another one by now.
     *
     * @return array{0: array<string, list<array<string, mixed>>>, 1: Collection<int, self>}
     */
    public static function heldOf(CallNote $note): array
    {
        $rows = $note->newQueryWithoutScopes()->whereKey($note->id)->where('call_notes.client_id', $note->client_id)
            ->leftJoin('client_memory_items as line', fn (JoinClause $join) => $join->on('line.source_id', '=', 'call_notes.capture_session_id')
                ->on('line.client_id', '=', 'call_notes.client_id')->where('line.source_type', 'call')->whereNull('line.assist_session_id'))
            ->orderBy('line.id')->lockForUpdate()->toBase()->get(['line.*', 'call_notes.sections']);

        return [
            json_decode((string) $rows->value('sections'), true) ?? [],
            self::hydrate($rows->whereNotNull('id')->map(fn (object $row): array => array_diff_key((array) $row, ['sections' => true]))->values()->all()),
        ];
    }

    /** A person gives it other words; not saved yet. Of the words it had, only a fingerprint is kept (says). */
    public function reword(string $text): void
    {
        if ($text === $this->text) {
            return;
        }
        $this->first_words_hash ??= self::fingerprint($this->text);
        $this->text = $text;
        $this->edited_at = now();
    }

    /** Whether a person pinned it or changed its words: it stays when the notes of its call are written again. */
    public function isKept(): bool
    {
        return $this->pinned || $this->edited_at !== null;
    }

    /** Whether a person is known to have given it other words. Of a line of before 2.4.1 that somebody touched, nobody knows. */
    public function isReworded(): bool
    {
        return $this->first_words_hash !== null;
    }

    /** Whether it has the mark that somebody has to check it. */
    public function isMarked(): bool
    {
        return str_contains($this->text, SaidNumbers::VERIFY);
    }

    /** Gives it that mark, once, and saves it. */
    public function mark(): void
    {
        if (! $this->isMarked()) {
            $this->update(['text' => mb_substr($this->text, 0, 500 - mb_strlen(SaidNumbers::VERIFY) - 1).' '.SaidNumbers::VERIFY]);
        }
    }

    /**
     * Whether [$text], said at [$atMs] of its call, says the same word for word: the words it has, or at its own moment the
     * ones it had before a person changed it. At another moment those may be what was agreed in the end.
     */
    public function says(string $text, ?int $atMs): bool
    {
        $words = self::fingerprint($text);

        return $words === self::fingerprint($this->text) || ($words === $this->first_words_hash && $this->isAt($atMs));
    }

    /** Whether [$atMs] is the moment of the call it comes from: notes that are written again name it a little differently. */
    public function isAt(?int $atMs): bool
    {
        return $atMs !== null && $this->at_ms !== null && abs($this->at_ms - $atMs) <= self::SAME_MOMENT_MS;
    }

    /**
     * An HMAC with the server's key of a line's words, whatever their spaces and capitals and whether they have to be
     * checked. Never a plain hash: a short sentence would be guessed at once.
     */
    private static function fingerprint(string $text): string
    {
        return hash_hmac('sha256', Str::lower(Str::squish(str_replace(SaidNumbers::VERIFY, '', $text))), 'client-memory|'.config('app.key'));
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'text' => $this->text,
            'happened_on' => $this->happened_on?->toDateString(),
            'pinned' => $this->pinned,
            'source' => ['type' => $this->source_type, 'id' => $this->source_id, 'at_ms' => $this->at_ms],
        ];
    }
}
