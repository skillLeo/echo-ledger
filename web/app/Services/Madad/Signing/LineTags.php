<?php

declare(strict_types=1);

namespace App\Services\Madad\Signing;

use App\Services\Madad\Agreed\Page;
use App\Services\Madad\ProjectFacts;

/**
 * Where each line of an agreement comes from, for its owner alone: from the call, from the confirmed page, added by them, a standard
 * sentence, or changed in a later version. It is read from the page it was made from, and never from what a line says about itself.
 */
final class LineTags
{
    /** @return array<string, list<array{0: string, 1: array<string, string>}>> by line: keys of SignWords with their values */
    public static function of(ProjectFacts $door, string $sourceId, int $sourceVersion, Page $agreement): array
    {
        $first = array_column($door->page($sourceId)?->versions()[0]['points'] ?? [], null, 'id');
        $hasCall = $door->callOfPage($sourceId) !== null;
        $tags = [];
        foreach ($agreement->body()['points'] as $line) {
            $changed = self::changedIn($agreement, $line);
            $isStandard = ($line['tag'] ?? null) === 'standard sentence';
            $wasInCall = $hasCall && isset($first[$line['id']]) && ($first[$line['id']]['tag'] ?? null) !== 'added after the call';
            $tags[$line['id']] = match (true) {
                $changed !== null => [['tag_new', ['version' => (string) $changed]]],
                $isStandard => [['tag_std', []]],
                str_starts_with($line['id'], AgreementMaker::OURS) => [['tag_you', []]],
                default => [...($wasInCall ? [['tag_call', []]] : []), ['tag_yes', ['version' => (string) $sourceVersion]]],
            };
        }

        return $tags;
    }

    /**
     * The version of the agreement in which the line got to be what it is; null when it is as it was in the first one.
     *
     * @param  array<string, mixed>  $line
     */
    private static function changedIn(Page $agreement, array $line): ?int
    {
        $versions = $agreement->versions();
        for ($at = count($versions) - 1; $at > 0; $at--) {
            if ((array_column($versions[$at - 1]['points'], null, 'id')[$line['id']] ?? null) !== $line) {
                return $at + 1;
            }
        }

        return null;
    }
}
