<?php

declare(strict_types=1);

namespace App\Services\Madad\Checking;

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\User;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Madad\Agreed\Body;
use App\Services\Madad\Agreed\Draft\ClaudePageWriter;
use App\Services\Madad\Agreed\Draft\GiftWords;
use App\Services\Madad\Agreed\Draft\HeOrShe;
use App\Services\Madad\Agreed\Draft\OwnerWords;
use App\Services\Madad\Agreed\Draft\PageLines;
use App\Services\Madad\Agreed\Draft\Problem;
use App\Services\Madad\Agreed\Draft\Said;
use App\Services\Madad\Agreed\Draft\TwoLanguages;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageFields;
use App\Services\Madad\Agreed\PageMoney;
use App\Services\Madad\Agreed\PageText;
use App\Services\Madad\Agreed\Reason;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\PageDrafts;
use App\Services\Madad\PagesAMonth;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\Paying;
use App\Services\Madad\SpeakTo;
use App\Services\Madad\Where;
use App\Services\SettingsRepository;
use App\Services\Titles\GenericTitles;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * "Check" of a page after a call: the lines that were made from it (PageDrafts), what its owner did with them (OwnerWork), and the
 * page that comes out. Only a line without an open question goes on the page, a part of a price only with its price, and only what
 * PageLines::body lets through: no quote, no minute, no private number, no question of ours. Nothing is sent from here.
 *
 * @phpstan-import-type Seen from PageDrafts
 * @phpstan-import-type Draft from PageLines
 * @phpstan-import-type Work from OwnerWork
 * @phpstan-import-type Added from OwnerWork
 * @phpstan-import-type OnLine from OwnerWork
 * @phpstan-import-type Value from \App\Services\Madad\Agreed\Draft\Point
 * @phpstan-import-type Month from PagesAMonth
 *
 * @phpstan-type Checked array{id: string, group: string, who: string|null, topic: string|null, label: array<string, string>, text: array<string, string>, value: Value, note: array<string, string>, options: list<Value>, asked: list<string>, open: list<string>, start_ms: int|null, end_ms: int|null, quote: string, mark: string, out: bool, waits: bool, mine: bool, tag: bool, asks: string|null, written: array<string, string>, suggests: array<string, string|true>, gift: 'said'|'in_price'|null, only_you: list<string>}
 * @phpstan-type Question array{id: string, ask: string, options: list<Value>, parts: array<string, Value|string|true>, n: int, of: int}
 */
final class CheckPage
{
    /** Questions of ours that no line of the call brings along. */
    public const PERSON = 'person';

    public const LOOK = 'look';

    public const CHANGED = 'changed';

    /** A line that no page may say as it is. No answer settles it: it gets other words, or it stays here. */
    public const BROKEN = 'broken';

    /** All questions of a line that have one answer each: they are asked together. */
    public const WHOLE = 'whole';

    /** The order of a page, as PageLook has it: the questions come in the same one. */
    public const ORDER = ['price_dates', 'tasks', 'open', 'not_included', 'terms'];

    private const ADDED = 'added after the call';

    private const MOST_ADDED = 20;

    /** Longer than two questions for the other language can take. */
    private const WRITING_SECONDS = 60;

    /** What a tap on an offered answer says; of the rest of the line nothing is settled by it. */
    private const PICKS = [
        'ask two readings of the amount' => ['money', 'unit', 'percent'],
        'ask which money was meant' => ['money', 'unit'],
        'ask two days are possible' => ['date', 'time'],
        'ask a part of which price' => ['of'],
        'ask two answers in the call' => ['money', 'unit', 'percent', 'of', 'date', 'time'],
    ];

    /** Questions that "Yes, that is right" answers. To the others it says nothing: there the owner says that the line is right as it stands. */
    private const YES = ['ask they said about', 'ask they said maybe', 'ask the words are not sure', 'ask only one side said it', self::LOOK, self::CHANGED];

    /** @var list<Checked>|null */
    private ?array $lines = null;

    private Page|Refused|false|null $page = false;

    /**
     * @param  Seen|null  $draft
     * @param  Work  $work
     */
    private function __construct(
        public readonly CaptureSession $call,
        public readonly Client $file,
        private readonly User $owner,
        public readonly ?array $draft,
        private array $work,
    ) {}

    /** The page of the call [$callId], for the person whose call it is and for nobody else. */
    public static function of(string $callId, User $owner, int $workspaceId): ?self
    {
        $call = CaptureSession::acrossPeople()->whereKey($callId)->where(['user_id' => $owner->id, 'workspace_id' => $workspaceId])->first();
        $file = $call === null ? null : app(ClientWorkspace::class)->projectOf($call);
        if ($call === null || $file === null) {
            return null;
        }
        $draft = app(PageDrafts::class)->of($call, $owner);

        return new self($call, $file, $owner, $draft, $draft === null ? [] : OwnerWork::of($draft['id']));
    }

    /**
     * The languages a new page is made in: the owner's own, and the other person's when it is known and another one.
     *
     * @return non-empty-list<string>
     */
    public static function languagesFor(CaptureSession $call, Client $file, string $ownerLanguage): array
    {
        $contact = $file->contacts()->whereNotNull('language')->when(! GenericTitles::namesNobody((string) $call->caller_name), static fn ($all) => $all->orderByRaw('case when name = ? then 0 else 1 end', [(string) $call->caller_name]))->orderBy('id')->value('language');
        $other = strtolower(substr((string) ($contact ?? $file->language), 0, 2));

        return array_values(array_unique([CheckWords::language($ownerLanguage), ...(in_array($other, Body::LANGUAGES, true) ? [$other] : [])]));
    }

    /**
     * The owner wants the page. One that is ready only opens, also when the AI notes are off by now: nothing is read or paid again, and
     * it keeps its languages. With no page left in this month "What now?" says so, and nothing is made. False: none can be made for this call.
     */
    public function want(string $ownerLanguage): bool
    {
        return ($this->draft['state'] ?? null) === 'ready'
            || app(PageDrafts::class)->want($this->call, $this->owner, $this->draft['languages'] ?? self::languagesFor($this->call, $this->file, $ownerLanguage)) !== null
            || ($this->month()['is_full'] && app(PageDrafts::class)->mayMake($this->file, $this->owner));
    }

    /** @return Month the pages of this month, for the owner alone */
    public function month(): array
    {
        return app(PagesAMonth::class)->of($this->call->id, $this->owner, (int) $this->file->workspace_id);
    }

    // ---- What is there ------------------------------------------------------------------------------------------------

    /** Whether there are lines to check: also of a page that did not get ready, when code could write some. */
    public function hasLines(): bool
    {
        return ($this->draft['page']['lines'] ?? []) !== [] || ($this->work['added'] ?? []) !== [];
    }

    /** @return list<string> */
    public function languages(): array
    {
        return $this->draft['languages'] ?? ['en'];
    }

    /**
     * Every line, with what its owner did: those of the call in their order, then what was added.
     *
     * @return list<Checked>
     */
    public function lines(): array
    {
        if ($this->lines !== null) {
            return $this->lines;
        }
        $body = $this->draft['page'] ?? ['lines' => [], 'now' => ['none', ''], 'changed' => []];
        $extra = $body['now'][0] === self::LOOK ? [self::LOOK] : [];
        $lines = [];
        foreach ($body['lines'] as $line) {
            $mark = self::mark($line);
            $did = $this->work['lines'][$line['id']] ?? [];
            // Another amount under the same id is another line: what was tapped for the old one says nothing about it.
            $did = ($did['mark'] ?? '') === $mark ? $did : array_intersect_key($did, ['out' => 0]);
            $asked = array_values(array_unique([...$line['asks'], ...(in_array($line['id'], $body['changed'], true) ? [self::CHANGED] : []), ...$extra]));
            $lines[] = [...array_intersect_key($line, array_flip(['id', 'group', 'who', 'topic', 'label', 'text', 'value', 'note', 'options', 'start_ms', 'end_ms'])),
                ...array_intersect_key($did, array_flip(['who', 'label', 'text', 'value'])), ...(isset($did['label']) || isset($did['text']) ? ['note' => []] : []),
                'asked' => $asked, 'open' => array_values(array_diff($asked, $did['done'] ?? [])), 'quote' => $line['proof'][0][1], 'mark' => $mark,
                'out' => $did['out'] ?? false, 'waits' => false, 'mine' => false, 'tag' => $did['new'] ?? false, 'asks' => null, 'written' => $did['written'] ?? [], 'suggests' => $line['suggests'] ?? [],
                'gift' => $this->gift($line, $did), 'only_you' => $line['only_you'] ?? []];
        }
        foreach ($this->work['added'] ?? [] as $line) {
            $lines[] = ['id' => $line['id'], 'group' => $line['group'], 'who' => $line['who'] ?? null, 'topic' => null, 'label' => $line['label'] ?? [], 'text' => $line['text'] ?? [], 'value' => $line['value'] ?? [], 'note' => [], 'options' => [],
                'asked' => [], 'open' => [], 'start_ms' => null, 'end_ms' => null, 'quote' => '', 'mark' => '', 'out' => false, 'waits' => false, 'mine' => true, 'tag' => true, 'asks' => $line['asks'] ?? null, 'written' => $line['written'] ?? [], 'suggests' => [], 'gift' => null, 'only_you' => []];
        }
        // A draft can be older than a rule of the page. Such a line is asked about by itself, or it would hold all the others back.
        foreach ($lines as &$line) {
            if (! $line['out'] && ($this->saysTwoThings($line) !== null || (self::isReady($line) && $this->tried($line) instanceof Refused))) {
                // What was asked before stays open: other words say nothing about the price or the day.
                [$line['asked'], $line['open']] = [[...$line['asked'], self::BROKEN], [...$line['open'], self::BROKEN]];
            }
        }
        unset($line);
        // Half of a price that is not on the page is half of nothing.
        do {
            $on = array_column(array_filter($lines, static fn (array $line): bool => self::isReady($line)), 'id');
            $isDone = true;
            foreach ($lines as &$line) {
                if (self::isReady($line) && isset($line['value']['of']) && ! in_array($line['value']['of'], $on, true)) {
                    [$line['waits'], $isDone] = [true, false];
                }
            }
            unset($line);
        } while (! $isDone);

        return $this->lines = $lines;
    }

    /**
     * Whether a line about something free has its name alone (said), or its owner tapped that it is in the price (in_price).
     * Null: it is no such line, or its owner wrote other words.
     *
     * @param  Draft  $line
     * @param  array<string, mixed>  $did
     * @return 'said'|'in_price'|null
     */
    private function gift(array $line, array $did): ?string
    {
        return match (true) {
            ($line['gift'] ?? false) !== true => null,
            ! isset($did['text']) => 'said',
            default => $did['text'] == $this->inPrice() ? 'in_price' : null,
        };
    }

    /** @return array<string, string> "in the price" in the languages of this page: only a tap of its owner writes it */
    public function inPrice(): array
    {
        return array_intersect_key(GiftWords::inPrice(), array_flip($this->languages()));
    }

    /**
     * The words of a question. Of something free only the name goes out, and often nothing more was said with it: so its question says that.
     *
     * @param  array{gift: string|null, label: array<string, string>}|null  $line
     */
    public static function asks(string $ask, string $language, ?array $line = null): string
    {
        if ($ask === Problem::MoreSaid->value && ($line['gift'] ?? null) !== null && $line['label'] !== []) {
            return CheckWords::say($language, 'ask_gift');
        }

        return Problem::tryFrom($ask)?->words()[$language] ?? CheckWords::say($language, in_array($ask, [self::LOOK, self::CHANGED, self::BROKEN], true) ? 'ask_'.$ask : 'ask_look');
    }

    /**
     * Whether the owner can tap that this is in the price. Without a name nobody could read what is, and a thing with a price is not.
     *
     * @param  Checked  $line
     */
    public static function canBeInPrice(array $line): bool
    {
        return $line['gift'] === 'said' && $line['label'] !== [] && $line['value'] === [] && self::isReady($line);
    }

    /** @param  Checked  $line */
    public static function isReady(array $line): bool
    {
        return ! $line['out'] && ! $line['waits'] && $line['open'] === [];
    }

    /** @return Checked */
    public function line(string $id): array
    {
        return array_find($this->lines(), static fn (array $line): bool => $line['id'] === $id) ?? throw new CannotCheck('changed', status: 404);
    }

    /** @return Value the value of a line as it came from the call, whatever its owner did with it */
    public function heard(string $id): array
    {
        return array_find($this->draft['page']['lines'] ?? [], static fn (array $line): bool => $line['id'] === $id)['value'] ?? [];
    }

    /**
     * The one question that is open, and how far they are; null: nothing to ask.
     *
     * @return Question|null
     */
    public function question(): ?array
    {
        $all = $this->isPersonKnown() && ! isset($this->work['them']) ? [] : [[self::PERSON, '', ! $this->isPersonKnown()]];
        $lines = array_filter($this->lines(), static fn (array $line): bool => ! $line['out']);
        usort($lines, static fn (array $one, array $other): int => array_search($one['group'], self::ORDER, true) <=> array_search($other['group'], self::ORDER, true));
        foreach ($lines as $line) {
            $together = $this->together($line);
            foreach (array_diff($line['asked'], $together) as $ask) {
                $all[] = [$ask, $line['id'], in_array($ask, $line['open'], true)];
            }
            if ($together !== []) {
                $all[] = [self::WHOLE, $line['id'], $this->parts($line) !== []];
            }
        }
        $open = array_values(array_filter($all, static fn (array $one): bool => $one[2]));
        if ($open === []) {
            return null;
        }
        [$ask, $id] = $open[0];

        return ['id' => $id, 'ask' => $ask, 'options' => $id === '' ? [] : $this->options($this->line($id), $ask), 'parts' => $ask === self::WHOLE ? $this->parts($this->line($id)) : [], 'n' => count($all) - count($open) + 1, 'of' => count($all)];
    }

    /**
     * The questions of a line that go with one tap. Each has one answer (Draft\Suggested), and all of them stand on the screen before it.
     * One alone is asked as it always was, and so is every question without an answer or with two.
     *
     * @param  Checked  $line
     * @return list<string>
     */
    private function together(array $line): array
    {
        $has = array_values(array_filter($line['asked'], fn (string $ask): bool => $this->suggested($line, $ask) !== null));

        return count($has) > 1 ? $has : [];
    }

    /**
     * Those of them that are open, each with its answer: a day as it is offered, "me" or "them", or true for the line as it stands.
     *
     * @param  Checked  $line
     * @return array<string, Value|string|true>
     */
    public function parts(array $line): array
    {
        $parts = [];
        foreach (array_intersect($this->together($line), $line['open']) as $ask) {
            $parts[$ask] = $this->suggested($line, $ask) ?? true;
        }

        return $parts;
    }

    /**
     * @param  Checked  $line
     * @return Value|string|true|null
     */
    private function suggested(array $line, string $ask): array|string|true|null
    {
        $is = $line['suggests'][$ask] ?? null;

        return match ($ask) {
            Problem::TwoDays->value => array_find($this->options($line, $ask), static fn (array $value): bool => $is !== null && ($value['date'] ?? null) === $is),
            Problem::Who->value => in_array($is, ['me', 'them'], true) ? $is : null,
            default => $is === true ? true : null,
        };
    }

    /**
     * What stands on the screen of a line: a tap counts for that alone. A draft can be made again, and its owner can have it open twice.
     *
     * @param  Checked  $line
     */
    public function seen(array $line): string
    {
        // "50%, website 5,000 riyals": the price that it is a part of stands there too.
        $of = array_column([$line['value'], ...$line['options']], 'of');
        $prices = array_map(static fn (array $one): array => [$one['id'], $one['label'], $one['value'], $one['out']], array_filter($this->lines(), static fn (array $one): bool => in_array($one['id'], $of, true)));

        return substr(hash('sha256', (string) json_encode([$this->them(), array_values($prices), $line['id'], $line['mark'], $line['who'], $line['label'], $line['text'], $line['value'], $line['note'], $line['quote'], $line['only_you'], $line['open'], $this->parts($line)])), 0, 16);
    }

    /**
     * The answers to tap: only what this question is about, each once. What the owner said meanwhile counts here too: their currency
     * for each amount, and between two answers their own as one more.
     *
     * @param  Checked  $line
     * @return list<Value>
     */
    public function options(array $line, string $ask): array
    {
        $fields = array_flip(self::PICKS[$ask] ?? []);
        $of = static fn (array $values): array => array_values(array_unique(array_filter(array_map(static fn (array $value): array => array_intersect_key($value, $fields), $values)), SORT_REGULAR));
        [$own, $offers] = [$line['value'], self::inUnit($line['options'], $line['value']['unit'] ?? null)];
        if ($ask === Problem::TwoAnswers->value && $offers !== []) {
            $between = array_flip(self::others($offers));
            $is = array_intersect_key($own, $between);
            $offers = $is === [] || array_any($offers, static fn (array $offer): bool => array_intersect_key($offer, $between) == $is) ? $offers : [...$offers, $own];
        }

        return $of($offers) ?: ($ask === Problem::TwoDays->value && ! isset($own['date']) ? [] : $of([$own]));
    }

    /**
     * Amounts that all have one currency, in the one of the line: another one there is what its owner said. Where the answers differ in
     * it, or an amount cannot be written in it, they stay as they were.
     *
     * @param  list<Value>  $offers
     * @return list<Value>
     */
    private static function inUnit(array $offers, ?string $unit): array
    {
        $units = array_values(array_unique(array_column($offers, 'unit')));
        if ($unit === null || count($units) !== 1 || $units[0] === $unit) {
            return $offers;
        }
        try {
            return array_map(static fn (array $offer): array => isset($offer['money'], $offer['unit']) ? [...$offer, 'money' => PageMoney::toCoins(PageFields::amount($offer['money'], $offer['unit']), $unit), 'unit' => $unit] : $offer, $offers);
        } catch (Refused) {
            return $offers;
        }
    }

    /**
     * The fields in which some values are not the same. An amount is what is written: 5,000 is the same number in each currency.
     *
     * @param  list<Value>  $values
     * @return list<string>
     */
    public static function others(array $values): array
    {
        $is = static fn (array $value, string $field): string => $field === 'money' && isset($value['money'], $value['unit']) ? PageFields::amount($value['money'], $value['unit']) : (string) ($value[$field] ?? '');

        return array_values(array_filter(['money', 'unit', 'percent', 'of', 'date', 'time'], static fn (string $field): bool => count(array_unique(array_map(static fn (array $value): string => $is($value, $field), $values))) > 1));
    }

    /** @param  Value  $value */
    public static function sign(array $value): string
    {
        ksort($value);

        return substr(hash('sha256', (string) json_encode($value)), 0, 12);
    }

    public static function isYes(string $ask): bool
    {
        return in_array($ask, self::YES, true);
    }

    /** Lines that stay here when it is sent now, because something about them is open. */
    public function waiting(): int
    {
        return count(array_filter($this->lines(), static fn (array $line): bool => ! $line['out'] && ! self::isReady($line)));
    }

    /**
     * What Madad left out, for its owner only. A private number is named and never shown, and it has no way onto the page.
     *
     * @return list<array{id: string, words: string|null, start_ms: int, why: string}>
     */
    public function leftOut(): array
    {
        $in = array_column($this->work['added'] ?? [], 'from');
        $rows = array_map(static fn (array $row): array => ['id' => 'r'.substr(hash('sha256', $row['ref'].'|'.$row['words'].'|'.$row['start_ms']), 0, 16),
            'words' => $row['why'] === Problem::Private->value ? null : $row['words'], 'start_ms' => $row['start_ms'], 'why' => $row['why']], $this->draft['page']['left_out'] ?? []);

        return array_values(array_filter($rows, static fn (array $row): bool => ! in_array($row['id'], $in, true)));
    }

    /** @return list<array{id: string, en: string, ar: string, ur: string}> what such calls often have and this one had not */
    public function notSaid(): array
    {
        $over = [...array_column($this->work['added'] ?? [], 'from'), ...($this->work['left'] ?? [])];

        return array_values(array_filter($this->draft['page']['not_said'] ?? [], static fn (array $one): bool => ! in_array('not_said:'.$one['id'], $over, true)));
    }

    /**
     * One thing the same person promised in an earlier call and that nobody spoke of in this one. Only while nothing else is asked.
     *
     * @return array{id: string, names: array<string, string>, quote: string, at: Carbon|null, call: string, start_ms: int, checked: bool}|null `checked`: the owner has looked at it, else the screen says that nobody has
     */
    public function oldPoint(): ?array
    {
        if ($this->draft === null || $this->draft['page'] === null || $this->isSent()) {
            return null;
        }
        $known = Known::of($this->file);
        $over = [...array_column($this->work['added'] ?? [], 'from'), ...($this->work['left'] ?? [])];
        $here = array_filter([...array_column($this->door()->heardIn($this->call->id)['facts'], 'topic_id'), ...array_column($this->lines(), 'topic')]);
        foreach ($known->points()->promises() as $promise) {
            $fact = $promise['said'][0];
            $names = array_intersect_key($known->topics[$fact['topic_id']]['names'] ?? [], array_flip(Body::LANGUAGES));
            if ($promise['shaken'] === 0 && $fact['said_by'] === 'them' && $fact['source']['recording_id'] !== $this->call->id && $names !== [] && ! in_array($fact['topic_id'], $here, true)
                && $fact['happened_at'] !== null && $fact['happened_at']->lessThan($this->call->started_at) && ! in_array('promise:'.$fact['id'], $over, true) && $this->isSamePerson($fact['source']['recording_id'])) {
                return ['id' => 'promise:'.$fact['id'], 'names' => $names, 'quote' => $fact['quote'], 'at' => $fact['happened_at'], 'call' => (string) $fact['source']['recording_id'], 'start_ms' => (int) $fact['source']['start_ms'], 'checked' => $fact['checked']];
            }
        }

        return null;
    }

    // ---- Who ----------------------------------------------------------------------------------------------------------

    /** @return list<string> who the other person can be */
    public function people(): array
    {
        $name = self::named($this->call);
        if ($name !== null && ! in_array($this->call->caller_source, ['window_title', 'calendar'], true)) {
            return [$name];
        }
        // What stands in a window or a calendar can be a person, a meeting or an app: it counts when it is a contact of the file, else it is asked.
        $contacts = $this->contacts();
        $same = $name === null ? null : array_find($contacts, static fn (string $contact): bool => mb_strtolower($contact) === mb_strtolower($name));

        return $same !== null ? [$same] : array_values(array_unique([...($contacts ?: [trim($this->file->name)]), ...array_filter([$name])]));
    }

    /** The name that a call itself carries, wherever it is from; null: none, or what apps write when they know none. */
    private static function named(CaptureSession $call): ?string
    {
        return GenericTitles::namesNobody((string) $call->caller_name) ? null : trim((string) $call->caller_name);
    }

    /** @return list<string> */
    private function contacts(): array
    {
        return array_values($this->file->contacts()->orderBy('id')->limit(6)->pluck('name')->map(trim(...))->filter()->all());
    }

    /** Whether an earlier call was with the person of this one. A file can have more people, and nobody reads what another one said. */
    private function isSamePerson(?string $callId): bool
    {
        $call = $callId === null || ! $this->isPersonKnown() ? null : CaptureSession::acrossPeople()->whereKey($callId)->where(['user_id' => $this->owner->id, 'workspace_id' => $this->call->workspace_id])->first();
        $contacts = $this->contacts();
        // The only contact of the file stands for a call without any name; a call with another one, wherever it is from, was not theirs.
        $was = $call === null ? null : self::named($call) ?? (count($contacts) === 1 ? $contacts[0] : null);

        return $was !== null && mb_strtolower($was) === mb_strtolower($this->them());
    }

    public function them(): string
    {
        return $this->work['them'] ?? $this->people()[0] ?? '';
    }

    /** The one whose form counts on this page. What the owner answered of who it was, stays as it is. */
    private function spokenTo(): string
    {
        return $this->work['them'] ?? SpeakTo::personOf($this->file, $this->them(), $this->call->filed_by === CaptureSession::FILED_BY_USER);
    }

    /** One name, and not that of a file: a firm said nothing in a call. */
    private function isPersonKnown(): bool
    {
        return isset($this->work['them']) || (count($this->people()) === 1 && $this->people() !== [trim($this->file->name)]);
    }

    // ---- The page that comes out --------------------------------------------------------------------------------------

    /** The page as it would be made now; null: no line is ready, or the rules of a page refuse it ([refused]). */
    public function page(): ?Page
    {
        if ($this->page === false) {
            $ready = array_values(array_filter($this->lines(), self::isReady(...)));
            try {
                $this->page = $ready === [] ? null : Page::draft($this->body($ready), 'me', ['them']);
            } catch (Refused $refused) {
                $this->page = $refused;
            }
        }

        return $this->page instanceof Page ? $this->page : null;
    }

    public function refused(): ?Reason
    {
        $this->page();

        return $this->page instanceof Refused ? $this->page->reason : null;
    }

    /**
     * One line as it would stand on the page, with its question still open: for its owner only. Null when it has no value yet that
     * a page could show.
     *
     * @param  Checked  $line
     */
    public function alone(array $line): ?Page
    {
        $page = $this->tried($line);

        return $page instanceof Page ? $page : null;
    }

    /** @param  Checked  $line */
    private function tried(array $line): Page|Refused
    {
        $line['value'] = isset($line['value']['of']) ? array_diff_key($line['value'], ['of' => 0]) : $line['value'];
        try {
            return Page::draft($this->body([$line]), 'me', ['them']);
        } catch (Refused $refused) {
            return $refused;
        }
    }

    /**
     * @param  list<Checked>  $lines
     * @return array<string, mixed>
     */
    private function body(array $lines): array
    {
        $own = array_column($lines, null, 'id');
        $points = array_map(static function (array $line) use ($own): array {
            $is = $own[$line['id']];

            return [...$line, ...($is['tag'] ? ['tag' => self::ADDED] : []), ...($is['asks'] === null ? [] : ['asks' => $is['asks']])];
        }, PageLines::body(array_map(self::forPage(...), $lines), array_column($lines, 'id'))['points']);
        $zone = app(SettingsRepository::class)->timezoneFor($this->owner);
        $at = $this->call->started_at->copy()->setTimezone($zone);
        $other = Where::of($this->file)['tz'] ?? null;
        $name = fn (string $name): array => array_fill_keys($this->languages(), $name);

        return ['call' => ['day' => $at->format('Y-m-d'), 'time' => $at->format('H:i'), 'zone' => $zone, ...(is_string($other) && $other !== $zone ? ['other_zone' => $other] : [])],
            'people' => [['id' => 'me', 'name' => $name(trim($this->owner->name))], ['id' => 'them', 'name' => $name($this->them())]], 'points' => $points];
    }

    /**
     * A line as PageLines takes it: what was asked about it, its quote, its minute and what only its owner sees are left behind here already.
     *
     * @param  Checked  $line
     * @return Draft
     */
    private static function forPage(array $line): array
    {
        return ['id' => $line['id'], 'group' => $line['group'], 'who' => $line['who'], 'topic' => $line['topic'], 'label' => $line['label'], 'text' => $line['text'], 'value' => $line['value'], 'note' => $line['note'],
            'asks' => [], 'options' => [], 'proof' => [['', '']], 'start_ms' => 0, 'end_ms' => 0, 'fact' => null];
    }

    /** The page that was made from this and is out. While one is, nothing changes here: "Send" says how it goes on. */
    public function isSent(): bool
    {
        $state = isset($this->work['page']) ? $this->door()->page($this->work['page']['id'])?->state() : null;

        return $state !== null && ($state->isOut() || $state->isAgreed());
    }

    public function pageId(): ?string
    {
        return $this->work['page']['id'] ?? null;
    }

    /** @return array{what: string, typed: array<string, string|array<string, string>>}|null what was typed and not saved yet */
    public function half(): ?array
    {
        return $this->work['open'] ?? null;
    }

    /** @return array<string, CannotCheck> the lines that no page may say as they are, by id */
    private function broken(): array
    {
        $broken = [];
        foreach ($this->lines() as $line) {
            if (in_array(self::BROKEN, $line['open'], true)) {
                $tried = $this->tried($line);
                $broken[$line['id']] = $this->saysTwoThings($line) ?? ($tried instanceof Refused ? CannotCheck::by($tried) : new CannotCheck('not_now'));
            }
        }

        return $broken;
    }

    /**
     * Why the two people would not read the same: the languages of a line differ, or its words speak to a man or a woman and nobody
     * said that this is right. How the owner speaks to the person in their own words is theirs; the language that was written for them may
     * speak like those words, or like the owner said for this person.
     *
     * @param  Checked  $line
     */
    private function saysTwoThings(array $line): ?CannotCheck
    {
        $field = array_filter($line['text']) === [] ? 'label' : 'text';
        // Our own "in the price" says the same in all languages, though ضمن can also be a limit: "within".
        if (TwoLanguages::inLine($line['label'], $line['gift'] === 'in_price' ? [] : $line['text'], $this->names()) !== []) {
            return new CannotCheck('languages', $field);
        }
        foreach (['label', 'text'] as $part) {
            $isOwn = $line['mine'] || isset($this->work['lines'][$line['id']][$part]);
            $written = array_intersect_key($line[$part], $isOwn ? [$line['written'][$part] ?? '' => 0] : $line[$part]);
            $right = [SpeakTo::of($this->file, $this->spokenTo()), ...self::spoken(array_diff_key($line[$part], $written))];
            if (array_diff(self::spoken($written), array_filter($right)) !== []) {
                return new CannotCheck('ask_broken', $part);
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $words  by language
     * @return list<string> HeOrShe: an English "he" is somebody the two talked about, in Arabic and Urdu the verb speaks to the reader
     */
    private static function spoken(array $words): array
    {
        return array_values(array_filter(array_map(HeOrShe::in(...), array_values(array_diff_key($words, ['en' => 0])), array_keys(array_diff_key($words, ['en' => 0])))));
    }

    /** Whether the owner is to be asked, once for this person, if a page speaks to them as to a woman or as to a man. [press] `speak` answers it. */
    public function asksHowToSpeak(): bool
    {
        return ! SpeakTo::isAnswered($this->file, $this->spokenTo()) && array_any($this->lines(), static fn (array $line): bool => [...self::spoken($line['label']), ...self::spoken($line['text'])] !== []);
    }

    /** @return list<array<string, string>> the two people of the page, by language */
    public function names(): array
    {
        return array_map(fn (string $name): array => array_fill_keys($this->languages(), $name), array_values(array_filter([trim($this->owner->name), $this->them()])));
    }

    // ---- One press ----------------------------------------------------------------------------------------------------

    /**
     * One press of the owner. It is saved when this returns; what it throws changed nothing.
     *
     * @param  array<string, mixed>  $typed
     */
    public function press(string $do, string $id, array $typed): void
    {
        if ($do === 'speak') {
            $this->speak($typed['as'] ?? null);

            return;
        }
        [$typed, $both] = in_array($do, ['edit', 'add'], true) && $this->draft !== null && ! $this->isSent() ? $this->inBoth($do, $id, $typed) : [$typed, []];
        $this->change(fn (array $work): array => $this->pressed($work, $do, $id, $typed, $both));
    }

    /**
     * The work of the owner with one press more, when the page can be made with it.
     *
     * @param  Work  $work
     * @param  array<string, mixed>  $typed
     * @param  array<string, string>  $both
     * @return Work
     */
    private function pressed(array $work, string $do, string $id, array $typed, array $both): array
    {
        [$was, $wasBroken] = [$this->refused(), $this->broken()];
        $new = Press::of($this, $work, $do, $id, $typed, $both);
        $this->work = $new;
        $this->again();
        $now = $this->refused();
        if ($now !== null && $now !== $was) {
            throw CannotCheck::by(new Refused($now));
        }
        // New words that no page may say are not taken, and what was fine is not broken by a press.
        foreach ($this->broken() as $broken => $why) {
            // The right person is always taken: a line that speaks to the one before in another way then waits for its owner.
            $waits = $do === 'person' && $this->saysTwoThings($this->line($broken)) !== null;
            if (! $waits && ($broken === $id && $do === 'edit' || ! isset($wasBroken[$broken]))) {
                throw $why;
            }
        }
        if (count($new['added'] ?? []) > self::MOST_ADDED) {
            throw new CannotCheck('long');
        }

        return $new;
    }

    /**
     * What the owner typed, with its day in the field of the day and its words in the other language of the page too. Before anything is
     * locked: a model may take some seconds for it. What cannot be saved anyway is refused here and costs nothing.
     *
     * @param  array<string, mixed>  $typed
     * @return array{0: array<string, mixed>, 1: array<string, string>} and the fields whose two languages go together, with the one that was written
     */
    private function inBoth(string $do, string $id, array $typed): array
    {
        $line = $do === 'edit' ? $this->line($id) : null;
        $was = array_filter(['label' => $line['label'] ?? [], 'text' => $line['text'] ?? []]);
        $words = array_flip($line === null ? ['words', 'date'] : [...array_keys($was), 'date']);
        $zone = app(SettingsRepository::class)->timezoneFor($this->owner);
        $since = [$this->call->started_at->copy()->setTimezone($zone)->format('Y-m-d'), now($zone)->format('Y-m-d')];
        $typed = [...$typed, ...(OwnerWords::withDay(array_intersect_key($typed, $words), $was, $line['value']['date'] ?? null, $since) ?? throw new CannotCheck('bad_day', 'date'))];
        $before = $this->work;
        try {
            $this->pressed($before, $do, $id, $typed, []);
        } finally {
            $this->work = $before;
            $this->again();
        }
        if ($line !== null && ! $line['mine'] && ! in_array($typed['why'] ?? null, ['said', 'want'], true)) {
            return [$typed, []]; // Nothing was changed, or it was refused above.
        }
        // One question at a time for a page: what may be spent is counted from what is booked, and a second tap would pay for the same words.
        $turn = Cache::lock('madad-page-words:'.$this->draft['id'], self::WRITING_SECONDS);
        $may = app(PageDrafts::class)->mayMake($this->file, $this->owner) && $turn->get();
        try {
            $both = app(OwnerWords::class)->inBoth(array_intersect_key($typed, $words), $was, $this->languages(), $this->names(), SpeakTo::of($this->file, $this->spokenTo()), $may ? app(Paying::class)->of($this->file, ClaudePageWriter::PURPOSE, $this->call->id) : null);
        } finally {
            $may ? $turn->release() : null;
        }

        $written = [];
        foreach ($both as $field => $words) {
            $isTyped = static fn (string $text, string $lang): bool => $text === Said::squeezed(is_string($typed[$field][$lang] ?? null) ? $typed[$field][$lang] : '');
            // What stayed as it was is the owner's own only when they typed it before.
            $isOwn = fn (string $lang): bool => $line !== null && ($line['mine'] || isset($this->work['lines'][$line['id']][$field])) && ($line['written'][$field] ?? '') !== $lang;
            $written[$field] = (string) array_find_key($words, static fn (string $text, string $lang): bool => ! $isTyped($text, $lang) || ($text === Said::squeezed($was[$field][$lang] ?? '') && ! $isOwn($lang)));
        }

        return [[...$typed, ...$both], $written];
    }

    /** The owner says once how the pages speak to this person. It changes no line. */
    private function speak(mixed $as): void
    {
        if ($this->draft === null || ! in_array($as, SpeakTo::ANSWERS, true)) {
            throw new CannotCheck('not_now');
        }
        if (! $this->isPersonKnown()) {
            throw new CannotCheck('who_is_it');
        }
        SpeakTo::say($this->file, $this->spokenTo(), $as);
        $this->again();
    }

    /**
     * "Next: send": the page is made, for its owner alone, and nothing goes out. Pressed twice it is one page.
     *
     * @param  string  $seen  the fingerprint of the page that was shown: nothing goes on that was not
     * @return string its id
     */
    public function next(string $seen): string
    {
        $this->change(function (array $work) use ($seen): array {
            if (! $this->isPersonKnown()) {
                throw new CannotCheck('who_is_it');
            }
            $page = $this->page() ?? throw ($this->refused() === null ? new CannotCheck('empty') : CannotCheck::by(new Refused($this->refused())));
            if (! hash_equals($page->fingerprint(), $seen)) {
                throw new CannotCheck('changed');
            }
            $made = $work['page'] ?? null;
            $isThere = $made !== null && $made['seen'] === $seen && $this->door()->page($made['id'])?->state() === State::Draft;
            $id = $isThere ? $made['id'] : $this->door()->addPage($page->body(), 'me', ['them'], Kind::Confirm, $this->call->id);
            app(PagesAMonth::class)->made($this->call->id, $this->owner, (int) $this->file->workspace_id, $id);

            return $this->work = [...$work, 'page' => ['id' => $id, 'seen' => $seen]];
        });

        return (string) $this->pageId();
    }

    /** @param  Closure(Work): Work  $change */
    private function change(Closure $change): void
    {
        if ($this->draft === null) {
            throw new CannotCheck('not_now');
        }
        $before = $this->work;
        try {
            OwnerWork::change($this->draft['id'], function (array $work) use ($change): array {
                $this->work = $work;
                $this->again();
                if ($this->isSent()) {
                    throw new CannotCheck('is_sent');
                }

                return $change($work);
            });
        } catch (CannotCheck $no) {
            $this->work = $before;
            $this->again();
            throw $no;
        }
    }

    private function again(): void
    {
        [$this->lines, $this->page] = [null, false];
    }

    private function door(): ProjectFacts
    {
        return ProjectFacts::of($this->file->id, (int) $this->file->workspace_id, (int) $this->owner->id);
    }

    /**
     * What a line said when somebody answered for it.
     *
     * @param  array<string, mixed>  $line
     */
    private static function mark(array $line): string
    {
        return substr(PageText::fingerprint(array_map(static fn (mixed $is): string => json_encode($is, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), [$line['group'], $line['who'], $line['label'], $line['text'], $line['value'], $line['options']])), 0, 16);
    }
}
