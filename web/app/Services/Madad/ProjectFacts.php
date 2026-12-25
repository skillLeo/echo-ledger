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
use App\Services\Workspaces\CurrentWorkspace;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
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
 * Two calls of a project may be read at the same moment, and a person may press two buttons at once, on two devices. So
 * everything saved here first locks the project's row (saving): one comes after the other, and what decides is read with a
 * lock too, because a plain read in a transaction that began earlier still shows the old rows. A caller that saves in a
 * transaction of its own takes what else it locks before it comes here, and gives it attempts (`DB::transaction($save, 3)`).
 *
 * @phpstan-type TopicRow array{id: string, slug: string, kind: string, names: array<string, string>, words: array<string, list<string>>, holds: list<string>, made_by: string, confirmed_at: ?Carbon, asked_at: ?Carbon}
 * @phpstan-type FactRow array{id: string, topic_id: ?string, kind: string, value: ?array<string, mixed>, status: string, closed_by: ?string, outcome: ?string, said_by: ?string, quote: string, answer: ?array<string, mixed>, language: ?string, happened_at: ?Carbon, source: array{type: string, recording_id: ?string, transcript_id: ?string, line: ?int, start_ms: ?int, end_ms: ?int, file_id: ?string, page: ?int, line_ref: ?string, url: ?string, quote_start: ?int, quote_end: ?int}, made_by: string, verdict: ?string, confirmed_at: ?Carbon, replaced_at: ?Carbon, agreement_id: ?string}
 * @phpstan-type RuleRow array{id: string, topic_id: ?string, kind: string, op: string, value: ?array<string, mixed>, text: string, private: bool, language: ?string, updated_at: CarbonInterface}
 * @phpstan-type Rule array{kind: string, op: string, text: string, value?: array<string, mixed>|null, topic_id?: string|null, language?: string|null, reader?: string|null}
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

    /** How far the start of one and the same line lies apart in two versions of a call's words, at most. */
    private const SAME_MOMENT_SECONDS = 30;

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
        return array_values($this->rows(ClientFact::class)->important()->withOpenProof()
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
                && ($fact->value === null || $other->value != $fact->value) && ! self::saidLater($fact, $other))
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
     * deal takes the place of the one before it, or finds that a later one is there already (settle). A call may be read
     * again: what the person said about it since holds (keepTheirWord).
     *
     * @param  array<string, mixed>  $fact  the columns of client_facts
     * @return string|null its id; null when this very fact is there already (the same fingerprint)
     */
    public function addFact(array $fact): ?string
    {
        try {
            // Its own savepoint: a fact that is there already must not end the caller's transaction.
            return $this->saving(function () use ($fact): string {
                $new = new ClientFact([...$fact, ...$this->keys()]);
                $place = in_array($new->source_type, ['call', 'voice_note', 'document'], true) ? $this->keepTheirWord($new) : null;
                $new->save();
                $place === null ? $this->settle($new) : $place->update(['replaced_at' => now(), 'replaced_by' => $new->id]);

                return $new->id;
            }, $fact);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * The person taps "Right": what was accepted in the call is a deal from now on, and what is a deal already is sure
     * again. What was only said or offered is heard right, and stays what it is.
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
            $fact->update(['verdict' => 'right', 'confirmed_at' => now(), ...($fact->status === 'accepted' ? ['status' => 'agreed', 'closed_by' => 'user'] : [])]);
            $this->settle($fact);

            return true;
        });
    }

    /**
     * The person taps "Fix" and types what is right. That is a new fact by their own hand, about the same thing and of the
     * same moment, and it stands at once: a deal in place of a deal or of a yes that waited, and still an offer in place of
     * an offer. The old one stays readable with the value it had. It goes with the call or the paper the old one is from:
     * a call that was in the wrong file leaves nothing behind.
     *
     * @param  string  $text  what the person typed
     * @param  array<string, mixed>|null  $value  what the number reader found in it
     * @return string|null the id of the new fact; null when it is too late, and nothing changed: another correction was
     *                     there before, or the proof does not open now
     */
    public function fix(string $factId, string $text, ?array $value = null, ?string $language = null, ?string $reader = null): ?string
    {
        return $this->saving(function () use ($factId, $text, $value, $language, $reader): ?string {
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
            $new = $this->ownEntry($old, $this->saidYes($old) ? 'agreed' : $old->status, ['quote' => $text, 'value' => $value, 'language' => $language, 'reader' => $reader]);
            $old->update(['verdict' => 'fixed', 'confirmed_at' => now(), 'replaced_at' => $old->replaced_at ?? now(), 'replaced_by' => $new->id]);
            $this->settle($new);

            return $new->id;
        }, $this->sourceOf($factId));
    }

    /**
     * The person taps "Not important": it is in no list, no count, no call pack and no question any more. What it had
     * replaced does not come back.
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

            return $fact->update(['verdict' => 'not_important', 'confirmed_at' => null]);
        });
    }

    /**
     * "Two prices. Which one is right?": the person picks one, and it is the deal from now on, whichever was said last.
     * One that only stands in a paper, or that nobody said yes to, cannot be a deal itself: their own entry says so then,
     * with its words and of its moment, and goes with the call or the paper these are from. Every other value of the topic
     * is behind it, so they are not asked again.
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
            $right = ['verdict' => 'right', 'confirmed_at' => now()];
            if ($this->saidYes($picked)) {
                $picked->update([...$right, ...($picked->status === 'accepted' ? ['status' => 'agreed', 'closed_by' => 'user'] : [])]);
                $stands = $picked;
            } else {
                $stands = $this->ownEntry($picked, 'agreed', $picked->only(['quote', 'value', 'language', 'reader']));
                $picked->update([...$right, 'replaced_at' => now(), 'replaced_by' => $stands->id]);
            }
            $this->answered($stands);
            $others = $this->rows(ClientFact::class)->important()->where('topic_id', $topicId)->whereNull('replaced_at')->whereKeyNot($stands->id)->lockForUpdate()->get();
            foreach ($others as $other) {
                if ($this->saidYes($other) || (($other->value['kind'] ?? null) === ($stands->value['kind'] ?? null) && $other->value != $stands->value)) {
                    $other->update(['replaced_at' => now(), 'replaced_by' => $stands->id]);
                }
            }

            return $stands->id;
        }, $this->sourceOf($factId));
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

    private function opens(string $factId): bool
    {
        return $this->rows(ClientFact::class)->whereKey($factId)->withOpenProof()->lockForUpdate()->value('id') !== null;
    }

    /** Somebody said yes to it, or closed it: a deal, or one that waits for the person. */
    private function saidYes(ClientFact $fact): bool
    {
        return in_array($fact->status, ['accepted', ...ClientFact::DEAL_STATUSES], true);
    }

    /**
     * What the person says themselves, about the same thing as [$of], of the same moment and from the same call or paper.
     *
     * @param  array<string, mixed>  $words  quote, value, language and reader
     */
    private function ownEntry(ClientFact $of, string $status, array $words): ClientFact
    {
        return ClientFact::query()->create([...$words, ...$of->only(['topic_id', 'kind', 'said_by', 'happened_at', 'capture_session_id', 'client_file_id']), ...$this->keys(), 'status' => $status,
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
        $was = $this->rows(ClientFact::class)->where($new->only(['capture_session_id', 'client_file_id', 'topic_id', 'kind']))
            ->where(fn (Builder $q) => $q->whereNotNull('verdict')->orWhereNotNull('replaced_at'))->orderByDesc('id')->lockForUpdate()->get()
            ->filter(fn (ClientFact $old): bool => $this->saysTheSame($old, $new))->sortBy([
                fn (ClientFact $a, ClientFact $b): int => self::apart($a, $new) <=> self::apart($b, $new),
                fn (ClientFact $a, ClientFact $b): int => ($a->verdict === null) <=> ($b->verdict === null),
            ])->first();
        $new->fill(match ($was?->verdict) {
            'not_important' => ['verdict' => 'not_important'],
            'fixed' => [...$was->only(['verdict', 'confirmed_at', 'replaced_by']), 'replaced_at' => now()],
            'right' => [...$was->only(['verdict', 'confirmed_at']), ...($new->status === 'accepted' ? ['status' => 'agreed', 'closed_by' => 'user'] : [])],
            default => [],
        });
        if ($new->topic_id === null || ! $this->saidYes($new) || $new->verdict === 'not_important' || $new->replaced_at !== null) {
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
            // The same value: theirs stays while its proof opens. When its words are gone, the new ones prove it, as sure as it was.
            $same && $this->opens($stands->id) => $behind,
            $same => $stands->confirmed_at === null ? [] : ['status' => 'agreed', 'closed_by' => $new->closed_by ?? 'user', 'confirmed_at' => $stands->confirmed_at],
            $new->status === 'agreed' => ['status' => 'accepted', 'closed_by' => null, 'verdict' => null, 'confirmed_at' => null],
            // Called off, as only the new words say: no question fits it yet, so what the person said stays.
            $new->status === 'cancelled' && $stands !== null => $behind,
            default => [],
        });

        return null;
    }

    /**
     * The same statement in other words of the same call: the same value, and a yes to it or none. Without a value or a
     * topic only the same words are the same. Another line of the very same words is another statement.
     */
    private function saysTheSame(ClientFact $old, ClientFact $new): bool
    {
        if ($new->transcript_id !== null && $new->transcript_id === $old->transcript_id && self::apart($old, $new) > self::SAME_MOMENT_SECONDS) {
            return false;
        }

        return $old->value == $new->value && ($old->status === 'cancelled') === ($new->status === 'cancelled') && $this->saidYes($old) === $this->saidYes($new)
            && (($new->value !== null && $new->topic_id !== null) || $old->quote === $new->quote);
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
            $agreement = $this->one(ClientAgreement::class, $agreementId, lock: true);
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
            $agreement = $this->one(ClientAgreement::class, $agreementId, lock: true);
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
     * Takes back all that one call agreed, in every version of it: up to the moment [$until], and in every file of its person
     * that [$in] lets through, because another one may have been chosen since. Whose it is comes from the recording's own
     * row, and which call an agreement is of from its lines: it names no recording that is filed elsewhere.
     *
     * @param  string|null  $until  as `at` stands in the lines
     * @param  (Closure(string): bool)|null  $in  asked with the id of a file; null: in all of them
     * @return array{id: string, version: int}|null the last of what it had agreed, also when it was taken back before
     */
    public static function takeBackOfCall(CaptureSession $recording, ?string $until = null, ?Closure $in = null): ?array
    {
        [$workspaceId, $userId] = [(int) $recording->workspace_id, (int) $recording->user_id];

        return DB::transaction(function () use ($recording, $until, $in, $workspaceId, $userId): ?array {
            $files = ClientAgreement::query()->withoutGlobalScopes([WorkspaceScope::class, OwnerScope::class])->where(['workspace_id' => $workspaceId, 'user_id' => $userId])
                ->where('created_at', '>=', $recording->created_at)->distinct()->orderBy('client_id')->pluck('client_id')->all();
            $made = [];
            foreach ($in === null ? $files : array_filter($files, $in) as $file) {
                $door = new self($file, $workspaceId, $userId);
                $made = [...$made, ...$door->saving(function () use ($door, $recording, $until): array {
                    $here = array_values(array_filter($door->agreements(), static fn (array $agreement): bool => ($agreement['lines']['call'] ?? null) === $recording->id
                        && ($until === null || $agreement['lines']['at'] <= $until)));
                    foreach ($here as $agreement) {
                        $door->takeBack($agreement['id']);
                    }

                    return $here;
                })];
            }
            usort($made, static fn (array $one, array $other): int => $other['lines']['at'] <=> $one['lines']['at']);

            return $made === [] ? null : ['id' => $made[0]['id'], 'version' => $made[0]['version']];
        }, self::ATTEMPTS);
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
        }, self::ATTEMPTS);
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
        $calls = $this->rows(CaptureSession::class)->where(fn (Builder $over) => $over->where('status', '!=', SessionStatus::Recording)->orWhereNotNull('ended_at'))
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
        $files = $this->rows(ClientFile::class)->whereIn('status', ['ready', 'extracting'])->whereNotNull('path')->pluck('id');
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
            'facts' => $this->rows(ClientFact::class)->important()->withOpenProof()->count(),
            'to_confirm' => $this->rows(ClientFact::class)->waiting()->withOpenProof()->count(),
            'rules' => $this->rows(ClientRule::class)->count(),
            'agreements' => $this->rows(ClientAgreement::class)->count(),
            'sources' => $this->rows(ClientFactSource::class)->count(),
            'sources_read' => $this->rows(ClientFactSource::class)->where('state', 'read')->count(),
        ];
    }

    // ---- Inside --------------------------------------------------------------------------------------------------

    /**
     * Everything the person or a call saves here goes through this. It locks the project's row, so what comes at the same
     * moment waits, and then sees what was saved. A new row locks what it points to as well (its foreign keys), and only when
     * it is written: that is taken here before, from the top down as everywhere, or two would wait for each other.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $save
     * @param  array<string, mixed>  $from  what a new row is read from: the words, the recording or the file
     * @return TResult
     */
    private function saving(Closure $save, array $from = []): mixed
    {
        return DB::transaction(function () use ($save, $from): mixed {
            $above = ['workspaces' => $this->workspaceId, 'users' => $this->userId, 'transcripts' => $from['transcript_id'] ?? null,
                'capture_sessions' => $from['capture_session_id'] ?? null, 'client_files' => $from['client_file_id'] ?? null];
            foreach (array_filter($above) as $table => $id) {
                DB::table($table)->where('id', $id)->sharedLock()->value('id');
            }
            $project = Client::acrossPeople()->whereKey($this->projectId)->where(['workspace_id' => $this->workspaceId, 'user_id' => $this->userId])->lockForUpdate()->first(['id']);
            if ($project === null) {
                throw new LogicException('This project, workspace and person do not belong together any more.');
            }

            return $save();
        }, self::ATTEMPTS);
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
     * @return Builder<TModel>
     */
    private function rows(string $model): Builder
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
