<?php

declare(strict_types=1);

namespace App\Services\Madad\Signing;

use RuntimeException;

/**
 * The standard sentences of an agreement to sign, from one table (resources/madad/sign/standard_sentences.json): each with its
 * country, language, version, whether a lawyer has read it, and whether it is on. Nobody promises what one of them is worth.
 *
 * @phpstan-type Row array{id: string, country: string, language: string, version: int, checked_by_lawyer: bool, on: bool, text: string}
 */
final class StandardSentences
{
    /** @var list<Row>|null */
    private static ?array $rows = null;

    /**
     * The sentences that are on, each in its newest version: id => what it says by language.
     *
     * @return array<string, array{version: int, isChecked: bool, text: array<string, string>}>
     */
    public static function all(): array
    {
        $all = [];
        foreach (self::rows() as $row) {
            if (! $row['on'] || $row['version'] < ($all[$row['id']]['version'] ?? 0)) {
                continue;
            }
            $is = ($all[$row['id']]['version'] ?? 0) === $row['version'] ? $all[$row['id']] : ['version' => $row['version'], 'isChecked' => true, 'text' => []];
            $all[$row['id']] = ['version' => $row['version'], 'isChecked' => $is['isChecked'] && $row['checked_by_lawyer'], 'text' => [...$is['text'], $row['language'] => $row['text']]];
        }

        return $all;
    }

    /** Whether the owner still has to ask a lawyer about one of them. */
    public static function needALawyer(): bool
    {
        return array_any(self::all(), static fn (array $one): bool => ! $one['isChecked']);
    }

    /** @return list<Row> */
    public static function rows(): array
    {
        if (self::$rows === null) {
            $rows = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/resources/madad/sign/standard_sentences.json'), true, flags: JSON_THROW_ON_ERROR)['sentences'] ?? [];
            self::$rows = $rows === [] ? throw new RuntimeException('standard_sentences.json is empty.') : $rows;
        }

        return self::$rows;
    }
}
