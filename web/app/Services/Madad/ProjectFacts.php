<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientAgreement;
use App\Models\ClientAgreementEvent;
use App\Models\ClientFact;
use App\Models\ClientFactSource;
use App\Models\ClientFile;
use App\Models\ClientPlace;
use App\Models\ClientRule;
use App\Models\ClientSentences;
use App\Models\ClientTopic;
use App\Models\Scopes\OwnerScope;
use App\Models\Scopes\WorkspaceScope;
use App\Models\Transcript;
use App\Models\User;
use App\Services\Deletions\DeletedKind;
use App\Services\Deletions\DeletedStep;
use App\Services\Deletions\DeletionLine;
use App\Services\Madad\Agreed\AgreedPage;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageOnLink;
use App\Services\Madad\Agreed\PageRows;
use App\Services\Madad\Agreed\Reason;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\Facts\Change;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\Pack\NameForms;
use App\Services\Madad\Pack\SentenceCheck;
use App\Services\Madad\Reading\NamedTopic;
use App\Services\Madad\Reading\ReadPapers;
use App\Services\SettingsRepository;
use App\Services\Workspaces\CurrentWorkspace;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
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
 * its text only, and one answer to it. A page after a call gets `pageOnLink`: that page, and one press on it.
 *
 * It gives plain rows, not models, so no caller can walk from a row to another one. Ids passed in must be of this
 * project; others are refused. The person's rules have their own methods: no list of facts ever holds one.
 *
 * Two calls of a project may be read at the same moment, and a person may press two buttons at once, on two devices. So
 * everything saved here first locks the project's row (saving): one comes after the other, and what decides is read with a
 * lock too, because a plain read in a transaction that began earlier still shows the old rows. A caller that saves in a
 * transaction of its own takes what else it locks before it comes here, and gives it attempts (`DB::transaction($save, 3)`).
 *
 * @phpstan-type TopicRow array{id: string, slug: string, kind: string, names: array<string, string>, words: array<string, list<string>>, holds: list<string>, made_by: string, made_at: Carbon, confirmed_at: ?Carbon, asked_at: ?Carbon}
 * @phpstan-type FactRow array{id: string, topic_id: ?string, kind: string, value: ?array<string, mixed>, status: string, closed_by: ?string, outcome: ?string, said_by: ?string, quote: string, answer: ?array<string, mixed>, language: ?string, happened_at: ?Carbon, in_doubt: bool, two_ways: bool, source: array{type: string, recording_id: ?string, transcript_id: ?string, line: ?int, start_ms: ?int, end_ms: ?int, file_id: ?string, page: ?int, line_ref: ?string, url: ?string, quote_start: ?int, quote_end: ?int}, proof: list<array<string, int|string|bool>>, second: array<int|string, mixed>|null, made_by: string, verdict: ?string, checked: bool, confirmed_at: ?Carbon, replaced_at: ?Carbon, replaced_by: ?string, agreement_id: ?string}
 * @phpstan-type RuleRow array{id: string, topic_id: ?string, kind: string, op: string, value: ?array<string, mixed>, text: string, private: bool, language: ?string, updated_at: CarbonInterface}
 * @phpstan-type Source array{source_type: string, capture_session_id?: string|null, transcript_id?: string|null, client_file_id?: string|null, happened_at?: CarbonInterface|null, pages?: int|null}
 * @phpstan-type Taken array{id: string, text_hash: string, reader?: ?string, prompt?: ?string, try: int, part: int, lost: bool, my_speaker: ?string, pages: ?int, links: array<string, string>}
 * @phpstan-type Unread array{from: Carbon, to: Carbon}
 * @phpstan-type CardPoint array{what: 'agreed'|'promise'|'yes_waits'|'offer', id: string, topic: array{id: string, kind: string, names: array<string, string>}|null, by: ?string, yes_by: ?string, value: ?array<string, mixed>, at: ?Carbon, due: ?string, late: bool, checked: bool, times: int}
 * @phpstan-type Counts array{calls: int, voice_notes: int, documents: int, last_call_at: ?Carbon, read: array{done: int, of: int}, knows: int, agreed: int, open: int, last_agreed: list<CardPoint>, to_settle: list<CardPoint>, private: array{rules: int}}
 * @phpstan-type SentencesRow array{mark: string, state: string, items: list<Sentence>|null, asked_at: Carbon}
 * @phpstan-type Rule array{kind: string, op: string, text: string, value?: array<string, mixed>|null, topic_id?: string|null, language?: string|null, reader?: string|null}
 *
 * @phpstan-import-type Shown from AgreementOnPage
 * @phpstan-import-type Point from ClientAgreement
 * @phpstan-import-type Sentence from SentenceCheck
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

    /** How far the start of one and the same line lies apart in two versions of a call's words, at most. */
    private const SAME_MOMENT_SECONDS = 30;

    /** And when it is asked about word for word, so that the line beside it is another one. */
    private const SAME_LINE_SECONDS = 2;

    /** What the list of all files shows of each: what was agreed last, and what is to settle, the most urgent first. */
    private const LAST_AGREED = 2;

    private const TO_SETTLE = 3;

    /** What says that the person answered a fact, or that something of theirs stands on it. */
    private const ANSWERS = ['verdict', 'confirmed_at', 'closed_by', 'outcome', 'agreement_id', 'replaced_at'];

    /** What the person is shown: what counts, and one of two prices that waits for them. */
    private const SHOWN = ['ok', 'changed'];

    /** While the words of a fact are looked at again, and when they are gone. */
    private const HIDES = ['ok' => 'waiting', 'changed' => 'gone', 'doubt' => 'waiting'];

    /** What the two readings of a statement each have for themselves; the other one stands in the column `second`. */
    private const READING = ['quote', 'quote_start', 'quote_end', 'value', 'status', 'answer'];

    /** A source of which nothing was read yet. */
    private const UNREAD = ['text_hash' => null, 'tries' => 0, 'parts' => 0, 'kept' => 0, 'dropped' => null, 'read_at' => null];

    /** In place of a label: the person was asked which voice is theirs and cannot say. For everybody else it is not known. */
    private const NOT_SURE = '';

    /** A source in one of these states was read here, or is going to be. */
    private const KNOWN = ['waiting', 'reading', 'read'];

    private ?string $zone = null;

    private ?User $person = null;

    private function __construct(
        public readonly string $projectId,
        private readonly int $workspaceId,
        private readonly int $userId,
    ) {}

    /** The facts of [$projectId], with its workspace and its maker; anything missing or not belonging together throws. */
    public static function of(?string $projectId, ?int $workspaceId, ?int $userId): self
    {
        if ($projectId === null || $projectId === '' || $workspaceId === null || $userId === null) {
            throw new LogicException('Facts are opened with a project, its workspace and its person together.');
        }
        self::onlyFor($workspaceId, $userId);
        $belongs = Client::acrossPeople()->whereKey($projectId)->where('workspace_id', $workspaceId)->where('user_id', $userId)->exists();
        if (! $belongs) {
            throw new LogicException('This project, workspace and person do not belong together.');
        }

        return new self($projectId, $workspaceId, $userId);
    }

    /** Nobody who is signed in opens the facts of somebody else, or those of another workspace. */
    private static function onlyFor(int $workspaceId, int $userId): void
    {
        $here = CurrentWorkspace::id();
        $person = CurrentWorkspace::userId();
        if (($here !== null && $here !== $workspaceId) || ($person !== null && $person !== $userId)) {
            throw new LogicException('Facts are opened only for the person who is signed in.');
        }
    }

    /**
     * The door of the project this agreement (any version of it), this fact or this topic is of, for an address that names
     * nothing else. Null when this person has no such row in this workspace, so the address answers 404.
     */
    public static function ofAgreement(string $agreementId, ?int $workspaceId, ?int $userId): ?self
    {
        return self::holding(ClientAgreement::class, $agreementId, $workspaceId, $userId);
    }

    public static function ofFact(string $factId, ?int $workspaceId, ?int $userId): ?self
    {
        return self::holding(ClientFact::class, $factId, $workspaceId, $userId);
    }

    public static function ofTopic(string $topicId, ?int $workspaceId, ?int $userId): ?self
    {
        return self::holding(ClientTopic::class, $topicId, $workspaceId, $userId);
    }

    /** @param  class-string<ClientAgreement|ClientFact|ClientTopic>  $model */
    private static function holding(string $model, string $id, ?int $workspaceId, ?int $userId): ?self
    {
        if ($workspaceId === null || $userId === null) {
            return self::of(null, $workspaceId, $userId);
        }
        $projectId = $model::query()->withoutGlobalScopes([WorkspaceScope::class, OwnerScope::class])
            ->whereKey($id)->where(['workspace_id' => $workspaceId, 'user_id' => $userId])->value('client_id');

        return $projectId === null ? null : self::of($projectId, $workspaceId, $userId);
    }

    // ---- Topics --------------------------------------------------------------------------------------------------

    /** @return list<TopicRow> */
    public function topics(): array
    {
        return array_values($this->rows(ClientTopic::class)->with(['covers' => fn ($q) => $q->withoutGlobalScopes([WorkspaceScope::class, OwnerScope::class])])
            ->orderBy('slug')->get()->reject(static fn (ClientTopic $topic): bool => NameForms::isOne($topic->slug))->values()->map(fn (ClientTopic $topic): array => [
                'id' => $topic->id,
                'slug' => $topic->slug,
                'kind' => $topic->kind,
                'names' => $topic->names,
                'words' => $topic->words ?? [],
                'holds' => array_values($topic->covers->modelKeys()),
                'made_by' => $topic->made_by,
                'made_at' => $topic->created_at,
                'confirmed_at' => $topic->confirmed_at,
                'asked_at' => $topic->asked_at,
            ])->all());
    }

    /**
     * How names of this project are written in the other alphabets (NameForms). They are kept beside the topics and are none:
     * nobody speaks of them, no fact is about them, and `topics` does not show them.
     *
     * @return array<string, array<string, string>> by their id: the name by language, what was typed first
     */
    public function nameForms(): array
    {
        return $this->rows(ClientTopic::class)->where('kind', 'person')->get(['slug', 'names'])->filter(static fn (ClientTopic $topic): bool => NameForms::isOne($topic->slug))
            ->mapWithKeys(static fn (ClientTopic $topic): array => [$topic->slug => $topic->names])->all();
    }

    /**
     * The projects that keep names in other alphabets, for the night that drops those of deleted names. Ids only.
     *
     * @return list<string>
     */
    public static function withNameForms(): array
    {
        return ClientTopic::query()->withoutGlobalScopes()->where('kind', 'person')->where('slug', 'like', 'name-%')->distinct()->orderBy('client_id')->pluck('client_id')->all();
    }

    /**
     * Those of names this project no longer has go: a name that was deleted is not kept in other letters.
     *
     * @param  list<string>  $ids
     */
    public function dropNameForms(array $ids): void
    {
        $ids = array_values(array_filter($ids, NameForms::isOne(...)));
        if ($ids !== []) {
            $this->saving(fn () => $this->rows(ClientTopic::class)->whereIn('slug', $ids)->get()->each(static fn (ClientTopic $topic) => $topic->delete()));
        }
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
        return $this->saving(fn (): string => $this->rows(ClientTopic::class)->where('slug', $slug)->lockForUpdate()->value('id')
            ?? ClientTopic::query()->create([...$this->keys(), 'slug' => $slug, 'kind' => $kind, 'names' => $names, 'words' => $words, 'made_by' => $madeBy])->id);
    }

    /** Says that [$topicId] ("everything") holds [$heldId] ("the app"), both of this project. */
    public function holdTopic(string $topicId, string $heldId): void
    {
        $this->saving(fn () => $this->one(ClientTopic::class, $topicId, lock: true)->cover($this->one(ClientTopic::class, $heldId, lock: true)));
    }

    // ---- Facts ---------------------------------------------------------------------------------------------------

    /**
     * The facts whose proof opens now, newest said first; of one topic when [$topicId] is given. What the person fixed is
     * there with the value it had; what is "Not important" to them is not.
     *
     * @return list<FactRow>
     */
    public function facts(?string $topicId = null): array
    {
        return array_values($this->openFacts()->important()
            ->when($topicId !== null, fn (Builder $q) => $q->where('topic_id', $this->one(ClientTopic::class, (string) $topicId)->id))
            ->get()->map($this->factRow(...))->all());
    }

    /**
     * The deal: for each topic its newest closed fact, when that one is agreed and its proof opens. A topic has no sure
     * deal, and is left out, while another value waits for the person that was said later, and while a call waits to be
     * read that began later: a warning with the older value could be wrong. "Right" after that call makes it sure again
     * (confirm).
     *
     * What is unread is asked before the facts: a call whose reading ends in between is unread here, or its facts are seen.
     * And what waits before what stands: a yes that is confirmed in between is seen as one of the two.
     *
     * @param  array{unread: Unread|null, ...}|null  $reading  what reading() said a moment ago
     * @return array<string, FactRow> by topic id
     */
    public function deal(?array $reading = null): array
    {
        $unread = ($reading ?? $this->reading())['unread'];
        // A yes to another price than the one there is waits like every yes: the deal is not sure while it does.
        $waiting = $this->openFacts(self::SHOWN)->whereNotNull('topic_id')->waiting()->get();

        return self::sure($this->openFacts()->whereNotNull('topic_id')->standing()->get(), $waiting, $unread)->map($this->factRow(...))->all();
    }

    /**
     * The sure deals, as `deal` says, among what was closed and stands and what waits for the person: both newest said
     * first, of one file.
     *
     * @param  Collection<int, ClientFact>  $closed
     * @param  Collection<int, ClientFact>  $waiting
     * @param  Unread|null  $unread
     * @return Collection<string, ClientFact> by topic id
     */
    private static function sure(Collection $closed, Collection $waiting, ?array $unread): Collection
    {
        $waiting = $waiting->unique('topic_id')->keyBy('topic_id');

        return $closed->unique('topic_id')->keyBy(fn (ClientFact $fact): string => (string) $fact->topic_id)
            ->filter(fn (ClientFact $fact): bool => $fact->status === 'agreed'
                && ($unread === null || $fact->happened_at >= $unread['from'] || $fact->confirmed_at >= $unread['to']))
            ->reject(fn (ClientFact $fact): bool => ($other = $waiting->get($fact->topic_id)) !== null
                && ($fact->value === null || $other->value != $fact->value) && ! self::saidLater($fact, $other));
    }

    /**
     * What the other side said yes to in a call and nobody read back, newest first: shown to the person to answer with
     * Right, Fix or Not important. Until then it is no deal.
     *
     * @return list<FactRow>
     */
    public function waiting(): array
    {
        return array_values($this->openFacts(self::SHOWN)->waiting()->get()->map($this->factRow(...))->all());
    }

    /**
     * The prices that a reading gave to a thing which has another one, newest said first: they wait for the person ("Two prices.
     * Which one is right?") and are in no other list, no pack, no comparison and no sentence.
     *
     * @return list<FactRow>
     */
    public function doubts(): array
    {
        return array_values($this->openFacts(['changed'])->whereNull('verdict')->whereNull('replaced_at')->get()->map($this->factRow(...))->all());
    }

    /**
     * What two engines heard differently, newest said first, with the first reading as the fact and the other one in `second`: the page
     * of the project asks which one is right. It is in no other list, no pack, no count, no comparison and no sentence. What stands on
     * the same words is asked about once: a promise and its day.
     *
     * @return list<FactRow>
     */
    public function heardTwoWays(): array
    {
        $asked = $this->openFacts(['doubt'])->whereNull('verdict')->whereNull('replaced_at')->get()
            // Whichever reading the yes belongs to: they see it before a tap makes it a deal.
            ->each(static fn (ClientFact $fact) => $fact->answer ??= $fact->second['answer'] ?? null)
            // Only what the page would show when it is right: about something, or with a yes to it.
            ->filter(static fn (ClientFact $fact): bool => FactProof::isWhole($fact) && ($fact->topic_id !== null || $fact->answer !== null));
        $things = $this->things();
        $questions = [];
        foreach ($asked->sortBy(static fn (ClientFact $fact): bool => $fact->topic_id === null) as $at => $fact) {
            $same = array_find_key($questions, static fn (ClientFact $one): bool => self::isOneQuestion($one, $fact, $things));
            if ($same === null) {
                $questions[$at] = $fact;
            } else {
                $questions[$same]->answer ??= $fact->answer; // One tap answers for both, so they see the yes to either.
            }
        }
        ksort($questions);

        return array_values(array_map($this->factRow(...), $questions));
    }

    /** Whether this id is of something in this project that two engines heard differently, also when it was answered since. */
    public function isAsked(string $factId): bool
    {
        return array_any($this->rows(ClientFact::class)->whereKey($factId)->get()->all(), static fn (ClientFact $fact): bool => isset($fact->second['quote']));
    }

    /**
     * The person says which of two readings is right, or that neither is. The right one is a fact from then on as if both engines had
     * heard it, and nobody holds it against an engine any more: with a yes to it that they were shown it is a deal, and a price beside
     * another one waits for "Which one is right?" as every price does. Of a reading that is no fact ("we can not do it for 5,000"), and
     * of neither, nothing stays but their answer. What was heard is not asked about twice.
     *
     * @param  'first'|'second'|'neither'  $which
     * @return 'stands'|'out'|null null when it is too late, and nothing changed: it was answered another way, or its proof does not open now
     */
    public function heardRight(string $factId, string $which): ?string
    {
        return $this->saving(function () use ($factId, $which): ?string {
            $fact = $this->one(ClientFact::class, $factId, lock: true);
            if ($fact->proof_state !== 'doubt' || $fact->verdict !== null || $fact->replaced_at !== null || ! $this->opens($factId, ['doubt'])) {
                // The same press twice is one answer.
                $isOut = $fact->proof_state === 'doubt' && $fact->verdict === 'not_important';
                $was = isset($fact->second['is_first']) ? 'second' : 'first';

                return match (true) {
                    $isOut => $which === 'neither' || ($which === 'second' && self::otherReading($fact) === null) ? 'out' : null,
                    default => $fact->confirmed_at !== null && isset($fact->second['quote']) && $which === $was ? 'stands' : null,
                };
            }
            $things = $this->things();
            $same = $this->openFacts(['doubt'])->where($fact->only(['capture_session_id', 'transcript_id', 'segment_index']))->whereNull('verdict')->whereNull('replaced_at')->lockForUpdate()->get()
                ->filter(static fn (ClientFact $one): bool => self::isOneQuestion($one, $fact, $things));
            foreach ($same as $one) {
                $other = $which === 'second' ? self::otherReading($one) : null;
                if ($which === 'neither' || ($which === 'second' && $other === null)) {
                    $one->update(['verdict' => 'not_important']);

                    continue;
                }
                if ($other !== null && isset($one->second['is_theirs'])) {
                    $this->ownReading($one, $other);

                    continue;
                }
                if ($other !== null) {
                    self::takeOther($one, $other);
                    // Another fact says these very words already: this one needs no mark against being read twice.
                    $one->fingerprint = $this->rows(ClientFact::class)->where('fingerprint', $one->fingerprint)->whereKeyNot($one->id)->exists() ? null : $one->fingerprint;
                }
                $this->answered($one);
                $one->update($this->asRight($one));
                $this->settle($one);
            }
            $this->letStand();

            return $which === 'neither' || ($which === 'second' && ! isset($fact->refresh()->second['is_first'])) ? 'out' : 'stands';
        }, $this->sourceOf($factId));
    }

    /**
     * They took the reading that only older words of the call have. Their own entry says it, as after "Fix", so no other words take it
     * away; what both engines hear now is put right by it.
     *
     * @param  array<string, mixed>  $other  what `otherReading` gave
     */
    private function ownReading(ClientFact $fact, array $other): void
    {
        $taken = (clone $fact)->fill(Arr::only($other, self::READING));
        $waits = self::isPrice($taken) && $this->besides($taken, $taken->value) !== null;
        $own = $this->ownEntry($taken, $taken->status !== 'accepted' ? $taken->status : ($waits ? 'offered' : 'agreed'), [...$taken->only(['quote', 'value', 'language', 'reader']), 'proof_state' => $waits ? 'changed' : 'ok']);
        // Of the two readings only this one is left here, for what the call says later.
        $fact->update(['verdict' => 'fixed', 'confirmed_at' => now(), 'replaced_at' => now(), 'replaced_by' => $own->id, 'proof_state' => 'ok', 'second' => [...Arr::only($fact->second ?? [], ['quote']), 'is_first' => true]]);
        $this->answered($own);
        $this->settle($own);
    }

    /**
     * How a reading stands that the person took: right, and a deal with a yes to it. A price beside another one only waits, for they
     * were asked which one was said and not yet which one counts.
     *
     * @return array<string, mixed>
     */
    private function asRight(ClientFact $fact): array
    {
        return ['confirmed_at' => now(), ...(match (true) {
            self::isPrice($fact) && $this->besides($fact, $fact->value) !== null => ['proof_state' => 'changed'],
            $fact->status === 'accepted' => ['verdict' => 'right', 'proof_state' => 'ok', 'status' => 'agreed', 'closed_by' => 'user'],
            default => ['verdict' => 'right', 'proof_state' => 'ok'],
        })];
    }

    /** They took this reading of two, and it waits beside another price since. */
    private static function isTaken(ClientFact $fact): bool
    {
        return $fact->verdict === null && $fact->confirmed_at !== null && isset($fact->second['quote']);
    }

    /**
     * Without what two engines heard differently while nobody has said which reading is right: it is no price beside another one, and
     * an answer about others is none about it.
     *
     * @param  Builder<ClientFact>  $facts
     * @return Builder<ClientFact>
     */
    private static function withoutTwoWays(Builder $facts): Builder
    {
        return $facts->where(static fn (Builder $q) => $q->whereNull('second')->orWhereNotNull('confirmed_at'));
    }

    /**
     * One tap answers for both: the same readings of the same place, about one thing, or one of the two is about none. A promise and
     * its day have a topic each, with one name.
     *
     * @param  array<string, NamedTopic>  $things
     */
    private static function isOneQuestion(ClientFact $one, ClientFact $other, array $things): bool
    {
        [$thing, $same] = [$things[$one->topic_id ?? ''] ?? null, $things[$other->topic_id ?? ''] ?? null];

        return self::readings($one) === self::readings($other) && ($one->topic_id === $other->topic_id || $thing === null || $same === null || $thing->isCalled($same));
    }

    /** @return array<string, NamedTopic> the topics of the project by their id */
    private function things(): array
    {
        return array_map(NamedTopic::known(...), array_column($this->topics(), null, 'id'));
    }

    /** What two engines heard in one place: the same for a promise and for its day. */
    private static function readings(ClientFact $fact): string
    {
        return (string) json_encode([$fact->transcript_id, $fact->segment_index, $fact->value['value'] ?? $fact->quote, $fact->second['value']['value'] ?? $fact->second['quote'] ?? null]);
    }

    /**
     * The columns of [$fact] when its other reading is the right one, with the reading it had in `second`. Null: the other one is no fact.
     *
     * @return array<string, mixed>|null
     */
    private static function otherReading(ClientFact $fact): ?array
    {
        $other = $fact->second;

        return ! isset($other['status']) ? null : [...Arr::only($other, self::READING), 'second' => [...$fact->only(self::READING), ...(isset($other['is_first']) ? [] : ['is_first' => true])]];
    }

    /** @param  array<string, mixed>  $other  what `otherReading` gave */
    private static function takeOther(ClientFact $fact, array $other): void
    {
        $fact->fill($other);
        $fact->fingerprint = self::fingerprint($fact);
    }

    /**
     * The promises that are "Not important" to the person, without their words: they are in no list, and an older one of the
     * same side about the same topic is settled with them. Only while their proof opens: a call that is in another project
     * now says nothing here.
     *
     * @return list<array{id: string, topic_id: ?string, said_by: ?string, happened_at: ?Carbon, start_ms: ?int}>
     */
    public function dismissedPromises(): array
    {
        return array_values($this->rows(ClientFact::class)->withOpenProof()->where(['kind' => 'promise', 'verdict' => 'not_important'])
            ->get(['id', 'topic_id', 'said_by', 'happened_at', 'start_ms'])->map(fn (ClientFact $fact): array => [
                'id' => $fact->id, 'topic_id' => $fact->topic_id, 'said_by' => $fact->said_by, 'happened_at' => $fact->happened_at, 'start_ms' => $fact->start_ms,
            ])->all());
    }

    /**
     * One fact as it stands now, whatever the person said about it, also when another one took its place (`replaced_by`).
     *
     * @return FactRow|null null when its proof does not open now, and for an id that is not of this project
     */
    public function fact(string $factId): ?array
    {
        $fact = $this->openFacts(self::SHOWN)->whereKey($factId)->first();

        return $fact === null ? null : $this->factRow($fact);
    }

    /**
     * What was heard in one call or voice note of this project, newest said first, for the page after it: also what the
     * person answered already, so nothing on the page jumps. `state` is how far the reading of its words is, and null while
     * nobody began, also when they were written down anew.
     *
     * @return array{state: string|null, facts: list<FactRow>}
     */
    public function heardIn(string $recordingId): array
    {
        $words = Transcript::query()->where(['capture_session_id' => $recordingId, 'kind' => TranscriptKind::Final])->select('id');

        return [
            'state' => $this->rows(ClientFactSource::class)->where('capture_session_id', $recordingId)->whereIn('transcript_id', $words)->value('state'),
            // Not what the person picked out of this call: that is their own entry.
            'facts' => array_values($this->openFacts(self::SHOWN)->where('capture_session_id', $recordingId)->where('source_type', '!=', 'user')->get()->map($this->factRow(...))->all()),
        ];
    }

    /** Why this call still waits to be read, in a fixed word (wasRead); null: it does not wait, or it is only not its turn yet. */
    public function whyItWaits(string $recordingId): ?string
    {
        $words = Transcript::query()->where(['capture_session_id' => $recordingId, 'kind' => TranscriptKind::Final])->select('id');

        return $this->rows(ClientFactSource::class)->where(['capture_session_id' => $recordingId, 'state' => 'waiting'])->whereIn('transcript_id', $words)->value('reason');
    }

    /**
     * Saves one fact. Its project, workspace and person are this door's; a row it points to must be of this project. A
     * deal takes the place of the one before it, or finds that a later one is there already (settle). A call may be read
     * again: what the person said about it since holds (keepTheirWord).
     *
     * @param  array<string, mixed>  $fact  the columns of client_facts
     * @return string|null its id; null when this very fact is there already (its fingerprint)
     */
    public function addFact(array $fact): ?string
    {
        return $this->add($fact, static fn (ClientFact $new): bool => false);
    }

    /**
     * Saves one fact that a model pointed at. Code does not decide alone which of two prices a thing has: the price that is
     * there stays, and another one for the same thing waits for the person, unless its own line names the old one as gone. And
     * no reading closes a deal: only the person does, or both sides in a read back.
     *
     * @param  array<string, mixed>  $fact  the columns of client_facts
     * @param  list<int|float|string>|null  $changes  the old price that the line names as gone (Facts\Change)
     * @return string|null as `addFact`
     */
    public function addRead(array $fact, ?array $changes = null): ?string
    {
        if (isset($fact['closed_by']) || in_array($fact['status'] ?? null, ClientFact::DEAL_STATUSES, true)) {
            throw new LogicException('What was read closes no deal.');
        }

        return $this->add($fact, fn (ClientFact $new): bool => $this->isInDoubt($new, $changes));
    }

    /**
     * @param  array<string, mixed>  $fact
     * @param  Closure(ClientFact): bool  $isInDoubt  asked once the person's own word about it is known
     */
    private function add(array $fact, Closure $isInDoubt): ?string
    {
        try {
            // Its own savepoint: a fact that is there already must not end the caller's transaction.
            return $this->saving(function () use ($fact, $isInDoubt): string {
                $new = new ClientFact([...$fact, ...$this->keys()]);
                $new->fill(['fingerprint' => $fact['fingerprint'] ?? self::fingerprint($new)]);
                $place = in_array($new->source_type, ['call', 'voice_note', 'document'], true) ? $this->keepTheirWord($new) : null;
                if ($new->proof_state === 'doubt' && $new->isChecked()) {
                    $new->proof_state = 'ok'; // The person has said that this reading is right.
                }
                if ($place === null && $isInDoubt($new)) {
                    $new->proof_state = 'changed';
                }
                $new->save();
                $place === null ? $this->settle($new) : $place->update(['replaced_at' => now(), 'replaced_by' => $new->id]);

                return $new->id;
            }, $fact);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * [$new] is another price than its thing has, and nothing says that it takes that place. What waits like that itself is no
     * price the thing has, and neither is one that cannot be shown: nobody could choose between the two.
     *
     * Of two prices in one source, one whose sentence names the thing and nothing else is surely meant for it. When that one comes
     * second, the first one waits: "This table for the printer is 340." – "The printer is 1,200." One that was said yes to only gives
     * way like that to another yes.
     *
     * @param  list<int|float|string>|null  $changes
     */
    private function isInDoubt(ClientFact $new, ?array $changes): bool
    {
        if ($new->topic_id === null || ! self::isPrice($new) || $new->proof_state !== 'ok' || $this->isAnswered($new)) {
            return false;
        }
        $topic = $this->one(ClientTopic::class, $new->topic_id, lock: true);
        $names = array_values(array_unique([...array_values($topic->names), ...array_merge(...array_values($topic->words ?? []))]));
        $isPlain = static fn (ClientFact $fact): bool => Change::isPlain($fact->quote, $fact->language, $names, $fact->value['value'] ?? null);
        $source = $new->only(['capture_session_id', 'client_file_id']);
        $there = $this->prices($new->topic_id)->where(fn (Builder $q) => $q->withOpenProof()->orWhere(fn (Builder $edited) => $this->isLookedAt($edited, except: $new->capture_session_id)))
            ->newestFirst()->lockForUpdate()->get()->filter(fn (ClientFact $fact): bool => self::isPrice($fact) && FactProof::isWhole($fact));
        $first = $isPlain($new) ? $there->filter(fn (ClientFact $fact): bool => $fact->only(array_keys($source)) === $source && ! $this->isAnswered($fact) && (! $this->saidYes($fact) || $this->saidYes($new)) && ! TwoValues::isSame($fact->value, $new->value) && ! $isPlain($fact)) : new Collection;
        $rest = $there->diff($first);
        $stands = array_filter([$rest->firstWhere('status', 'agreed'), $rest->first()]);
        $takesPlaceOf = static fn (ClientFact $fact): bool => in_array($fact->value['value'], $changes ?? [], false) && ($new->value['per'] ?? null) === ($fact->value['per'] ?? null)
            && $new->said_by !== null && $new->said_by === $fact->said_by && self::saidLater($new, $fact);
        if ($stands !== [] && ! array_any($stands, static fn (ClientFact $fact): bool => TwoValues::isSame($fact->value, $new->value)) && ! array_all($stands, $takesPlaceOf)) {
            return true;
        }
        $first->each->update(['proof_state' => 'changed']);

        return false;
    }

    /** A sum of money, or a mere number, that something costs. */
    private static function isPrice(ClientFact $fact): bool
    {
        return $fact->kind === 'price' && in_array($fact->value['kind'] ?? null, ['amount', 'number'], true) && is_numeric($fact->value['value'] ?? null);
    }

    /** @return Builder<ClientFact> what was said to be the price of a thing and is not behind another one or "Not important" */
    private function prices(string $topicId): Builder
    {
        return $this->rows(ClientFact::class)->where(['topic_id' => $topicId, 'kind' => 'price'])->important()->whereNull('replaced_at');
    }

    /**
     * Facts of a call whose words were edited a moment ago: they are hidden, and may well say the same when code has looked.
     *
     * @param  Builder<ClientFact>  $facts
     * @param  string|null  $except  the call that is looked at now
     * @return Builder<ClientFact>
     */
    private function isLookedAt(Builder $facts, ?string $except = null): Builder
    {
        return self::withoutTwoWays($facts->where('proof_state', 'waiting'))->whereIn('capture_session_id', $this->rows(ClientFactSource::class)->where(['state' => 'waiting', 'reason' => 'edited'])
            ->when($except !== null, fn (Builder $q) => $q->where('capture_session_id', '!=', $except))->whereNotNull('capture_session_id')->select('capture_session_id'));
    }

    /**
     * After a reading, when a call or a paper went, or when the person answered: a price that waited beside another one, when nothing
     * is left that it could be compared with, is the price its thing has. A right price would be lost for ever, for the person is only
     * asked about two.
     */
    public function letStand(): void
    {
        $this->saving(function (): void {
            $doubts = $this->rows(ClientFact::class)->withOpenProof(['changed'])->whereNull('verdict')->whereNull('replaced_at')->orderBy('happened_at')->orderBy('id')->lockForUpdate()->get()->groupBy('topic_id');
            foreach ($doubts as $topicId => $alone) {
                // One in Trash counts: it can come back. One that is not important to the person does not.
                $others = $this->prices($topicId)
                    ->where(fn (Builder $q) => $q->where('proof_state', 'ok')->orWhere(fn (Builder $edited) => $this->isLookedAt($edited)))->lockForUpdate()->get()->all();
                if (! array_any($others, self::isPrice(...))) {
                    ($alone->first($this->saidYes(...)) ?? $alone->first())?->update(['proof_state' => 'ok']);
                }
            }
        });
    }

    /**
     * What makes a fact of a source the same one, so reading it twice adds nothing twice: the line and its words, what they
     * are about and what they say. The same line of a new transcript is another one, because the old one's proof is gone.
     */
    private static function fingerprint(ClientFact $fact): ?string
    {
        $source = $fact->transcript_id ?? $fact->client_file_id ?? $fact->source_url;
        if ($source === null || $fact->source_type === 'user') {
            return null;
        }

        return ClientFact::fingerprint($fact->source_type, $source, (string) ($fact->segment_index ?? $fact->line_ref), $fact->kind, (string) $fact->topic_id,
            $fact->status, json_encode($fact->value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), Text::fold((string) preg_replace('/\s+/u', ' ', $fact->quote)));
    }

    /**
     * The person taps "Right": what was accepted in the call is a deal from now on, and what is a deal already is sure
     * again. What was only said or offered is heard right, and stays what it is. A price that was not important before counts again,
     * and one that stood in its place meanwhile waits beside it as it did.
     *
     * @return bool false when it is too late, and nothing changed: another value took its place, they fixed it before, or
     *              its proof does not open now
     */
    public function confirm(string $factId): bool
    {
        return $this->saving(function () use ($factId): bool {
            $fact = $this->asked($factId);
            if ($fact === null || $fact->replaced_at !== null) {
                return false;
            }
            $this->answered($fact);
            $wasInDoubt = $fact->proof_state === 'changed';
            $other = $fact->verdict === 'not_important' && self::isPrice($fact) ? $this->besides($fact, $fact->value) : null;
            $other === null || $other->status === 'agreed' || $this->isAnswered($other) ?: $other->update(['proof_state' => 'changed']);
            $fact->update(['verdict' => 'right', 'confirmed_at' => now(), 'proof_state' => 'ok', ...($fact->status === 'accepted' ? ['status' => 'agreed', 'closed_by' => 'user'] : [])]);
            $this->settle($fact);
            if ($wasInDoubt && $fact->replaced_at === null) {
                $this->putBehind($fact, onlyBefore: true);
            }

            return true;
        });
    }

    /**
     * The person taps "Fix" and types what is right. That is a new fact by their own hand, about the same thing and of the
     * same moment, and it stands at once: a deal in place of a deal or of a yes that waited, and still an offer in place of
     * an offer. The old one stays readable with the value it had. It goes with the call or the paper the old one is from:
     * a call that was in the wrong file leaves nothing behind.
     *
     * One of two prices that is fixed says nothing about the other one, so the person is still asked which of the two is right. What
     * they typed stands meanwhile, unless the other one is a deal or what they said is right.
     *
     * @param  string  $text  what the person typed
     * @param  array<string, mixed>|null  $value  what the number reader found in it
     * @param  bool  $byAnother  somebody else may do it by now: then it is nobody's promise (Correction::isOnlyDayOrNumber)
     * @return string|null the id of the new fact; null when it is too late, and nothing changed: another correction was
     *                     there before, or the proof does not open now
     */
    public function fix(string $factId, string $text, ?array $value = null, ?string $language = null, ?string $reader = null, bool $byAnother = false): ?string
    {
        return $this->saving(function () use ($factId, $text, $value, $language, $reader, $byAnother): ?string {
            $old = $this->asked($factId);
            if ($old === null) {
                // The same button pressed twice is one correction.
                $was = $this->one(ClientFact::class, $factId, lock: true);
                $typed = $was->verdict === 'fixed' ? $this->rows(ClientFact::class)->whereKey($was->replaced_by)->lockForUpdate()->first() : null;

                return $typed?->quote === $text ? $typed->id : null;
            }
            if (trim($text) === '' || ($value === null && $old->value !== null)) {
                throw new LogicException('A correction says what is right, and gives a value where there was one.');
            }
            $this->answered($old);
            $other = $old->proof_state === 'changed' ? $this->besides($old, $value) : null;
            $waits = $other !== null && ($other->status === 'agreed' || $this->isAnswered($other));
            // Nobody said yes to the number they typed, so beside a deal it is only what was offered.
            $new = $this->ownEntry($old, $this->saidYes($old) ? ($waits ? 'offered' : 'agreed') : $old->status, ['quote' => $text, 'value' => $value, 'language' => $language, 'reader' => $reader, 'proof_state' => $waits ? 'changed' : 'ok', ...($byAnother ? ['said_by' => null] : [])]);
            $old->update(['verdict' => 'fixed', 'confirmed_at' => now(), 'replaced_at' => $old->replaced_at ?? now(), 'replaced_by' => $new->id, 'proof_state' => 'ok']);
            $waits ?: $other?->update(['proof_state' => 'changed']);
            $this->settle($new);
            $this->letStand();

            return $new->id;
        }, $this->sourceOf($factId));
    }

    /**
     * The person taps "Not important": it is in no list, no count, no call pack and no question any more. What it had
     * replaced does not come back. A price that waited beside it stands now, or is asked about beside the next one.
     *
     * @return bool false when it is too late, and nothing changed: they fixed it before, or its proof does not open now
     */
    public function notImportant(string $factId): bool
    {
        return $this->saving(function () use ($factId): bool {
            $fact = $this->asked($factId);
            if ($fact === null) {
                return false;
            }
            $this->answered($fact);
            $fact->update(['verdict' => 'not_important', 'confirmed_at' => null]);
            $this->letStand();

            return true;
        });
    }

    /**
     * "Two prices. Which one is right?": the person picks one, and it is the deal from now on, whichever was said last.
     * One that only stands in a paper, or that nobody said yes to, cannot be a deal itself: their own entry says so then,
     * with its words and of its moment, and goes with the call or the paper these are from. Every other value of the topic
     * is behind it, so they are not asked again.
     *
     * When nobody said yes to any price of the topic, there is no deal to make: the right one is what was offered.
     *
     * @return string|null the id of what stands now, the same one for the same press twice; null when it is too late, and
     *                     nothing changed: another value took its place, they fixed it before, or its proof does not open now
     */
    public function choose(string $topicId, string $factId): ?string
    {
        return $this->saving(function () use ($topicId, $factId): ?string {
            if ($this->one(ClientFact::class, $factId, lock: true)->topic_id !== $this->one(ClientTopic::class, $topicId, lock: true)->id) {
                throw new LogicException('This fact is about another topic.');
            }
            $picked = $this->asked($factId);
            if ($picked === null) {
                return null;
            }
            if ($picked->replaced_at !== null) {
                // The same press twice: their own entry says it since the first one.
                $own = $picked->verdict === 'right' ? $this->rows(ClientFact::class)->standing()->where('source_type', 'user')->whereKey($picked->replaced_by)->lockForUpdate()->first() : null;

                return $own?->value == $picked->value ? $own?->id : null;
            }
            $right = ['verdict' => 'right', 'confirmed_at' => now(), 'proof_state' => 'ok'];
            $prices = self::withoutTwoWays($this->rows(ClientFact::class)->important()->where('topic_id', $topicId))->whereNull('replaced_at')->lockForUpdate()->get();
            $isOnlyOffered = ! $prices->contains($this->saidYes(...)) && ($picked->verdict === 'right' || $prices->contains('proof_state', 'changed'));
            if ($isOnlyOffered || $this->saidYes($picked)) {
                $picked->update([...$right, ...($picked->status === 'accepted' ? ['status' => 'agreed', 'closed_by' => 'user'] : [])]);
                $stands = $picked;
            } else {
                $stands = $this->ownEntry($picked, 'agreed', $picked->only(['quote', 'value', 'language', 'reader']));
                $picked->update([...$right, 'replaced_at' => now(), 'replaced_by' => $stands->id]);
            }
            $this->answered($stands);
            $this->putBehind($stands);

            return $stands->id;
        }, $this->sourceOf($factId));
    }

    /**
     * The person said that [$stands] is right: every other value of its topic is behind it.
     *
     * @param  bool  $onlyBefore  they were asked about this one alone: what was said later still waits for them
     */
    private function putBehind(ClientFact $stands, bool $onlyBefore = false): void
    {
        $others = self::withoutTwoWays($this->rows(ClientFact::class)->important()->where('topic_id', $stands->topic_id))->whereNull('replaced_at')->whereKeyNot($stands->id)->lockForUpdate()->get();
        foreach ($onlyBefore ? $others->reject(fn (ClientFact $other): bool => self::saidLater($other, $stands)) : $others as $other) {
            if ($this->saidYes($other) || (($other->value['kind'] ?? null) === ($stands->value['kind'] ?? null) && $other->value != $stands->value)) {
                $other->update(['replaced_at' => now(), 'replaced_by' => $stands->id]);
            }
        }
    }

    /**
     * The price that a thing has while [$fact] waits beside it: the deal, or else the last one. None when it is the same as [$value].
     *
     * @param  array<string, mixed>|null  $value  what the person typed in place of [$fact], or its own
     */
    private function besides(ClientFact $fact, ?array $value): ?ClientFact
    {
        $there = $this->prices((string) $fact->topic_id)->withOpenProof()->newestFirst()->lockForUpdate()->get()->filter(self::isPrice(...));
        $stands = $there->firstWhere('status', 'agreed') ?? $there->first();

        return $stands === null || TwoValues::isSame($stands->value, $value ?? []) ? null : $stands;
    }

    /** The person answers "Later" when they are asked which of two values is right: `asked_at` says when. */
    public function askedAbout(string $topicId): void
    {
        $this->saving(fn () => $this->one(ClientTopic::class, $topicId, lock: true)->update(['asked_at' => now()]));
    }

    /**
     * The fact a person answers: read under the lock, so of two answers at one moment the second sees the first. A
     * correction is the last word about the old fact, and nobody answers what no screen shows any more.
     */
    private function asked(string $factId): ?ClientFact
    {
        $fact = $this->one(ClientFact::class, $factId, lock: true);

        return $fact->verdict === 'fixed' || ! $this->opens($factId) ? null : $fact;
    }

    /** @param  list<string>  $states */
    private function opens(string $factId, array $states = self::SHOWN): bool
    {
        return $this->rows(ClientFact::class)->whereKey($factId)->withOpenProof($states)->lockForUpdate()->value('id') !== null;
    }

    /** Somebody said yes to it, or closed it: a deal, or one that waits for the person. */
    private function saidYes(ClientFact $fact): bool
    {
        return in_array($fact->status, ['accepted', ...ClientFact::DEAL_STATUSES], true);
    }

    /**
     * What the person says themselves, about the same thing as [$of], of the same moment and from the same call or paper.
     *
     * @param  array<string, mixed>  $words  quote, value, language and reader; and said_by when it is not the one of [$of]
     */
    private function ownEntry(ClientFact $of, string $status, array $words): ClientFact
    {
        return ClientFact::query()->create([...$of->only(['said_by']), ...$words, ...$of->only(['topic_id', 'kind', 'happened_at', 'capture_session_id', 'client_file_id']), ...$this->keys(), 'status' => $status,
            'closed_by' => $status === 'agreed' ? 'user' : null, 'source_type' => 'user', 'made_by' => 'user', 'confirmed_at' => now()]);
    }

    /**
     * The call or paper of a fact, to be locked above the project: it is of the same one for ever, so it can be read before.
     *
     * @return array<string, string|null>
     */
    private function sourceOf(string $factId): array
    {
        return $this->rows(ClientFact::class)->whereKey($factId)->first(['capture_session_id', 'client_file_id'])?->only(['capture_session_id', 'client_file_id']) ?? [];
    }

    /** The person says what is right about what somebody said yes to: from now on nothing they knew changes it by itself. */
    private function answered(ClientFact $fact): void
    {
        if ($fact->topic_id !== null && $this->saidYes($fact)) {
            $this->one(ClientTopic::class, $fact->topic_id, lock: true)->update(['answered_at' => now()]);
        }
    }

    /**
     * Before [$new] is saved. A call may be read again, because its words got better or a line was edited, and its old facts
     * go with the old words; what the person said about it since holds all the same. The same thing heard once more keeps
     * their answer and is not asked again. Another value never takes the place of what they said is right: it waits for
     * them. And what another call replaced does not come back.
     *
     * @return ClientFact|null what they said is right and [$new] says in the new words: it takes that very place
     */
    private function keepTheirWord(ClientFact $new): ?ClientFact
    {
        $answered = $this->rows(ClientFact::class)->where($new->only(['capture_session_id', 'client_file_id', 'topic_id', 'kind']))
            ->where(static fn (Builder $q) => $q->whereNotNull('verdict')->orWhereNotNull('replaced_at')->orWhere(static fn (Builder $taken) => $taken->whereNotNull('confirmed_at')->whereNotNull('second')))->orderByDesc('id')->lockForUpdate()->get();
        // This reading they took: it was right, and may be put right or "Not important" since. Of neither reading it was none.
        $isNeither = static fn (ClientFact $old): bool => $old->verdict === 'not_important' && $old->proof_state === 'doubt';
        $isTaken = static fn (ClientFact $old): bool => self::isTaken($old) || ($old->verdict !== null && ! $isNeither($old));
        // Of two answers about the same two readings the later one counts.
        $answered = $answered->reject(fn (ClientFact $old): bool => $answered->contains(fn (ClientFact $later): bool => $later->transcript_id !== $old->transcript_id && strcmp($later->id, $old->id) > 0 && $this->isBeside($later, $old)));
        $took = fn (ClientFact $fact): bool => $answered->contains(fn (ClientFact $old): bool => $isTaken($old) && $this->saysTheSame($old, $fact));
        $other = $new->proof_state === 'doubt' ? self::otherReading($new) : null;
        $tookThis = $took($new);
        // They took the other one, and this very one was wrong. The newest words in which they did that count.
        $right = $tookThis ? null : $answered->first(fn (ClientFact $old): bool => $isTaken($old) && $this->isBeside($old, $new));
        if ($other !== null && ! $tookThis && $took((clone $new)->fill($other))) {
            self::takeOther($new, $other); // Of these two readings they took the second one.
            $new->proof_state = 'ok';
        } elseif ($tookThis && $new->proof_state === 'doubt') {
            $new->proof_state = 'ok'; // And here the first one.
        } elseif ($right?->verdict === 'fixed' && $right->transcript_id !== $new->transcript_id && $new->proof_state === 'ok') {
            $new->fill([...$right->only(['verdict', 'confirmed_at', 'replaced_by']), 'replaced_at' => now()]); // What they typed stands.

            return null;
        } elseif ($right !== null && $right->transcript_id !== $new->transcript_id) {
            // New words have it for sure now, and the proof of the right one is gone with the old words: they are asked once more, and
            // nothing goes without a word. A yes to the right one is shown with it while its words are there.
            $yes = $this->yesAgain($right, $new);
            $of = $this->saidYes($right) ? ['status' => $yes === null ? 'offered' : 'accepted', 'answer' => $yes] : $right->only(['status', 'answer']);
            $new->fill($new->proof_state === 'doubt' ? [] : ['proof_state' => 'doubt', 'second' => [...$right->only(self::READING), ...$of, 'is_theirs' => true]]);
        } elseif ($right !== null && in_array($right->proof_state, self::SHOWN, true)) {
            $new->fill(['verdict' => 'not_important', 'proof_state' => 'doubt']); // The right one stands. Words they put right themselves hide it first.

            return null;
        }
        // That neither is right holds for the second one too, in words that came later. What they type in the same words is said by them.
        $neither = $answered->first(fn (ClientFact $old): bool => $isNeither($old) && ($this->saysTheSame($old, $new) || $this->isBeside($old, $new)));
        $was = $answered->filter(fn (ClientFact $old): bool => $this->saysTheSame($old, $new) || ($old->is($neither) && $old->transcript_id !== $new->transcript_id))->sortBy([
            fn (ClientFact $a, ClientFact $b): int => [self::between($a, $new), self::apart($a, $new)] <=> [self::between($b, $new), self::apart($b, $new)],
            fn (ClientFact $a, ClientFact $b): int => ($a->verdict === null) <=> ($b->verdict === null),
        ])->first();
        $new->fill(match ($was?->verdict) {
            // Neither of two readings was right: such an answer is about what was heard, and settles nothing.
            'not_important' => ['verdict' => 'not_important', ...($was->proof_state === 'doubt' ? ['proof_state' => 'doubt'] : [])],
            'fixed' => [...$was->only(['verdict', 'confirmed_at', 'replaced_by']), 'replaced_at' => now()],
            'right' => [...$was->only(['verdict', 'confirmed_at']), ...($new->status === 'accepted' ? ['status' => 'agreed', 'closed_by' => 'user'] : [])],
            // A price they took, which waits beside another one: that one may only come later in these words, so it waits first (letStand).
            default => $was !== null && self::isTaken($was) ? ['confirmed_at' => $was->confirmed_at, 'proof_state' => 'changed'] : [],
        });
        if (($was?->replaced_at === null && $new->proof_state === 'changed') || $new->topic_id === null || ! $this->saidYes($new) || $new->verdict === 'not_important' || $new->replaced_at !== null) {
            return null;
        }

        $closed = $this->rows(ClientFact::class)->closed()->where('topic_id', $new->topic_id)->newestFirst()->lockForUpdate()->get();
        $stands = $closed->firstWhere('replaced_at', null);
        $behind = ['replaced_at' => now(), 'replaced_by' => $stands?->id];
        if ($was !== null && $was->is($stands) && ! $this->opens($was->id)) {
            return $was;
        }
        // It was behind what the person picked, or behind another call: not only behind an older reading of this call.
        $by = $was?->replaced_at === null ? null : $this->rows(ClientFact::class)->whereKey($was->replaced_by)->lockForUpdate()->first();
        $elsewhere = $was?->replaced_at !== null && ($by === null || $by->confirmed_at !== null || $by->capture_session_id !== $new->capture_session_id);
        if ($elsewhere && $stands !== null && ($stands->is($by) || self::saidLater($stands, $new))) {
            $new->fill($behind);

            return null;
        }
        if ($closed->contains(fn (ClientFact $other): bool => self::saidLater($other, $new)) || (! $elsewhere && ! $this->knewIt($new, $stands))) {
            return null;
        }
        $same = $stands?->status === 'agreed' && $new->status !== 'cancelled' && $stands->value == $new->value;
        $new->fill(match (true) {
            // The same value: theirs stays while its proof opens. When its words are gone, the new ones of that call prove it, as
            // sure as it was. Nobody has looked at those of another call: they wait.
            $same && $this->opens($stands->id) => $behind,
            $same => $stands->confirmed_at === null || $stands->capture_session_id !== $new->capture_session_id ? [] : ['status' => 'agreed', 'closed_by' => $new->closed_by ?? 'user', 'confirmed_at' => $stands->confirmed_at],
            $new->status === 'agreed' => ['status' => 'accepted', 'closed_by' => null, 'verdict' => null, 'confirmed_at' => null],
            // Called off, as only the new words say: no question fits it yet, so what the person said stays.
            $new->status === 'cancelled' && $stands !== null => $behind,
            default => [],
        });

        return null;
    }

    /**
     * The same statement in other words of the same call: the same value, and a yes to it or none. Without a value or a
     * topic only the same words are the same. What was said somewhere else in the call is another statement, also when the
     * call has new words by now: an answer never reaches what nobody was asked about.
     */
    private function saysTheSame(ClientFact $old, ClientFact $new): bool
    {
        if ($new->transcript_id !== null && self::between($old, $new) > self::SAME_MOMENT_SECONDS) {
            return false;
        }
        // Which of two readings is right is said about one line only: the same may be said for sure a moment later.
        if ((isset($old->second['quote']) || isset($new->second['quote'])) && $this->isOtherLine($old, $new)) {
            return false;
        }

        return $old->value == $new->value && ($old->status === 'cancelled') === ($new->status === 'cancelled') && $this->saidYes($old) === $this->saidYes($new)
            && (($new->value !== null && $new->topic_id !== null) || $old->quote === $new->quote);
    }

    /**
     * New words may have a line some seconds earlier or later. It is another one only when either of the two is still there beside it.
     */
    private function isOtherLine(ClientFact $old, ClientFact $new): bool
    {
        if ($old->transcript_id === $new->transcript_id) {
            return $old->segment_index !== $new->segment_index;
        }

        return self::between($old, $new) > self::SAME_LINE_SECONDS && ($this->isIn($new->transcript_id, $old) || $this->isIn($old->transcript_id, $new));
    }

    /** Whether these words of a call have the line of [$fact], in one of its readings, where it was said. */
    private function isIn(?string $transcriptId, ClientFact $fact): bool
    {
        $quotes = array_filter([$fact->quote, $fact->second['quote'] ?? null], static fn (?string $quote): bool => ($quote ?? '') !== '');
        $has = static fn (array $line): bool => array_any($quotes, static fn (string $quote): bool => str_contains(($line['text'] ?? '')."\n".($line['check']['text'] ?? ''), $quote));

        return array_any(Transcript::query()->whereKey($transcriptId)->first()->segments ?? [], static fn (array $line): bool => $has($line)
            && self::between($fact, new ClientFact(['start_ms' => $line['start_ms'] ?? null, 'end_ms' => $line['end_ms'] ?? null, 'happened_at' => $fact->happened_at])) <= self::SAME_LINE_SECONDS);
    }

    /**
     * The yes to [$old] in the newer words of the call, which have [$new] in its place now: the gates are asked whether it would be one had
     * the old words still stood there. "Agreed, five thousand" is a yes to that one alone, and "agreed, see you on Monday" is one to both.
     *
     * @return array<string, mixed>|null null when nobody said yes to it, or these words are gone
     */
    private function yesAgain(ClientFact $old, ClientFact $new): ?array
    {
        $yes = $this->saidYes($old) ? $old->answer : null;
        $lines = $yes === null ? [] : Lines::ofCall(Transcript::query()->whereKey($new->transcript_id)->first()->segments ?? [], $this->mySpeaker((string) $new->capture_session_id, (string) $new->transcript_id));
        $here = $lines[$new->segment_index ?? -1] ?? null;
        if ($yes === null || $here === null || (string) $old->quote === '') {
            return null;
        }
        $lines[$new->segment_index] = $here->heardAs(str_replace((string) $new->quote, (string) $old->quote, $here->text));
        $topic = array_find($this->topics(), static fn (array $topic): bool => $topic['id'] === $new->topic_id);
        $words = $topic === null ? [] : NamedTopic::known($topic)->all();
        $apart = static fn (Line $line): float => abs(($line->startMs ?? 0) - ($yes['start_ms'] ?? 0)) / 1000;
        $there = $new->answer !== null ? [$new->answer['segment_index'] => (string) $new->answer['quote']]
            : array_map(static fn (): string => (string) $yes['quote'], array_filter($lines, static fn (Line $line): bool => $apart($line) <= self::SAME_MOMENT_SECONDS && str_contains($line->text, (string) $yes['quote'])));
        uksort($there, static fn (int $one, int $other): int => $apart($lines[$one]) <=> $apart($lines[$other]));
        foreach ($there as $at => $quote) {
            $claim = new Claim($here->ref, (string) $old->quote, $new->kind, 'offered', topicWords: $words, yesRef: $lines[$at]->ref, yesQuote: $quote);
            $found = Gates::run('call', $lines, [$claim], $new->happened_at)->facts[0] ?? null;
            if ($found?->yes !== null) {
                return $found->columns()['answer'];
            }
        }

        return null;
    }

    /** [$new] says what the other one of the two readings of [$old] says, with a yes to it or without one: they were asked what was said. */
    private function isBeside(ClientFact $old, ClientFact $new): bool
    {
        $other = self::otherReading($old);

        return $other !== null && $this->saysTheSame((clone $old)->fill([...$other, 'status' => $new->status]), $new);
    }

    /** Seconds of the call from the one line to the other; none while they overlap, because new words may cut the lines in other places. */
    private static function between(ClientFact $one, ClientFact $other): float
    {
        return $one->start_ms === null || $other->start_ms === null ? self::apart($one, $other)
            : max(0, $one->start_ms - ($other->end_ms ?? $other->start_ms), $other->start_ms - ($one->end_ms ?? $one->start_ms)) / 1000;
    }

    private static function apart(ClientFact $one, ClientFact $other): float
    {
        return abs($one->happened_at?->diffInSeconds($other->happened_at) ?? 0);
    }

    /**
     * The person said what is right about this topic after [$new] was said, and knew the call: it was read before that, or
     * what stands is a moment of it. A call that is read for the first time after their answer is news.
     */
    private function knewIt(ClientFact $new, ?ClientFact $stands): bool
    {
        $answered = $this->rows(ClientTopic::class)->whereKey($new->topic_id)->lockForUpdate()->first()?->answered_at;
        if ($answered === null || $answered < $new->happened_at) {
            return false;
        }
        $read = $this->rows(ClientFactSource::class)->where('capture_session_id', $new->capture_session_id)->lockForUpdate()->first()?->created_at;
        $began = $new->happened_at->copy()->subMilliseconds((int) $new->start_ms);

        return $read === null || $read <= $answered || ($stands !== null && $stands->happened_at >= $began);
    }

    /**
     * [$other] was said after [$fact]. The same moment is written a little earlier or later in other words of the same call,
     * and an entry of the person has the moment of the old words.
     */
    private static function saidLater(ClientFact $other, ClientFact $fact): bool
    {
        $otherWords = $other->transcript_id !== $fact->transcript_id && ($other->source_type === 'user' || $other->capture_session_id === $fact->capture_session_id);

        return $other->happened_at > ($otherWords ? $fact->happened_at->copy()->addSeconds(self::SAME_MOMENT_SECONDS) : $fact->happened_at);
    }

    /**
     * One closed fact stands for a topic: the one that was said last, whatever order the calls are read in; at the same
     * moment the one that came last ("Fix"). What was only said, offered or accepted replaces nothing. What was replaced
     * stays so, and nothing that was said before it stands again: an old price would come back when a newer one goes.
     */
    private function settle(ClientFact $new): void
    {
        if ($new->topic_id === null || $new->replaced_at !== null || $new->verdict === 'not_important' || ! in_array($new->status, ClientFact::DEAL_STATUSES, true)) {
            return;
        }
        $closed = $this->rows(ClientFact::class)->closed()->where('topic_id', $new->topic_id)->whereKeyNot($new->id)->newestFirst()->lockForUpdate()->get();
        $later = $closed->first(fn (ClientFact $other): bool => self::saidLater($other, $new));
        foreach ($later === null ? $closed->whereNull('replaced_at') : [$new] as $old) {
            $old->update(['replaced_at' => now(), 'replaced_by' => ($later ?? $new)->id]);
        }
    }

    // ---- The sentences before a call -------------------------------------------------------------------------------

    /**
     * What was asked for the page before a call (Pack\Sentences) and what was kept of it, the newest question first. `mark`
     * says which facts it was made from; `items` is null while nobody has answered.
     *
     * @return list<SentencesRow>
     */
    public function sentences(): array
    {
        return array_values($this->rows(ClientSentences::class)->orderByDesc('id')->get()->map(static fn (ClientSentences $asked): array => [
            'mark' => $asked->mark, 'state' => $asked->state, 'items' => $asked->items, 'asked_at' => $asked->created_at,
        ])->all());
    }

    /**
     * Takes the one question for [$mark], before it is sent. Not when it was asked before, whatever came of it, and not while
     * another one of this project is on its way, which is at most [$seconds] old. [$may] counts what was spent and says
     * whether one more may be asked: nobody else can take one here meanwhile.
     *
     * @param  Closure(): bool  $may
     * @return bool true: it is the caller's to ask
     */
    public function takeSentences(string $mark, int $seconds, Closure $may): bool
    {
        return $this->saving(function () use ($mark, $seconds, $may): bool {
            $asked = $this->rows(ClientSentences::class)->lockForUpdate()->get(['id', 'mark', 'state', 'created_at']);
            $since = now()->subSeconds($seconds);
            if ($asked->contains(static fn (ClientSentences $one): bool => $one->mark === $mark || ($one->state === 'writing' && $one->created_at->gt($since))) || ! $may()) {
                return false;
            }
            ClientSentences::query()->create([...$this->keys(), 'mark' => $mark, 'state' => 'writing']);

            return true;
        });
    }

    /**
     * What is kept of the answer: nothing at all is an answer too, and the question is not asked again.
     *
     * @param  list<Sentence>  $items
     */
    public function keepSentences(string $mark, array $items): void
    {
        $this->saving(fn () => $this->rows(ClientSentences::class)->where('mark', $mark)->lockForUpdate()->first()?->forceFill(['state' => 'written', 'items' => $items])->save());
    }

    /** The question for [$mark] was never worked on: as if nobody had asked. */
    public function dropSentences(string $mark): void
    {
        $this->saving(fn () => $this->rows(ClientSentences::class)->where('mark', $mark)->delete());
    }

    /** What was made from facts that are not those of the page any more goes. */
    public function keepOnlySentences(string $mark): void
    {
        $this->saving(fn () => $this->rows(ClientSentences::class)->where('mark', '!=', $mark)->delete());
    }

    /**
     * The projects that keep any, for the night that drops old ones. Ids only.
     *
     * @return list<string>
     */
    public static function withSentences(): array
    {
        return ClientSentences::query()->withoutGlobalScopes()->distinct()->orderBy('client_id')->pluck('client_id')->all();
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
            'updated_at' => $rule->updated_at,
        ])->all());
    }

    /**
     * Saves a rule the person typed. Rules come from their own hand only: never from a call, a file or an AI.
     *
     * @param  Rule  $rule
     * @param  int|null  $most  how many rules a project may have
     * @return string|null its id; null when the project has [$most] rules already
     */
    public function addRule(array $rule, ?int $most = null): ?string
    {
        return $this->saving(fn (): ?string => $most !== null && $this->rows(ClientRule::class)->lockForUpdate()->count() >= $most
            ? null
            : ClientRule::query()->create([...self::ruleColumns($rule), ...$this->keys()])->id);
    }

    /**
     * Writes a rule anew at its place in the list: all of it, so no old number stays behind new words. It stays private.
     *
     * @param  Rule  $rule
     * @param  CarbonInterface|null  $seen  its `updated_at` when the person opened it
     * @return bool false when it was changed since [$seen], and nothing changed now
     */
    public function changeRule(string $id, array $rule, ?CarbonInterface $seen = null): bool
    {
        return $this->saving(function () use ($id, $rule, $seen): bool {
            $there = $this->one(ClientRule::class, $id, lock: true);
            if ($seen !== null && $there->updated_at->getTimestamp() !== $seen->getTimestamp()) {
                return false;
            }
            // The database keeps whole seconds: two changes in one of them must still be told apart.
            $there->forceFill([...self::ruleColumns($rule), 'updated_at' => max(now()->startOfSecond(), $there->updated_at->addSecond())])->save();

            return true;
        });
    }

    public function removeRule(string $id): void
    {
        $this->saving(fn () => $this->one(ClientRule::class, $id, lock: true)->delete());
    }

    /**
     * The seven columns a rule is, each of them said.
     *
     * @param  Rule  $rule
     * @return array<string, mixed>
     */
    private static function ruleColumns(array $rule): array
    {
        return [...['value' => null, 'topic_id' => null, 'language' => null, 'reader' => null], ...Arr::only($rule, ['kind', 'op', 'text', 'value', 'topic_id', 'language', 'reader'])];
    }

    // ---- Agreements ----------------------------------------------------------------------------------------------

    /**
     * Every version of what was read back in calls, newest first. One whose text is not the text it was made with is left out
     * and reported: nobody may see it as agreed. A page after a call is none of these (page).
     *
     * @return list<AgreementRow>
     */
    public function agreements(): array
    {
        return array_values($this->cards()->orderByDesc('created_at')->orderByDesc('version')->orderByDesc('id')->get()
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
        return $this->saving(fn (): string => ClientAgreement::query()->create([
            ...$agreement, 'text' => ClientAgreement::exactText((int) ($agreement['version'] ?? 1), $shown, $points), ...$this->keys(),
        ])->id, Arr::only($agreement, ['capture_session_id']));
    }

    /**
     * This version went to the client: from now on their page shows it. The first time counts; sending it again changes
     * nothing, and neither does it change what the client answered.
     *
     * @return bool false when their page does not show it: it was taken back, its text is not the one it was made with, or a
     *              newer version went to them already
     */
    public function markSent(string $agreementId): bool
    {
        return $this->saving(function () use ($agreementId): bool {
            $agreement = $this->card($agreementId);
            $first = $agreement->root_id ?? $agreement->id;
            $newer = $this->rows(ClientAgreement::class)->where(fn (Builder $q) => $q->whereKey($first)->orWhere('root_id', $first))
                ->where('version', '>', $agreement->version)->whereNotNull('sent_at')->lockForUpdate()->value('id');
            if ($agreement->withdrawn_at !== null || $newer !== null || ! self::fits($agreement)) {
                return false;
            }

            return $agreement->sent_at !== null || $agreement->update(['sent_at' => now(), 'status' => 'sent']);
        });
    }

    /**
     * Takes a version back: it stays readable and is agreed no more, and the client's page shows nothing of it. A fact it had
     * closed is again what it was before the read back, a yes that waits for the person; one they said "Right" to is their
     * own word and stays.
     *
     * @return bool false when it was taken back before, and nothing changed
     */
    public function takeBack(string $agreementId): bool
    {
        return $this->saving(function () use ($agreementId): bool {
            $agreement = $this->card($agreementId);
            if ($agreement->withdrawn_at !== null) {
                return false;
            }
            $closed = $this->rows(ClientFact::class)->where(['agreement_id' => $agreement->id, 'status' => 'agreed', 'closed_by' => 'read_back'])->whereNull('confirmed_at');
            foreach ($closed->lockForUpdate()->get() as $fact) {
                $fact->update(['status' => 'accepted', 'closed_by' => null]);
            }

            return $agreement->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
        });
    }

    /**
     * Takes back all that one call agreed: up to the moment [$until], and in every file of its person that [$in] lets
     * through, because another one may have been chosen since. Whose it is comes from the recording's own row, and which call
     * a point is of from the lines of the agreement: it names no recording that is filed elsewhere.
     *
     * @param  CaptureSession  $recording  its whole row, as it is filed now
     * @param  string|null  $until  as `at` stands in the lines
     * @param  (Closure(string): bool)|null  $in  asked with the id of a file; null: in all of them
     * @param  string|null  $only  the id of version 1 of one agreement; null: of every one
     * @return array{id: string, version: int}|null the last of what it had agreed itself, also when it was taken back before
     */
    public static function takeBackOfCall(CaptureSession $recording, ?string $until = null, ?Closure $in = null, ?string $only = null): ?array
    {
        $row = $recording->getAttributes();
        if (! isset($row['id'], $row['workspace_id'], $row['user_id'], $row['created_at']) || ! array_key_exists('client_id', $row)) {
            throw new LogicException('What a call agreed is taken back with the whole row of its recording.');
        }
        [$workspaceId, $userId] = [(int) $recording->workspace_id, (int) $recording->user_id];

        return DB::transaction(function () use ($recording, $until, $in, $only, $workspaceId, $userId): ?array {
            foreach (['workspaces' => $workspaceId, 'users' => $userId] as $table => $id) {
                DB::table($table)->where('id', $id)->sharedLock()->value('id');
            }
            $rows = ClientAgreement::query()->withoutGlobalScopes([WorkspaceScope::class, OwnerScope::class])->where(['workspace_id' => $workspaceId, 'user_id' => $userId])
                ->where('created_at', '>=', $recording->created_at)->orderBy('client_id')->get(['client_id', 'capture_session_id'])
                ->filter(static fn (ClientAgreement $agreement): bool => $in === null || $in($agreement->client_id));
            // A next version names the call it is of: those are locked here, before the first file.
            DB::table('capture_sessions')->whereIn('id', $rows->pluck('capture_session_id')->filter()->unique()->all())->orderBy('id')->sharedLock()->pluck('id');
            $agreed = [];
            foreach ($rows->pluck('client_id')->unique()->all() as $file) {
                $door = new self($file, $workspaceId, $userId);
                $agreed = [...$agreed, ...$door->saving(fn (): array => $door->takeOut($recording, $until, $only))];
            }
            usort($agreed, static fn (array $one, array $other): int => $other['lines']['at'] <=> $one['lines']['at']);

            return $agreed === [] ? null : ['id' => $agreed[0]['id'], 'version' => $agreed[0]['version']];
        }, self::ATTEMPTS);
    }

    /**
     * A point goes wherever it stands: every version that holds one of this call is taken back, also the version of a later
     * call that carried it on. What else that one says goes on.
     *
     * @return list<AgreementRow> what the call had agreed itself
     */
    private function takeOut(CaptureSession $call, ?string $until, ?string $only): array
    {
        $roots = [];
        foreach ($this->agreements() as $version) {
            $roots[$version['root_id'] ?? $version['id']][$version['version']] = $version;
            // Filed under another one, the call opens from here no more.
            if ($version['recording_id'] === $call->id && $call->client_id !== $this->projectId) {
                $this->one(ClientAgreement::class, $version['id'], lock: true)->update(['capture_session_id' => null]);
            }
        }
        if ($call->client_id !== $this->projectId) {
            $this->pagesLeft($call);
        }
        $agreed = [];
        foreach ($only === null ? $roots : array_intersect_key($roots, [$only => true]) as $root => $versions) {
            ksort($versions);
            $back = [];
            $inTime = true; // a version that carries a point on has it from the call's own one before it
            foreach ($versions as $number => $version) {
                if (! array_any($version['lines']['points'] ?? [], static fn (array $point): bool => $point['call'] === $call->id)) {
                    continue;
                }
                $isOwn = $version['lines']['call'] === $call->id;
                $inTime = $isOwn ? $until === null || $version['lines']['at'] <= $until : $inTime;
                if ($inTime) {
                    $back[$number] = $version;
                    $agreed = $isOwn ? [...$agreed, $version] : $agreed;
                }
            }
            $goesOn = $this->goOnWithout($call, (string) $root, $versions, $back);
            if ($goesOn !== null) {
                // What was heard in the other calls is agreed as before.
                $heard = $this->rows(ClientFact::class)->whereIn('agreement_id', array_column($back, 'id'))->where('status', 'agreed')
                    ->where(fn (Builder $q) => $q->whereNull('capture_session_id')->orWhere('capture_session_id', '!=', $call->id));
                foreach ($heard->lockForUpdate()->get() as $fact) {
                    $fact->update(['agreement_id' => $goesOn]);
                }
            }
            foreach ($back as $version) {
                $this->takeBack($version['id']);
            }
        }

        return $agreed;
    }

    /**
     * A call was filed: under another person or project, in the Inbox, or back where it was. A page after it stands as it was sent,
     * but what it says is no agreement with the person the call left (agreedPages), also when the call is deleted later. When the
     * call comes back, it is one again.
     *
     * @param  CaptureSession  $recording  its whole row, as it is filed now
     */
    public static function callFiled(CaptureSession $recording): void
    {
        $pages = static fn (): Builder => ClientAgreement::acrossPeople()->whereNotNull('kind');
        $left = $pages()->where('capture_session_id', $recording->id)->when($recording->client_id !== null, static fn (Builder $q) => $q->where('client_id', '!=', $recording->client_id));
        $back = $recording->client_id === null ? null : $pages()->where(['left_call' => $recording->id, 'client_id' => $recording->client_id]);
        // Most calls have no page: it is only asked for, and no row is locked.
        $files = collect([$left, $back])->filter()->flatMap(static fn (Builder $of) => $of->toBase()->distinct()->get(['client_id', 'workspace_id', 'user_id']))->sortBy('client_id');
        foreach ($files as $of) {
            $door = new self($of->client_id, (int) $of->workspace_id, (int) $of->user_id);
            $door->saving(static fn () => $recording->client_id === $door->projectId ? $door->pagesBack($recording) : $door->pagesLeft($recording));
        }
    }

    /** From here a page opens no call that is filed elsewhere, and it remembers which one it was. */
    private function pagesLeft(CaptureSession $call): void
    {
        $this->rows(ClientAgreement::class)->whereNotNull('kind')->where('capture_session_id', $call->id)->lockForUpdate()->get()
            ->each(static fn (ClientAgreement $version) => $version->forceFill(['capture_session_id' => null, 'left_call' => $call->id])->save());
    }

    private function pagesBack(CaptureSession $call): void
    {
        $this->rows(ClientAgreement::class)->whereNotNull('kind')->where('left_call', $call->id)->lockForUpdate()->get()
            ->each(static fn (ClientAgreement $version) => $version->forceFill(['capture_session_id' => $call->id, 'left_call' => null])->save());
    }

    /**
     * What stands of an agreement when the versions [$back] go. Is it all in an older version that still stands, then that
     * one; else a next version: the frozen text of the newest one without the points of this call. Both sides said yes to
     * the rest in its own call, so it is agreed. It is sent to nobody by itself, and says in its lines which call is out.
     *
     * @param  array<int, AgreementRow>  $versions  all of one agreement by number, the oldest first
     * @param  array<int, AgreementRow>  $back
     * @return string|null its id; null when nothing is left, or when the newest one does not go
     */
    private function goOnWithout(CaptureSession $call, string $root, array $versions, array $back): ?string
    {
        $open = array_filter($versions, static fn (array $version): bool => $version['withdrawn_at'] === null);
        $newest = array_key_last($open);
        if ($newest === null || ! isset($back[$newest])) {
            return null;
        }
        $last = $open[$newest];
        $left = array_filter($last['lines']['points'] ?? [], static fn (array $point): bool => $point['call'] !== $call->id);
        if ($left === []) {
            return null;
        }
        $older = array_diff_key($open, $back);
        $stands = $older === [] ? null : $older[array_key_last($older)];
        $says = static fn (array $point): array => [$point['topic'], $point['value'], $point['words']];
        $said = array_map($says, $stands['lines']['points'] ?? []);
        if ($stands !== null && array_all($left, static fn (array $point): bool => in_array($says($point), $said, true))) {
            return $stands['id'];
        }
        $rest = static fn (array $points): array => array_values(array_intersect_key($points, $left)); // all three lists have one order
        $highest = max(1, (int) $this->rows(ClientAgreement::class)->where('root_id', $root)->max('version'));
        $isHere = $last['recording_id'] !== null && DB::table('capture_sessions')->where(['id' => $last['recording_id'], 'client_id' => $this->projectId])->exists();

        return $this->addAgreement(array_map(static fn (array $page): array => [...$page, 'points' => $rest($page['points'])], $last['shown']), $rest($last['points']), [
            'version' => $highest + 1, 'root_id' => $root, 'previous_id' => $last['id'], 'capture_session_id' => $isHere ? $last['recording_id'] : null,
            'status' => 'agreed', 'agreed_at' => $last['agreed_at'],
            'lines' => [...$last['lines'] ?? [], 'points' => $rest($last['lines']['points'] ?? []), 'without' => [...$last['lines']['without'] ?? [], $call->id]],
        ]);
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
        $newest = $this->cards()->where(fn (Builder $q) => $q->whereKey($agreementId)->orWhere('root_id', $agreementId))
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
        }, self::ATTEMPTS);
    }

    /** @return Builder<ClientAgreement> what was read back in calls, without the pages after a call */
    private function cards(): Builder
    {
        return $this->rows(ClientAgreement::class)->whereNull('kind');
    }

    /** One of them by its id, locked. A page is refused: only a press changes it. */
    private function card(string $id): ClientAgreement
    {
        return $this->cards()->whereKey($id)->lockForUpdate()->first() ?? throw new LogicException('ClientAgreement of this project not found.');
    }

    // ---- Pages after a call ----------------------------------------------------------------------------------------

    /**
     * Saves a new page as a draft: nobody but its owner has it.
     *
     * @param  array<string, mixed>  $body  as Page::draft takes it, with the day of the call
     * @param  list<string>  $others  who must say yes, by the ids they have on the page
     * @param  string|null  $recordingId  the call it is from
     * @return string the id of its first version, which is the id of the page
     */
    public function addPage(array $body, string $owner, array $others, Kind $kind = Kind::Confirm, ?string $recordingId = null): string
    {
        $row = PageRows::columns(Page::draft($body, $owner, $others, $kind), 1);

        return $this->saving(fn (): string => ClientAgreement::query()->create([...$row, 'page_state' => State::Draft->value, 'capture_session_id' => $recordingId, ...$this->keys()])->id,
            ['capture_session_id' => $recordingId], isKnown: false);
    }

    /** The page [$pageId], to read. Null when this project has none, or when it is not the one that was saved: that is reported. */
    public function page(string $pageId): ?Page
    {
        try {
            return PageRows::of($this->rows(ClientAgreement::class), $this->rows(ClientAgreementEvent::class), $pageId)?->page;
        } catch (Refused) {
            return null;
        }
    }

    /**
     * The call the page [$pageId] is from, for its owner's own screen. Null when this project has no such page, when it was made
     * without a call, and when the call is gone or is in another file now. It only reads.
     */
    public function callOfPage(string $pageId): ?string
    {
        $page = $this->rows(ClientAgreement::class)->whereKey($pageId)->whereNotNull('kind')->whereNull('root_id');

        return $this->rows(CaptureSession::class)->whereIn('id', $page->select('capture_session_id'))->value('id');
    }

    /**
     * The pages of this project that everybody said yes to, the one that was sent last first; they are documents, and no fact changes
     * because of them. None while the pages after a call are switched off for their owner, and none whose call the person took out of this
     * file since: a page of that call is no agreement with this person. It only reads.
     *
     * @return list<AgreedPage>
     */
    public function agreedPages(): array
    {
        return array_values(array_filter($this->pagesWithYes(), static fn (AgreedPage $page): bool => $page->page->state()->isAgreed()));
    }

    /**
     * The same, and those on which somebody asks for changes that their owner has not answered.
     *
     * @return list<AgreedPage>
     */
    public function pagesWithYes(): array
    {
        $owner = $this->person();
        if ($owner === null || ! app(PageSwitch::class)->isOn($owner, $this->workspaceId)) {
            return [];
        }
        $pages = PageRows::withYes($this->rows(ClientAgreement::class)->whereNull('left_call'), $this->rows(ClientAgreementEvent::class));
        $calls = array_filter(array_map(static fn (array $one): ?string => $one[0]->capture_session_id, $pages));
        // Wherever that call is now, also in another workspace: only its place is asked.
        $calls = $calls === [] ? collect() : CaptureSession::acrossPeople()->withTrashed()->where('user_id', $this->userId)->whereKey($calls)->toBase()->pluck('client_id', 'id');
        $here = array_filter($pages, fn (array $one): bool => $calls->get((string) $one[0]->capture_session_id, $this->projectId) === $this->projectId);
        $here = array_map(static fn (array $one): AgreedPage => new AgreedPage($one[0]->id, $one[1]), array_values($here));
        usort($here, static fn (AgreedPage $a, AgreedPage $b): int => [$b->sentAt() ?? $b->at(), $b->at(), $b->id] <=> [$a->sentAt() ?? $a->at(), $a->at(), $a->id]);

        return $here;
    }

    /**
     * The projects in which a page was agreed on, for the bell of a day on a page (Agreed\AgreedDays): whose they are, and nothing of
     * the pages. Which of them counts is for agreedPages to say.
     *
     * @return list<array{client_id: string, workspace_id: int, user_id: int}>
     */
    public static function withAgreedPages(): array
    {
        return array_values(ClientAgreement::acrossPeople()->whereNotNull('kind')->whereNull('root_id')->whereNull('withdrawn_at')->whereNull('left_call')->whereIn('page_state', [State::Agreed->value, State::Signed->value])
            ->orderBy('client_id')->distinct()->toBase()->get(['client_id', 'workspace_id', 'user_id'])
            ->map(static fn (object $row): array => ['client_id' => (string) $row->client_id, 'workspace_id' => (int) $row->workspace_id, 'user_id' => (int) $row->user_id])->all());
    }

    /**
     * One press of the page's owner: `$door->press($id, fn (Page $page, int $at) => $page->send($seen, $at))`. Presses on one page
     * come one after the other, also those of two people in the same second: each gets the page as the one before left it.
     * What Page refuses comes back as Refused, and nothing is written. When the page ends, its links end with it.
     *
     * @param  Closure(Page, int): mixed  $press
     */
    public function press(string $pageId, Closure $press, ?string $linkId = null): Page
    {
        return $this->saving(function () use ($pageId, $press, $linkId): Page {
            $rows = PageRows::of($this->rows(ClientAgreement::class), $this->rows(ClientAgreementEvent::class), $pageId, lock: true) ?? throw new Refused(Reason::NotWhole);
            if ($rows->isShut()) {
                throw new Refused($rows->page->state() === State::Closed ? Reason::Closed : Reason::TakenBack);
            }
            $events = $rows->page->events();
            $was = $rows->page->state();
            // A server's clock that was set back never makes a press older than the one before it.
            $press($rows->page, max(now()->getTimestamp(), $events === [] ? 0 : $events[count($events) - 1]['at']));
            $rows->save($this->keys(), $linkId);
            if ($rows->isShut()) {
                app(AgreementLinks::class)->takeBack($pageId, $this->workspaceId, $this->userId);
            }
            // An agreed page, and what is asked for since, are quoted in the pack: a call that runs reads it again.
            $isQuoted = static fn (State $state): bool => $state->isAgreed() || $state === State::Changes;
            if ($rows->page->state() !== $was && ($isQuoted($was) || $isQuoted($rows->page->state()))) {
                $this->savedNow();
            }

            return $rows->page;
        }, isKnown: false);
    }

    /**
     * For the page behind somebody's link and nothing else (the test of this door names its one caller), as onPage: the ids are
     * those of the link's own row.
     *
     * @return PageOnLink|null null when it was not sent, when it was taken back or closed, and when it is not the one that was saved
     */
    public static function pageOnLink(string $pageId, string $projectId, int $workspaceId, int $userId): ?PageOnLink
    {
        $door = new self($projectId, $workspaceId, $userId);
        try {
            $rows = PageRows::of($door->rows(ClientAgreement::class), $door->rows(ClientAgreementEvent::class), $pageId);
        } catch (Refused) {
            return null;
        }

        return $rows === null || $rows->isShut() || $rows->page->state() === State::Draft ? null
            : new PageOnLink($rows->page, $rows->newest()->shown(), fn (Closure $press, string $linkId): Page => $door->press($pageId, $press, $linkId));
    }

    // ---- What is read, and counts --------------------------------------------------------------------------------

    /**
     * A finished call, a voice note or a paper waits to be read: a new one, one with new words, or one that was in another
     * file of this person before. The very words that wait, that are being read or that were read do not wait again; those
     * that failed, were left out or wait for a yes to their price do when somebody asks for it [$again].
     *
     * @param  Source  $source
     * @param  string|null  $skip  a fixed word: nobody may read it, and this is why
     * @return bool false when nothing new waits here
     */
    public function waits(array $source, ?string $skip = null, ?string $reason = null, bool $again = false): bool
    {
        ['links' => $links, 'which' => $which] = self::links($source);

        return $this->saving(function () use ($source, $links, $which, $skip, $reason, $again): bool {
            $row = $this->rows(ClientFactSource::class)->where($which)->lockForUpdate()->first();
            $isNew = $row === null || $row->transcript_id !== ($links['transcript_id'] ?? null);
            if (! $isNew && ! ($again && (in_array($row->state, ['failed', 'skipped'], true) || ($row->state === 'waiting' && $row->reason === 'long')))) {
                return false;
            }
            // Written down anew while it waited: it is still one the person asked for, and may stop.
            $reason ??= $row?->state === 'waiting' && $row->reason === 'asked' ? 'asked' : null;
            $row ??= new ClientFactSource([...$this->keys(), ...$source]);
            // Another transcript has its own labels: who of them is the person must be asked again.
            $row->fill([...$source, ...self::UNREAD, 'state' => $skip === null ? 'waiting' : 'skipped', 'reason' => $skip ?? $reason, ...($isNew ? ['my_speaker' => null] : [])]);
            if (! $this->isThere($row)) {
                return false;
            }
            $this->rows(ClientFactSource::class, everyFile: true)->where($which)->where('client_id', '!=', $this->projectId)->delete();

            return $row->touch() && $skip === null;
        }, $links);
    }

    /**
     * What a source is read from, and what names its one row here: the call, or the paper.
     *
     * @param  Source  $source
     * @return array{links: array<string, string>, which: array<string, string>}
     */
    private static function links(array $source): array
    {
        $links = array_filter(Arr::only($source, ['capture_session_id', 'transcript_id', 'client_file_id']));
        $which = Arr::only($links, isset($links['client_file_id']) ? ['client_file_id'] : ['capture_session_id']);

        return $which === [] ? throw new LogicException('What is read is a call, a voice note or a file.') : ['links' => $links, 'which' => $which];
    }

    /**
     * What is read next in this file. Corrected words first: code looks at them for nothing, and until then nothing of that
     * call is shown. Then the call or paper that waits longest, then those the person asked for (`asked`), the newest first.
     * One that could not be read (`busy`, `money`) comes again after [$retry] minutes, and one whose job never came back after
     * [$lost]. A paper with a price nobody said yes to (`long`) is none of them.
     *
     * @return array{recording_id: string, transcript_id: string, edited: bool}|array{paper_id: string, edited: false}|null
     */
    public function nextToRead(int $retry = 9, int $lost = 30): ?array
    {
        $now = ['edited', 'asked', 'who', 'long'];
        $waits = fn (): Builder => $this->rows(ClientFactSource::class)->where(fn (Builder $there) => $there
            ->where(fn (Builder $call) => $call->whereIn('capture_session_id', $this->rows(CaptureSession::class)->select('id'))
                ->whereIn('transcript_id', Transcript::query()->where(['kind' => TranscriptKind::Final, 'status' => TranscriptStatus::Completed])->select('id')))
            ->orWhereIn('client_file_id', $this->rows(ClientFile::class)->where('status', 'ready')->select('id')));
        $row = $waits()->where(['state' => 'waiting', 'reason' => 'edited'])->where(fn (Builder $q) => $q->where('tries', 0)->orWhere('updated_at', '<=', now()->subMinutes($retry)))
            ->orderBy('happened_at')->orderBy('id')->first()
            ?? $waits()->where(fn (Builder $q) => $q
                ->where(fn (Builder $new) => $new->where('state', 'waiting')->where(fn (Builder $why) => $why->whereNull('reason')->orWhere('reason', 'who')))
                ->orWhere(fn (Builder $late) => $late->where('state', 'waiting')->whereNotIn('reason', $now)->where('updated_at', '<=', now()->subMinutes($retry)))
                ->orWhere(fn (Builder $gone) => $gone->where('state', 'reading')->where('updated_at', '<=', now()->subMinutes($lost))))
                ->orderBy('happened_at')->orderBy('id')->first()
            ?? $waits()->where(['state' => 'waiting', 'reason' => 'asked'])->orderByDesc('happened_at')->orderByDesc('id')->first();

        return match (true) {
            $row === null => null,
            $row->client_file_id !== null => ['paper_id' => $row->client_file_id, 'edited' => false],
            default => ['recording_id' => (string) $row->capture_session_id, 'transcript_id' => (string) $row->transcript_id, 'edited' => $row->reason === 'edited'],
        };
    }

    /**
     * For the nightly look, with nobody signed in: finished calls of a file that have words and that no reader was told about.
     *
     * @return list<string> the recordings, newest first
     */
    public static function missed(Carbon $from, Carbon $to, int $most): array
    {
        return array_values(array_map(strval(...), CaptureSession::acrossPeople()->whereNotNull('client_id')->whereNull('origin')->whereBetween('ended_at', [$from, $to])
            ->whereHas('finalTranscript', fn (Builder $words) => $words->where('status', TranscriptStatus::Completed)
                ->whereNotExists(fn (QueryBuilder $row) => $row->from('client_fact_sources')->whereColumn('client_fact_sources.transcript_id', 'transcripts.id')))
            ->orderByDesc('ended_at')->limit($most)->pluck('id')->all()));
    }

    /**
     * The same for papers, and for a pasted text: those that can be read since these days and that no reader was told about,
     * and copies of a paper that is no longer there, for which they were left out.
     *
     * @return list<string> the papers, newest first
     */
    public static function missedPapers(Carbon $from, Carbon $to, int $most): array
    {
        $left = static fn (QueryBuilder $row): QueryBuilder => $row->from('client_fact_sources')->whereColumn('client_fact_sources.client_file_id', 'client_files.id')->where(['state' => 'skipped', 'reason' => 'twice'])
            ->whereNotExists(static fn (QueryBuilder $other) => $other->from('client_fact_sources as other')->whereColumn('other.client_id', 'client_fact_sources.client_id')
                ->whereColumn('other.text_hash', 'client_fact_sources.text_hash')->whereNotNull('other.client_file_id')->whereIn('other.state', self::KNOWN));

        return array_values(array_map(strval(...), ClientFile::query()->withoutGlobalScopes()->where('status', 'ready')
            ->where(static fn (Builder $q) => $q->where(static fn (Builder $new) => $new->whereBetween('updated_at', [$from, $to])
                ->whereNotExists(static fn (QueryBuilder $row) => $row->from('client_fact_sources')->whereColumn('client_fact_sources.client_file_id', 'client_files.id')))
                ->orWhereExists($left))
            ->orderByDesc('created_at')->limit($most)->pluck('id')->all()));
    }

    /**
     * For the nightly look as well: calls a file knows that are in another one by now, that show another version of their
     * words, or whose words were saved after they were read. Nobody was told while the page was switched off.
     *
     * @return list<array{recording: string, client: string}> with the file that knows them
     */
    public static function changed(int $most): array
    {
        return array_values(ClientFactSource::query()->withoutGlobalScopes([WorkspaceScope::class, OwnerScope::class])
            ->join('capture_sessions', 'capture_sessions.id', '=', 'client_fact_sources.capture_session_id')->join('transcripts', 'transcripts.id', '=', 'client_fact_sources.transcript_id')
            ->whereNull('capture_sessions.deleted_at')->where(fn (Builder $q) => $q
            ->whereNull('capture_sessions.client_id')->orWhereColumn('capture_sessions.client_id', '!=', 'client_fact_sources.client_id')
            ->orWhere('transcripts.kind', '!=', TranscriptKind::Final->value)
            ->orWhere(fn (Builder $later) => $later->whereIn('client_fact_sources.state', ['read', 'failed'])->whereColumn('transcripts.updated_at', '>=', 'client_fact_sources.updated_at')))
            ->orderByDesc('client_fact_sources.updated_at')->limit($most)->toBase()->get(['client_fact_sources.capture_session_id as recording', 'client_fact_sources.client_id as file'])
            ->map(static fn (object $row): array => ['recording' => (string) $row->recording, 'client' => (string) $row->file])->all());
    }

    /**
     * For the nightly look too: the files in which a call or a paper waits, those after [$after] in the order of their ids.
     * Their three ids and nothing of what is in them, so the door opens for each of them as it always does. A paper that waits
     * for a yes to its price is not one of them.
     *
     * @return list<array{client: string, workspace: int, user: int}>
     */
    public static function whereSourcesWait(int $most, string $after = ''): array
    {
        return array_values(ClientFactSource::query()->withoutGlobalScopes([WorkspaceScope::class, OwnerScope::class])->whereIn('state', ['waiting', 'reading'])
            ->where(fn (Builder $why) => $why->whereNull('reason')->orWhere('reason', '!=', 'long'))
            ->where('client_id', '>', $after)
            ->toBase()->groupBy('client_id', 'workspace_id', 'user_id')->orderBy('client_id')->limit($most)->get(['client_id', 'workspace_id', 'user_id'])
            ->map(static fn (object $row): array => ['client' => (string) $row->client_id, 'workspace' => (int) $row->workspace_id, 'user' => (int) $row->user_id])->all());
    }

    /**
     * The finished calls and voice notes of this file that nobody read and that do not wait either, newest first: for the
     * person who asks for the old ones, and for the price of it.
     *
     * @return list<array{source_type: string, capture_session_id: string, transcript_id: string, happened_at: Carbon, ms: int}>
     */
    public function unreadCalls(): array
    {
        $known = $this->rows(ClientFactSource::class)->whereNotNull('capture_session_id')->where('state', '!=', 'failed')->select('transcript_id')->whereNotNull('transcript_id');

        return array_values($this->rows(CaptureSession::class)->where('capture_sessions.status', SessionStatus::Completed)->whereNull('origin')
            ->join('transcripts', fn (JoinClause $join) => $join->on('transcripts.capture_session_id', '=', 'capture_sessions.id')
                ->where('transcripts.kind', TranscriptKind::Final->value)->where('transcripts.status', TranscriptStatus::Completed->value))
            ->whereNotIn('transcripts.id', $known)->orderByDesc('started_at')->orderByDesc('capture_sessions.id')
            ->toBase()->get(['capture_sessions.id', 'transcripts.id as words_id', 'source_app', 'started_at', 'ended_at', 'capture_sessions.duration_ms'])
            ->map(static fn (object $call): array => ['source_type' => $call->source_app === SourceApp::VoiceNote->value ? 'voice_note' : 'call', 'capture_session_id' => (string) $call->id,
                'transcript_id' => (string) $call->words_id, 'happened_at' => Carbon::parse($call->started_at), 'ms' => self::length($call)])->all());
    }

    /**
     * The papers of this file that nobody read and that wait for the person, newest first: for the price of them. With the
     * pages of each: null when nobody was told about it, 0 when it waits to be counted. A photo that was left out while
     * nobody could read one is one of them.
     *
     * @return list<array{source_type: string, client_file_id: string, happened_at: Carbon, pages: int|null}>
     */
    public function unreadPapers(): array
    {
        $known = $this->rows(ClientFactSource::class)->whereNotNull('client_file_id')->get(['client_file_id', 'state', 'reason', 'pages'])->keyBy('client_file_id');
        $papers = $this->rows(ClientFile::class)->where('status', 'ready')->orderByDesc('created_at')->orderByDesc('id')->get(['id', 'mime', 'created_at']);
        foreach ($papers as $paper) {
            $row = $known->get($paper->id);
            if ($row?->state === 'skipped' && $row->reason === 'kind' && str_starts_with($paper->mime, 'image/')) {
                $known->forget([$paper->id]);
            }
        }
        $waits = static fn (?ClientFactSource $row): bool => $row === null || self::isForThePerson($row) || ($row->state === 'failed' && $row->pages > 0);

        return array_values($papers->filter(static fn (ClientFile $paper): bool => $waits($known->get($paper->id)))
            ->map(static fn (ClientFile $paper): array => ['source_type' => 'document', 'client_file_id' => $paper->id, 'happened_at' => $paper->created_at, 'pages' => $known->get($paper->id)?->pages])->all());
    }

    /**
     * How far each paper of this file is that a reader was told about: `price` when it waits for a yes to its price or to be
     * counted for it, else the state of its reading, with the fixed word beside it.
     *
     * @return array<string, array{state: string, reason: string|null, pages: int|null}> by the paper
     */
    public function papersHowFar(): array
    {
        return $this->rows(ClientFactSource::class)->whereIn('client_file_id', $this->rows(ClientFile::class)->select('id'))->get(['client_file_id', 'state', 'reason', 'pages'])
            ->mapWithKeys(static fn (ClientFactSource $row): array => [(string) $row->client_file_id => ['state' => self::isForThePerson($row) ? 'price' : $row->state, 'reason' => $row->reason, 'pages' => $row->pages]])->all();
    }

    /** A paper that nobody reads before the person saw its price and said yes: counted, or still to be counted. */
    private static function isForThePerson(ClientFactSource $row): bool
    {
        return $row->state === 'waiting' && ($row->pages === 0 || $row->reason === 'long');
    }

    /** How long a call was, for its price. When nobody measured it, from its start to its end; when it has none, an hour. */
    public static function length(object $call): int
    {
        $ms = (int) $call->duration_ms ?: (int) ($call->ended_at === null ? 0 : Carbon::parse($call->started_at)->diffInMilliseconds($call->ended_at));

        return $ms > 0 ? $ms : 3_600_000;
    }

    /** Whether a call was read here, is read now or waits for it: what the person never asked for, stopped or saw fail is not. */
    public function knows(string $recordingId): bool
    {
        return $this->rows(ClientFactSource::class)->where('capture_session_id', $recordingId)->whereIn('state', self::KNOWN)->exists();
    }

    /**
     * Words of a call were corrected, by hand or by a second hearing. What was read there waits for another look by code
     * (lookedAgain), so no deal stands on the old words meanwhile. A reading that runs now, or that is not through all the
     * parts of a long call, goes on: what is paid is not paid again, and at its end the same look follows.
     *
     * A call that could not be read to its end keeps what the person said yes to in the parts before. That is looked at as
     * well, and the call is one that failed again after it.
     *
     * Words that nobody was sure of, so that nothing was asked about them, are read as those of a new call.
     *
     * @param  string|null  $hash  of the words as they are now: the very ones that were read are not looked at again, unless a
     *                             line was changed and put back meanwhile and what it says is still hidden
     * @return bool true when that look can start now
     */
    public function wordsChanged(string $recordingId, string $transcriptId, ?string $hash = null): bool
    {
        $links = ['capture_session_id' => $recordingId, 'transcript_id' => $transcriptId];

        return $this->saving(function () use ($links, $hash): bool {
            $row = $this->rows(ClientFactSource::class)->where($links)->lockForUpdate()->first();
            $areThese = $row !== null && $row->text_hash === $hash && in_array($row->state, ['read', 'reading', 'failed'], true);
            $isHidden = $areThese && $row->state !== 'reading' && $this->readFrom($links)->whereIn('proof_state', ['waiting', 'gone'])->exists();
            if ($row === null || ($areThese && ! $isHidden)) {
                $row?->touch(); // changed() asks about it because of its time.

                return false;
            }
            if ($row->state === 'skipped' && $row->reason === 'empty') {
                $row->delete();

                return false;
            }
            foreach (self::HIDES as $shown => $hidden) {
                // Of two readings the person's own answer stays, whatever the words are now.
                $this->readFrom($links)->where('proof_state', $shown)->when($shown === 'doubt', fn (Builder $q) => $q->whereNull('verdict'))->update(['proof_state' => $hidden]);
            }
            if ($row->state === 'failed' && ! $this->readFrom($links)->exists()) {
                $row->touch();

                return false;
            }

            return in_array($row->state, ['read', 'failed'], true) && $row->fill(['tries' => 0, 'state' => 'waiting', 'reason' => 'edited'])->touch();
        }, $links);
    }

    /**
     * Code could not look at the corrected words. The others of this file go first, and it tries again later, [$most] times
     * in all. Then the call counts as not read: nothing of it is shown, and the person can ask for it.
     */
    public function couldNotLook(string $recordingId, string $transcriptId, int $most = 3): bool
    {
        $links = ['capture_session_id' => $recordingId, 'transcript_id' => $transcriptId];

        return $this->saving(function () use ($links, $most): bool {
            $row = $this->rows(ClientFactSource::class)->where([...$links, 'state' => 'waiting', 'reason' => 'edited'])->lockForUpdate()->first();

            return $row !== null && $row->fill(['tries' => $row->tries + 1, ...($row->tries + 1 < $most ? [] : ['state' => 'failed', 'reason' => 'error'])])->touch();
        }, $links);
    }

    /** @return list<FactRow> what was read from these words of a call: every one of them is looked at again */
    public function toLookAt(string $recordingId, string $transcriptId): array
    {
        return array_values($this->readFrom(['capture_session_id' => $recordingId, 'transcript_id' => $transcriptId])->with(FactProof::WITH)->orderBy('id')->get()->map($this->factRow(...))->all());
    }

    /**
     * What code found in the corrected words, for each fact of the call. The same value of the same thing: the fact stays,
     * with its words as they are now. Another value is another fact. A fact whose words are gone has no proof to open, so
     * nothing shows it until they come back: a line that is put back as it was brings back what it said.
     *
     * @param  array<string, array<string, mixed>|null>  $now  by the fact's id: the columns of client_facts with its topic, or null
     * @param  array{text_hash: string, reason: string|null}  $with
     * @param  Closure(): bool  $same  the words are still those that were looked at; asked under the lock
     * @return bool false when the words changed once more, or the call went: nothing is saved
     */
    public function lookedAgain(string $recordingId, string $transcriptId, array $now, array $with, Closure $same): bool
    {
        $links = ['capture_session_id' => $recordingId, 'transcript_id' => $transcriptId];

        return $this->saving(function () use ($links, $now, $with, $same): bool {
            $row = $this->rows(ClientFactSource::class)->where([...$links, 'state' => 'waiting', 'reason' => 'edited'])->lockForUpdate()->first();
            if ($row === null || ! $this->isThere($row) || ! $same()) {
                return false;
            }
            $stands = $new = [];
            // Those the other side said yes to come first: the bare offer that stood in for one while its yes was gone hides
            // again when the yes is back. What was in doubt until now is looked at beside all the others.
            $facts = $this->readFrom($links)->orderBy('id')->lockForUpdate()->get()->sortBy(static fn (ClientFact $fact): array => [$fact->second !== null && $fact->confirmed_at === null, $fact->answer === null]);
            foreach ($facts as $fact) {
                $found = $now[$fact->id] ?? null;
                if ($fact->proof_state === 'doubt') {
                    // They have said that neither reading is right. Another value is another fact.
                    $isSame = $found !== null && $found['value'] == $fact->value && $found['topic_id'] === $fact->topic_id;
                    $stands = $isSame ? [...$stands, self::says($found)] : $stands;
                    $new = $isSame || $found === null ? $new : [...$new, $found];
                } elseif ($found !== null && ! in_array(self::says($found), $stands, true) && $this->takeNewWords($fact, $found)) {
                    $stands[] = self::says($found);
                } else {
                    $fact->update(['proof_state' => self::HIDES[$fact->proof_state] ?? $fact->proof_state]);
                    $new = $found === null ? $new : [...$new, $found];
                }
            }
            foreach ($new as $found) {
                // One of them says so already: the line says again what it said before it was changed the first time.
                if (! in_array(self::says($found), $stands, true)) {
                    $stands[] = self::says($found);
                    $this->addRead(Arr::except($found, 'changes'), $found['changes'] ?? null);
                }
            }

            // One that was never read to its end is still that: the person can ask for it, now with its new words.
            $state = $row->read_at === null ? ['state' => 'failed', 'reason' => 'changed'] : ['state' => 'read'];

            $row->fill([...$with, ...$state, 'kept' => $this->readFrom($links)->whereIn('proof_state', self::SHOWN)->count()])->touch();
            $this->letStand();

            return true;
        }, $links);
    }

    /**
     * What a sentence says about a thing, whether or not somebody said yes to it.
     *
     * @param  array<string, mixed>  $found
     */
    private static function says(array $found): string
    {
        return (string) json_encode(Arr::only($found, ['segment_index', 'quote_start', 'kind', 'topic_id', 'value']));
    }

    /**
     * The fact says in the corrected words what it said before: it keeps its place and gets their proof. One that the other
     * side said yes to is not the same without that yes.
     *
     * @param  array<string, mixed>  $found
     */
    private function takeNewWords(ClientFact $fact, array $found): bool
    {
        if ($found['value'] != $fact->value || $found['topic_id'] !== $fact->topic_id || ($fact->answer !== null && $found['status'] !== 'accepted')) {
            return false;
        }
        if (isset($fact->second['is_theirs']) && ! $this->isAnswered($fact) && $found['proof_state'] === 'ok') {
            $found = [...$found, 'proof_state' => 'doubt', 'second' => $fact->second]; // The person said that it was wrong: still a question.
        }
        // What waited beside another price still does.
        $isInDoubt = in_array($fact->proof_state, ['changed', 'gone'], true) && $found['proof_state'] === 'ok';
        $fact->fill(Arr::only($found, ['quote', 'quote_start', 'quote_end', 'answer', 'language', 'said_by', 'speaker', 'start_ms', 'end_ms', 'proof_state', 'reader']));
        $fact->proof_state = $isInDoubt ? 'changed' : $fact->proof_state;
        $wasTwoWays = $fact->second !== null && $found['proof_state'] === 'ok' && ! $this->isAnswered($fact);
        $fact->second = $this->isAnswered($fact) ? $fact->second : $found['second'];
        $fact->status = $this->isAnswered($fact) ? $fact->status : $found['status'];
        if ($wasTwoWays && $this->isInDoubt($fact, $found['changes'] ?? null)) {
            $fact->proof_state = 'changed'; // Heard the same by now, so it is a price like any other: beside another one it waits.
        }
        $fact->fingerprint = self::fingerprint($fact);
        // Two lines, or two facts of one line, may say the same by now: one of them is enough.
        if ($this->rows(ClientFact::class)->where('fingerprint', $fact->fingerprint)->whereKeyNot($fact->id)->exists()) {
            return false;
        }

        return $fact->save();
    }

    /** The person said something about it, or something of theirs stands on it: no reading and no look takes that away. */
    private function isAnswered(ClientFact $fact): bool
    {
        return array_filter($fact->only(self::ANSWERS), static fn (mixed $answer): bool => $answer !== null) !== [];
    }

    /**
     * @param  array{capture_session_id: string, transcript_id: string}  $links
     * @return Builder<ClientFact> what was found in a line of these words, not what the person typed about them
     */
    private function readFrom(array $links): Builder
    {
        return $this->rows(ClientFact::class)->where($links)->where('source_type', '!=', 'user')->whereNotNull('segment_index');
    }

    /**
     * The person says which of the two voices of a recording is theirs. A call that still waits is read with the answer, for
     * nothing more. One that was read, in part or whole, begins anew and is paid anew: only when they know that ([$again]).
     *
     * @return bool false when nothing changed: it is known already, was never read, or would be paid once more and not [$again]
     */
    public function iAm(string $recordingId, string $transcriptId, string $label, bool $again = true): bool
    {
        $links = ['capture_session_id' => $recordingId, 'transcript_id' => $transcriptId];

        return $this->saving(function () use ($links, $label, $again): bool {
            $row = $this->rows(ClientFactSource::class)->where($links)->lockForUpdate()->first();
            // One that was left out stays left out: nobody knows its day, or it says nothing.
            if ($row === null || $row->my_speaker === $label || ! in_array($row->state, self::KNOWN, true)) {
                return false;
            }
            if ($row->state === 'waiting' && $row->reason !== 'edited' && $row->parts === 0) {
                return $row->fill(['my_speaker' => $label])->touch();
            }

            return $again && $row->fill([...self::UNREAD, 'state' => 'waiting', 'reason' => 'who', 'my_speaker' => $label])->touch();
        }, $links);
    }

    /** The person cannot say which of the two voices is theirs, and is not asked again: nobody said yes in this call then. */
    public function cannotSay(string $recordingId, string $transcriptId): bool
    {
        $links = ['capture_session_id' => $recordingId, 'transcript_id' => $transcriptId];

        return $this->saving(fn (): bool => $this->rows(ClientFactSource::class)->where($links)->whereNull('my_speaker')->update(['my_speaker' => self::NOT_SURE]) > 0, $links);
    }

    /**
     * The person wants no more old calls read. The one that is read now is finished, for it is paid; those that only wait do
     * so no more. A call that ended just now, corrected words and an answered question are not what they stopped.
     *
     * @param  Carbon  $before  a call from before then is an old one
     * @return int how many do not wait any more
     */
    public function stopWaiting(Carbon $before): int
    {
        return $this->saving(fn (): int => $this->askedFor($before)->update(['state' => 'failed', 'reason' => 'stopped']));
    }

    /** Whether calls wait that the person said yes to, and that Stop would stop. */
    public function asksForOld(Carbon $before): bool
    {
        return $this->askedFor($before)->exists();
    }

    /**
     * The calls that wait because the person asked. One that was tried says only why it waits (`busy`, `money`, `key`): an old
     * one was asked for, a new one is read by itself. A long one that is read in part is not among them: the rest of it is
     * read as well, or what was paid would be lost. Nor is one whose language is not open: it can wait for months, nobody can
     * hurry it, and it holds up no other call.
     *
     * @return Builder<ClientFactSource>
     */
    private function askedFor(Carbon $before): Builder
    {
        return $this->rows(ClientFactSource::class)->whereNotNull('capture_session_id')->where(['state' => 'waiting', 'parts' => 0])
            ->where(fn (Builder $why) => $why->where('reason', 'asked')->orWhere(fn (Builder $late) => $late->whereNotIn('reason', ['asked', 'edited', 'who', LanguageSwitch::REASON])->where('happened_at', '<', $before)));
    }

    /**
     * How many calls and voice notes of this file are how far, by their state and the fixed word beside it.
     *
     * @param  list<string>  $without  recordings that are not counted here
     * @return list<array{state: string, reason: string|null, calls: int}>
     */
    public function howFar(array $without = []): array
    {
        return array_values($this->rows(ClientFactSource::class)->whereIn('capture_session_id', $this->rows(CaptureSession::class)->select('id'))
            ->whereNotIn('capture_session_id', $without)->toBase()->groupBy('state', 'reason')->orderBy('state')->orderBy('reason')->selectRaw('state, reason, count(*) as calls')->get()
            ->map(static fn (object $row): array => ['state' => (string) $row->state, 'reason' => $row->reason === null ? null : (string) $row->reason, 'calls' => (int) $row->calls])->all());
    }

    /** @return list<string> the recordings the person asked for that are read next and nobody said whose voice is whose, newest first */
    public function askedNext(int $most): array
    {
        return array_values(array_map(strval(...), $this->rows(ClientFactSource::class)->where(['state' => 'waiting', 'reason' => 'asked'])->whereNull('my_speaker')
            ->whereIn('capture_session_id', $this->rows(CaptureSession::class)->select('id'))->orderByDesc('happened_at')->orderByDesc('id')->limit($most)->pluck('capture_session_id')->all()));
    }

    /** The label that is the person in a recording with one channel, once they said it. */
    public function mySpeaker(string $recordingId, string $transcriptId): ?string
    {
        return self::known($this->rows(ClientFactSource::class)->where(['capture_session_id' => $recordingId, 'transcript_id' => $transcriptId])->first()?->my_speaker);
    }

    private static function known(?string $label): ?string
    {
        return $label === self::NOT_SURE ? null : $label;
    }

    /** @return list<string> the recordings that were read without knowing which of their two voices is the person, newest first */
    public function askWho(): array
    {
        return array_values(array_map(strval(...), $this->rows(ClientFactSource::class)->where(['state' => 'read', 'reason' => 'who'])->whereNull('my_speaker')
            ->whereIn('capture_session_id', $this->rows(CaptureSession::class)->select('id'))->orderByDesc('happened_at')->pluck('capture_session_id')->all()));
    }

    /**
     * A call went to another file, or to none. All this file knew from it goes, also what the person answered, because it was
     * about somebody else; and so do the topics that nothing but this call had named. A deal it had taken the place of stands
     * again, unless a later one from elsewhere stands by now, or the person fixed it by hand. A call that is deleted is
     * another matter: its words were said, so what it had replaced stays replaced.
     *
     * @return bool it was read here, or waited to be
     */
    public function forgetCall(string $recordingId): bool
    {
        return $this->saving(fn (): bool => ! $this->rows(CaptureSession::class)->whereKey($recordingId)->exists() // It may be here again.
            && $this->forget('capture_session_id', $recordingId), ['capture_session_id' => $recordingId]);
    }

    /**
     * A paper went to another file, as a call does, or it was deleted, and what was found in it with it. The names go that
     * nothing else carries.
     *
     * @return list<string> the copies of a paper that is no longer there: they were left out because of it, and nobody read them
     */
    public function forgetPaper(string $fileId): array
    {
        return $this->saving(function () use ($fileId): array {
            if ($this->rows(ClientFile::class)->whereKey($fileId)->exists()) {
                return []; // It is here again.
            }
            $this->forget('client_file_id', $fileId);
            $this->dropUnnamed();
            $papers = $this->rows(ClientFactSource::class)->whereNotNull('client_file_id')->whereNotNull('text_hash')->orderBy('id')->get(['client_file_id', 'state', 'reason', 'text_hash']);

            return array_values($papers->where('reason', 'twice')->whereNotIn('text_hash', $papers->whereIn('state', self::KNOWN)->pluck('text_hash')->all())->unique('text_hash')->pluck('client_file_id')->all());
        });
    }

    /**
     * @param  'capture_session_id'|'client_file_id'  $column
     * @return bool it was read here, or waited to be
     */
    private function forget(string $column, string $id): bool
    {
        $facts = $this->rows(ClientFact::class)->where($column, $id);
        $topics = $facts->clone()->whereNotNull('topic_id')->distinct()->pluck('topic_id')->all();
        $this->standAgain($facts->clone()->lockForUpdate()->get(['id', 'replaced_at', 'replaced_by'])->keyBy('id')->all());
        $facts->delete();
        $this->dropUnnamed(array_values($topics));

        $source = $this->rows(ClientFactSource::class)->where($column, $id);
        $isKnown = $source->clone()->whereIn('state', self::KNOWN)->exists();
        $source->delete();
        $this->letStand();

        return $isKnown;
    }

    /**
     * Before the facts of something that moved go: what had only them in front of it stands or waits again, as if it had
     * never been here. Where a later fact from elsewhere had taken their place, that one is in front of it now.
     *
     * @param  array<string, ClientFact>  $going  all facts of the call or the paper, by id
     */
    private function standAgain(array $going): void
    {
        $behind = $this->rows(ClientFact::class)->whereIn('replaced_by', array_keys($going))->whereNotIn('id', array_keys($going))->lockForUpdate()->get();
        foreach ($behind as $fact) {
            $front = $going[(string) $fact->replaced_by];
            while (isset($going[(string) $front->replaced_by])) {
                $front = $going[(string) $front->replaced_by];
            }
            $fact->update($front->replaced_at === null ? ['replaced_at' => null, 'replaced_by' => null] : ['replaced_by' => $front->replaced_by]);
        }
    }

    /**
     * Names that nothing carries any more, and that nobody but a reading made. How a name is written in the other alphabets
     * is no such one: it never has facts, and goes with its name (dropNameForms).
     *
     * @param  list<string>|null  $topics  only of these; null: of all in the file
     */
    private function dropUnnamed(?array $topics = null): void
    {
        $this->rows(ClientTopic::class)->when($topics !== null, fn (Builder $q) => $q->whereKey($topics))->where('made_by', 'ai')->whereNull('confirmed_at')
            ->whereNotIn('slug', array_keys($this->nameForms()))
            ->whereNotIn('id', $this->rows(ClientFact::class)->whereNotNull('topic_id')->select('topic_id'))
            ->whereNotIn('id', $this->rows(ClientRule::class)->whereNotNull('topic_id')->select('topic_id'))->delete();
    }

    /**
     * After a call was deleted for good, and its facts with it: the names that only this call had given to things go too.
     */
    public static function callErased(CaptureSession $recording): void
    {
        $door = $recording->client_id === null ? null : new self($recording->client_id, (int) $recording->workspace_id, (int) $recording->user_id);
        if ($door?->rows(ClientTopic::class)->where('made_by', 'ai')->exists() === true) {
            $door->saving(fn () => $door->dropUnnamed());
            $door->letStand();
        }
    }

    /**
     * A job takes a call, a voice note or a file to read it for facts. Of two jobs at one moment one gets it, so nothing is
     * asked or paid twice. Null for the other one, when these very words were read already by this reader with this question,
     * and when they are not in this file (any more). Other words are taken at once, also while the old ones are being read;
     * the same ones again when the job that took them did not come back within [$minutes]: it is `lost` then, and its
     * question may be paid. What failed or was skipped waits for somebody who asks for it [$again]. A long call goes on
     * with its next `part`, also when a line of it was corrected since: wordsChanged says what follows then. The very same
     * paper twice in one file is read once: the second is left out as `twice`.
     *
     * @param  Source  $source
     * @param  array{text_hash: string, reader: string, prompt: string}  $with  a keyed hash of the words, and who reads them how
     * @return Taken|null
     */
    public function takeToRead(array $source, array $with, int $minutes = 30, bool $again = false): ?array
    {
        ['links' => $links, 'which' => $which] = self::links($source);

        return $this->saving(function () use ($source, $with, $links, $which, $minutes, $again): ?array {
            $row = $this->rows(ClientFactSource::class)->where($which)->lockForUpdate()->first();
            $areThese = $row !== null && $row->transcript_id === ($links['transcript_id'] ?? null);
            $goesOn = $areThese && $row->parts > 0 && ($row->state === 'waiting' || self::isBetween($row));
            $same = $goesOn || ($areThese && $row->only(array_keys($with)) === $with);
            if ($same && ($row->state === 'read' || (! $again && in_array($row->state, ['failed', 'skipped'], true)) || ($row->state === 'reading' && $row->updated_at > now()->subMinutes($minutes)))) {
                return null;
            }
            // Another transcript has its own labels: who of them is the person must be asked again.
            if ($row !== null && $row->transcript_id !== ($links['transcript_id'] ?? null)) {
                $row->my_speaker = null;
            }
            $row ??= new ClientFactSource([...$this->keys(), ...$source]);
            $isLost = $areThese && $row->state === 'reading' && ! $goesOn && $row->updated_at <= now()->subMinutes($minutes);
            // What is lost ends as the reading it was, with the parts it had: nothing of half a call stays behind.
            $row->fill([...$links, ...($goesOn || $isLost ? [] : [...$with, 'parts' => 0]), 'state' => 'reading', 'reason' => null, 'tries' => $same ? $row->tries + 1 : 1]);
            if (! $this->isThere($row)) {
                return null;
            }
            // It was in another file of the same person before: there is one row for each call, and it is read here now.
            $this->rows(ClientFactSource::class, everyFile: true)->where($which)->where('client_id', '!=', $this->projectId)->delete();
            if (isset($which['client_file_id']) && $this->rows(ClientFactSource::class)->where('client_file_id', '!=', $which['client_file_id'])->where('text_hash', $row->text_hash)->whereIn('state', self::KNOWN)->exists()) {
                $row->fill(['state' => 'skipped', 'reason' => 'twice', 'tries' => 0])->touch();

                return null;
            }
            $row->touch();

            return self::taken($row, $isLost, $links);
        }, $links);
    }

    /**
     * The job of the next part of a long call: whatever the queue does, one job asks about it, and nobody when the call was
     * taken anew, moved or stopped since. Null for all the others.
     *
     * @param  Taken  $taken  what the reading of the last part gave on
     * @param  int  $seconds  no job runs longer: one that began before that was `lost`, and its question may be paid
     * @return Taken|null
     */
    public function takePart(array $taken, int $seconds): ?array
    {
        return $this->saving(function () use ($taken, $seconds): ?array {
            $row = $this->rows(ClientFactSource::class)->whereKey($taken['id'])->where(['state' => 'reading', 'parts' => $taken['part'], ...self::readWith($taken)])->lockForUpdate()->first();
            $isNext = $row !== null && self::isBetween($row);
            if ($row === null || (! $isNext && $row->updated_at > now()->subSeconds($seconds))) {
                return null;
            }
            $row->fill(['reason' => null])->touch();

            return self::taken($row, ! $isNext, $taken['links']);
        }, $taken['links']);
    }

    /** A part of it is read and the job of the next one has not begun: no question is on its way. */
    private static function isBetween(ClientFactSource $row): bool
    {
        return $row->state === 'reading' && $row->reason === 'next';
    }

    /**
     * @param  array<string, string>  $links
     * @return Taken
     */
    private static function taken(ClientFactSource $row, bool $isLost, array $links): array
    {
        return ['id' => $row->id, 'text_hash' => (string) $row->text_hash, 'reader' => $row->reader, 'prompt' => $row->prompt, 'try' => $row->tries, 'part' => $row->parts, 'lost' => $isLost, 'my_speaker' => self::known($row->my_speaker), 'pages' => $row->pages, 'links' => $links];
    }

    /**
     * The words, the reader and the question of a job: when one of them is another one by now, somebody else reads it. A job
     * that was in the queue before a deploy says only its words.
     *
     * @param  Taken  $taken
     * @return array<string, string|null>
     */
    private static function readWith(array $taken): array
    {
        return Arr::only($taken, ['text_hash', 'reader', 'prompt']);
    }

    /**
     * What became of it: `read`, `failed`, `skipped` (nothing in it to read) or `waiting` (once more, later); `reading` when
     * a part of it is read and the next one follows. The reason is a fixed word, and the numbers are counts: nothing of what
     * was said stands here. A job that saves facts says this first, in the same transaction, and saves nothing when the
     * answer is false. With its [$first] part it finds the place empty (letGo); the counts of the next ones are added. One
     * that waits goes on later with the part it stopped at; one that failed leaves no half of a call behind.
     *
     * @param  Taken  $taken  what takeToRead gave
     * @param  array{reason?: string|null, kept?: int, dropped?: array<string, int>|null, asked?: bool, pages?: int|null}  $counts  not `asked` (no money): it does not count as a try, and those before it still do; `pages` of a paper, once they are counted
     * @return bool false when it is not this job's any more: it was taken again, maybe by a newer reader, its words are other ones now, or it went
     */
    public function wasRead(array $taken, string $state, array $counts = [], bool $first = true): bool
    {
        return $this->saving(function () use ($taken, $state, $counts, $first): bool {
            $row = $this->rows(ClientFactSource::class)->whereKey($taken['id'])->where(['state' => 'reading', 'tries' => $taken['try'], ...self::readWith($taken)])->lockForUpdate()->first();
            if ($row === null) {
                return false;
            }
            if (! $this->isThere($row)) {
                // It went to Trash with its question on the way: nobody was killed, and it is read when it comes back.
                $row->fill(['state' => 'waiting', 'reason' => null, 'tries' => 0])->touch();

                return false;
            }
            // A call that has cost what a call may cost keeps what was read of it: it is paid, and nobody can read the rest. It
            // counts as one that nobody read (reading()), so what the rest may have changed is not sure.
            $isStopped = $state === 'failed' && ($counts['reason'] ?? null) === 'limit';
            if ($first ? in_array($state, ['reading', 'read'], true) : in_array($state, ['failed', 'skipped'], true) && ! $isStopped) {
                $this->letGo($row);
            }
            $dropped = $first ? [] : $row->dropped ?? [];
            foreach ($counts['dropped'] ?? [] as $why => $many) {
                $dropped[$why] = ($dropped[$why] ?? 0) + $many;
            }
            $row->fill([
                'state' => $state, 'reason' => $state === 'reading' ? 'next' : $counts['reason'] ?? null, 'kept' => ($first ? 0 : $row->kept) + ($counts['kept'] ?? 0), 'dropped' => $dropped === [] ? null : $dropped,
                'read_at' => $state === 'read' ? now() : null, 'parts' => match ($state) {
                    'reading' => $row->parts + 1,
                    'waiting' => $row->parts,
                    default => 0,
                },
                // Each part has its own tries. One that asked nobody gives back only itself: those that were paid before it
                // still count, else a question could be paid for ever while waits stand between them.
                ...($state === 'reading' ? ['tries' => 1] : (($counts['asked'] ?? true) ? [] : ['tries' => max(0, $row->tries - 1)])),
                ...(isset($counts['pages']) ? ['pages' => $counts['pages']] : []),
            ]);

            return $row->touch();
        }, $taken['links']);
    }

    /**
     * What the parts of a paper gave that are read: how many the gates dropped, by reason, and how many facts with a value it
     * gave, and how many of those are sure.
     *
     * @return array{dropped: array<string, int>, values: int, sure: int}
     */
    public function soFar(string $fileId): array
    {
        $values = $this->rows(ClientFact::class)->where(['client_file_id' => $fileId, 'made_by' => 'import'])->whereNotNull('value');

        return ['dropped' => $this->rows(ClientFactSource::class)->where('client_file_id', $fileId)->first()->dropped ?? [], 'values' => $values->clone()->count(), 'sure' => $values->clone()->whereIn('proof_state', self::SHOWN)->count()];
    }

    /**
     * A source is read anew: what its last reading found and nobody answered goes, so an old guess never stands beside a new
     * one. What was heard during the call stays, and what the person answered, closed or marked as kept or broken; and what
     * stands behind another fact, because the new ones may not bring it back (keepTheirWord).
     */
    private function letGo(ClientFactSource $source): void
    {
        $this->rows(ClientFact::class)->where(array_filter($source->only(['capture_session_id', 'client_file_id'])))->whereIn('made_by', ['after_call', 'import'])
            ->whereNull(self::ANSWERS)->delete();
    }

    /** The words that were taken to be read are still the ones this file shows: not in Trash, not moved, not written anew. */
    private function isThere(ClientFactSource $source): bool
    {
        if ($source->client_file_id !== null) {
            return $this->rows(ClientFile::class)->whereKey($source->client_file_id)->sharedLock()->value('id') !== null;
        }

        return $this->rows(CaptureSession::class)->whereKey($source->capture_session_id)->sharedLock()->value('id') !== null
            && Transcript::query()->whereKey($source->transcript_id)->where(['capture_session_id' => $source->capture_session_id, 'kind' => TranscriptKind::Final])->sharedLock()->value('id') !== null;
    }

    /**
     * How much of the project is read for facts: its calls and voice notes that are over, and its documents. A call that is
     * still sent or written down counts as not read, and so does one that failed or was kept as sound only; one without a
     * sound or without words any more does not count. `unread` is when the newest call began that nobody read, and when the
     * last of them ended: they may hold a change, so nothing is sure that was agreed before the one or confirmed before the
     * other.
     *
     * @return array{done: int, of: int, unread: Unread|null}
     */
    public function reading(): array
    {
        $there = $this->there()[$this->projectId] ?? null;

        return $there === null ? ['done' => 0, 'of' => 0, 'unread' => null] : Arr::only($there, ['done', 'of', 'unread']);
    }

    /** @return Counts how much is known about this file, for a screen that shows numbers */
    public function counts(): array
    {
        return $this->overview()[$this->projectId];
    }

    /**
     * How far the reading is of each source that has a reader: `waiting`, `reading`, `read`, `failed` or `skipped`, a call by
     * the transcript that was read and a document by its file. One that is not here was never given to a reader; a paper that
     * waits for a yes to its price is not here either. `closed`: the transcripts that wait only until their language is open.
     *
     * @return array{transcripts: array<string, string>, files: array<string, string>, closed: list<string>}
     */
    public function sourceStates(): array
    {
        $sources = $this->rows(ClientFactSource::class)->get(['transcript_id', 'client_file_id', 'state', 'reason', 'pages'])->reject(self::isForThePerson(...));

        return [
            'transcripts' => $sources->whereNotNull('transcript_id')->pluck('state', 'transcript_id')->all(),
            'files' => $sources->whereNotNull('client_file_id')->pluck('state', 'client_file_id')->all(),
            'closed' => array_values($sources->where('state', 'waiting')->where('reason', LanguageSwitch::REASON)->pluck('transcript_id')->filter()->all()),
        ];
    }

    /**
     * The same for every file of this person in this workspace in one go, for the list of all of them: never more than
     * eight questions to the database. The number of rules stands apart: where others may look on, it is left out.
     *
     * @return array<string, Counts> by file, also one with nothing in it
     */
    public static function countsFor(?int $workspaceId, ?int $userId): array
    {
        if ($workspaceId === null || $userId === null) {
            throw new LogicException('Facts are counted for a workspace and its person together.');
        }
        self::onlyFor($workspaceId, $userId);

        return (new self('', $workspaceId, $userId))->overview(everyFile: true);
    }

    /** @return array<string, Counts> */
    private function overview(bool $everyFile = false): array
    {
        $files = $this->files($everyFile)->pluck('id');
        $there = $this->there($everyFile);
        $rules = $this->rows(ClientRule::class, $everyFile)->toBase()->groupBy('client_id')->selectRaw('client_id, count(*) as rules')->pluck('rules', 'client_id');
        $today = now($this->zone())->toDateString();
        $known = $this->rows(ClientFact::class, $everyFile)->withOpenProof(self::SHOWN)->newestFirst()
            // What stands, and the promises that are "Not important": they are counted nowhere, and settle older ones.
            ->where(fn (Builder $q) => $q->where(fn (Builder $stands) => $stands->important()->whereNull('replaced_at'))
                ->orWhere(fn (Builder $dismissed) => $dismissed->where(['kind' => 'promise', 'verdict' => 'not_important'])))
            ->get(['id', 'client_id', 'topic_id', 'kind', 'value', 'status', 'outcome', 'said_by', 'source_type', 'capture_session_id', 'transcript_id', 'start_ms', 'end_ms', 'happened_at', 'confirmed_at', 'verdict', 'closed_by', 'made_by', 'proof_state'])
            ->groupBy('client_id')->map(fn (Collection $facts, string $file): array => self::points($facts, $there[$file]['unread'] ?? null, $today));
        $topics = $this->rows(ClientTopic::class, $everyFile)
            ->whereKey($known->flatMap(fn (array $of): array => [...$of['deals'], ...array_column($of['open'], 'fact')])->pluck('topic_id')->filter()->unique()->values()->all())
            ->get(['id', 'slug', 'kind', 'names'])->keyBy('id');

        return $files->mapWithKeys(fn (string $file): array => [$file => [
            'calls' => $there[$file]['calls'] ?? 0,
            'voice_notes' => $there[$file]['voice_notes'] ?? 0,
            'documents' => $there[$file]['documents'] ?? 0,
            'last_call_at' => $there[$file]['last_call_at'] ?? null,
            'read' => ['done' => $there[$file]['done'] ?? 0, 'of' => $there[$file]['of'] ?? 0],
            'knows' => $known[$file]['knows'] ?? 0,
            'agreed' => $known[$file]['agreed'] ?? 0,
            'open' => $known[$file]['still_open'] ?? 0,
            'last_agreed' => array_map(fn (ClientFact $deal): array => self::point(['what' => 'agreed', 'fact' => $deal], $topics), $known[$file]['deals'] ?? []),
            'to_settle' => array_map(fn (array $point): array => self::point($point, $topics), $known[$file]['open'] ?? []),
            'private' => ['rules' => (int) ($rules[$file] ?? 0)],
        ]])->all();
    }

    /**
     * What stands in one file, counted as the page of this file shows it (Pack\Known): worked out from everything that
     * stands, and only what has a proof to show is told.
     *
     * @param  Collection<int, ClientFact>  $facts  what stands and the promises that are "Not important", newest said first
     * @param  Unread|null  $unread
     * @return array{knows: int, agreed: int, still_open: int, deals: list<ClientFact>, open: list<array{what: 'promise'|'yes_waits'|'offer', fact: ClientFact, yes_by?: string|null, due?: string|null, late?: bool, said?: non-empty-list<ClientFact>}>}
     */
    private static function points(Collection $facts, ?array $unread, string $today): array
    {
        [$dismissed, $known] = $facts->partition(fn (ClientFact $fact): bool => $fact->verdict === 'not_important');
        // Of a price that waits beside another one only a yes counts: it waits for the person, and a deal is not sure meanwhile.
        $stands = $known->where('proof_state', 'ok');
        $closed = $stands->filter(fn (ClientFact $fact): bool => $fact->topic_id !== null && in_array($fact->status, ClientFact::DEAL_STATUSES, true));
        $waiting = $known->filter(fn (ClientFact $fact): bool => $fact->topic_id !== null && $fact->status === 'accepted' && $fact->verdict === null);
        $deals = self::sure($closed, $waiting, $unread)->filter(FactProof::isWhole(...))->sortByDesc('happened_at');
        $shown = array_values($stands->filter(FactProof::isWhole(...))->all());
        $doubts = $known->where('proof_state', 'changed')->filter(FactProof::isWhole(...));
        $open = (new OpenPoints($shown, array_values($dismissed->all()), array_values($doubts->all())))->all($today);

        return ['knows' => count(array_unique(array_filter(array_map(fn (ClientFact $fact): ?string => $fact->topic_id, $shown)))), 'agreed' => $deals->count(), 'still_open' => count($open),
            'deals' => array_values($deals->take(self::LAST_AGREED)->all()), 'open' => array_slice($open, 0, self::TO_SETTLE)];
    }

    /**
     * @param  array{what: 'agreed'|'promise'|'yes_waits'|'offer', fact: ClientFact, yes_by?: string|null, due?: string|null, late?: bool, said?: non-empty-list<ClientFact>}  $point
     * @param  Collection<array-key, ClientTopic>  $topics
     * @return CardPoint
     */
    private static function point(array $point, Collection $topics): array
    {
        $fact = $point['fact'];
        $topic = $topics->get((string) $fact->topic_id);

        return ['what' => $point['what'], 'id' => $fact->id, 'topic' => $topic === null ? null : ['id' => $topic->slug, 'kind' => $topic->kind, 'names' => $topic->names], 'by' => $fact->said_by, 'yes_by' => $point['yes_by'] ?? null,
            'value' => $fact->value, 'at' => $fact->happened_at ?? $fact->confirmed_at, 'due' => $point['due'] ?? null, 'late' => $point['late'] ?? false, 'checked' => $fact->isChecked(), 'times' => count($point['said'] ?? [$fact])];
    }

    /**
     * The calls that are over, the voice notes and the documents of this file, or of every file: how many there are, and
     * how many of them were read, as `reading` says.
     *
     * @return array<string, array{calls: int, voice_notes: int, documents: int, last_call_at: Carbon|null, done: int, of: int, unread: Unread|null}> by file, only one with something in it
     */
    private function there(bool $everyFile = false): array
    {
        $none = ['calls' => 0, 'voice_notes' => 0, 'documents' => 0, 'last_call_at' => null, 'done' => 0, 'of' => 0, 'unread' => null];
        $there = [];
        $read = $this->rows(ClientFactSource::class, $everyFile)->whereIn('state', ['read', 'skipped'])->toBase();
        $calls = $this->rows(CaptureSession::class, $everyFile)->whereNotNull('client_id')
            ->where(fn (Builder $over) => $over->where('status', '!=', SessionStatus::Recording)->orWhereNotNull('ended_at'))
            ->leftJoinSub(Transcript::query()->toBase()->where('kind', TranscriptKind::Final->value)->select(['id as words_id', 'capture_session_id as words_of', 'status as words_status', 'error_code as words_error']),
                'words', 'words.words_of', '=', 'capture_sessions.id')
            ->leftJoinSub($read->clone()->select(['transcript_id as read_words', 'client_id as read_in', 'state as read_state']),
                'done', fn (JoinClause $join) => $join->on('done.read_words', '=', 'words.words_id')->on('done.read_in', '=', 'capture_sessions.client_id'))
            ->toBase()->get(['id', 'client_id', 'source_app', 'status', 'started_at', 'ended_at', 'duration_ms', 'words_id', 'words_status', 'words_error', 'read_state'])->keyBy('id');
        foreach ($calls as $call) {
            $file = $there[$call->client_id] ?? $none;
            $isNote = $call->source_app === SourceApp::VoiceNote->value;
            $file[$isNote ? 'voice_notes' : 'calls']++;
            if (! $isNote) {
                $file['last_call_at'] = max($file['last_call_at'], $call->started_at);
            }
            $finished = $call->status === SessionStatus::Completed->value;
            $state = $finished && $call->words_status === TranscriptStatus::Completed->value ? $call->read_state : null;
            $noSound = $call->words_status === TranscriptStatus::Failed->value && $call->words_error === TranscriptErrorCode::NoAudio->value;
            // One without a sound or without words has nothing in it to read.
            if (! $noSound && ($call->words_id !== null || ! $finished) && $state !== 'skipped') {
                $file['of']++;
                $file['done'] += (int) ($state === 'read');
                if ($state === null) {
                    $began = Carbon::parse($call->started_at);
                    $ended = $call->ended_at === null ? $began->copy()->addMilliseconds((int) $call->duration_ms) : Carbon::parse($call->ended_at);
                    $file['unread'] = ['from' => max($file['unread']['from'] ?? $began, $began), 'to' => max($file['unread']['to'] ?? $ended, $ended)];
                }
            }
            $there[$call->client_id] = $file;
        }
        $papers = $this->rows(ClientFile::class, $everyFile)->whereNotNull('path')
            ->leftJoinSub($read->clone()->whereNotNull('client_file_id')->select(['client_file_id as read_file', 'client_id as read_in', 'state as read_state']),
                'done', fn (JoinClause $join) => $join->on('done.read_file', '=', 'client_files.id')->on('done.read_in', '=', 'client_files.client_id'))
            ->toBase()->get(['id', 'client_id', 'status', 'read_state'])->keyBy('id');
        foreach ($papers as $paper) {
            $file = $there[$paper->client_id] ?? $none;
            $file['documents']++;
            // While papers are switched off, one that is not read yet is not on its way: nobody waits for it.
            if ($paper->status !== 'failed' && $paper->read_state !== 'skipped' && ($paper->read_state === 'read' || ReadPapers::isOn())) {
                $file['of']++;
                $file['done'] += (int) ($paper->read_state === 'read');
            }
            $there[$paper->client_id] = $file;
        }

        return array_map(static fn (array $file): array => [...$file, 'last_call_at' => $file['last_call_at'] === null ? null : Carbon::parse($file['last_call_at'])], $there);
    }

    // ---- After a restore -------------------------------------------------------------------------------------------

    /**
     * What goes or is taken back alone, for the list of deletions that a restored backup repeats (DeletedKinds). What went
     * with its project, its call or its file goes with them again. No screen deletes a topic, a fact or a draft of an
     * agreement yet; the first one that does finds its line here.
     *
     * @return list<DeletedKind>
     */
    public static function deletions(): array
    {
        // As in saving(): the pack of a call that still runs is older than this, and a rule that is gone leaves no row to tell.
        $noted = static function (Model $row): void {
            Client::acrossPeople()->whereKey($row->getAttribute('client_id'))->toBase()->update(['facts_saved_ms' => (int) now()->getTimestampMs()]);
        };

        return [
            DeletedKind::deleted('own_rule', ClientRule::class, 'own rules of a project', static function (ClientRule $rule) use ($noted): void {
                $rule->delete();
                $noted($rule);
            }),
            DeletedKind::deleted('topic', ClientTopic::class, 'topics of a project'),
            DeletedKind::deleted('fact', ClientFact::class, 'facts of a project'),
            DeletedKind::ended('agreement', ClientAgreement::class, 'withdrawn_at', 'agreements taken back', static function (ClientAgreement $agreement, DeletionLine $line) use ($noted): void {
                $agreement->forceFill(['status' => 'withdrawn', 'withdrawn_at' => Carbon::createFromTimestamp($line->at)] + ($agreement->page_state === null ? [] : ['page_state' => State::TakenBack->value]))->save();
                $noted($agreement);
            }),
            // Taken away, its row stays without a country, so our user is not asked again.
            new DeletedKind('place', ClientPlace::class, new DeletedStep('places of the other side', static fn (ClientPlace $place): bool => $place->country !== null, static function (ClientPlace $place): void {
                $place->forceFill(['country' => null, 'city' => null])->save();
            }), columns: ['country'], lost: static fn (ClientPlace $place): bool => $place->country === null),
            DeletedKind::deleted('agreement_deleted', ClientAgreement::class, 'agreements deleted'),
        ];
    }

    // ---- Inside --------------------------------------------------------------------------------------------------

    /**
     * Everything the person or a call saves here goes through this. It locks the project's row, so what comes at the same
     * moment waits, and then sees what was saved. A new row locks what it points to as well (its foreign keys), and only when
     * it is written: that is taken here before, from the top down as everywhere, or two would wait for each other. The
     * project keeps when that was, for the pack of a call that runs (CallPack::savedAt).
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $save
     * @param  array<string, mixed>  $from  what a new row is read from: the words, the recording or the file
     * @param  bool  $isKnown  false for what no pack holds: a press on a page makes a call that runs read its pack again only when that page is quoted there
     * @return TResult
     */
    private function saving(Closure $save, array $from = [], bool $isKnown = true): mixed
    {
        return DB::transaction(function () use ($save, $from, $isKnown): mixed {
            $above = ['workspaces' => $this->workspaceId, 'users' => $this->userId, 'transcripts' => $from['transcript_id'] ?? null,
                'capture_sessions' => $from['capture_session_id'] ?? null, 'client_files' => $from['client_file_id'] ?? null];
            foreach (array_filter($above) as $table => $id) {
                DB::table($table)->where('id', $id)->sharedLock()->value('id');
            }
            $project = $this->files()->lockForUpdate()->first(['id']);
            if ($project === null) {
                throw new LogicException('This project, workspace and person do not belong together any more.');
            }
            $saved = $save();
            if ($isKnown) {
                $this->savedNow();
            }

            return $saved;
        }, self::ATTEMPTS);
    }

    /** A pack of this project from before this moment can lack something. */
    private function savedNow(): void
    {
        $this->files()->toBase()->update(['facts_saved_ms' => (int) now()->getTimestampMs()]);
    }

    /** @return Builder<Client> this file, or every file of this person in this workspace */
    private function files(bool $everyFile = false): Builder
    {
        return Client::acrossPeople()->where(Arr::except($this->keys(), 'client_id'))->when(! $everyFile, fn (Builder $q) => $q->whereKey($this->projectId));
    }

    /** The person's time zone: the day it is for them, and the times of a proof. */
    private function zone(): string
    {
        return $this->zone ??= app(SettingsRepository::class)->timezoneFor($this->person());
    }

    private function person(): ?User
    {
        return $this->person ??= User::query()->find($this->userId);
    }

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
     * @param  class-string<TModel>  $model  one of the five models of this class, or a call or file its facts are read from
     * @param  bool  $everyFile  of the other files of this person in this workspace too
     * @return Builder<TModel>
     */
    private function rows(string $model, bool $everyFile = false): Builder
    {
        return $model::query()->withoutGlobalScopes([WorkspaceScope::class, OwnerScope::class])->where($everyFile ? Arr::except($this->keys(), 'client_id') : $this->keys());
    }

    /**
     * @param  list<string>  $states
     * @return Builder<ClientFact> the facts whose proof opens now, newest said first, with what shows their proof
     */
    private function openFacts(array $states = ['ok']): Builder
    {
        return $this->rows(ClientFact::class)->withOpenProof($states)->with(FactProof::WITH)->newestFirst();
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
    private function factRow(ClientFact $fact): array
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
            'in_doubt' => $fact->proof_state === 'changed',
            'two_ways' => $fact->proof_state === 'doubt',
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
            'proof' => FactProof::of($fact, $this->zone()),
            'second' => $fact->second,
            'made_by' => $fact->made_by,
            'verdict' => $fact->verdict,
            'checked' => $fact->isChecked(),
            'confirmed_at' => $fact->confirmed_at,
            'replaced_at' => $fact->replaced_at,
            'replaced_by' => $fact->replaced_by,
            'agreement_id' => $fact->agreement_id,
        ];
    }
}
