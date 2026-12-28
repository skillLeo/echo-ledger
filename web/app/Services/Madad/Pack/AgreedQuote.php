<?php

declare(strict_types=1);

namespace App\Services\Madad\Pack;

use App\Services\Madad\Agreed\AgreedPage;
use App\Services\Madad\Shown\Clock;
use App\Services\Madad\Shown\PeopleWords;
use Illuminate\Support\Carbon;

/**
 * The newest page of a project that both sides said yes to, quoted: its day, and its lines of prices, days and tasks word for word, under
 * "On the page of 14 January" (docs/MADAD_PACK.md, section 6). It says what stands on that page and nothing else: it is under no topic, no
 * check compares anything with it, and every fact and every deal is as if it were not there.
 *
 * What the other side asks for since, on a page that waits for our user, stands beside it, word for word too. When something of it cannot
 * be quoted, all of it is left out and reported: half of it would say something else, and everything around it goes on.
 *
 * @phpstan-type Page array{id: string, version: int, at: string, about: string, lines: list<array{group: string, by?: string, text: string, lang: string}>, asked?: list<array{by: string, out?: true, text: string, lang: string, page: string}>, cut?: true}
 */
final class AgreedQuote
{
    /** @return Page|null */
    public static function of(Known $known, string $lang): ?array
    {
        return rescue(static fn (): ?array => self::quote($known, $lang));
    }

    /** @return Page|null */
    private static function quote(Known $known, string $lang): ?array
    {
        $agreed = $known->pages[0] ?? null;
        if ($agreed === null) {
            return null;
        }
        $words = PeopleWords::in($lang);
        $at = (string) $known->at(Carbon::createFromTimestamp($agreed->at()));
        $asked = [];
        foreach (array_filter($known->asked, static fn (AgreedPage $page): bool => $page->at() >= $agreed->at()) as $page) {
            array_push($asked, ...array_map(static fn (array $one): array => array_filter(['by' => $one['who'], 'out' => $one['out'], 'text' => $one['text'], 'lang' => $one['lang'], 'page' => $page->id]), $page->asked($lang)));
        }

        return array_filter([
            'id' => $agreed->id, 'version' => $agreed->page->version(), 'at' => $at, 'about' => $words->w('agreed.onPage', ['day' => (new Clock($words, $known->zone))->short($at)]),
            'lines' => array_map(static fn (array $line): array => array_filter(array_diff_key($line, ['day' => 0])), $agreed->lines($lang)), 'asked' => $asked,
        ]) + ['lines' => []];
    }
}
