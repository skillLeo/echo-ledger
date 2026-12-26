<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use RuntimeException;

/**
 * What people often forget to say in a call, for each kind of work (resources/madad/draft/often_forgotten.json). A model says
 * which of them were talked about; the questions are ours. Nobody fills one in by himself: the owner asks the other side, writes
 * it, or leaves it.
 *
 * @phpstan-type Question array{id: string, en: string, ar: string, ur: string}
 */
final class OftenForgotten
{
    public const MOST = 2;

    /** @var array<string, list<Question>>|null */
    private static ?array $kinds = null;

    /**
     * The first ones that nobody spoke of. A kind of work that we do not know has none.
     *
     * @param  list<string>  $talked
     * @return list<Question>
     */
    public static function of(?string $work, array $talked): array
    {
        return array_slice(array_values(array_filter(self::kinds()[$work ?? ''] ?? [], static fn (array $one): bool => ! in_array($one['id'], $talked, true))), 0, self::MOST);
    }

    /** @return array<string, array<string, string>> for the question to a model: id => what it is, by kind of work */
    public static function asked(): array
    {
        return array_map(static fn (array $questions): array => array_column($questions, 'en', 'id'), self::kinds());
    }

    /** @return array<string, list<Question>> */
    public static function kinds(): array
    {
        return self::$kinds ??= (json_decode((string) file_get_contents(dirname(__DIR__, 5).'/resources/madad/draft/often_forgotten.json'), true) ?? throw new RuntimeException('The list of what people forget to say cannot be read.'))['kinds'];
    }
}
