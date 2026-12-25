<?php

declare(strict_types=1);

namespace App\Services\Madad\Pack;

use App\Models\CaptureSession;
use App\Models\Client;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Titles\GenericTitles;

/**
 * The people, companies and products of one project, for the engines that write down a call. Never a name with a number
 * in it, also not as a word: an engine that waits for "fifty" hears it.
 *
 * An engine takes only so many, so they stand in the order in which they are likely to be said: the people and the company
 * of the file, who spoke in its last calls, whom an open promise names, the people it remembers, its vocabulary. The person's
 * own rules move no name: the order would tell that there is one.
 *
 * @phpstan-type Name array{id: string, kind: string, en?: string, ar?: string, ur?: string}
 */
final class PackNames
{
    /** The kinds of the number reader that are a number. */
    private const NUMBERS = ['amount', 'number', 'percent', 'duration', 'date', 'time', 'code'];

    /** What the name of a project of each kind is. */
    private const FILE_IS = ['project' => 'product', 'interview' => 'person'];

    /** So many contacts stand at the head. A project with more has a list of people, and most of them are not in the call. */
    private const FIRST_CONTACTS = 20;

    /** Who spoke in so many of the last calls stands before the others. */
    private const LAST_CALLS = 3;

    /**
     * @param  list<array{id: string, names: array<string, string>, ...}>  $people  topics of the kind person, with their names
     * @param  array<string, array<string, string>>  $forms  names in the other alphabets, by NameForms::idOf
     * @param  list<string>  $promised  what open promises are about, in any language
     * @return list<Name> what was typed stands first in each, then the same name in the other alphabets
     */
    public static function of(Client $file, array $people, array $forms = [], array $promised = []): array
    {
        $contacts = array_map(static fn ($contact): ?array => self::name("n-c{$contact->id}", 'person', $contact->name, $contact->language), $file->contacts()->orderBy('id')->get()->all());
        $parts = preg_split('/\s+[·|–—-]\s+|[,،]\s*/u', $file->name) ?: [];
        $names = [
            ...array_slice($contacts, 0, self::FIRST_CONTACTS),
            // "James · Harbor Foods": the person, then the company.
            ...array_map(static fn (int $n, string $part): ?array => self::name("n-f{$n}",
                self::FILE_IS[$file->kind] ?? ($n === 0 && count($parts) > 1 ? 'person' : 'company'), $part), array_keys($parts), $parts),
            ...self::numbered('n-l', self::spoke($file)),
        ];
        $later = [
            ...array_map(static fn (array $topic): array => ['id' => "n-{$topic['id']}", 'kind' => 'person', ...array_filter($topic['names'], self::isSafe(...))], $people),
            ...array_slice($contacts, self::FIRST_CONTACTS),
            ...self::numbered('n-s', array_values($file->speaker_names ?? [])),
            ...array_map(static fn ($term): ?array => self::name("n-k{$term->id}", 'product', $term->term), $file->keyterms()->orderBy('id')->get()->all()),
        ];
        $said = array_map(self::plain(...), $promised);
        $isPromised = static fn (?array $name): bool => array_filter(self::words($name ?? []), static fn (string $word): bool => array_filter($said, static fn (string $text): bool => str_contains($text, self::plain($word))) !== []) !== [];

        return self::once([...$names, ...array_filter($later, $isPromised), ...$later], $forms);
    }

    /**
     * Each name once, at its first place, with every alphabet it is known in.
     *
     * @param  array<array-key, Name|null>  $names
     * @param  array<string, array<string, string>>  $forms
     * @return list<Name>
     */
    private static function once(array $names, array $forms): array
    {
        $kept = $places = [];
        foreach ($names as $name) {
            $words = self::words($name ?? []);
            if ($name === null || $words === []) {
                continue;
            }
            $name += $forms[NameForms::idOf(self::typed($name))] ?? [];
            $words = self::folded($name);
            $there = array_unique(array_values(array_intersect_key($places, array_flip($words))));
            sort($there);
            // "Khalid" and "خالد" stood there as two contacts: a name in both alphabets shows that they are one. "Khaled" stays
            // beside "Khalid", though both are "خالد": each is how somebody writes it.
            $at = null;
            foreach ($there as $other) {
                $both = self::folded($kept[$other]);
                if (array_diff_assoc(array_intersect_key($both, $words), $words) !== []) {
                    continue;
                }
                $name = $at === null ? $kept[$other] + $name : $name + $kept[$other];
                $words += $both;
                unset($kept[$other]);
                $at ??= $other;
                $places = array_map(static fn (int $place): int => $place === $other ? $at : $place, $places);
            }
            if ($at !== null || array_diff_key(array_flip($words), $places) !== []) {
                $at ??= count($places);
                $kept[$at] = $name;
                $places += array_fill_keys(array_values($words), $at);
            }
        }
        ksort($kept);

        return array_values($kept);
    }

    /**
     * @param  array<string, string>  $name
     * @return array<string, string> its words by language, as they are compared
     */
    private static function folded(array $name): array
    {
        return array_map(static fn (string $word): string => Text::fold($word, KeyFacts::guessLang($word)), self::words($name));
    }

    /**
     * Who spoke in the last calls of the project, the newest first, as far as they have a name.
     *
     * @return list<string>
     */
    private static function spoke(Client $file): array
    {
        $calls = CaptureSession::acrossPeople()->where(['client_id' => $file->id, 'workspace_id' => $file->workspace_id, 'user_id' => $file->user_id])
            ->latest('started_at')->limit(self::LAST_CALLS)->get(['id', 'caller_name', 'speaker_names']);
        $names = $calls->flatMap(static fn (CaptureSession $call): array => [$call->caller_name, ...array_values($call->speaker_names ?? [])])->all();

        return array_values(array_filter($names, static fn (mixed $name): bool => is_string($name) && ! GenericTitles::namesNobody(trim($name))));
    }

    /**
     * @param  list<mixed>  $names
     * @return list<Name|null>
     */
    private static function numbered(string $id, array $names): array
    {
        return array_map(static fn (int $n, mixed $name): ?array => self::name($id.$n, 'person', $name), array_keys($names), $names);
    }

    /** @return Name|null */
    private static function name(string $id, string $kind, mixed $text, ?string $language = null): ?array
    {
        $text = is_string($text) ? trim($text) : '';
        if ($text === '' || ! self::isSafe($text)) {
            return null;
        }
        $script = preg_match('/\p{Arabic}/u', $text) !== 1 ? 'en' : ($language === 'ur' || KeyFacts::guessLang($text) === 'ur' ? 'ur' : 'ar');

        return ['id' => $id, 'kind' => $kind, $script => $text];
    }

    /**
     * @param  array<string, string>  $name
     * @return array<string, string> by language, what was typed first
     */
    public static function words(array $name): array
    {
        return array_diff_key($name, ['id' => 0, 'kind' => 0]);
    }

    /** @param  array<string, string>  $name */
    public static function typed(array $name): string
    {
        return (string) (array_values(self::words($name))[0] ?? '');
    }

    /** [$text] with a space around each word, to look for a whole name in it. */
    private static function plain(string $text): string
    {
        return ' '.trim((string) preg_replace('/[^\p{L}\p{M}]+/u', ' ', Text::fold($text, KeyFacts::guessLang($text)))).' ';
    }

    public static function isSafe(string $name): bool
    {
        return preg_match('/\p{N}/u', $name) !== 1
            && array_filter(KeyFacts::read($name), static fn ($fact): bool => in_array($fact->kind, self::NUMBERS, true)) === [];
    }
}
