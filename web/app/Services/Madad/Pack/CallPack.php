<?php

declare(strict_types=1);

namespace App\Services\Madad\Pack;

use App\Models\Client;
use App\Services\Madad\KeyFacts\Book;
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
    public const FORMAT = '1.1';

    private const MAX_BYTES = 256 * 1024;

    private const MAX = ['topics' => 200, 'words' => 20, 'names' => 400, 'promises' => 100, 'rules' => 50];

    /** The values a later call can be compared with. "Tomorrow" and "Thursday" mean another day by then. */
    private const LASTING = ['amount', 'percent', 'number', 'duration', 'date', 'month', 'time'];

    private const APART = ['own_price', 'not_included'];

    private function __construct(private Known $known) {}

    /** @return array<string, mixed> */
    public static function of(Client $file): array
    {
        return (new self(Known::of($file)))->make($file);
    }

    /** @return array<string, mixed> */
    private function make(Client $file): array
    {
        $topics = $this->topics();
        $rules = array_values(array_filter(array_reverse($this->known->door->privateRules()), self::canWatch(...)));
        $promises = $this->promises();
        $names = PackNames::of($file, array_values(array_filter($topics, static fn (array $topic): bool => $topic['kind'] === 'person')),
            $this->known->door->nameForms(), LikelyNames::promised($this->known));

        $pack = [
            'pack' => self::FORMAT,
            // A later pack has a higher one: when two answers cross on the way, the relay keeps the newer.
            'version' => (int) now()->getTimestampMs(),
            'workspace_id' => (int) $file->workspace_id,
            'user_id' => (int) $file->user_id,
            'file_id' => $file->id,
            'kind' => $file->kind,
            'them' => Where::of($file),
            'made_at' => $this->known->at(now()),
            'read' => ['done' => $this->known->reading['done'], 'of' => $this->known->reading['of']],
            'money' => (object) $this->money(),
            'topics' => [],
            'promises' => array_slice($promises, 0, self::MAX['promises']),
            'names' => array_slice($names, 0, self::MAX['names']),
            'private' => ['rules' => $this->rules(array_slice($rules, 0, self::MAX['rules']))],
        ];
        $cut = count($promises) > self::MAX['promises'] || count($names) > self::MAX['names'] || count($rules) > self::MAX['rules']
            || array_filter($this->known->topics, static fn (array $topic): bool => max([0, ...array_map(count(...), $topic['words'])]) > self::MAX['words']) !== [];
        $room = self::MAX_BYTES - self::size([...$pack, 'cut' => true]);
        foreach ($topics as $topic) {
            $room -= self::size($topic) + 1;
            if ($room < 0 || count($pack['topics']) === self::MAX['topics']) {
                $cut = true;
                break;
            }
            $pack['topics'][] = $topic;
        }
        $there = array_column($pack['topics'], 'id');
        foreach ($pack['topics'] as $n => $topic) {
            // Of what it holds only what is in this pack too.
            $pack['topics'][$n] = array_filter([...$topic, 'holds' => array_values(array_intersect($topic['holds'] ?? [], $there))], static fn (mixed $part): bool => $part !== []);
        }

        return array_filter([...$pack, 'cut' => $cut ?: null], static fn (mixed $part): bool => $part !== null);
    }

    /**
     * Every topic of the project, also one that has no fact, in the order they were last spoken of or made: what does not
     * fit is the oldest. So a topic that is there for a private rule looks like any other, and its words are still heard.
     *
     * @return list<array<string, mixed>>
     */
    private function topics(): array
    {
        $said = [];
        foreach ($this->known->facts as $fact) {
            $said[$fact['topic_id'] ?? ''][] = $fact;
        }
        $topics = array_values($this->known->topics);
        $last = static fn (array $topic): Carbon => $said[$topic['id']][0]['happened_at'] ?? $topic['made_at'];
        usort($topics, static fn (array $a, array $b): int => [$last($b), $b['id']] <=> [$last($a), $a['id']]);

        return array_map(fn (array $topic): array => $this->topic($topic, $said[$topic['id']] ?? []), $topics);
    }

    /**
     * @param  TopicRow  $topic
     * @param  list<FactRow>  $facts  what stands about it, newest first
     * @return array<string, mixed>
     */
    private function topic(array $topic, array $facts): array
    {
        $deal = $this->deal($topic['id']);
        $lasts = static fn (array $fact): bool => in_array($fact['value']['kind'] ?? null, self::LASTING, true);
        // That it was called off is the newest word about a value too, also without a number.
        $newest = array_values(array_filter($facts, static fn (array $fact): bool => $lasts($fact) || $fact['status'] === 'cancelled'))[0] ?? null;
        $scope = array_values(array_filter($facts, static fn (array $fact): bool => ($fact['value']['kind'] ?? null) === 'scope'))[0] ?? null;

        return array_filter([
            'id' => $topic['slug'],
            'kind' => $topic['kind'],
            'names' => $topic['names'],
            'words' => array_filter(array_map(static fn (array $words): array => array_slice($words, 0, self::MAX['words']), $topic['words'])),
            'holds' => array_values(array_filter(array_map(fn (string $id): ?string => $this->known->topics[$id]['slug'] ?? null, $topic['holds']))),
            'deal' => $deal,
            // Where no value is sure enough to be the deal, the newest one that was said still helps to know what they talk about,
            // and to answer "What did we say about it?": with how it stood, and that it was only "about" so much.
            'last' => $newest === null || $newest['id'] === ($deal['fact_id'] ?? null) ? null : array_filter([
                'value' => $lasts($newest) ? Known::value($newest['value']) : null, 'soft' => $newest['value']['soft'] ?? false, 'tax' => $newest['value']['tax'] ?? null, 'status' => $newest['status'],
                'by' => $newest['said_by'], 'at' => $this->known->at($newest['happened_at']), 'proof' => $newest['proof'],
            ]),
            'apart' => $scope === null || ! in_array($scope['value']['value'] ?? null, self::APART, true) ? null : ['how' => $scope['value']['value'], 'proof' => $scope['proof']],
        ], static fn (mixed $part): bool => $part !== null && $part !== []);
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
            'at' => $this->known->at($fact['happened_at']), 'proof' => $fact['proof'],
        ], static fn (mixed $part): bool => $part !== null);
    }

    /** @return list<array<string, mixed>> */
    private function promises(): array
    {
        return array_map(static fn (array $promise): array => array_filter([
            'id' => $promise['id'], 'topic' => $promise['topic']['slug'], 'by' => $promise['by'], 'what' => $promise['topic']['names'],
            'due' => $promise['due'], 'times' => $promise['times'], 'proof' => $promise['proof'],
        ], static fn (mixed $part): bool => $part !== null), $this->known->promises());
    }

    /**
     * Whether anything said in a call can ever break this rule. "Not below" and "not above" need the number. "Never" needs
     * what it forbids (a kind, with its unit or value when it has one: "in instalments"), or else its topic. Any other rule
     * would stay silent for ever and only look like a guard: it is in no pack, and the person is told so where they write it.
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
     * number without a money word (`bare`) is in the money of all the others, when they have the same.
     *
     * @return array<string, string>
     */
    private function money(): array
    {
        $units = [];
        foreach ($this->known->facts as $fact) {
            if (($fact['value']['kind'] ?? null) === 'amount' && isset($fact['value']['unit'])) {
                $units[$fact['value']['unit']] = $fact['value']['unit'];
            }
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

    /** @param  array<array-key, mixed>  $part */
    private static function size(array $part): int
    {
        return strlen(json_encode($part, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
