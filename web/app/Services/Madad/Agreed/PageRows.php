<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

use App\Models\ClientAgreement;
use App\Models\ClientAgreementEvent;
use App\Services\Madad\PageNumbers;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * A page after a call as its rows: each version is one of client_agreements, each press one of client_agreement_events. Only the
 * door of a project (ProjectFacts) uses it, with queries that name the project, its workspace and its person; nothing here is
 * counted, that is what Page does.
 *
 * What was saved is opened only when it is whole: every version has the text it was made with, the presses are a chain
 * without a gap, and the last one is the one version 1 names. Else somebody wrote past this class, and nobody is shown it.
 *
 * A look reads the head of every press and opens only what still counts: a page can have two hundred answers of 60 KB. That
 * the old ones are whole too is checked each night.
 *
 * @phpstan-import-type Event from Page
 * @phpstan-import-type Head from Page
 */
final class PageRows
{
    /** Of a press only that it is there: who pressed what and when. */
    private const HEADS = ['id', 'agreement_id', 'n', 'version', 'what', 'hash', 'head'];

    /** How many presses were there when it was read. */
    private int $saved;

    /** @var list<string> who had to answer then */
    private readonly array $others;

    /** @param  non-empty-list<ClientAgreement>  $versions */
    private function __construct(private array $versions, public readonly Page $page)
    {
        $this->saved = count($page->events());
        $this->others = $page->others;
    }

    /**
     * What a new row of version [$number] holds.
     *
     * @return array{kind: string, version: int, text: string}
     */
    public static function columns(Page $page, int $number): array
    {
        $body = $page->versions()[$number - 1];

        return ['kind' => $page->kind->value, 'version' => $number, 'text' => ClientAgreement::exactText($number, PageCard::of($body, $page->owner), page: [
            'kind' => $page->kind->value, 'owner' => $page->owner, 'others' => $page->others, 'body' => $body,
        ])];
    }

    /**
     * The page whose version 1 is [$pageId]; null when these queries hold none. One that is not whole is refused and reported.
     *
     * To be read only, it is read without a lock. Somebody who presses between two of the queries leaves half of the page before
     * and half of the one after: then it is read once more while nobody can press, and only that look says it is not whole.
     *
     * @param  Builder<ClientAgreement>  $versions
     * @param  Builder<ClientAgreementEvent>  $events
     * @param  bool  $lock  to write to it: version 1 is locked first, and the rest is read as it is now
     */
    public static function of(Builder $versions, Builder $events, string $pageId, bool $lock = false): ?self
    {
        try {
            return self::read($versions, $events, $pageId, $lock ? 'write' : null);
        } catch (Refused $refused) {
            if (! $lock) {
                try {
                    return DB::transaction(static fn (): ?self => self::read($versions, $events, $pageId, 'read'));
                } catch (Refused) {
                    // As below: it is not the one that was saved.
                }
            }
            report(new LogicException("The page {$pageId} is not the one that was saved."));

            throw $refused;
        }
    }

    /**
     * Every page of these queries that everybody said yes to, and those on which somebody asks for changes, with its first version as its
     * row: four questions to the database, however many pages there are. It only reads. One that is not whole is reported and left out.
     *
     * @param  Builder<ClientAgreement>  $versions
     * @param  Builder<ClientAgreementEvent>  $events
     * @return list<array{0: ClientAgreement, 1: Page}>
     */
    public static function withYes(Builder $versions, Builder $events): array
    {
        $wanted = [State::Agreed, State::Signed, State::Changes];
        $first = $versions->clone()->whereNotNull('kind')->whereNull('root_id')->whereNull('withdrawn_at')->whereIn('page_state', $wanted)->orderBy('id')->get();
        if ($first->isEmpty()) {
            return [];
        }
        $ids = $first->modelKeys();
        $later = $versions->clone()->whereIn('root_id', $ids)->orderBy('version')->get()->groupBy('root_id');
        $heads = $events->clone()->whereIn('agreement_id', $ids)->orderBy('n')->get(self::HEADS)->groupBy('agreement_id');
        // What says how it stands: these are opened, of all the others only that they are there.
        $yes = $events->clone()->whereIn('agreement_id', $ids)->whereIn('what', ['sent', 'yes', 'signed', 'changes'])->get()->groupBy('agreement_id');
        $pages = [];
        foreach ($first as $row) {
            $rows = [$row, ...$later->get($row->id, [])];
            $said = $yes->get($row->id, collect())->keyBy('n');
            try {
                $page = self::whole($rows, $heads->get($row->id, collect())->map(static fn (ClientAgreementEvent $one): ?array => $one->head())->values()->all(),
                    static fn (int $n): ?array => ($said->get($n) ?? $events->clone()->where('agreement_id', $row->id)->where('n', $n)->first())?->press());
                $isWanted = in_array($page->state(), $wanted, true);
            } catch (Refused) {
                // Somebody presses just now, or it is not the one that was saved: `of` looks once more, and says which.
                $again = rescue(static fn (): ?self => self::of($versions, $events, $row->id), report: false);
                [$rows, $page, $isWanted] = [$again->versions ?? [], $again?->page, in_array($again?->page->state(), $wanted, true)];
            }
            if ($page !== null && $isWanted && ! array_any($rows, static fn (ClientAgreement $one): bool => $one->withdrawn_at !== null)) {
                $pages[] = [$row, $page];
            }
        }

        return $pages;
    }

    /**
     * @param  Builder<ClientAgreement>  $versions
     * @param  Builder<ClientAgreementEvent>  $events
     * @param  'write'|'read'|null  $lock  with which lock: nobody else reads it to write, nobody else writes, or none
     */
    private static function read(Builder $versions, Builder $events, string $pageId, ?string $lock): ?self
    {
        [$unlocked, $versions, $events] = [$events, $versions->clone(), $events->clone()];
        if ($lock !== null) {
            $versions->lock($lock === 'write');
            $events->lock($lock === 'write');
        }
        $first = $versions->clone()->whereKey($pageId)->whereNotNull('kind')->whereNull('root_id')->first();
        if (! $first instanceof ClientAgreement) {
            return null;
        }
        $rows = [$first, ...$versions->clone()->where('root_id', $pageId)->orderBy('version')->get()];
        $heads = $events->clone()->where('agreement_id', $pageId)->orderBy('n')->get(self::HEADS)->map(static fn (ClientAgreementEvent $row): ?array => $row->head())->values()->all();
        // A press never changes once it is there, so it can be opened later than the rest was read.
        $page = self::whole($rows, $heads, static fn (int $n): ?array => $unlocked->clone()->where('agreement_id', $pageId)->where('n', $n)->first()?->press());
        // Everything that counts now is opened here, so one that is not whole is refused before anybody is shown it.
        $page->state();

        return new self($rows, $page);
    }

    /**
     * The page says it is open, and one of its versions was taken back: a restored backup did that, because the page was taken
     * back after the backup was made. Nobody is shown it and nobody answers it.
     */
    public function isShut(): bool
    {
        return in_array($this->page->state(), [State::TakenBack, State::Closed], true) || array_any($this->versions, static fn (ClientAgreement $row): bool => $row->withdrawn_at !== null);
    }

    /** Version [$this->page->version()] as its row. */
    public function newest(): ClientAgreement
    {
        return $this->versions[count($this->versions) - 1];
    }

    /**
     * Writes what was pressed since it was read: new versions, the presses, and the copies of where it stands.
     *
     * @param  array{client_id: string, workspace_id: int, user_id: int}  $keys
     * @param  string|null  $linkId  the link it came through; null for the page's owner
     */
    public function save(array $keys, ?string $linkId = null): void
    {
        $presses = array_slice($this->page->events(), $this->saved);
        if ($presses === []) {
            return;
        }
        $first = $this->versions[0];
        // Chosen with the press that sends it, so nobody has read the row before.
        if ($this->page->others !== $this->others) {
            $first->fill(['text' => self::columns($this->page, 1)['text']]);
        }
        for ($number = count($this->versions) + 1; $number <= $this->page->version(); $number++) {
            $this->versions[] = ClientAgreement::query()->create([...self::columns($this->page, $number), 'root_id' => $first->id, 'previous_id' => $this->newest()->id, ...$keys]);
        }
        foreach ($presses as $press) {
            ClientAgreementEvent::query()->create([...ClientAgreementEvent::row($press, $first->id), 'link_id' => $linkId, ...$keys]);
            PageNumbers::pressed($first->id, $press['what'], $press['at'], $linkId !== null);
            if ($press['what'] === 'sent') {
                $this->versions[$press['version'] - 1]->fill(['sent_at' => Carbon::createFromTimestamp($press['at'])]);
            }
        }
        $last = $presses[count($presses) - 1];
        $at = Carbon::createFromTimestamp($last['at']);
        $state = $this->page->state();
        $this->newest()->fill(match ($state) {
            State::Draft => ['status' => 'draft'],
            State::Sent, State::Opened => ['status' => 'sent'],
            State::Changes, State::No => ['status' => 'different', 'client_answer' => 'different', 'client_answered_at' => $at],
            State::Agreed, State::Signed => ['status' => 'confirmed', 'client_answer' => 'yes', 'client_answered_at' => $at],
            // With every version, so an older copy of the database that has only the first ones is shut too.
            State::TakenBack, State::Closed => [],
        });
        $first->fill(['page_state' => $state->value, 'last_event_hash' => $last['hash']]);
        foreach ($this->versions as $row) {
            $row->fill($this->isOver($state) ? ['status' => 'withdrawn', 'withdrawn_at' => $row->withdrawn_at ?? $at] : [])->save();
        }
        $this->saved = count($this->page->events());
    }

    /**
     * Every page of the whole server that is not whole any more: a press or a version that somebody changed, took out or put
     * in past our code. For the check of each night and nothing else.
     *
     * @return list<string> the ids of their first versions
     */
    public static function broken(): array
    {
        $broken = [];
        $pages = ClientAgreement::acrossPeople()->where(static fn (Builder $q) => $q->where(static fn (Builder $page) => $page->whereNotNull('kind')->whereNull('root_id'))
            // A page that was made to look like none still has its presses.
            ->orWhereIn('id', ClientAgreementEvent::acrossPeople()->select('agreement_id')));
        foreach ($pages->select('id')->lazyById(200) as $row) {
            try {
                $page = self::of(ClientAgreement::acrossPeople(), ClientAgreementEvent::acrossPeople(), $row->id);
                if ($page === null || ! $page->saysItsState() || ! $page->page->isWhole()) {
                    $broken[] = $row->id;
                }
            } catch (Refused) {
                $broken[] = $row->id;
            }
        }

        return $broken;
    }

    /** Whether the copy for lists is what the presses say. One that a restored backup shut says so before its presses do. */
    private function saysItsState(): bool
    {
        return ($this->versions[0]->page_state ?? State::Draft->value) === $this->page->state()->value || ($this->isShut() && $this->versions[0]->page_state === State::TakenBack->value);
    }

    private function isOver(State $state): bool
    {
        return $state === State::TakenBack || $state === State::Closed;
    }

    /**
     * @param  non-empty-list<ClientAgreement>  $rows  by version
     * @param  list<Head|null>  $heads  null for a row that does not say what it holds
     * @param  Closure(int): (Event|null)  $open
     */
    private static function whole(array $rows, array $heads, Closure $open): Page
    {
        $parts = [];
        foreach ($rows as $n => $row) {
            $part = $row->fits() ? $row->page() : null;
            if ($part === null || $row->version !== $n + 1 || $row->kind !== $part['kind'] || array_diff_key($part, ['body' => 0]) !== array_diff_key($parts[0] ?? $part, ['body' => 0])) {
                throw new Refused(Reason::NotWhole);
            }
            $parts[] = $part;
        }
        $known = array_values(array_filter($heads));
        if (count($known) !== count($heads) || ($known === [] ? null : $known[count($known) - 1]['hash']) !== $rows[0]->last_event_hash) {
            throw new Refused(Reason::NotWhole);
        }

        return Page::savedInPart(array_column($parts, 'body'), $known, $open, $parts[0]['owner'], $parts[0]['others'], Kind::from($parts[0]['kind']));
    }
}
