<?php

declare(strict_types=1);

namespace App\Services\Madad\Answering;

use App\Enums\TranscriptKind;
use App\Jobs\MakeAgreedPaperJob;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientAgreementFile;
use App\Models\ClientAgreementLink;
use App\Models\User;
use App\Services\ActivityFeed;
use App\Services\Madad\Agreed\Body;
use App\Services\Madad\Agreed\NotClear;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageChanges;
use App\Services\Madad\Agreed\PageDay;
use App\Services\Madad\Agreed\PageFields;
use App\Services\Madad\Agreed\PageLook;
use App\Services\Madad\Agreed\PageMarks;
use App\Services\Madad\Agreed\PageMoney;
use App\Services\Madad\Agreed\PageText;
use App\Services\Madad\Agreed\Reason;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Voice\PageVoices;
use App\Services\SettingsRepository;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * A page after a call for the person who sent it, once somebody answered (docs/MADAD_API.md, AG-09): each change alone with what it
 * does to the page, what the call says about it and what their own rules say, and the presses that answer it.
 *
 * Every press goes through Page behind the door of the project, with the fingerprint of what they looked at. Whether it is agreed
 * is only ever asked of Page itself, never read out of a form. What the call says and the private rules are for the owner alone:
 * nothing of them goes into a press.
 *
 * @phpstan-import-type Value from Body
 * @phpstan-import-type Change from Body
 * @phpstan-import-type Typed from PageFields
 * @phpstan-import-type Says from OwnRules
 *
 * @phpstan-type Said array{part: string, quote: string, start_ms: int, sure: bool, lang: string|null, says: string}
 * @phpstan-type Asked array{id: string, person: string, isSpoken: bool, kind: string, which: string, about: string, old: string, new: string, why: string, needs: list<string>, does: list<string>, fields: list<string>, now: array<string, string>, unit: string, typed: array<string, mixed>, also: array<string, string>, isWords: bool}
 */
final class AnswerPage
{
    /** Of the words that go with an answer (Page). */
    public const LETTERS = 500;

    private ?CallWords $call = null;

    private ?OwnRules $rules = null;

    private function __construct(private readonly ProjectFacts $door, public readonly string $pageId, public readonly Page $page, private readonly User $owner, private readonly int $workspaceId, private readonly ?string $recordingId) {}

    /**
     * The page [$pageId] of [$owner] in this workspace; null when they have none with this id and when nothing ever happened to it. An
     * agreement to sign is answered here too. Its next version waits for the signature of its owner (Signing\OwnerSigns).
     */
    public static function of(string $pageId, int $workspaceId, User $owner): ?self
    {
        $door = ProjectFacts::ofAgreement($pageId, $workspaceId, (int) $owner->id);
        $page = $door?->page($pageId);

        return $page === null || $page->events() === [] ? null : new self($door, $pageId, $page, $owner, $workspaceId, $door->callOfPage($pageId));
    }

    public function projectId(): string
    {
        return $this->door->projectId;
    }

    /** The name [$person] has on the page, in [$lang]. */
    public function name(string $person, string $lang): string
    {
        $names = array_column($this->page->body()['people'] ?? [], 'name', 'id')[$person] ?? [];

        return $names[$lang] ?? $names['en'] ?? array_values($names)[0] ?? '';
    }

    /** @return list<string> the languages the page can be read in */
    public function languages(): array
    {
        $first = (array) ($this->page->body()['people'][0]['name'] ?? []);

        return array_values(array_filter(AnswerWords::LANGUAGES, static fn (string $lang): bool => isset($first[$lang]))) ?: ['en'];
    }

    /** The language [$person] reads the page in: the one of their link, else the page's first. */
    public function languageOf(string $person): string
    {
        $chosen = $this->link($person)?->language;
        $all = $this->languages();

        return in_array($chosen, $all, true) ? $chosen : $all[0];
    }

    /** @return list<string> who gave this answer to the version that is open now */
    public function whoSaid(string ...$what): array
    {
        return array_values(array_filter($this->page->others, fn (string $person): bool => in_array($this->page->answerOf($person)['what'] ?? null, $what, true)));
    }

    // ---- What was asked for -------------------------------------------------------------------------------------------

    /**
     * Every change that waits for an answer, of everybody, in the order they were asked.
     *
     * @return list<Asked>
     */
    public function asked(string $lang): array
    {
        $all = [];
        foreach ($this->whoSaid('changes') as $person) {
            $sent = PageChanges::sent($this->page, $person);
            $link = $this->link($person);
            $spoken = $link === null ? [] : app(PageVoices::class)->saidByVoice($link, $this->page);
            foreach ((new PageMarks($sent, $this->page->owner, $lang))->all() as $mark) {
                $change = $mark['kind'] === 'pick' ? null : $sent->find($mark['id']);
                if ($change === null) {
                    continue;
                }
                $line = $this->lineOf($change);
                $fields = $this->fieldsOf($change, $line, $lang);
                $all[] = [...$mark, 'person' => $person, 'isSpoken' => in_array($mark['id'], $spoken, true), 'does' => $this->does($change, $line, $lang), 'fields' => $fields, 'now' => $line === null ? [] : PageFields::of($line, $lang),
                    'unit' => (string) ($change['value']['unit'] ?? $change['line']['value']['unit'] ?? $line['value']['unit'] ?? ''),
                    'typed' => PageFields::typed($sent, $mark['which'], $lang), 'also' => self::alsoSays($change, $lang), 'isWords' => isset($change['text']) || (is_array($change['line']) && ! isset($change['line']['value']))];
            }
        }

        return $all;
    }

    /**
     * What they picked of the offered answers: it needs nobody's yes any more.
     *
     * @return list<array{person: string, about: string, new: string}>
     */
    public function picked(string $lang): array
    {
        $all = [];
        foreach ($this->whoSaid('changes', 'yes') as $person) {
            $list = $this->page->answerOf($person)['what'] === 'changes' ? PageChanges::sent($this->page, $person) : PageChanges::none($this->page, $this->page->answerOf($person)['data']['picks'] ?? []);
            foreach ((new PageMarks($list, $this->page->owner, $lang))->all() as $mark) {
                if ($mark['kind'] === 'pick') {
                    $all[] = ['person' => $person, 'about' => $mark['about'], 'new' => $mark['new']];
                }
            }
        }

        return $all;
    }

    /**
     * The changes that hang together, by "only if": each list is one frame on the screen.
     *
     * @param  list<Asked>  $asked
     * @return list<list<Asked>>
     */
    public function together(array $asked): array
    {
        $frame = array_combine(array_column($asked, 'id'), array_keys($asked));
        foreach ($asked as $one) {
            foreach ($this->change($one['person'], $one['id'])['only_if'] ?? [] as $other) {
                [$from, $to] = [$frame[$one['id']], $frame[$other] ?? $frame[$one['id']]];
                $frame = array_map(static fn (int $n): int => $n === max($from, $to) ? min($from, $to) : $n, $frame);
            }
        }
        $frames = [];
        foreach ($asked as $one) {
            $frames[$frame[$one['id']]][] = $one;
        }

        return array_values($frames);
    }

    /**
     * What the call says about a change: each place with `says`, the part of the line that was looked for and nothing beside it.
     * Null: there is no value in it that code could look for.
     *
     * @return array{new: Said|null, old: Said|null, until: int|null, hasCall: bool}|null
     */
    public function saidOf(string $person, string $id, string $lang): ?array
    {
        $change = $this->change($person, $id);
        $new = $change['value'] ?? $change['line']['value'] ?? null;
        $old = $this->lineOf($change)['value'] ?? null;
        if ($new !== null && $old !== null) {
            // A part that stays as it is says nothing about the change.
            $isOther = static fn (string $part): bool => ($new[$part] ?? null) !== ($old[$part] ?? null);
            $moves = array_filter($new, static fn (string $part): bool => in_array($part, ['money', 'unit'], true) ? $isOther('money') || $isOther('unit') : $isOther($part), ARRAY_FILTER_USE_KEY);
            $new = $moves === [] ? $new : $moves;
        }
        if ($new === null && $old === null) {
            return null;
        }
        $call = $this->call();
        // Of the old line only the part that would change: beside a new day its old price says nothing. An amount and a percent stand
        // for each other, so "2,000 SAR" instead of "50%" asks for the old percent.
        $parts = [...($new ?? []), 'unit' => '', ...(isset($new['money']) || isset($new['percent']) ? ['money' => 0, 'percent' => 0] : [])];

        return ['new' => $new === null ? null : $this->placeOf($new, $lang), 'old' => $old === null ? null : $this->placeOf($new === null ? $old : array_intersect_key($old, $parts), $lang),
            'until' => $call?->until, 'hasCall' => $call !== null];
    }

    /**
     * @param  Value  $value
     * @return Said|null
     */
    private function placeOf(array $value, string $lang): ?array
    {
        $place = $this->call()?->find($value);
        if ($place === null) {
            return null;
        }

        return [...$place, 'says' => $this->written($value, $place['part'], $lang)];
    }

    /** @param  Value  $value */
    private function written(array $value, string $part, string $lang): string
    {
        return match ($part) {
            'money' => PageMoney::write((int) $value['money'], (string) $value['unit'], $lang),
            'percent' => $value['percent'].'%',
            'date' => PageDay::write((string) $value['date'], $lang),
            default => (new PageLook($this->page, $this->page->owner, $lang))->time((string) ($value['date'] ?? ''), (string) $value['time']),
        };
    }

    /** @return list<Says> what the owner's private rules say about a change, when they would accept it */
    public function rulesOf(string $person, string $id): array
    {
        $change = $this->change($person, $id);
        try {
            $says = $this->rulesOn(PageChanges::of($this->page, [array_diff_key($change, ['only_if' => 0])], [])->body);
        } catch (Refused) {
            // It is possible only with the others: then its own value is all there is.
            $new = $change['value'] ?? $change['line']['value'] ?? null;
            $says = [$new === null ? [] : $this->rules()->about($this->lineOf($change)['value'] ?? null, $new)];
        }

        return array_values(array_unique(array_merge(...array_values($says)), SORT_REGULAR));
    }

    /**
     * The sentences of a fair answer, for each change and each answer to it, in the language of who asked.
     *
     * @return array<string, array{accept: string, keep: string, offer: string}>
     */
    public function sentences(string $lang): array
    {
        $sentences = [];
        foreach ($this->asked($lang) as $one) {
            $sentences[$one['id']] = FairAnswer::sentences([...$one, 'name' => $this->nameOf($one, $lang)], $lang);
        }

        return $sentences;
    }

    /**
     * What a line is called in a sentence about a new value: "First payment", "James Carter · Sends the first payment". Never with
     * its value: "First payment, 50%: I can offer 45%" would say two of them.
     *
     * @param  Asked  $one
     */
    private function nameOf(array $one, string $lang): string
    {
        $change = $this->change($one['person'], $one['id']);
        $line = $this->lineOf($change) ?? (is_array($change['line']) ? $change['line'] : []);
        $words = $line['label'] ?? $line['text'] ?? [];

        return implode(' · ', array_filter([$this->name($line['who'] ?? '', $lang), $words[$lang] ?? $words['en'] ?? array_first($words) ?? '']));
    }

    /** @return Collection<int, ClientAgreementFile> the files [$person] sent with their changes */
    public function filesOf(string $person): Collection
    {
        $answer = $this->page->answerOf($person);

        return ($answer['press'] ?? '') === '' ? collect() : $this->files()->where('press', $answer['press'])->orderBy('id')->get();
    }

    /** One file that was sent with an answer to this page, now or earlier. */
    public function file(string $id): ?ClientAgreementFile
    {
        return $this->files()->whereNotNull('press')->whereKey($id)->first();
    }

    // ---- The owner's presses ------------------------------------------------------------------------------------------

    /**
     * Answers every change that was asked for, and sends the next version. Nothing is saved when something is missing or not clear.
     *
     * @param  array<string, string>  $chosen  'accept', 'keep' or 'offer', by the id of the change
     * @param  array<string, Typed>  $typed  what was typed for an offer, by the id of the change
     * @param  string  $seen  standing() of the page they looked at
     * @param  string  $known  the rules of their own they said "I know" to: the keys of CannotAnswer::$rules, with commas
     *
     * @throws CannotAnswer
     */
    public function reply(array $chosen, array $typed, string $seen, string $note, string $known, string $lang): Page
    {
        $this->mustStand($seen);
        $answers = [];
        $moves = [];
        foreach ($this->whoSaid('changes') as $person) {
            foreach (PageChanges::sent($this->page, $person)->changes as $change) {
                $id = $change['id'];
                $how = $chosen[$id] ?? '';
                $answers[$id] = match ($how) {
                    'accept', 'keep' => $how,
                    'offer' => ['offer' => $this->offer($person, $change, $typed[$id] ?? [], $lang)],
                    default => throw new CannotAnswer('answer_every', $id),
                };
                if ($how !== 'keep') {
                    $moves[is_string($change['line']) ? $change['line'] : $change['line']['id']] = $id;
                }
            }
        }
        $note = $this->following($note, $answers, $typed);
        // First on a copy: what the page would be, and whether it is possible at all.
        $try = clone $this->page;
        $this->trying(static fn (): State => $try->reply($answers, $seen, now()->getTimestamp(), $note), $answers);
        if ($this->rules()->isToldIn($this->withoutOurs($note, $lang), $try->body())) {
            throw new CannotAnswer('tells_rule', 'note');
        }
        // Every line of the page as it would be, also those that are only counted again: half of a lower price is lower too.
        $this->mustKnow($try->body(), $known, $moves);

        return $this->press(static fn (Page $page, int $at): State => $page->reply($answers, $seen, $at, $note), $answers);
    }

    /**
     * The fair answer of the app to exactly these choices, in the language [$in], for an app that has no script to write it: the owner
     * reads it and can change it before anything goes. Empty when more than one person asked. Nothing is saved, and what is not clear is
     * refused as reply() refuses it.
     *
     * @param  array<string, string>  $chosen
     * @param  array<string, Typed>  $typed
     *
     * @throws CannotAnswer
     */
    public function fairNote(array $chosen, array $typed, string $seen, string $lang, string $in): string
    {
        $this->mustStand($seen);
        $askers = $this->whoSaid('changes');
        if (count($askers) !== 1) {
            return '';
        }
        $answers = [];
        foreach (PageChanges::sent($this->page, $askers[0])->changes as $change) {
            $how = $chosen[$change['id']] ?? '';
            $answers[$change['id']] = match ($how) {
                'accept', 'keep' => $how,
                'offer' => ['offer' => $this->offer($askers[0], $change, $typed[$change['id']] ?? [], $lang)],
                default => throw new CannotAnswer('answer_every', $change['id']),
            };
        }
        $says = $this->chosenSentences($answers, $typed, $in);
        $note = '';
        foreach (['keep', 'offer', 'accept'] as $how) {
            foreach ($says as $one) {
                $next = trim($note.' '.$one['says']);
                $note = $one['how'] === $how && mb_strlen($next) <= self::LETTERS ? $next : $note;
            }
        }

        return $note;
    }

    /**
     * Sends the page as the owner changed it themselves: every answer to the one before ends with it.
     *
     * @param  string  $known  the rules of their own they said "I know" to
     *
     * @throws CannotAnswer
     */
    public function sendNew(PageChanges $list, string $seen, string $known): Page
    {
        $this->mustStand($seen);
        $this->mustKnow($list->body, $known);

        return $this->press(static fn (Page $page, int $at): State => $page->sendNewVersion($list->body, $seen, $at));
    }

    /**
     * Nothing is agreed, and nobody can answer any more. [$isBack]: before anybody asked for something.
     *
     * @throws CannotAnswer
     */
    public function end(string $seen, bool $isBack): Page
    {
        $this->mustStand($seen);

        return $this->press(static function (Page $page, int $at) use ($seen, $isBack): State {
            // An answer that came in this second is read first.
            hash_equals($page->standing(), $seen) || throw new Refused(Reason::OldVersion);

            return $isBack ? $page->takeBack($at) : $page->close($at);
        });
    }

    // ---- What happened ------------------------------------------------------------------------------------------------

    /**
     * Every press on the page in its order, for the owner.
     *
     * @return list<array{what: string, with: array<string, string>, at: int, good: bool}>
     */
    public function happened(string $lang): array
    {
        $all = [];
        foreach ($this->page->events() as $event) {
            // An answer of the owner is "sent" once more, right behind it.
            $what = ['sent' => 'did_sent', 'opened' => 'did_opened', 'yes' => 'did_yes', 'signed' => $event['who'] === $this->page->owner ? 'did_you_signed' : 'did_signed', 'changes' => 'did_changes', 'no' => 'did_no', 'answer taken back' => 'did_back', 'page taken back' => 'did_take_back', 'closed' => 'did_close'][$event['what']] ?? null;
            if ($what !== null) {
                $all[] = ['what' => $what, 'with' => ['person' => $this->name($event['who'], $lang), 'version' => (string) $event['version']], 'at' => $event['at'], 'good' => in_array($what, ['did_yes', 'did_signed', 'did_you_signed'], true)];
            }
        }

        return $all;
    }

    /** When [$person] gave the answer that stands now. */
    public function answeredAt(string $person): ?int
    {
        return $this->page->answerOf($person)['at'] ?? null;
    }

    /** When the last press was: of an agreed page the yes that was missing. */
    public function lastAt(): int
    {
        return array_last($this->page->events())['at'];
    }

    /** Nobody can say yes to it any more: it is too long ago that it was sent. */
    public function isLate(): bool
    {
        $sent = array_filter($this->page->events(), fn (array $event): bool => $event['what'] === 'sent' && $event['version'] === $this->page->version());

        return $this->page->state()->isOut() && now()->getTimestamp() - (int) (array_last($sent)['at'] ?? 0) > Page::ANSWER_DAYS * 86_400;
    }

    /** Whether it would be agreed at once if they accepted everything as it was asked: Page says it, on a copy. */
    public function canAgreeAtOnce(): bool
    {
        $answers = array_fill_keys(array_merge(...array_map(fn (string $person): array => array_column(PageChanges::sent($this->page, $person)->changes, 'id'), $this->whoSaid('changes'))), 'accept');
        try {
            return $answers !== [] && (clone $this->page)->reply($answers, $this->page->standing(), now()->getTimestamp())->isAgreed();
        } catch (Refused) {
            return false;
        }
    }

    /**
     * The lines of the page that are not as they were in version 1, by id: "new" or "changed".
     *
     * @return array<string, string>
     */
    public function sinceFirst(): array
    {
        $first = array_column($this->page->versions()[0]['points'], null, 'id');
        $marks = [];
        foreach (($this->page->state()->isAgreed() ? $this->page->agreedBody() : $this->page->body())['points'] as $line) {
            $was = $first[$line['id']] ?? null;
            if ($was === null || ! Body::same($was, $line)) {
                $marks[$line['id']] = $was === null ? 'new' : 'changed';
            }
        }

        return $this->page->version() === 1 && ! $this->page->state()->isAgreed() ? [] : $marks;
    }

    // ---- Inside -------------------------------------------------------------------------------------------------------

    /** @return Change */
    private function change(string $person, string $id): array
    {
        return PageChanges::sent($this->page, $person)->find($id) ?? throw new Refused(Reason::UnknownChange);
    }

    /**
     * @param  Change  $change
     * @return array<string, mixed>|null the line of the page that it is about
     */
    private function lineOf(array $change): ?array
    {
        return is_string($change['line']) ? array_find($this->page->body()['points'], static fn (array $line): bool => $line['id'] === $change['line']) : null;
    }

    /**
     * The parts for which something else can be offered; none where only words stand: they are accepted or not.
     *
     * @param  Change  $change
     * @param  array<string, mixed>|null  $line
     * @return list<string>
     */
    private function fieldsOf(array $change, ?array $line, string $lang): array
    {
        $fields = $line !== null ? array_keys(PageFields::of($line, $lang)) : array_values(array_intersect(['money', 'percent', 'date', 'time'], array_keys($change['line']['value'] ?? [])));

        return in_array('text', $fields, true) ? [] : $fields;
    }

    /**
     * What this change alone does: how much less or later it is, and which lines are counted again.
     *
     * @param  Change  $change
     * @param  array<string, mixed>|null  $line
     * @return list<string>
     */
    private function does(array $change, ?array $line, string $lang): array
    {
        $does = [];
        [$old, $new] = [$line['value'] ?? [], $change['value'] ?? []];
        if (isset($old['money'], $new['money']) && $old['unit'] === ($new['unit'] ?? $old['unit']) && $old['money'] !== $new['money']) {
            $does[] = AnswerWords::say($lang, $new['money'] < $old['money'] ? 'less' : 'more', ['money' => "\u{2068}".PageMoney::write(abs($new['money'] - $old['money']), $old['unit'], $lang)."\u{2069}"]);
        }
        if (isset($old['date'], $new['date']) && $old['date'] !== $new['date']) {
            $days = (int) (new DateTimeImmutable($old['date']))->diff(new DateTimeImmutable($new['date']))->format('%r%a');
            $does[] = AnswerWords::count($lang, $days > 0 ? 'later' : 'earlier', abs($days));
        }
        try {
            $alone = PageChanges::of($this->page, [array_diff_key($change, ['only_if' => 0])], []);
        } catch (Refused) {
            return $does; // it is possible only with the others
        }
        foreach ((new PageMarks($alone, $this->page->owner, $lang))->groups() as $group) {
            foreach ($group['lines'] as $row) {
                if ($row['kind'] === 'counted') {
                    $does[] = AnswerWords::say($lang, 'becomes', ['what' => "\u{2068}".($row['about'] === '' ? $row['old'] : $row['about'])."\u{2069}", 'new' => "\u{2068}".$row['new']."\u{2069}"]);
                }
            }
        }

        return $does;
    }

    /**
     * What was typed for an offer, as the page keeps it.
     *
     * @param  Change  $change
     * @param  Typed  $typed
     * @return Value
     */
    private function offer(string $person, array $change, array $typed, string $lang): array
    {
        $line = $this->lineOf($change);
        try {
            if ($line === null) {
                $sent = PageChanges::sent($this->page, $person);
                $fields = $this->fieldsOf($change, null, $lang);
                $fields !== [] || throw new NotClear('no_offer');
                foreach ($fields as $part) {
                    trim($typed[$part] ?? '') !== '' || throw new NotClear(['money' => 'bad_amount', 'percent' => 'bad_percent', 'date' => 'bad_day', 'time' => 'bad_time'][$part]);
                }
                $list = PageFields::put($sent, $change['id'], [...PageFields::typed($sent, $change['id'], $lang), ...array_intersect_key($typed, array_flip($fields))], $lang);

                return $list->find($change['id'])['line']['value'] ?? throw new NotClear('no_offer');
            }
            $this->fieldsOf($change, $line, $lang) !== [] || throw new NotClear('no_offer');
            $which = (string) array_search($line['id'], array_column($this->page->body()['points'], 'id'), true);
            $list = PageFields::put(PageChanges::none($this->page), $which, [...array_intersect_key($typed, array_flip(['money', 'percent', 'date', 'time'])), 'why' => 'want', 'offer' => 'other'], $lang);

            return $list->picks[$line['id']] ?? $list->ofLine($line['id'])['value'] ?? throw new NotClear('no_offer');
        } catch (NotClear $notClear) {
            throw new CannotAnswer($notClear->note, $change['id']);
        }
    }

    /**
     * What the owner's rules say about every line that would have another value on [$body] than on the page now.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, list<Says>> by the id of the line
     */
    private function rulesOn(array $body): array
    {
        $was = array_column($this->page->body()['points'], 'value', 'id');
        $says = [];
        foreach ($body['points'] as $line) {
            if (isset($line['value']) && ! Body::same($was[$line['id']] ?? null, $line['value'])) {
                $says[$line['id']] = $this->rules()->about($was[$line['id']] ?? null, $line['value']);
            }
        }

        return array_filter($says);
    }

    /**
     * What breaks a rule of the owner goes out only when they said "I know" to that rule on that line. One more that is broken asks
     * again, and then every one of them is named.
     *
     * @param  array<string, mixed>  $body  the page as it would be
     * @param  array<string, string>  $moves  the change that moves a line, by the id of the line
     *
     * @throws CannotAnswer
     */
    private function mustKnow(array $body, string $known, array $moves = []): void
    {
        $broken = [];
        $first = null;
        foreach ($this->rulesOn($body) as $line => $rules) {
            foreach ($rules as $says) {
                if ($says['breaks']) {
                    $broken[] = ['key' => $key = substr(hash('sha256', $line."\n".$says['text']), 0, 16), 'text' => $says['text']];
                    $first ??= in_array($key, explode(',', $known), true) ? null : $line;
                }
            }
        }
        if ($first !== null) {
            throw new CannotAnswer('breaks_rule', $moves[$first] ?? array_first($moves) ?? '', rules: $broken);
        }
    }

    /**
     * [$note] as it is saved: no sentence of the app in it says something else than what was chosen last (FairAnswer::follow).
     *
     * @param  array<string, 'accept'|'keep'|array{offer: Value}>  $answers
     * @param  array<string, Typed>  $typed
     *
     * @throws CannotAnswer
     */
    private function following(string $note, array $answers, array $typed): string
    {
        $askers = $this->whoSaid('changes');
        if ($note === '' || count($askers) !== 1) {
            return $note; // then the app wrote nothing into it
        }
        $lang = $this->languageOf($askers[0]);

        return FairAnswer::follow($note, $this->sentences($lang), $this->chosenSentences($answers, $typed, $lang), self::LETTERS) ?? throw new CannotAnswer('text_other', 'note');
    }

    /**
     * The sentence of the app for each answer that was chosen, with an offer as the page writes it (`says`) and as it was typed.
     *
     * @param  array<string, 'accept'|'keep'|array{offer: array<string, mixed>}>  $answers
     * @param  array<string, Typed>  $typed
     * @return array<string, array{how: string, says: string, typed: string}>
     */
    private function chosenSentences(array $answers, array $typed, string $lang): array
    {
        $sentences = $this->sentences($lang);
        $now = [];
        foreach ($this->asked($lang) as $one) {
            $id = $one['id'];
            $value = is_array($answers[$id]) ? $answers[$id]['offer'] : null;
            $how = is_array($answers[$id]) ? 'offer' : $answers[$id];
            $with = static fn (array $parts): string => $value === null ? $sentences[$id][$how] : substr_replace($sentences[$id]['offer'], "\u{2068}".implode(', ', $parts)."\u{2069}", (int) strrpos($sentences[$id]['offer'], ':new'), 4);
            $as = [];
            // Only what is another one than on the page, as the script does it: beside "2,000 SAR" the old "50%" would be wrong.
            foreach (array_filter($one['fields'], static fn (string $part): bool => isset($value[$part])) as $part) {
                $text = PageText::plainDigits($typed[$id][$part] ?? '');
                $as[] = match ($part) {
                    'money' => $text.' '.$one['unit'],
                    'percent' => $value[$part].'%',
                    'date' => PageDay::write((string) $value[$part], $lang),
                    default => $text,
                };
            }
            $says = array_map(fn (string $part): string => $this->written($value ?? [], $part, $lang), array_filter(['money', 'percent', 'date', 'time'], static fn (string $part): bool => isset($value[$part])));
            $now[$id] = ['how' => $how, 'says' => $with($says), 'typed' => $with($as)];
        }

        return $now;
    }

    /**
     * [$note] without the sentences this app wrote into it, as they are: they say only what stands on the page or what the other side
     * wrote themselves. Every word of the owner's own stays, so a number of theirs is still found.
     */
    private function withoutOurs(string $note, string $lang): string
    {
        $bare = static fn (string $text): string => (string) preg_replace('/[\x{2066}-\x{2069}]/u', '', $text);
        $ours = [];
        foreach (array_unique([...array_map($this->languageOf(...), $this->whoSaid('changes')), $lang]) as $language) {
            foreach ($this->sentences($language) as $sentence) {
                array_push($ours, $bare($sentence['accept']), $bare($sentence['keep']));
            }
        }
        usort($ours, static fn (string $one, string $other): int => strlen($other) <=> strlen($one));

        return str_replace($ours, ' · ', $bare($note));
    }

    /**
     * The words of a change in the languages it is not shown in. The page's own fields write one language; whoever sends more past
     * them could say one thing to the owner and another one on the page, so the owner reads all of it before a yes.
     *
     * @param  Change  $change
     * @return array<string, string> by language
     */
    private static function alsoSays(array $change, string $lang): array
    {
        $also = [];
        foreach ([$change['text'] ?? [], ...(is_array($change['line']) ? [$change['line']['label'] ?? [], $change['line']['text'] ?? []] : [])] as $words) {
            $shown = isset($words[$lang]) ? $lang : (isset($words['en']) ? 'en' : array_key_first($words));
            foreach (array_diff_key($words, [$shown => 0]) as $other => $text) {
                $also[$other] = implode(': ', array_filter([$also[$other] ?? '', $text]));
            }
        }

        return $also;
    }

    /**
     * One press of the owner, and what follows it: the PDF of a page that is agreed now, and a bell that is answered.
     *
     * @param  callable(Page, int): State  $press
     * @param  array<string, mixed>  $answers
     */
    private function press(callable $press, array $answers = []): Page
    {
        $page = $this->trying(fn (): Page => $this->door->press($this->pageId, static fn (Page $page, int $at): State => $press($page, $at)), $answers);
        if ($page->state()->isAgreed()) {
            // Theirs was the last yes that was missing. A page never fails because of its PDF: that can be asked for again.
            rescue(fn () => MakeAgreedPaperJob::dispatch($this->pageId, $this->projectId(), $this->workspaceId, (int) $this->owner->id));
        }
        $keys = array_map(static fn (array $event): string => ActivityFeed::AGREEMENT_ANSWERED.':'.$event['hash'], $page->events());
        rescue(fn () => $this->owner->unreadNotifications()->whereIn('dedupe_key', $keys)->update(['read_at' => now()]));

        return $page;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $do
     * @param  array<string, mixed>  $answers
     * @return T
     */
    private function trying(callable $do, array $answers = []): mixed
    {
        try {
            return $do();
        } catch (Refused $refused) {
            throw match ($refused->reason) {
                Reason::OldVersion, Reason::NoChanges => new CannotAnswer('changed'),
                Reason::NotPossibleNow, Reason::Closed, Reason::TakenBack, Reason::AlreadyAgreed => new CannotAnswer('over'),
                Reason::NothingChanged => new CannotAnswer('nothing_new'),
                Reason::NeedsCondition => new CannotAnswer('needs_condition', $this->withoutCondition($answers)),
                Reason::TwoForOneLine => new CannotAnswer('two_for_one'),
                Reason::PartsAreMore => new CannotAnswer('parts_more'),
                Reason::PriceIsNeeded => new CannotAnswer('price_needed'),
                Reason::TooBig => new CannotAnswer('too_big'),
                Reason::TooMuch => new CannotAnswer('long', 'note'),
                Reason::EmptyPage => new CannotAnswer('last_line'),
                default => $refused,
            };
        }
    }

    /**
     * The change that was accepted without the one it was only for.
     *
     * @param  array<string, mixed>  $answers
     */
    private function withoutCondition(array $answers): string
    {
        foreach ($this->whoSaid('changes') as $person) {
            foreach (PageChanges::sent($this->page, $person)->changes as $change) {
                if (($answers[$change['id']] ?? null) === 'accept' && array_any($change['only_if'] ?? [], static fn (string $other): bool => ($answers[$other] ?? null) !== 'accept')) {
                    return $change['id'];
                }
            }
        }

        return '';
    }

    private function mustStand(string $seen): void
    {
        hash_equals($this->page->standing(), $seen) || throw new CannotAnswer('changed');
    }

    private function link(string $person): ?ClientAgreementLink
    {
        return ClientAgreementLink::acrossPeople()->where(['agreement_id' => $this->pageId, 'workspace_id' => $this->workspaceId, 'user_id' => $this->owner->id, 'person' => $person])->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /** @return Builder<ClientAgreementFile> the files that came through a link of this page */
    private function files(): Builder
    {
        $links = ClientAgreementLink::acrossPeople()->where(['agreement_id' => $this->pageId, 'workspace_id' => $this->workspaceId, 'user_id' => $this->owner->id])->select('id');

        return ClientAgreementFile::acrossPeople()->where(['workspace_id' => $this->workspaceId, 'user_id' => $this->owner->id, 'client_id' => $this->projectId()])->whereIn('link_id', $links)->whereNotNull('path');
    }

    /** The words of the page's call; null when there are none. */
    private function call(): ?CallWords
    {
        if ($this->call !== null) {
            return $this->call;
        }
        $id = $this->recordingId();
        $words = $id === null ? null : CaptureSession::query()->where(['user_id' => $this->owner->id, 'workspace_id' => $this->workspaceId])->find($id)
            ?->transcripts()->where('kind', TranscriptKind::Final)->first();
        if ($words === null || ($words->segments ?? []) === []) {
            return null;
        }

        return $this->call = new CallWords($words->segments, $words->language, $this->day(), $this->country());
    }

    /** The recording of the call the page is about, for the owner's own link to a minute; null when it is not known. */
    public function recordingId(): ?string
    {
        return $this->recordingId;
    }

    private function rules(): OwnRules
    {
        return $this->rules ??= new OwnRules($this->door->privateRules(), $this->day(), $this->country());
    }

    /** The day of the call where the owner is. */
    private function day(): string
    {
        return (string) ($this->page->body()['call']['day'] ?? (new DateTimeImmutable('@'.$this->page->events()[0]['at']))->setTimezone($this->zone())->format('Y-m-d'));
    }

    private function country(): ?string
    {
        $country = $this->zone()->getLocation()['country_code'] ?? '';

        return preg_match('/^[A-Z]{2}$/D', $country) === 1 ? $country : null;
    }

    private function zone(): DateTimeZone
    {
        return new DateTimeZone(app(SettingsRepository::class)->timezoneFor($this->owner));
    }

    /** What the project is called. */
    public function project(): string
    {
        return (string) Client::query()->whereKey($this->projectId())->value('name');
    }
}
