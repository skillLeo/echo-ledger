<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Enums\SessionStatus;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientAgreement;
use App\Models\ClientFact;
use App\Models\ClientFactSource;
use App\Models\ClientFile;
use App\Models\ClientRule;
use App\Models\ClientTopic;
use App\Models\Scopes\OwnerScope;
use App\Models\Scopes\WorkspaceScope;
use App\Services\Deletions\DeletedKind;
use App\Services\Deletions\DeletionLine;
use App\Services\Workspaces\CurrentWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The one door to what a project knows: its topics, facts with proof, the person's own rules, agreements and the
 * sources they were read from. Nothing else in the application names those tables or their models
 * (tests/Feature/Facts/OneDoorTest.php searches for it), because a query that forgets one of the three keys would
 * bring one customer's facts into another customer's call.
 *
 * It opens only with the project, its workspace and its maker together: `ProjectFacts::of($project, $workspace,
 * $person)` throws when one is missing, when they do not belong together, and when somebody else is signed in. A
 * queue job and the relay have nobody signed in, so they pass the three from their own row. It never answers "no rows"
 * instead of throwing. Every query below names the three again.
 *
 * A page that anybody with a link can open never gets this door. The page of an agreement gets `onPage`: one version,
 * its text only, and one answer to it.
 *
 * It gives plain rows, not models, so no caller can walk from a row to another one. Ids passed in must be of this
 * project; others are refused. The person's rules have their own methods: no list of facts ever holds one.
 *
 * Two calls of a project may be read at the same moment. What they save is put in order under a lock, and when they clash
 * the database asks to start again: a caller that saves in a transaction of its own gives it attempts too
 * (`DB::transaction($save, 3)`).
 *
 * @phpstan-type TopicRow array{id: string, slug: string, kind: string, names: array<string, string>, words: array<string, list<string>>, holds: list<string>, made_by: string, confirmed_at: ?Carbon, asked_at: ?Carbon}
 * @phpstan-type FactRow array{id: string, topic_id: ?string, kind: string, value: ?array<string, mixed>, status: string, closed_by: ?string, outcome: ?string, said_by: ?string, quote: string, answer: ?array<string, mixed>, language: ?string, happened_at: ?Carbon, source: array{type: string, recording_id: ?string, transcript_id: ?string, line: ?int, start_ms: ?int, end_ms: ?int, file_id: ?string, page: ?int, line_ref: ?string, url: ?string, quote_start: ?int, quote_end: ?int}, made_by: string, verdict: ?string, confirmed_at: ?Carbon, replaced_at: ?Carbon, agreement_id: ?string}
 * @phpstan-type RuleRow array{id: string, topic_id: ?string, kind: string, op: string, value: ?array<string, mixed>, text: string, private: bool, language: ?string}
 *
 * @phpstan-import-type Shown from AgreementOnPage
 * @phpstan-import-type Point from ClientAgreement
 *
 * @phpstan-type AgreementRow array{id: string, root_id: ?string, version: int, status: string, shown: Shown, points: list<Point>, fingerprint: string, lines: ?array<string, mixed>, recording_id: ?string, agreed_at: ?Carbon, sent_at: ?Carbon, withdrawn_at: ?Carbon, client_answer: ?string, client_note: ?string, client_answered_at: ?Carbon}
 */
final class ProjectFacts
{
    /** What a fact, a topic or a rule can be about. */
    public const KINDS = ClientFact::KINDS;

    /** How a rule limits: "not below", "not above", "never". */
    public const RULE_OPS = ClientRule::OPS;

    /** How often what is saved here starts again after a clash with another call read at the same moment. */
    private const ATTEMPTS = 3;

    private function __construct(
        private readonly string $projectId,
        private readonly int $workspaceId,
        private readonly int $userId,
    ) {}

    /** The facts of [$projectId], with its workspace and its maker; anything missing or not belonging together throws. */
    public static function of(?string $projectId, ?int $workspaceId, ?int $userId): self
    {
        if ($projectId === null || $projectId === '' || $workspaceId === null || $userId === null) {
            throw new LogicException('Facts are opened with a project, its workspace and its person together.');
        }
        $here = CurrentWorkspace::id();
        $person = CurrentWorkspace::userId();
        if (($here !== null && $here !== $workspaceId) || ($person !== null && $person !== $userId)) {
            throw new LogicException('Facts are opened only for the person who is signed in.');
        }
        $belongs = Client::acrossPeople()->whereKey($projectId)->where('workspace_id', $workspaceId)->where('user_id', $userId)->exists();
        if (! $belongs) {
            throw new LogicException('This project, workspace and person do not belong together.');
        }

        return new self($projectId, $workspaceId, $userId);
    }

    // ---- Topics --------------------------------------------------------------------------------------------------

    /** @return list<TopicRow> */
    public function topics(): array
    {
        return array_values($this->rows(ClientTopic::class)->with(['covers' => fn ($q) => $q->withoutGlobalScopes([WorkspaceScope::class, OwnerScope::class])])
            ->orderBy('slug')->get()->map(fn (ClientTopic $topic): array => [
                'id' => $topic->id,
                'slug' => $topic->slug,
                'kind' => $topic->kind,
                'names' => $topic->names,
                'words' => $topic->words ?? [],
                'holds' => array_values($topic->covers->modelKeys()),
                'made_by' => $topic->made_by,
                'confirmed_at' => $topic->confirmed_at,
                'asked_at' => $topic->asked_at,
            ])->all());
    }

    /**
     * The topic with this [$slug], made when it is new. One that is there stays as it is: a name the person confirmed is
     * never written over by a later call.
     *
     * @param  array<string, string>  $names  by language: en, ar, ur
     * @param  array<string, list<string>>|null  $words  what people say for it, by language
     * @return string its id
     */
    public function saveTopic(string $slug, string $kind, array $names, string $madeBy, ?array $words = null): string
    {
        $there = $this->rows(ClientTopic::class)->where('slug', $slug);
        try {
            return $there->clone()->value('id') ?? DB::transaction(fn (): string => ClientTopic::query()->create([
                ...$this->keys(), 'slug' => $slug, 'kind' => $kind, 'names' => $names, 'words' => $words, 'made_by' => $madeBy,
            ])->id, self::ATTEMPTS);
        } catch (UniqueConstraintViolationException) {
            // Two calls of the project were read at the same moment. A plain read in a caller's transaction would still not
            // see the other one's topic; one with a lock does, or starts that transaction again.
            return $there->sharedLock()->firstOrFail(['id'])->id;
        }
    }

    /** Says that [$topicId] ("everything") holds [$heldId] ("the app"), both of this project. */
    public function holdTopic(string $topicId, string $heldId): void
    {
        $this->one(ClientTopic::class, $topicId)->cover($this->one(ClientTopic::class, $heldId));
    }

    // ---- Facts ---------------------------------------------------------------------------------------------------

    /**
     * The facts whose proof opens now, newest said first; of one topic when [$topicId] is given.
     *
     * @return list<FactRow>
     */
    public function facts(?string $topicId = null): array
    {
        return array_values($this->rows(ClientFact::class)->withOpenProof()
            ->when($topicId !== null, fn (Builder $q) => $q->where('topic_id', $this->one(ClientTopic::class, (string) $topicId)->id))
            ->newestFirst()->get()->map(self::factRow(...))->all());
    }

    /**
     * The deal: for each topic its newest closed fact, when that one is agreed and its proof opens. A topic has no sure
     * deal, and is left out, while another value waits for the person that was said later, and while a call waits to be
     * read that began later: a warning with the older value could be wrong. "Right" after that call makes it sure again
     * (confirm).
     *
     * @return array<string, FactRow> by topic id
     */
    public function deal(): array
    {
        $open = $this->rows(ClientFact::class)->withOpenProof()->whereNotNull('topic_id')->newestFirst();
        $waiting = $open->clone()->waiting()->get()->unique('topic_id')->keyBy('topic_id');
        $unread = $this->reading()['unread'];

        return $open->standing()->get()
            ->unique('topic_id')
            ->filter(fn (ClientFact $fact): bool => $fact->status === 'agreed'
                && ($unread === null || $fact->happened_at >= $unread['from'] || $fact->confirmed_at >= $unread['to']))
            ->reject(fn (ClientFact $fact): bool => ($other = $waiting->get($fact->topic_id)) !== null
                && ($fact->value === null || $other->value != $fact->value) && $other->happened_at >= $fact->happened_at)
            ->mapWithKeys(fn (ClientFact $fact): array => [(string) $fact->topic_id => self::factRow($fact)])->all();
    }

    /**
     * What the other side said yes to in a call and nobody read back, newest first: shown to the person to answer with
     * Right, Fix or Not important. Until then it is no deal.
     *
     * @return list<FactRow>
     */
    public function waiting(): array
    {
        return array_values($this->rows(ClientFact::class)->waiting()->withOpenProof()->newestFirst()->get()->map(self::factRow(...))->all());
    }

    /**
     * Saves one fact. Its project, workspace and person are this door's; a row it points to must be of this project. A
     * deal takes the place of the one before it, or finds that a later one is there already (settle).
     *
     * @param  array<string, mixed>  $fact  the columns of client_facts
     * @return string|null its id; null when this very fact is there already (the same fingerprint)
     */
    public function addFact(array $fact): ?string
    {
        try {
            // Its own savepoint: a fact that is there already must not end the caller's transaction.
            return DB::transaction(function () use ($fact): string {
                $this->lockTopic($fact['topic_id'] ?? null);
                $new = ClientFact::query()->create([...$fact, ...$this->keys()]);
                $this->settle($new);

                return $new->id;
            }, self::ATTEMPTS);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * The person taps "Right": what was accepted in the call is a deal from now on, and what is a deal already is sure
     * again. What was only said or offered is heard right, and stays what it is.
     */
    public function confirm(string $factId): void
    {
        DB::transaction(function () use ($factId): void {
            $this->lockTopic($this->one(ClientFact::class, $factId)->topic_id);
            $fact = $this->one(ClientFact::class, $factId, lock: true);
            $fact->update(['verdict' => 'right', 'confirmed_at' => now(), ...($fact->status === 'accepted' ? ['status' => 'agreed', 'closed_by' => 'user'] : [])]);
            $this->settle($fact);
        }, self::ATTEMPTS);
    }

    /**
     * One closed fact stands for a topic: the one that was said last, whatever order the calls are read in; at the same
     * moment the one that came last ("Fix"). What was only said, offered or accepted replaces nothing. What was replaced
     * stays so, and nothing that was said before it stands again: an old price would come back when a newer one goes.
     */
    private function settle(ClientFact $new): void
    {
        if ($new->topic_id === null || $new->replaced_at !== null || ! in_array($new->status, ClientFact::DEAL_STATUSES, true)) {
            return;
        }
        $closed = $this->rows(ClientFact::class)->closed()->where('topic_id', $new->topic_id)->whereKeyNot($new->id)->newestFirst()->lockForUpdate()->get();
        $later = $closed->first(fn (ClientFact $other): bool => $other->happened_at > $new->happened_at);
        foreach ($later === null ? $closed->whereNull('replaced_at') : [$new] as $old) {
            $old->update(['replaced_at' => now(), 'replaced_by' => ($later ?? $new)->id]);
        }
    }

    /** One deal of a topic after the other, so that each sees the one before. */
    private function lockTopic(?string $topicId): void
    {
        if ($topicId !== null) {
            $this->one(ClientTopic::class, $topicId, lock: true);
        }
    }

    // ---- The person's own rules: for their screen "Your rules" and the checks of their own call --------------------

    /**
     * Private: these words and numbers never go to an AI that writes a sentence, a page, an export for others or a log.
     *
     * @return list<RuleRow>
     */
    public function privateRules(): array
    {
        return array_values($this->rows(ClientRule::class)->orderBy('id')->get()->map(fn (ClientRule $rule): array => [
            'id' => $rule->id,
            'topic_id' => $rule->topic_id,
            'kind' => $rule->kind,
            'op' => $rule->op,
            'value' => $rule->value,
            'text' => $rule->text,
            'private' => $rule->private,
            'language' => $rule->language,
        ])->all());
    }

    /**
     * Saves a rule the person typed. Rules come from their own hand only: never from a call, a file or an AI.
     *
     * @param  array{kind: string, op: string, text: string, value?: array<string, mixed>|null, topic_id?: string|null, private?: bool, language?: string|null, reader?: string|null}  $rule
     * @return string its id
     */
    public function addRule(array $rule): string
    {
        return ClientRule::query()->create([...$rule, ...$this->keys()])->id;
    }

    public function removeRule(string $id): void
    {
        $this->one(ClientRule::class, $id)->delete();
    }

    // ---- Agreements ----------------------------------------------------------------------------------------------

    /**
     * Every version, newest first. One whose text is not the text it was made with is left out and reported: nobody may
     * see it as agreed.
     *
     * @return list<AgreementRow>
     */
    public function agreements(): array
    {
        return array_values($this->rows(ClientAgreement::class)->orderByDesc('created_at')->orderByDesc('version')->orderByDesc('id')->get()
            ->filter(self::fits(...))->map(fn (ClientAgreement $agreement): array => [
                'id' => $agreement->id,
                'root_id' => $agreement->root_id,
                'version' => $agreement->version,
                'status' => $agreement->status,
                'shown' => $agreement->shown(),
                'points' => $agreement->points(),
                'fingerprint' => $agreement->text_hash,
                'lines' => $agreement->lines,
                'recording_id' => $agreement->capture_session_id,
                'agreed_at' => $agreement->agreed_at,
                'sent_at' => $agreement->sent_at,
                'withdrawn_at' => $agreement->withdrawn_at,
                'client_answer' => $agreement->client_answer,
                'client_note' => $agreement->client_note,
                'client_answered_at' => $agreement->client_answered_at,
            ])->all());
    }

    /**
     * Saves a version of an agreement. Its text is frozen from here on: a change is a new version, with `root_id` and
     * `previous_id`.
     *
     * @param  Shown  $shown  what the card and the client's page show, by language
     * @param  list<Point>  $points  what each of its lines is about, in the same order
     * @param  array<string, mixed>  $agreement  the other columns of client_agreements
     * @return string its id
     */
    public function addAgreement(array $shown, array $points = [], array $agreement = []): string
    {
        return ClientAgreement::query()->create([...$agreement, 'text' => ClientAgreement::exactText((int) ($agreement['version'] ?? 1), $shown, $points), ...$this->keys()])->id;
    }

    /**
     * For the client's page and nothing else (the test of this door names its one caller): the newest sent version of one
     * agreement. The page is open to whoever has the link, also to somebody signed in to another account, so it never
     * opens this door. The ids are those of the link's own row: [$agreementId] is version 1.
     *
     * @return AgreementOnPage|null null when nothing was sent, when it was taken back, when the ids do not belong
     *                              together and when the text is not the one the version was made with
     */
    public static function onPage(string $agreementId, string $projectId, int $workspaceId, int $userId): ?AgreementOnPage
    {
        $door = new self($projectId, $workspaceId, $userId);
        $agreement = $door->newestSent($agreementId);

        return $agreement === null ? null : new AgreementOnPage(
            id: $agreement->id,
            version: $agreement->version,
            shown: $agreement->shown(),
            fingerprint: $agreement->text_hash,
            answer: ['confirmed' => 'yes', 'different' => 'different'][$agreement->status] ?? null,
            save: fn (string $fingerprint, string $answer, ?string $words): bool => $door->saveAnswer($agreementId, $fingerprint, $answer, $words),
        );
    }

    private function newestSent(string $agreementId, bool $lock = false): ?ClientAgreement
    {
        $newest = $this->rows(ClientAgreement::class)->where(fn (Builder $q) => $q->whereKey($agreementId)->orWhere('root_id', $agreementId))
            ->whereNotNull('sent_at')->orderByDesc('version')->when($lock, fn (Builder $q) => $q->lockForUpdate())->first();

        return $newest !== null && $newest->withdrawn_at === null && self::fits($newest) ? $newest : null;
    }

    private function saveAnswer(string $agreementId, string $fingerprint, string $answer, ?string $words): bool
    {
        $words = $answer === 'different' && $words !== null && trim($words) !== '' ? $words : null;
        if (! in_array($answer, ClientAgreement::CLIENT_ANSWERS, true) || mb_strlen((string) $words) > ClientAgreement::NOTE_LETTERS) {
            throw new LogicException('An answer is yes, or different with at most '.ClientAgreement::NOTE_LETTERS.' letters.');
        }

        return DB::transaction(function () use ($agreementId, $fingerprint, $answer, $words): bool {
            $agreement = $this->newestSent($agreementId, lock: true);
            if ($agreement === null || ! hash_equals($agreement->text_hash, $fingerprint)) {
                return false;
            }

            // The first yes stays with its time: whoever has the link later cannot take it away, only say what is different.
            $first = $agreement->client_answer === 'yes' ? [] : ['client_answer' => $answer, 'client_answered_at' => now()];

            // And what they wrote stays when they say yes after it.
            $note = $words === null ? [] : ['client_note' => $words];

            return $agreement->update(['status' => $answer === 'yes' ? 'confirmed' : 'different', ...$note, ...$first]);
        });
    }

    // ---- What is read, and counts --------------------------------------------------------------------------------

    /**
     * How much of the project is read for facts: its calls and voice notes that are over, and its documents. A call that is
     * still sent or written down counts as not read, and so does one that failed or was kept as sound only; one without a
     * sound or without words any more does not count. `unread` is when the newest call began that nobody read, and when the
     * last of them ended: they may hold a change, so nothing is sure that was agreed before the one or confirmed before the
     * other.
     *
     * @return array{done: int, of: int, unread: array{from: Carbon, to: Carbon}|null}
     */
    public function reading(): array
    {
        $sources = $this->rows(ClientFactSource::class)->whereIn('state', ['read', 'skipped'])->get();
        $began = $ended = [];
        $done = 0;
        $calls = $this->own(CaptureSession::class)->where(fn (Builder $over) => $over->where('status', '!=', SessionStatus::Recording)->orWhereNotNull('ended_at'))
            ->with('finalTranscript:id,capture_session_id,status,error_code')->get(['id', 'status', 'started_at', 'ended_at', 'duration_ms']);
        foreach ($calls as $call) {
            $words = $call->finalTranscript;
            $finished = $call->status === SessionStatus::Completed;
            $source = $finished && $words?->status === TranscriptStatus::Completed ? $sources->firstWhere('transcript_id', $words->id) : null;
            if ($call->hasNoAudio() || ($finished && $words === null) || $source?->state === 'skipped') {
                continue; // Nothing in it to read.
            }
            if ($source !== null) {
                $done++;
            } else {
                $began[] = $call->started_at;
                $ended[] = $call->ended_at ?? $call->started_at->addMilliseconds($call->duration_ms ?? 0);
            }
        }
        $files = $this->own(ClientFile::class)->whereIn('status', ['ready', 'extracting'])->whereNotNull('path')->pluck('id');
        $states = $sources->whereNotNull('client_file_id')->pluck('state', 'client_file_id');
        $documents = $files->reject(fn (string $id): bool => $states->get($id) === 'skipped');

        return [
            'done' => $done + $documents->filter(fn (string $id): bool => $states->get($id) === 'read')->count(),
            'of' => $done + count($began) + $documents->count(),
            'unread' => $began === [] ? null : ['from' => max($began), 'to' => max($ended)],
        ];
    }

    /**
     * How much is known, for a screen that shows numbers only.
     *
     * @return array{topics: int, facts: int, to_confirm: int, rules: int, agreements: int, sources: int, sources_read: int}
     */
    public function counts(): array
    {
        return [
            'topics' => $this->rows(ClientTopic::class)->count(),
            'facts' => $this->rows(ClientFact::class)->withOpenProof()->count(),
            'to_confirm' => $this->rows(ClientFact::class)->waiting()->withOpenProof()->count(),
            'rules' => $this->rows(ClientRule::class)->count(),
            'agreements' => $this->rows(ClientAgreement::class)->count(),
            'sources' => $this->rows(ClientFactSource::class)->count(),
            'sources_read' => $this->rows(ClientFactSource::class)->where('state', 'read')->count(),
        ];
    }

    // ---- After a restore -------------------------------------------------------------------------------------------

    /**
     * What goes or is taken back alone, for the list of deletions that a restored backup repeats (DeletedKinds). What went
     * with its project, its call or its file goes with them again. No screen deletes a topic or a fact yet; the first one
     * that does finds its line here.
     *
     * @return list<DeletedKind>
     */
    public static function deletions(): array
    {
        return [
            DeletedKind::deleted('own_rule', ClientRule::class, 'own rules of a project'),
            DeletedKind::deleted('topic', ClientTopic::class, 'topics of a project'),
            DeletedKind::deleted('fact', ClientFact::class, 'facts of a project'),
            DeletedKind::ended('agreement', ClientAgreement::class, 'withdrawn_at', 'agreements taken back', static function (ClientAgreement $agreement, DeletionLine $line): void {
                $agreement->forceFill(['status' => 'withdrawn', 'withdrawn_at' => Carbon::createFromTimestamp($line->at)])->save();
            }),
        ];
    }

    // ---- Inside --------------------------------------------------------------------------------------------------

    /** @return array{client_id: string, workspace_id: int, user_id: int} */
    private function keys(): array
    {
        return ['client_id' => $this->projectId, 'workspace_id' => $this->workspaceId, 'user_id' => $this->userId];
    }

    /**
     * Every query of this class starts here: the three keys said in the query itself, so it holds with nobody signed in.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model  one of the five models of this class
     * @return Builder<TModel>
     */
    private function rows(string $model): Builder
    {
        return $model::query()->withoutGlobalScopes([WorkspaceScope::class, OwnerScope::class])->where($this->keys());
    }

    /**
     * The same for the calls and files the facts are read from.
     *
     * @template TModel of CaptureSession|ClientFile
     *
     * @param  class-string<TModel>  $model
     * @return Builder<TModel>
     */
    private function own(string $model): Builder
    {
        return $model::query()->withoutGlobalScopes([WorkspaceScope::class, OwnerScope::class])->where($this->keys());
    }

    /**
     * One row of this project by its id; an id of another project is refused like one that does not exist.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @return TModel
     */
    private function one(string $model, string $id, bool $lock = false): Model
    {
        $row = $this->rows($model)->whereKey($id)->when($lock, fn (Builder $q) => $q->lockForUpdate())->first();

        return $row ?? throw new LogicException(class_basename($model).' of this project not found.');
    }

    private static function fits(ClientAgreement $agreement): bool
    {
        if ($agreement->fits()) {
            return true;
        }
        report(new LogicException("The text of agreement {$agreement->id} is not the one it was made with."));

        return false;
    }

    /** @return FactRow */
    private static function factRow(ClientFact $fact): array
    {
        return [
            'id' => $fact->id,
            'topic_id' => $fact->topic_id,
            'kind' => $fact->kind,
            'value' => $fact->value,
            'status' => $fact->status,
            'closed_by' => $fact->closed_by,
            'outcome' => $fact->outcome,
            'said_by' => $fact->said_by,
            'quote' => $fact->quote,
            'answer' => $fact->answer,
            'language' => $fact->language,
            'happened_at' => $fact->happened_at,
            'source' => [
                'type' => $fact->source_type,
                'recording_id' => $fact->capture_session_id,
                'transcript_id' => $fact->transcript_id,
                'line' => $fact->segment_index,
                'start_ms' => $fact->start_ms,
                'end_ms' => $fact->end_ms,
                'file_id' => $fact->client_file_id,
                'page' => $fact->page,
                'line_ref' => $fact->line_ref,
                'url' => $fact->source_url,
                'quote_start' => $fact->quote_start,
                'quote_end' => $fact->quote_end,
            ],
            'made_by' => $fact->made_by,
            'verdict' => $fact->verdict,
            'confirmed_at' => $fact->confirmed_at,
            'replaced_at' => $fact->replaced_at,
            'agreement_id' => $fact->agreement_id,
        ];
    }
}
