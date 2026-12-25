<?php

declare(strict_types=1);

namespace App\Services\Madad\Pack;

use App\Models\Client;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;

/**
 * The people, companies and products of one project, for the engines that write down a call. Never a name with a number
 * in it, also not as a word: an engine that waits for "fifty" hears it.
 */
final class PackNames
{
    /** The kinds of the number reader that are a number. */
    private const NUMBERS = ['amount', 'number', 'percent', 'duration', 'date', 'time', 'code'];

    /** What the name of a project of each kind is. */
    private const FILE_IS = ['project' => 'product', 'interview' => 'person'];

    /**
     * @param  list<array{id: string, names: array<string, string>}>  $people  topics of the kind person, with their names
     * @return list<array{id: string, kind: string, en?: string, ar?: string, ur?: string}>
     */
    public static function of(Client $file, array $people): array
    {
        $names = [];
        foreach ($file->contacts()->orderBy('id')->get() as $contact) {
            $names[] = self::name("n-c{$contact->id}", 'person', $contact->name, $contact->language);
        }
        $parts = preg_split('/\s+[·|–—-]\s+|[,،]\s*/u', $file->name) ?: [];
        foreach ($parts as $n => $part) {
            // "James · Harbor Foods": the person, then the company.
            $names[] = self::name("n-f{$n}", self::FILE_IS[$file->kind] ?? ($n === 0 && count($parts) > 1 ? 'person' : 'company'), $part);
        }
        foreach ($people as $topic) {
            $names[] = ['id' => "n-{$topic['id']}", 'kind' => 'person', ...array_filter($topic['names'], self::isSafe(...))];
        }
        foreach (array_values($file->speaker_names ?? []) as $n => $speaker) {
            $names[] = self::name("n-s{$n}", 'person', $speaker);
        }
        foreach ($file->keyterms()->orderBy('id')->get() as $term) {
            $names[] = self::name("n-k{$term->id}", 'product', $term->term);
        }
        $known = [];

        return array_values(array_filter($names, static function (?array $name) use (&$known): bool {
            $words = array_diff_key($name ?? [], ['id' => 0, 'kind' => 0]);
            $isNew = array_diff(array_map(static fn (string $word): string => Text::fold($word, KeyFacts::guessLang($word)), $words), $known) !== [];
            array_push($known, ...array_map(static fn (string $word): string => Text::fold($word, KeyFacts::guessLang($word)), array_values($words)));

            return $isNew;
        }));
    }

    /** @return array{id: string, kind: string, en?: string, ar?: string, ur?: string}|null */
    private static function name(string $id, string $kind, mixed $text, ?string $language = null): ?array
    {
        $text = is_string($text) ? trim($text) : '';
        if ($text === '' || ! self::isSafe($text)) {
            return null;
        }
        $script = preg_match('/\p{Arabic}/u', $text) !== 1 ? 'en' : ($language === 'ur' || KeyFacts::guessLang($text) === 'ur' ? 'ur' : 'ar');

        return ['id' => $id, 'kind' => $kind, $script => $text];
    }

    private static function isSafe(string $name): bool
    {
        return preg_match('/\p{N}/u', $name) !== 1
            && array_filter(KeyFacts::read($name), static fn ($fact): bool => in_array($fact->kind, self::NUMBERS, true)) === [];
    }
}
