<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Exceptions\ApiError;
use App\Services\Madad\Reading\NotRead;
use Closure;
use Throwable;

/**
 * A writer whose lines say the same in both languages, or were written twice. Only the lines that differ are asked for once more,
 * in one question. What still differs stays as it was written first: the gates behind it (PageLines) let none of it out.
 *
 * @phpstan-import-type Sent from PageWriter
 */
final class WritesAgain implements PageWriter
{
    public function __construct(private readonly PageWriter $writer) {}

    public function write(array $points, array $languages, Closure $pay): array
    {
        $written = $this->writer->write($points, $languages, $pay);
        $again = [];
        // A point that was left out in both languages was left out on purpose.
        foreach (count($languages) === 2 ? array_filter($points, static fn (array $point): bool => ($written[$point['id']] ?? []) !== []) : [] as $point) {
            $why = self::why($written[$point['id']], $languages);
            if ($why !== []) {
                $again[] = [...$point, 'again' => 'Last time the two languages did not say the same ('.implode(', ', $why).'). Write both anew, so that they do.'];
            }
        }
        if ($again === []) {
            return $written;
        }
        try {
            $second = $this->writer->write($again, $languages, $pay);
        } catch (Throwable $e) {
            $e instanceof NotRead || $e instanceof ApiError ? null : report($e);

            return $written; // The first answer is there and paid for.
        }
        foreach (array_column($again, 'id') as $id) {
            if (isset($second[$id]) && self::why($second[$id], $languages) === []) {
                $written[$id] = $second[$id];
            }
        }

        return $written;
    }

    /**
     * @param  array<string, array{label: string, text: string}>  $words
     * @param  non-empty-list<string>  $languages
     * @return list<string> what is different, in a word for the writer; empty: nothing
     */
    private static function why(array $words, array $languages): array
    {
        // An English "he" is somebody the two talked about; in Arabic and Urdu the verb itself speaks to a man or a woman.
        $isOne = static fn (string $language): bool => $language !== 'en' && HeOrShe::in(TwoLanguages::line($words[$language] ?? []), $language) !== null;

        return match (true) {
            array_any($languages, static fn (string $language): bool => TwoLanguages::line($words[$language] ?? []) === '') => ['one language is empty'],
            TwoLanguages::look($words, $languages) !== BothSay::Same => TwoLanguages::differ(TwoLanguages::line($words[$languages[0]]), $languages[0], TwoLanguages::line($words[$languages[1]]), $languages[1]),
            array_any($languages, $isOne) => ['a form that fits only a man or only a woman'],
            default => [],
        };
    }
}
