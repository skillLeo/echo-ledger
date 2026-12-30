<?php

declare(strict_types=1);

namespace App\Services\Madad\Pack;

use App\Models\Client;
use App\Services\Madad\ProjectFacts;
use App\Stt\KeytermPolicy;

/**
 * The names an engine is told before it hears a call: of this project only, and never more than MOST in one request
 * (demand D-23), the ones that are likeliest to be said.
 *
 * @phpstan-import-type Name from PackNames
 */
final class LikelyNames
{
    /** An engine that waits for more hears them where nobody said them. */
    public const MOST = 100;

    /** @return list<Name> every name of [$file], the likeliest first (PackNames) */
    public static function all(Client $file): array
    {
        $door = ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id);
        $people = array_values(array_filter($door->topics(), static fn (array $topic): bool => $topic['kind'] === 'person'));
        usort($people, static fn (array $a, array $b): int => [$b['made_at'], $b['id']] <=> [$a['made_at'], $a['id']]);
        $people = array_map(static fn (array $topic): array => ['id' => $topic['slug'], 'names' => $topic['names']], $people);
        $forms = $door->nameForms();
        $agreed = $door->agreedPages();
        $names = PackNames::of($file, $people, $forms, agreed: $agreed);

        // Whom a promise names matters only when not all of them fit; the facts are many, and a call waits for this.
        return count($names) <= self::MOST ? $names : PackNames::of($file, $people, $forms, self::promised(Known::of($file)), $agreed);
    }

    /**
     * What the open promises are about: the words of their proof, and the names of their topics.
     *
     * @return list<string>
     */
    public static function promised(Known $known): array
    {
        $said = [];
        foreach ($known->promises() as $promise) {
            array_push($said, ...array_values($promise['topic']['names']), ...array_column($promise['proof'], 'quote'));
        }

        return array_values(array_filter($said, 'is_string'));
    }

    /**
     * What one stream is told: each name in the letters of the language it hears, and how to write it in the language of the
     * captions. While nobody has said which language it is, a name goes as it was typed, and in its other alphabets after
     * all the others. A name without a form stays as it is: a name is never translated.
     *
     * @param  list<Name>  $names  of the project, the likeliest first
     * @param  list<string>  $more  words without other alphabets, after them
     * @param  int  $chars  how many letters the engine takes: each term counts as itself, and with its two sides
     * @return list<array{source: string, target: string}>
     */
    public static function heard(array $names, array $more, ?string $speaks, string $into, int $chars): array
    {
        $first = $others = $known = [];
        foreach ($names as $name) {
            $words = PackNames::words($name);
            // The vocabulary brings the same people once more, as they were typed: "Khalid" beside "خالد".
            $known += array_flip(array_map(mb_strtolower(...), array_values($words)));
            $own = $words[$speaks ?? ''] ?? PackNames::typed($name);
            $first[] = ['source' => $own, 'target' => $words[$into] ?? $own];
            foreach ($speaks === null ? $words : [] as $word) {
                $others[] = ['source' => $word, 'target' => $words[$into] ?? $word];
            }
        }
        $more = array_filter($more, static fn (string $word): bool => ! isset($known[mb_strtolower($word)]));
        $told = [];
        foreach ([...$first, ...array_map(static fn (string $word): array => ['source' => $word, 'target' => $word], $more), ...$others] as $term) {
            $key = mb_strtolower($term['source']);
            $chars -= isset($told[$key]) || ! self::fits($term) ? 0 : 2 * mb_strlen($term['source']) + mb_strlen($term['target']);
            if (count($told) === self::MOST || $chars < 0) {
                break;
            }
            if (! isset($told[$key]) && self::fits($term)) {
                $told[$key] = $term;
            }
        }

        return array_values($told);
    }

    /**
     * [$words], the vocabulary today's captions know, without what the person noted behind the name of a contact of [$file],
     * and without addresses.
     *
     * @param  list<string>  $words
     * @return list<string>
     */
    public static function besides(?Client $file, array $words): array
    {
        $contacts = $file?->contacts()->orderBy('id')->pluck('name')->all() ?? [];
        // "Omar 0500000000" is no name for `all`, and "Omar" is one here.
        $words = [...KeytermPolicy::forEngines(array_map(PackNames::withoutNote(...), $contacts)), ...array_diff($words, KeytermPolicy::forEngines($contacts))];

        return array_values(array_filter($words, static fn (string $word): bool => ! PackNames::isAddress($word)));
    }

    /**
     * No engine takes a longer one, and none may be told a number, a day, a month or a price (KeytermPolicy), on neither side:
     * the other alphabet can write one where this one has none. Such a pair does not go at all, as nobody knows which words of
     * the two belong together.
     *
     * @param  array{source: string, target: string}  $term
     */
    private static function fits(array $term): bool
    {
        $sides = [$term['source'], $term['target']];

        return mb_strlen($sides[0]) <= KeytermPolicy::MAX_CHARS && count(explode(' ', $sides[0])) <= KeytermPolicy::MAX_WORDS
            && KeytermPolicy::forEngines($sides) === KeytermPolicy::sanitize($sides);
    }
}
