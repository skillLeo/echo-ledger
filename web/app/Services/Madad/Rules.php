<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Exceptions\ApiError;
use App\Models\Client;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\Pack\CallPack;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "Your rules" of one file ("not below 4,500 SAR"): the only way to them for the apps (docs/MADAD_API.md, MM-15a) and the
 * website's tab. A rule comes from the words its person typed and from nothing else. Code reads the number in them, and
 * what is not clear is asked, never guessed. The words and the number go into no log, no error and no request to a model.
 *
 * @phpstan-type Typed array{text: string, op?: string|null, kind?: string|null, topic_id?: string|null, language?: string|null}
 * @phpstan-type Value array<string, int|float|string>
 * @phpstan-type Understood array{kind: string|null, op: string|null, value: Value|null, language: string, problem: string|null, which_money: bool}
 * @phpstan-type Shown array{id: string, topic_id: string|null, kind: string, op: string, value: array<string, mixed>|null, text: string, language: string|null, private: bool, watched: bool, updated_at: string}
 */
final readonly class Rules
{
    public const OPS = ['at_least', 'at_most', 'never'];

    public const KINDS = ['price', 'payment', 'date', 'scope', 'quantity', 'person', 'place', 'promise', 'condition', 'other'];

    public const LANGUAGES = ['en', 'ar', 'ur', 'ur-Latn'];

    /** The reader that read the number, kept with the rule as with a fact. */
    private const READER = 'kf-1';

    /** What a limit can be: the kinds two values can be compared in (docs/MADAD_PACK.md, 5). */
    private const LIMITS = ['amount', 'percent', 'number', 'duration', 'date', 'month'];

    /** What a rule with `never` may name besides: "never on a Friday". */
    private const NAMED = [...self::LIMITS, 'weekday', 'time'];

    /** Kinds of a rule whose bare number is money. */
    private const MONEY = ['price', 'payment'];

    /** What a value is about when the person did not pick it. Not for a percent (a discount, a first payment), a bare number (pages, money) or how long. */
    private const KIND_OF = ['amount' => 'price', 'date' => 'date', 'month' => 'date', 'weekday' => 'date', 'time' => 'date'];

    private const PROBLEMS = [
        'rule_needs_number' => 'Write one number, for example 4,500 SAR, 10% or 2 weeks.',
        'rule_one_number' => 'Write one clear number only, for example 4,500 SAR.',
        'rule_needs_money' => 'Write the currency too, for example 4,500 SAR.',
    ];

    private function __construct(private ProjectFacts $door) {}

    /** The rules of [$file], for its own person only: the caller has checked who asks. */
    public static function of(Client $file): self
    {
        return new self(ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id));
    }

    /**
     * What a typed rule may be made of, for every door that takes one. [$saves] is false where only its meaning is asked.
     *
     * @return array<string, list<mixed>>
     */
    public static function fields(bool $saves = true): array
    {
        return [
            // One line of words: control characters are no words a person typed.
            'text' => ['required', 'string', 'max:'.config('madad.MM-15a.letters'), static function (string $field, mixed $value, Closure $fail): void {
                if (is_string($value) && preg_match('/\p{Cc}/u', $value) !== 0) {
                    $fail('validation.regex')->translate();
                }
            }],
            'op' => [$saves ? 'required' : 'nullable', Rule::in(self::OPS)],
            'kind' => [$saves ? 'required_without:topic_id' : 'nullable', 'nullable', Rule::in(self::KINDS)],
            'topic_id' => ['nullable', 'string', 'max:26'],
            'language' => ['nullable', Rule::in(self::LANGUAGES)],
        ];
    }

    /** @return list<Shown> in the order they were added */
    public function all(): array
    {
        return array_map(static fn (array $rule): array => [
            'id' => $rule['id'],
            'topic_id' => $rule['topic_id'],
            'kind' => $rule['kind'],
            'op' => $rule['op'],
            'value' => $rule['value'],
            'text' => $rule['text'],
            'language' => $rule['language'],
            'private' => $rule['private'],
            'watched' => CallPack::canWatch($rule),
            'updated_at' => $rule['updated_at']->toIso8601String(),
        ], $this->door->privateRules());
    }

    /**
     * What Madad understands of the words, before anything is saved: the screen says "Not below 4,500 SAR" from it. `kind`
     * and `op` are the ones picked, else what the words say for sure, else null: then the person picks. `watched` is false
     * when no call could ever break the rule ("never in instalments", about no topic): the screen says so before it is saved.
     *
     * @param  Typed  $typed
     * @return array{kind: string|null, op: string|null, value: Value|null, language: string, which_money: bool, watched: bool|null}
     */
    public function readBack(array $typed): array
    {
        $read = $this->understand($typed);
        if ($read['problem'] !== null) {
            throw self::problem($read['problem']);
        }
        unset($read['problem']);
        $rule = ['op' => $read['op'], 'topic_id' => $typed['topic_id'] ?? null, 'value' => $read['value']];

        return [...$read, 'watched' => $rule['op'] === null ? null : CallPack::canWatch($rule)];
    }

    /**
     * @param  Typed  $typed  with `op`, and with `kind` or a topic
     * @return Shown
     */
    public function add(array $typed): array
    {
        $most = (int) config('madad.MM-15a.rules');
        $id = $this->door->addRule($this->row($typed), $most)
            ?? throw new ApiError(422, 'rules_full', 'This file has :count rules, and that is the most. Delete one first.', values: ['count' => $most]);

        return $this->one($id);
    }

    /**
     * The same place in the list with new words; the old ones are gone. [$seen] is the `updated_at` the screen had: when
     * the rule was changed since, nothing happens.
     *
     * @param  Typed  $typed
     * @return Shown
     */
    public function change(string $id, array $typed, Carbon $seen): array
    {
        $this->one($id);
        if (! $this->door->changeRule($id, $this->row($typed), $seen)) {
            throw new ApiError(409, 'rule_changed', 'This rule was changed somewhere else meanwhile. Look at it again.');
        }

        return $this->one($id);
    }

    /** Really gone: no copy is kept for an Undo, the screen adds the words again. */
    public function remove(string $id): void
    {
        $this->one($id);
        $this->door->removeRule($id);
    }

    /**
     * What the typed words say. Pure: it reads and saves nothing.
     *
     * @param  array<string, string>  $money  which money a word means in this file ({@see money()})
     * @return Understood
     */
    public static function read(string $text, ?string $op = null, ?string $kind = null, ?string $language = null, array $money = []): array
    {
        $language ??= KeyFacts::guessLang($text);
        $facts = KeyFacts::read($text, $language);
        $op ??= self::opOf($text, $language, $facts);
        $found = self::different(array_values(array_filter($facts, static fn (Fact $f): bool => in_array($f->kind, $op === 'never' ? self::NAMED : self::LIMITS, true))));
        $said = ['kind' => $kind, 'op' => $op, 'value' => null, 'language' => $language, 'problem' => null, 'which_money' => false];
        $clear = count($found) === 1 && $found[0]->also === [] && $found[0]->twoMeanings === [];
        if (! $clear) {
            // "Never in instalments" needs no number, and one that is not clear is no limit there: the words stay.
            return ['problem' => $op === 'never' || $op === null ? null : ($found === [] ? 'rule_needs_number' : 'rule_one_number')] + $said;
        }

        [$of, $value, $unit] = $found[0]->row();
        $kind ??= self::KIND_OF[$of] ?? null;
        $said['kind'] = $kind;
        if ($of === 'number' && in_array($kind, self::MONEY, true)) {
            if (! isset($money['bare'])) {
                return ['problem' => $op === 'never' || $op === null ? null : 'rule_needs_money'] + $said;
            }
            [$of, $unit] = ['amount', $money['bare']];
        }
        if ($of === 'amount' && $unit !== null) {
            $unit = $money[$unit] ?? $unit;
            $said['which_money'] = in_array($unit, self::moneyWords(), true);
        }
        $per = self::per($facts);

        return ['value' => array_filter(['kind' => $of, 'value' => $value, 'unit' => $unit, 'per' => $per], static fn (mixed $part): bool => $part !== null)] + $said;
    }

    /**
     * Which money a word means in a file that has these [$units] (codes and plain names): "riyals" are the ones whose code
     * stands in it, when that is only one. `bare`, a number without a money word, is in the money of all the others, when
     * they have the same.
     *
     * @param  list<string>  $units
     * @return array<string, string>
     */
    public static function money(array $units): array
    {
        $codes = [];
        foreach (Book::data()['units']['same_currency'] as [$word, $code]) {
            if (in_array($code, $units, true)) {
                $codes[$word][] = $code;
            }
        }
        $money = array_map(static fn (array $of): string => $of[0], array_filter($codes, static fn (array $of): bool => count($of) === 1));
        $all = array_values(array_unique(array_map(static fn (string $unit): string => $money[$unit] ?? $unit, $units)));

        return count($all) === 1 ? ['bare' => $all[0], ...$money] : $money;
    }

    /**
     * @param  Typed  $typed
     * @return Understood
     */
    private function understand(array $typed): array
    {
        $kind = $typed['kind'] ?? null;
        if (isset($typed['topic_id'])) {
            $topic = array_column($this->door->topics(), null, 'id')[$typed['topic_id']] ?? throw new NotFoundHttpException;
            $kind ??= $topic['kind'];
        }
        $units = [];
        foreach ($this->door->facts() as $fact) {
            // What nobody has looked at names no money for a rule: the person is asked which one it is.
            if ($fact['checked'] && ($fact['value']['kind'] ?? null) === 'amount' && is_string($fact['value']['unit'] ?? null)) {
                $units[$fact['value']['unit']] = true;
            }
        }

        return self::read($typed['text'], $typed['op'] ?? null, $kind, $typed['language'] ?? null, self::money(array_keys($units)));
    }

    /**
     * The whole rule as it is saved, so no old number can stand beside new words.
     *
     * @param  Typed  $typed
     * @return array{kind: string, op: string, text: string, value: Value|null, topic_id: string|null, language: string|null, reader: string|null}
     */
    private function row(array $typed): array
    {
        $read = $this->understand($typed);
        if ($read['problem'] !== null) {
            throw self::problem($read['problem']);
        }

        return ['kind' => $read['kind'] ?? 'other', 'op' => $read['op'] ?? 'never', 'text' => $typed['text'], 'value' => $read['value'],
            'topic_id' => $typed['topic_id'] ?? null, 'language' => $read['language'], 'reader' => $read['value'] === null ? null : self::READER];
    }

    /** @return Shown */
    private function one(string $id): array
    {
        return array_column($this->all(), null, 'id')[$id] ?? throw new NotFoundHttpException;
    }

    private static function problem(string $code): ApiError
    {
        return new ApiError(422, $code, self::PROBLEMS[$code]);
    }

    /**
     * The op the words say for sure, else null. Some words say it alone ("at least"), some only with a "not" ("not below").
     *
     * @param  list<Fact>  $facts
     */
    private static function opOf(string $text, string $language, array $facts): ?string
    {
        $line = ' '.implode(' ', array_column(Text::tokens($text, $language), 'word')).' ';
        $has = static fn (string $word): bool => str_contains($line, ' '.implode(' ', array_column(Text::tokens($word, $language), 'word')).' ');
        $not = array_filter($facts, static fn (Fact $f): bool => $f->kind === 'not') !== [];
        $number = array_filter($facts, static fn (Fact $f): bool => in_array($f->kind, self::LIMITS, true)) !== [];
        $says = [];
        foreach (config('madad.MM-15a.op_words') as $op => ['alone' => $alone, 'with_not' => $withNot]) {
            if (array_any($alone, $has)) {
                $says[$op] = true;
            } elseif ($not && array_any($withNot, $has)) {
                // "Never more than two rounds", with a number the reader did not find: not sure, so the person picks.
                $says[$number ? $op : 'unsure'] = true;
            }
        }
        if ($says !== []) {
            return count($says) === 1 && ! isset($says['unsure']) ? array_key_first($says) : null;
        }

        // A "not" and no number: "no work before the first payment". With a number it could be a limit.
        return $not && ! $number ? 'never' : null;
    }

    /**
     * Without the ones that say the same again: "4,500 riyals (four thousand five hundred riyals)".
     *
     * @param  list<Fact>  $facts
     * @return list<Fact>
     */
    private static function different(array $facts): array
    {
        $out = [];
        foreach ($facts as $fact) {
            foreach ($out as $one) {
                if ($one->row() === $fact->row()) {
                    continue 2;
                }
            }
            $out[] = $fact;
        }

        return $out;
    }

    /** @param  list<Fact>  $facts */
    private static function per(array $facts): ?string
    {
        $per = array_values(array_unique(array_map(static fn (Fact $f): string => (string) $f->value, array_filter($facts, static fn (Fact $f): bool => $f->kind === 'per'))));

        return count($per) === 1 ? $per[0] : null;
    }

    /** @return list<string> the money words more than one country has: "riyal" */
    private static function moneyWords(): array
    {
        $codes = [];
        foreach (Book::data()['units']['same_currency'] as [$word, $code]) {
            $codes[$word][] = $code;
        }

        return array_keys(array_filter($codes, static fn (array $of): bool => count($of) > 1));
    }
}
