<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

use App\Services\Madad\KeyFacts\Text;
use Closure;

/**
 * One page after a call and its life: who said yes to what. Every press is an event. Events are only added, never changed, and
 * where the page stands is counted from them each time.
 *
 *     $page = Page::draft($body, 'khalid', ['james']);
 *     $page->send($page->fingerprint(), at: 100);
 *     $page->yes('james', $page->fingerprint(), 'James Carter', press: 'p1', at: 220);
 *     $page->state()                                                                    → State::Agreed
 *
 * Who presses sends back what they saw: the others and the owner's own signature the fingerprint of the page, the owner's
 * answers what stood there when they pressed (standing). Something else by now, and nothing is written. The rules hold in one
 * process only: whoever saves a page locks its row first.
 *
 * No clock, no database, no network and no AI inside: the time comes in as whole seconds.
 *
 * @phpstan-import-type Change from Body
 * @phpstan-import-type Value from Body
 *
 * @phpstan-type Event array{n: int, version: int, fingerprint: string, who: string, what: string, at: int, before: string, press?: string, data?: array<string, mixed>, hash: string, shut?: true}
 * @phpstan-type Head array{n: int, version: int, who: string, what: string, at: int, press?: string, hash: string, says?: bool}
 */
final class Page
{
    /** A price is not open for ever: so many days after it was sent a yes comes too late. */
    public const ANSWER_DAYS = 30;

    /** So many days "yes, if you accept my changes" counts. */
    public const CHANGES_DAYS = 7;

    public const REASONS = ['not what we said', 'more time', 'talk first', 'do not want'];

    private const DAY = 24 * 60 * 60;

    private const NAME_LETTERS = 120;

    private const WORDS_LETTERS = 500;

    /** What somebody can say to a version; the last one counts. */
    private const ANSWERS = ['yes', 'signed', 'changes', 'no', 'answer taken back'];

    /** @var list<string> of each version */
    private array $fingerprints = [];

    /**
     * @param  non-empty-list<array<string, mixed>>  $versions
     * @param  list<string>  $others  everybody who must say yes
     * @param  list<Event>  $events
     * @param  (Closure(int): (Event|null))|null  $open  the press with this number, for a page that was saved in part
     */
    private function __construct(private array $versions, public readonly string $owner, public private(set) array $others, public readonly Kind $kind, private array $events, private readonly ?Closure $open = null)
    {
        $this->fingerprints = array_map(PageText::fingerprint(...), $versions);
    }

    /**
     * A page nobody has got yet. The owner and everybody who must answer stand on it.
     *
     * @param  array<string, mixed>  $body
     * @param  list<string>  $others
     */
    public static function draft(array $body, string $owner, array $others, Kind $kind = Kind::Confirm): self
    {
        $body = Body::checked($body, isAgreement: $kind === Kind::Agreement);
        $others = array_values(array_unique($others));
        if ($others === [] || in_array($owner, $others, true) || array_diff([$owner, ...$others], Body::people($body)) !== []) {
            throw new Refused(Reason::WhoAnswers);
        }

        return new self([$body], $owner, $others, $kind, []);
    }

    /**
     * A page as it was saved. One that somebody changed since, in a version or in an event, is not opened any more.
     *
     * @param  list<array<string, mixed>>  $versions
     * @param  list<Event>  $events
     * @param  list<string>  $others
     */
    public static function saved(array $versions, array $events, string $owner, array $others, Kind $kind = Kind::Confirm): self
    {
        if ($versions === [] || $others === [] || ! self::areWhole($events) || ($events === [] ? 1 : $events[count($events) - 1]['version']) !== count($versions)) {
            throw new Refused(Reason::NotWhole);
        }
        $page = new self($versions, $owner, $others, $kind, $events);
        if (! array_all($events, static fn (array $event): bool => $event['fingerprint'] === ($page->fingerprints[$event['version'] - 1] ?? null))) {
            throw new Refused(Reason::NotWhole);
        }

        return $page;
    }

    /**
     * A page as it was saved, of which only the heads of its presses are read: who, what, when. What somebody said in one is opened
     * when it is asked for, so an answer that was replaced long ago costs nothing. Whoever keeps the heads must be sure that nobody
     * changed them; every press that is opened is checked as in saved().
     *
     * @param  list<array<string, mixed>>  $versions
     * @param  list<Head>  $heads
     * @param  Closure(int): (Event|null)  $open  the press with this number
     * @param  list<string>  $others
     */
    public static function savedInPart(array $versions, array $heads, Closure $open, string $owner, array $others, Kind $kind = Kind::Confirm): self
    {
        if ($versions === [] || $others === [] || ($heads === [] ? 1 : $heads[count($heads) - 1]['version']) !== count($versions)) {
            throw new Refused(Reason::NotWhole);
        }
        $page = new self($versions, $owner, $others, $kind, [], $open);
        $before = '';
        foreach ($heads as $n => $head) {
            $event = ['n' => $head['n'], 'version' => $head['version'], 'fingerprint' => $page->fingerprints[$head['version'] - 1] ?? throw new Refused(Reason::NotWhole), 'who' => $head['who'],
                'what' => $head['what'], 'at' => $head['at'], 'before' => $before, ...(isset($head['press']) ? ['press' => $head['press']] : []), 'hash' => $head['hash']];
            // One that says nothing more is whole already.
            $isShut = $head['says'] ?? false;
            if ($isShut ? $head['n'] !== $n + 1 : ! self::isNext($event, $n + 1, $before)) {
                throw new Refused(Reason::NotWhole);
            }
            $page->events[] = $isShut ? [...$event, 'shut' => true] : $event;
            $before = $head['hash'];
        }

        return $page;
    }

    /**
     * What is kept beside a press, to read a page in part. "says": there is more in the press itself.
     *
     * @param  Event  $event
     * @return Head
     */
    public static function head(array $event): array
    {
        return [...array_diff_key($event, ['fingerprint' => 0, 'before' => 0, 'data' => 0]), ...(isset($event['data']) ? ['says' => true] : [])];
    }

    /** Whether every press can be opened and is the one that was saved. Of a page in part only one is held at a time. */
    public function isWhole(): bool
    {
        if ($this->open === null) {
            return self::areWhole($this->events);
        }
        try {
            foreach ($this->events as $event) {
                $this->opening($event);
            }
        } catch (Refused) {
            return false;
        }

        return true;
    }

    // ---- What is true now ---------------------------------------------------------------------------------------------

    public function version(): int
    {
        return count($this->versions);
    }

    /** @return array<string, mixed> */
    public function body(): array
    {
        return $this->versions[count($this->versions) - 1];
    }

    public function fingerprint(): string
    {
        return $this->fingerprints[count($this->fingerprints) - 1];
    }

    /** @return non-empty-list<array<string, mixed>> */
    public function versions(): array
    {
        return $this->versions;
    }

    /** @return list<Event> with "shut" where what was said is not opened (savedInPart) */
    public function events(): array
    {
        return $this->events;
    }

    public function state(): State
    {
        $end = $this->last(['page taken back', 'closed']);
        if ($end !== null) {
            return $end['what'] === 'closed' ? State::Closed : State::TakenBack;
        }
        if ($this->last(['sent'], version: $this->version()) === null) {
            return State::Draft;
        }
        if (array_all($this->others, $this->hasSaidYes(...))) {
            return $this->kind === Kind::Confirm ? State::Agreed : State::Signed;
        }
        $answers = array_column(array_filter(array_map($this->answerOf(...), $this->others)), 'what');

        return match (true) {
            in_array('no', $answers, true) => State::No,
            in_array('changes', $answers, true) => State::Changes,
            $this->last(['opened'], version: $this->version()) !== null => State::Opened,
            default => State::Sent,
        };
    }

    /**
     * The newest answer of a person to the version that is open now. One that was taken back is none.
     *
     * @return Event|null
     */
    public function answerOf(string $person): ?array
    {
        $event = $this->last(self::ANSWERS, $person, $this->version());

        return $event === null || $event['what'] === 'answer taken back' ? null : $event;
    }

    /**
     * The press number [$n] with what was said in it, also one to an earlier version: what the owner answered, and what it was an
     * answer to. Null when there is none with this number; Refused when it is not the one that was saved. It only reads.
     *
     * @return Event|null
     */
    public function said(int $n): ?array
    {
        $event = $this->events[$n - 1] ?? null;

        return isset($event['shut']) ? $this->opening($event) : $event;
    }

    /**
     * What stands there for the owner: this version and every answer to it. Their own answer sends it back, so nobody accepts
     * a price that was changed while they looked at another one.
     */
    public function standing(): string
    {
        return PageText::fingerprint([$this->fingerprint(), ...array_map(fn (string $person): string => $this->answerOf($person)['hash'] ?? '', $this->others)]);
    }

    /**
     * The page everybody said yes to, for the PDF and the memory. An offered day that was picked stands in it when everybody
     * who answers picked the same one: nobody says yes to a day somebody else chose without them. Else the question stays open.
     *
     * @return array<string, mixed>
     */
    public function agreedBody(): array
    {
        if (! $this->state()->isAgreed()) {
            throw new Refused(Reason::NotAgreed);
        }
        $picks = array_map(fn (string $person): array => $this->answerOf($person)['data']['picks'] ?? [], $this->others);
        $first = array_shift($picks);

        return Body::withPicks($this->body(), array_filter($first, static fn (array $value, string $question): bool => array_all($picks, static fn (array $other): bool => isset($other[$question]) && Body::same($other[$question], $value)), ARRAY_FILTER_USE_BOTH));
    }

    /**
     * What may be remembered of the page. Nothing at all of one that is not agreed, and no question that is still open.
     *
     * A line the other side wrote has no topic of its own. It is left out until our code has found one.
     *
     * @param  array<string, string>  $topics  what our own code found for such lines, by their id
     * @return list<array{topic: string, line: string, who: string|null, value: Value|null, strength: Strength, version: int, at: int}>
     */
    public function forMemory(array $topics = []): array
    {
        $state = $this->state();
        if (! $state->isAgreed()) {
            return [];
        }
        $at = $this->events[count($this->events) - 1]['at'];
        $lines = array_filter(array_map(static fn (array $line): array => [...$line, 'topic' => $line['topic'] ?? $topics[$line['id']] ?? null], $this->agreedBody()['points']),
            static fn (array $line): bool => $line['topic'] !== null && $line['group'] !== 'open' && ($line['tag'] ?? null) !== 'standard sentence');

        return array_values(array_map(fn (array $line): array => ['topic' => $line['topic'], 'line' => $line['id'], 'who' => $line['who'] ?? null, 'value' => $line['value'] ?? null,
            'strength' => $state === State::Signed ? Strength::Signed : Strength::Confirmed, 'version' => $this->version(), 'at' => $at], $lines));
    }

    // ---- The owner ----------------------------------------------------------------------------------------------------

    /**
     * Who must say yes, as the owner chooses it with the press that sends the page. Only before anything was pressed: once
     * somebody has the page, everybody who answers stays the same.
     *
     * @param  list<string>  $others
     */
    public function answeredBy(array $others): void
    {
        if ($this->events !== []) {
            throw new Refused(Reason::SentAlready);
        }
        $this->others = self::draft($this->body(), $this->owner, $others, $this->kind)->others;
    }

    /** Sends this version. It is the owner's own yes to it, so [$seen] is the fingerprint of the page they looked at. */
    public function send(string $seen, int $at): State
    {
        if ($this->state() !== State::Draft) {
            throw new Refused(Reason::SentAlready);
        }
        $this->mustBeSeen($seen);
        if ($this->kind === Kind::Agreement && $this->last(['signed'], $this->owner, $this->version()) === null) {
            throw new Refused(Reason::SignFirst);
        }

        return $this->add($this->owner, 'sent', $at);
    }

    /**
     * Answers the changes that were asked for, every one: "accept", "keep", or ['offer' => value]. It makes a new version. When
     * every change was accepted as it was asked, that is the page they said yes to already.
     *
     * @param  array<string, mixed>  $answers  by the id of the change
     * @param  string  $seen  standing() when the owner looked
     */
    public function reply(array $answers, string $seen, int $at, string $note = ''): State
    {
        $asked = array_filter(array_combine($this->others, array_map($this->answerOf(...), $this->others)), static fn (?array $answer): bool => ($answer['what'] ?? null) === 'changes');
        if ($this->state() !== State::Changes || $asked === []) {
            throw new Refused(Reason::NoChanges);
        }
        $this->mustStand($seen);
        $changes = array_column(array_merge(...array_values(array_map(static fn (array $answer): array => $answer['data']['changes'], $asked))), null, 'id');
        if (array_diff_key($answers, $changes) !== [] || array_diff_key($changes, $answers) !== []) {
            throw new Refused(Reason::AnswerEvery);
        }
        $answers = array_map(self::answerTo(...), $answers);
        $take = array_filter(array_map(fn (array $change): ?array => $this->taken($change, $answers), $changes));
        $body = Body::withChanges(Body::withPicks($this->body(), self::together(array_map(static fn (array $answer): array => $answer['data']['picks'] ?? [], $asked))), self::once($asked, $take));
        $note = $this->words($note);

        return $this->nextVersion($body, $at, 'replied', ['answers' => $answers, 'to' => array_map(static fn (array $answer): int => $answer['n'], $asked), ...($note === '' ? [] : ['note' => $note])]);
    }

    /**
     * The owner changes the page themselves: after a no, or because they saw a mistake. All answers so far end here.
     *
     * @param  array<string, mixed>  $body
     * @param  string  $seen  standing() when the owner looked
     */
    public function sendNewVersion(array $body, string $seen, int $at): State
    {
        $this->mustBeOut();
        $this->mustStand($seen);
        $body = Body::checked($body, was: $this->body());
        if (array_diff([$this->owner, ...$this->others], Body::people($body)) !== []) {
            throw new Refused(Reason::WhoAnswers);
        }
        if (PageText::fingerprint($body) === $this->fingerprint()) {
            throw new Refused(Reason::NothingChanged);
        }

        return $this->nextVersion($body, $at, 'changed by owner');
    }

    /** Whether it went out once, in this version or in one before. */
    public function wasSent(): bool
    {
        return $this->last(['sent']) !== null;
    }

    public function takeBack(int $at): State
    {
        // An agreement that its owner signed and did not send: a wrong one must not have to go out before it can be taken back.
        $isOnlySigned = $this->state() === State::Draft && $this->last(['signed'], $this->owner) !== null;
        $isOnlySigned || $this->mustBeOut();

        return $this->add($this->owner, 'page taken back', $at);
    }

    public function close(int $at): State
    {
        $this->mustBeOut();

        return $this->add($this->owner, 'closed', $at);
    }

    // ---- The other side -----------------------------------------------------------------------------------------------

    /** The page was really on somebody's screen. It comes from the page itself: whatever only loads the link is nobody. */
    public function opened(string $person, int $at): State
    {
        $state = $this->state();
        if (! in_array($person, $this->others, true) || ! in_array($state, [State::Sent, State::Opened], true) || $this->last(['opened'], $person, $this->version()) !== null) {
            return $state;
        }

        return $this->add($person, 'opened', $at);
    }

    /** @param  array<mixed>  $picks  one of the offered answers, by the id of an open question */
    public function yes(string $person, string $seen, string $name, string $press, int $at, array $picks = []): State
    {
        if ($this->kind !== Kind::Confirm) {
            throw new Refused(Reason::NeedsSignature);
        }
        $picks = Body::picks($picks);

        return $this->answer($person, 'yes', $seen, $press, $at, ['name' => $this->name($name), ...($picks === [] ? [] : ['picks' => $picks])], function () use ($picks): array {
            Body::withPicks($this->body(), $picks);

            return [];
        });
    }

    /** @param  bool  $codeOk  the code that was sent to them came back right */
    public function sign(string $person, string $seen, string $name, string $press, int $at, bool $codeOk = false): State
    {
        if ($this->kind !== Kind::Agreement) {
            throw new Refused(Reason::NeedsNoSignature);
        }
        $data = ['name' => $this->name($name)];
        if (! $codeOk && $this->pressed($person, $press) === null) {
            throw new Refused(Reason::NoCode);
        }

        return $this->answer($person, 'signed', $seen, $press, $at, $data);
    }

    /**
     * Somebody asks for changes. They say yes to everything else, and yes to the page with their changes.
     *
     * @param  array<mixed>  $changes
     * @param  array<mixed>  $picks
     */
    public function ask(string $person, string $seen, array $changes, string $name, string $press, int $at, array $picks = []): State
    {
        $changes = Body::changes($changes);
        $picks = Body::picks($picks);
        $ids = array_column($changes, 'id');
        if ($changes === []) {
            throw new Refused(Reason::NothingChanged);
        }
        if (count(array_unique($ids)) !== count($ids) || array_any($changes, static fn (array $change): bool => in_array($change['id'], $change['only_if'] ?? [], true) || array_diff($change['only_if'] ?? [], $ids) !== [])) {
            throw new Refused(Reason::BadCondition);
        }

        return $this->answer($person, 'changes', $seen, $press, $at, ['name' => $this->name($name), 'changes' => $changes, ...($picks === [] ? [] : ['picks' => $picks])], function () use ($person, $changes, $picks, $ids): array {
            // One answer of the owner must never count for two people's changes.
            foreach (array_diff($this->others, [$person]) as $other) {
                if (array_intersect(array_column($this->answerOf($other)['data']['changes'] ?? [], 'id'), $ids) !== []) {
                    throw new Refused(Reason::BadCondition);
                }
            }
            $wanted = PageText::fingerprint(Body::withChanges(Body::withPicks($this->body(), $picks), $changes));

            return $wanted === $this->fingerprint() ? throw new Refused(Reason::NothingChanged) : ['yes_to' => $wanted];
        });
    }

    public function no(string $person, string $seen, string $reason, string $press, int $at, string $words = ''): State
    {
        if (! in_array($reason, self::REASONS, true)) {
            throw new Refused(Reason::UnknownReason);
        }
        $words = $this->words($words);

        return $this->answer($person, 'no', $seen, $press, $at, ['reason' => $reason, ...($words === '' ? [] : ['words' => $words])]);
    }

    /** Somebody takes their changes or their no back. A yes stays: only a new page can change it. */
    public function takeAnswerBack(string $person, int $at): State
    {
        $state = $this->state();
        if ($state->isAgreed()) {
            throw new Refused(Reason::AlreadyAgreed);
        }
        $this->mustNotHaveEnded($state);
        if (! in_array($person, $this->others, true) || ! in_array($this->answerOf($person)['what'] ?? null, ['changes', 'no'], true)) {
            throw new Refused(Reason::NothingToTakeBack);
        }

        return $this->add($person, 'answer taken back', $at);
    }

    // ---- The chain ----------------------------------------------------------------------------------------------------

    /**
     * Whether no event was changed, taken out or put in later: each one holds the hash of the one before. It cannot see that
     * the last ones are missing, so whoever saves the events keeps their number too.
     *
     * @param  array<mixed>  $events
     */
    public static function areWhole(array $events): bool
    {
        $before = '';
        $n = 0;
        foreach ($events as $event) {
            if (! is_array($event) || ! self::isNext($event, ++$n, $before)) {
                return false;
            }
            $before = $event['hash'];
        }

        return true;
    }

    /**
     * Whether [$event] is press [$n], the one after the press with the hash [$before], and nobody changed it.
     *
     * @param  array<mixed>  $event
     */
    private static function isNext(array $event, int $n, string $before): bool
    {
        if (($event['n'] ?? null) !== $n || ($event['before'] ?? null) !== $before || ! is_string($event['hash'] ?? null)) {
            return false;
        }
        try {
            return hash_equals(PageText::fingerprint(array_diff_key($event, ['hash' => 0])), $event['hash']);
        } catch (Refused) {
            return false;
        }
    }

    // ---- Inside -------------------------------------------------------------------------------------------------------

    private function hasSaidYes(string $person): bool
    {
        $answer = $this->last(self::ANSWERS, $person, $this->version());
        if ($answer !== null || $this->kind === Kind::Agreement || $this->version() === 1) {
            return ($answer['what'] ?? null) === ($this->kind === Kind::Confirm ? 'yes' : 'signed');
        }
        // "If the owner accepts all of them, it is agreed": they said yes to exactly the page that stands here now. Who said
        // anything to this version since, also a "no" they took back, says yes to it again or not at all.
        $asked = $this->last(['changes'], $person, $this->version() - 1);
        $reply = $this->last(['replied'], version: $this->version());

        return $asked !== null && $reply !== null && ($reply['data']['to'][$person] ?? null) === $asked['n'] && $asked['data']['yes_to'] === $this->fingerprint()
            && self::CHANGES_DAYS * self::DAY >= $reply['at'] - $asked['at'];
    }

    /**
     * One answer to the version that was seen. A phone that sends the same press twice gets the same answer twice and writes one
     * event; other words under the same press are refused, never dropped in silence.
     *
     * @param  array<string, mixed>  $data
     * @param  (Closure(): array<string, mixed>)|null  $check  the last look at it, and what else is kept
     */
    private function answer(string $person, string $what, string $seen, string $press, int $at, array $data, ?Closure $check = null): State
    {
        $before = $this->pressed($person, $press);
        if ($before !== null) {
            return $before['what'] === $what && Body::same([$before['fingerprint'], array_diff_key($before['data'] ?? [], ['yes_to' => 0])], [$seen, $data]) ? $this->after($before['n']) : throw new Refused(Reason::PressWasUsed);
        }
        $state = $this->state();
        $signsFirst = $what === 'signed' && $person === $this->owner;
        if ($signsFirst ? $state !== State::Draft : ! in_array($person, $this->others, true)) {
            throw new Refused($signsFirst ? Reason::SentAlready : Reason::NotOnThisPage);
        }
        $this->mustNotHaveEnded($state);
        if ($state === State::Draft && ! $signsFirst) {
            throw new Refused(Reason::NotSent);
        }
        $this->mustBeSeen($seen);
        if ($state->isAgreed()) {
            throw new Refused(Reason::AlreadyAgreed);
        }
        $sent = $this->last(['sent'], version: $this->version());
        if ($sent !== null && in_array($what, ['yes', 'signed'], true) && $at - $sent['at'] > self::ANSWER_DAYS * self::DAY) {
            throw new Refused(Reason::TooOld);
        }
        if (($data['name'] ?? null) === '') {
            throw new Refused(Reason::NoName);
        }
        if (preg_match('/^[\x21-\x7e]{1,64}$/D', $press) !== 1) {
            throw new Refused(Reason::BadPress);
        }

        return $this->add($person, $what, $at, [...$data, ...($check === null ? [] : $check())], $press);
    }

    /**
     * The change the owner's answer leads to; null: the line stays as it is.
     *
     * @param  Change  $change
     * @param  array<string, mixed>  $answers  from answerTo()
     * @return Change|null
     */
    private function taken(array $change, array $answers): ?array
    {
        $how = $answers[$change['id']];
        if ($how === 'keep') {
            return null;
        }
        if ($how === 'accept') {
            // The lower price was only for the later day.
            return array_all($change['only_if'] ?? [], static fn (string $other): bool => ($answers[$other] ?? null) === 'accept') ? $change : throw new Refused(Reason::NeedsCondition);
        }
        if (is_array($change['line'])) {
            return [...$change, 'line' => [...$change['line'], 'value' => $how['offer']]];
        }

        // Another day instead of taking the line out: then it stays, with that day and with the words it had.
        return [...array_diff_key($change, ['text' => 0]), 'kind' => 'change', 'value' => $how['offer']];
    }

    /** @return string|array{offer: Value} what the owner answered to one change, with only what an answer can have */
    private static function answerTo(mixed $how): string|array
    {
        if ($how === 'accept' || $how === 'keep') {
            return $how;
        }
        if (! is_array($how) || ! isset($how['offer']) || count($how) !== 1) {
            throw new Refused(Reason::UnknownAnswer);
        }

        return ['offer' => Body::value($how['offer'])];
    }

    /**
     * The changes the owner takes, each one once. Two people who want the same day for one line are both right. When they want
     * two different ones the owner takes one of them, and never believes they took both.
     *
     * @param  array<string, Event>  $asked  by person
     * @param  array<string, Change>  $take  by the id of the change
     * @return list<Change>
     */
    private static function once(array $asked, array $take): array
    {
        $wanted = [];
        foreach ($asked as $answer) {
            $lines = [];
            foreach (array_intersect_key($take, array_column($answer['data']['changes'], null, 'id')) as $id => $change) {
                if (is_string($change['line'])) {
                    $lines[$change['line']][$id] = array_diff_key($change, ['id' => 0, 'why' => 0, 'only_if' => 0]);
                }
            }
            foreach ($lines as $line => $changes) {
                if (! isset($wanted[$line])) {
                    $wanted[$line] = $changes;
                } elseif (Body::same(array_values($wanted[$line]), array_values($changes))) {
                    $take = array_diff_key($take, $changes);
                } else {
                    throw new Refused(Reason::TwoForOneLine);
                }
            }
        }

        return array_values($take);
    }

    /**
     * The picks of several people that do not speak against each other.
     *
     * @param  array<string, array<string, Value>>  $all
     * @return array<string, Value>
     */
    private static function together(array $all): array
    {
        $picks = [];
        $against = [];
        foreach ($all as $one) {
            foreach ($one as $question => $value) {
                $against += isset($picks[$question]) && ! Body::same($picks[$question], $value) ? [$question => true] : [];
                $picks[$question] = $value;
            }
        }

        return array_diff_key($picks, $against);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $data
     */
    private function nextVersion(array $body, int $at, string $what, array $data = []): State
    {
        $this->mustBeTime($at);
        $this->versions[] = $body;
        $this->fingerprints[] = PageText::fingerprint($body);
        $this->add($this->owner, $what, $at, $data);

        // An agreement needs the owner's new signature first.
        return $this->kind === Kind::Confirm ? $this->add($this->owner, 'sent', $at) : $this->state();
    }

    /** @param  array<string, mixed>  $data */
    private function add(string $who, string $what, int $at, array $data = [], string $press = ''): State
    {
        $this->mustBeTime($at);
        $last = $this->events === [] ? null : $this->events[count($this->events) - 1];
        $event = ['n' => count($this->events) + 1, 'version' => $this->version(), 'fingerprint' => $this->fingerprint(), 'who' => $who, 'what' => $what, 'at' => $at, 'before' => $last['hash'] ?? '',
            ...($press === '' ? [] : ['press' => $press]), ...($data === [] ? [] : ['data' => $data])];
        $this->events[] = [...$event, 'hash' => PageText::fingerprint($event)];

        return $this->state();
    }

    /**
     * @param  list<string>  $what
     * @return Event|null
     */
    private function last(array $what, ?string $who = null, ?int $version = null): ?array
    {
        for ($at = count($this->events) - 1; $at >= 0; $at--) {
            $event = $this->events[$at];
            if (in_array($event['what'], $what, true) && ($who === null || $event['who'] === $who) && ($version === null || $event['version'] === $version)) {
                return $this->inFull($event);
            }
        }

        return null;
    }

    /** @return Event|null */
    private function pressed(string $person, string $press): ?array
    {
        $event = array_find($this->events, static fn (array $event): bool => $event['who'] === $person && ($event['press'] ?? null) === $press);

        return $event === null ? null : $this->inFull($event);
    }

    /**
     * [$event] with what was said in it, which is kept from now on.
     *
     * @param  Event  $event
     * @return Event
     */
    private function inFull(array $event): array
    {
        return isset($event['shut']) ? $this->events[$event['n'] - 1] = $this->opening($event) : $event;
    }

    /**
     * The press as it was saved, checked against what stands here.
     *
     * @param  Event  $event
     * @return Event
     */
    private function opening(array $event): array
    {
        $whole = $this->open === null ? null : ($this->open)($event['n']);

        return $whole !== null && $whole['hash'] === $event['hash'] && $whole['fingerprint'] === $event['fingerprint'] && self::isNext($whole, $event['n'], $event['before'])
            ? $whole : throw new Refused(Reason::NotWhole);
    }

    /** Where the page stood right after event [$n]. */
    private function after(int $n): State
    {
        $events = array_slice($this->events, 0, $n);
        $versions = array_slice($this->versions, 0, $events[$n - 1]['version']);

        return (new self($versions, $this->owner, $this->others, $this->kind, $events, $this->open))->state();
    }

    /** A name is something somebody can read: with a letter in it. Empty when it is none. */
    private function name(string $name): string
    {
        $name = PageText::typed($name);
        if (mb_strlen($name) > self::NAME_LETTERS) {
            throw new Refused(Reason::TooMuch);
        }

        // The Arabic stretch is a letter to the computer, and a line to everybody else.
        return preg_match('/(?!\x{0640})['.Text::LETTER.']/u', $name) === 1 ? $name : '';
    }

    private function words(string $words): string
    {
        $words = PageText::typed($words);

        return mb_strlen($words) <= self::WORDS_LETTERS ? $words : throw new Refused(Reason::TooMuch);
    }

    private function mustBeSeen(string $seen): void
    {
        hash_equals($this->fingerprint(), $seen) || throw new Refused(Reason::OldVersion);
    }

    private function mustStand(string $seen): void
    {
        hash_equals($this->standing(), $seen) || throw new Refused(Reason::OldVersion);
    }

    /** Sent once, and nobody has the last word yet. Also while the next version of an agreement waits for the owner's signature. */
    private function mustBeOut(): void
    {
        $state = $this->state();
        $state->isOut() || ($state === State::Draft && $this->last(['sent']) !== null) || throw new Refused(Reason::NotPossibleNow);
    }

    private function mustNotHaveEnded(State $state): void
    {
        if ($state === State::TakenBack || $state === State::Closed) {
            throw new Refused($state === State::Closed ? Reason::Closed : Reason::TakenBack);
        }
    }

    private function mustBeTime(int $at): void
    {
        if ($this->events !== [] && $at < $this->events[count($this->events) - 1]['at']) {
            throw new Refused(Reason::BadTime);
        }
    }
}
