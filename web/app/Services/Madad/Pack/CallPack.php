<?php

declare(strict_types=1);

namespace App\Services\Madad\Pack;

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientPlace;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\OpenPoints;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Where;
use Illuminate\Support\Carbon;

/**
 * The call pack (docs/MADAD_PACK.md): what one project knows, made ready so that nothing is looked up while people talk.
 * Code makes it from the one door; no model writes a word of it. It is made new whenever the relay asks and is kept
 * nowhere, so nothing that was deleted, moved, renamed or taken back since can still stand in it.
 *
 * Only the relay gets it, never an app or a page: `private` holds the person's own rules.
 *
 * @phpstan-import-type FactRow from ProjectFacts
 * @phpstan-import-type TopicRow from ProjectFacts
 * @phpstan-import-type RuleRow from ProjectFacts
 */
final readonly class CallPack
{
    /** Another first number is another format: the relay takes such a pack as none. */
    public const FORMAT = '1.4';

    private const MAX_BYTES = 256 * 1024;

    private const MAX = ['topics' => 200, 'words' => 20, 'names' => 400, 'promises' => 100, 'rules' => 50, 'agreed' => 60];

    /** The room for what the pages say, all lists together: the topics of the person's rules have theirs before it. */
    private const AGREED_BYTES = 32 * 1024;

    /** The values a later call can be compared with. "Tomorrow" and "Thursday" mean another day by then. */
    private const LASTING = ['amount', 'percent', 'number', 'duration', 'date', 'month', 'time'];

    private const APART = ['own_price', 'not_included'];

    /** So long, in milliseconds, can it take from the moment that is kept until others see what was saved. */
    private const UNTIL_SEEN = 5000;

    private function __construct(private Known $known) {}

    /** @return array<string, mixed> */
    public static function of(Client $file): array
    {
        // Taken before anything is read, the project's own row too: of two packs that are made at once the later one has the
        // higher version, and the relay keeps that one. Taken at the end, a slow pack with older facts would win.
        $version = (int) now()->getTimestampMs();
        $file = $file->refresh();

        return (new self(Known::of($file)))->make($file, $version);
    }

    /**
     * When something that stands in a pack was saved or taken away last, on the clock of its `version`: a pack with a lower
     * one can lack it. Never too low, or a call goes on with the old file; too high costs one more question for a ticket.
     */
    public static function savedAt(Client $file): int
    {
        // A call in the bin takes its facts along without the door. These moments are kept in whole seconds.
        $seconds = array_map(static fn (mixed $at): int => $at === null ? 0 : Carbon::parse($at)->getTimestamp() + 1, [
            $file->updated_at,
            CaptureSession::onlyTrashed()->where('client_id', $file->id)->max('deleted_at'),
            ClientPlace::query()->where('client_id', $file->id)->max('updated_at'),
        ]);

        return max((int) $file->facts_saved_ms, max($seconds) * 1000) + self::UNTIL_SEEN;
    }

    /** @return array<string, mixed> */
    private function make(Client $file, int $version): array
    {
        $all = $this->known->door->privateRules();
        $known = $this->ofThisFile(array_column($all, 'topic_id'));
        $topics = $this->topics($known);
        // A rule about a topic that is not here is left out: without its topic it would hold the whole file to it.
        $rules = array_values(array_filter(array_reverse($all), static fn (array $rule): bool => self::canWatch($rule) && ($rule['topic_id'] === null || isset($known[$rule['topic_id']]))));
        // A rule that is not in the pack, or has nothing that a code can compare: the relay is told that there is one, never which.
        $silent = count($rules) < count($all) || count($rules) > self::MAX['rules'] || in_array(null, array_column($rules, 'value'), true);
        $promises = $this->promises();
        $open = self::fit($promises, intdiv(self::MAX_BYTES, 4), self::MAX['promises']);
        $names = PackNames::of($file, array_values(array_filter($topics, static fn (array $topic): bool => $topic['kind'] === 'person')),
            $this->known->door->nameForms(), LikelyNames::promised($this->known), $this->known->pages);

        $pack = [
            'pack' => self::FORMAT,
            'version' => $version,
            'workspace_id' => (int) $file->workspace_id,
            'user_id' => (int) $file->user_id,
            'file_id' => $file->id,
            'kind' => $file->kind,
            'them' => Where::of($file),
            'made_at' => $this->known->at(now()),
            'read' => ['done' => $this->known->reading['done'], 'of' => $this->known->reading['of']],
            'money' => (object) $this->money($rules),
            'topics' => [],
            'promises' => $open,
            'names' => array_slice($names, 0, self::MAX['names']),
            'private' => ['rules' => $this->rules(array_slice($rules, 0, self::MAX['rules']))],
            ...($silent ? ['silent_rule' => true] : []),
        ];
        // The topics of the rules have their room first, or a rule would be silent. The order stays one for all.
        $ruled = array_flip(array_column($pack['private']['rules'], 'topic'));
        $first = array_filter($topics, static fn (array $topic): bool => isset($ruled[$topic['id']]));
        $room = self::MAX_BYTES - self::size([...$pack, 'cut' => true]);
        $agreed = AgreedInPack::of($this->known, $known);
        $points = self::inTheirRoom($agreed, min(self::AGREED_BYTES, $room - self::size(self::fit($first, $room, self::MAX['topics']))));
        $pack += $points;
        $kept = self::fit($first + $topics, self::MAX_BYTES - self::size([...$pack, 'cut' => true]), self::MAX['topics']);
        ksort($kept);
        $pack['topics'] = array_values($kept);
        $cut = count($open) < count($promises) || count($names) > self::MAX['names'] || count($rules) > self::MAX['rules'] || count($kept) < count($topics) || $points !== $agreed
            || array_filter($known, static fn (array $topic): bool => max([0, ...array_map(count(...), $topic['words'])]) > self::MAX['words']) !== [];
        $there = array_column($pack['topics'], 'id');
        $heard = array_values(array_filter($pack['private']['rules'], static fn (array $rule): bool => ! isset($rule['topic']) || in_array($rule['topic'], $there, true)));
        if (count($heard) < count($pack['private']['rules'])) {
            // Smaller than the rule that went, so the pack stays under its limit.
            $pack['silent_rule'] = true;
        }
        $pack['private']['rules'] = $heard;
        foreach ($pack['topics'] as $n => $topic) {
            // Of what it holds only what is in this pack too.
            $pack['topics'][$n] = array_filter([...$topic, 'holds' => array_values(array_intersect($topic['holds'] ?? [], $there))], static fn (mixed $part): bool => $part !== []);
        }
        foreach ($points as $list => $lines) {
            $pack[$list] = array_map(static fn (array $line): array => isset($line['topic']) && ! in_array($line['topic'], $there, true) ? array_diff_key($line, ['topic' => 0]) : $line, $lines);
        }

        return array_filter([...$pack, 'cut' => $cut ?: null], static fn (mixed $part): bool => $part !== null);
    }

    /**
     * The topics that are this file's own: one the person made or confirmed, one with a fact that stands, one a rule is
     * about, one about which somebody has to look at a page. Any other was made while a call or a paper was read that is not here any more: it can be about somebody else.
     *
     * @param  array<array-key, string|null>  $ruled  the topics of the rules
     * @return array<string, TopicRow> by id
     */
    private function ofThisFile(array $ruled): array
    {
        $needed = array_flip(array_filter([...array_column($this->known->facts, 'topic_id'), ...array_keys($this->known->look), ...$ruled]));

        return array_filter($this->known->topics, static fn (array $topic): bool => $topic['made_by'] === 'user' || $topic['confirmed_at'] !== null || isset($needed[$topic['id']]));
    }

    /**
     * The topics in the order they were last spoken of or made: what does not fit is the oldest. One that has no fact is
     * there too, so a topic that only a private rule is about looks like any other, and its words are still heard.
     *
     * @param  array<string, TopicRow>  $topics
     * @return list<array<string, mixed>>
     */
    private function topics(array $topics): array
    {
        $said = [];
        foreach ($this->known->facts as $fact) {
            $said[$fact['topic_id'] ?? ''][] = $fact;
        }
        $last = static fn (array $topic): Carbon => $said[$topic['id']][0]['happened_at'] ?? $topic['made_at'];
        usort($topics, static fn (array $a, array $b): int => [$last($b), $b['id']] <=> [$last($a), $a['id']]);

        $words = $this->known->words();

        return array_map(fn (array $topic): array => $this->topic($topic, $said[$topic['id']] ?? [], $words[$topic['id']] ?? []), $topics);
    }

    /**
     * @param  TopicRow  $topic
     * @param  list<FactRow>  $facts  what stands about it, newest first
     * @param  list<FactRow>  $words  that, and another price that waits beside its own
     * @return array<string, mixed>
     */
    private function topic(array $topic, array $facts, array $words): array
    {
        $deal = $this->deal($topic['id']);
        $scope = array_values(array_filter($facts, static fn (array $fact): bool => ($fact['value']['kind'] ?? null) === 'scope'))[0] ?? null;

        return array_filter([
            'id' => $topic['slug'],
            'kind' => $topic['kind'],
            'names' => $topic['names'],
            'words' => array_filter(array_map(static fn (array $words): array => array_slice($words, 0, self::MAX['words']), $topic['words'])),
            'holds' => array_values(array_filter(array_map(fn (string $id): ?string => $this->known->topics[$id]['slug'] ?? null, $topic['holds']))),
            'deal' => $deal,
            'last' => $this->last($words, $deal),
            'change' => AgreedInPack::change($this->known, $topic['id']),
            'apart' => $scope === null || ! $scope['checked'] || ! in_array($scope['value']['value'] ?? null, self::APART, true) ? null : ['how' => $scope['value']['value'], 'proof' => $scope['proof']],
        ], static fn (mixed $part): bool => $part !== null && $part !== []);
    }

    /**
     * The newest word about the value, when that is not the deal: it still helps to know what they talk about, and to answer
     * "What did we say about it?", with how it stood and that it was only "about" so much. Null when the newest word is one
     * this pack cannot hold ("on Thursday", "it is included"): an older value beside it would not be the last word any more.
     *
     * @param  list<FactRow>  $facts  newest first
     * @param  array<string, mixed>|null  $deal
     * @return array<string, mixed>|null
     */
    private function last(array $facts, ?array $deal): ?array
    {
        foreach ($facts as $fact) {
            $value = $fact['value'] ?? [];
            $isOff = OpenPoints::isCalledOff($fact);
            if (! $isOff && (! isset($value['kind']) || ($value['kind'] === 'scope' && in_array($value['value'] ?? null, self::APART, true)))) {
                continue; // Nothing about how much or when.
            }
            if ($fact['id'] === ($deal['fact_id'] ?? null) || (! $isOff && ! in_array($value['kind'], self::LASTING, true))) {
                return null;
            }

            // Nobody has looked at it: only that there is such a word, so that nothing older is taken for the last one.
            if (! $fact['checked']) {
                return array_filter(['status' => $isOff ? 'cancelled' : $fact['status'], 'by' => $fact['said_by'], 'at' => $this->known->at($fact['happened_at'])]);
            }

            return array_filter([
                ...($isOff ? [] : ['value' => Known::value($value), 'soft' => $value['soft'] ?? false, 'tax' => $value['tax'] ?? null]), 'status' => $isOff ? 'cancelled' : $fact['status'],
                'by' => $fact['said_by'], 'at' => $this->known->at($fact['happened_at']), 'proof' => $fact['proof'],
            ]);
        }

        return null;
    }

    /**
     * What both sides agreed, when it is sure (ProjectFacts::deal) and a value that can be compared.
     *
     * @return array<string, mixed>|null
     */
    private function deal(string $topicId): ?array
    {
        $fact = $this->known->deals[$topicId] ?? null;
        $value = $fact['value'] ?? [];
        if ($fact === null || ! in_array($value['kind'] ?? null, self::LASTING, true) || ($value['soft'] ?? false)) {
            return null;
        }

        return array_filter([
            'fact_id' => $fact['id'], 'value' => Known::value($value), 'tax' => $value['tax'] ?? null, 'closed_by' => $fact['closed_by'],
            'at' => $this->known->at($fact['happened_at']), 'proof' => $fact['proof'], ...AgreedInPack::strength($fact),
        ], static fn (mixed $part): bool => $part !== null);
    }

    /** @return list<array<string, mixed>> */
    private function promises(): array
    {
        return array_map(static fn (array $promise): array => array_filter([
            'id' => $promise['id'], 'topic' => $promise['topic']['slug'], 'by' => $promise['by'], 'what' => $promise['topic']['names'],
            'due' => $promise['due'], 'times' => $promise['times'], 'proof' => $promise['proof'],
        ], static fn (mixed $part): bool => $part !== null), $this->known->checkedPromises());
    }

    /**
     * Whether anything said in a call can ever break this rule. "Not below" and "not above" need the number. "Never" needs
     * what it forbids (a kind, with its unit or value when it has one: "in instalments"), or else its topic. Any other rule
     * would stay silent for ever and only look like a guard: it is in no pack, and the person is told so where they write it.
     * The pack says only that there is one (`silent_rule`), so that nothing the person types in a call goes to a model.
     *
     * @param  array{op: string, topic_id?: string|null, value?: array<string, mixed>|null, ...}  $rule
     */
    public static function canWatch(array $rule): bool
    {
        $value = $rule['value'] ?? [];

        return $rule['op'] === 'never' ? isset($value['kind']) || isset($rule['topic_id'])
            : isset($value['value']) && in_array($value['kind'] ?? null, self::LASTING, true);
    }

    /**
     * The person's own rules, for code only: never for a model, a sentence, a page or a log.
     *
     * @param  list<RuleRow>  $rules
     * @return list<array<string, mixed>>
     */
    private function rules(array $rules): array
    {
        return array_map(fn (array $rule): array => array_filter([
            'id' => $rule['id'], 'topic' => $this->known->topics[$rule['topic_id'] ?? '']['slug'] ?? null, 'kind' => $rule['kind'], 'op' => $rule['op'],
            'value' => $rule['value'] === null ? null : Known::value($rule['value']), 'text' => $rule['text'],
        ], static fn (mixed $part): bool => $part !== null), $rules);
    }

    /**
     * Which money a word means in this project: "riyals" are the ones whose code stands in it, when that is only one. A
     * number without a money word (`bare`) is in the money of all the others, when they have the same. What was agreed, said
     * in a call or set as a rule decides. The money of a paper or a web page counts only while none of those names a code: one
     * line in the price list of the other side would silence the person's own rule else. What nobody has looked at names none.
     *
     * @param  list<RuleRow>  $rules
     * @return array<string, string>
     */
    private function money(array $rules): array
    {
        $checked = array_filter($this->known->facts, static fn (array $fact): bool => $fact['checked']);
        $said = array_filter($checked, static fn (array $fact): bool => ! in_array($fact['source']['type'], ['document', 'web'], true));
        $units = self::moneyOf([...$rules, ...array_values($this->known->deals), ...array_values($said)]);
        if (array_intersect($units, array_column(Book::data()['units']['same_currency'], 1)) === []) {
            $units += self::moneyOf(array_values($checked));
        }
        $codes = [];
        foreach (Book::data()['units']['same_currency'] as [$word, $code]) {
            if (isset($units[$code])) {
                $codes[$word][] = $code;
            }
        }
        $money = array_map(static fn (array $of): string => $of[0], array_filter($codes, static fn (array $of): bool => count($of) === 1));
        $all = array_unique(array_map(static fn (string $unit): string => $money[$unit] ?? $unit, array_values($units)));

        return count($all) === 1 ? ['bare' => $all[0], ...$money] : $money;
    }

    /**
     * @param  list<array{value: array<string, mixed>|null, ...}>  $of  facts or rules
     * @return array<string, string> the money their amounts are in, each once
     */
    private static function moneyOf(array $of): array
    {
        $units = array_map(static fn (array $one): ?string => ($one['value']['kind'] ?? null) === 'amount' ? $one['value']['unit'] ?? null : null, $of);
        $units = array_values(array_filter($units, is_string(...)));

        return array_combine($units, $units);
    }

    /**
     * Of each of these lists what fits into so many bytes, all together; the first list has its room first.
     *
     * @param  array<string, list<array<string, mixed>>>  $lists
     * @return array<string, list<array<string, mixed>>>
     */
    private static function inTheirRoom(array $lists, int $bytes): array
    {
        $fits = [];
        foreach ($lists as $name => $list) {
            // Its name and its brackets need room as well.
            $some = array_values(self::fit($list, $bytes - self::size([$name => []]) - 1, self::MAX['agreed']));
            if ($some !== []) {
                $fits[$name] = $some;
                $bytes -= self::size([$name => $some]) + 1;
            }
        }

        return $fits;
    }

    /**
     * The first of [$parts] that fit into so many bytes and are not more than [$most].
     *
     * @template TPart of array
     *
     * @param  array<int, TPart>  $parts
     * @return array<int, TPart> with their keys
     */
    private static function fit(array $parts, int $bytes, int $most): array
    {
        $fits = [];
        foreach ($parts as $key => $part) {
            $bytes -= self::size($part) + 1;
            if ($bytes < 0 || count($fits) === $most) {
                break;
            }
            $fits[$key] = $part;
        }

        return $fits;
    }

    /** @param  array<array-key, mixed>  $part */
    private static function size(array $part): int
    {
        return strlen(json_encode($part, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
